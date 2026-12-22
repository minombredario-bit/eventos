<?php

declare(strict_types=1);

namespace App\Service\Payment;

use App\Entity\Inscripcion;
use App\Entity\Payment;
use App\Entity\Subscription;
use App\Entity\Usuario;
use App\Enum\PaymentMethod;
use App\Enum\PaymentType;
use App\Repository\PaymentRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Crea objetos Payment y genera los datos necesarios para iniciar el pago.
 *
 * Responsabilidades:
 * - Crear la entidad Payment y persistirla
 * - Generar el formulario de redirección a Redsys
 * - Detectar si debe usar token o redirección
 */
final class PaymentFactory
{
    public function __construct(
        private readonly RedsysService $redsys,
        private readonly EntityManagerInterface $em,
        private readonly PaymentRepository $paymentRepository,
        private readonly UrlGeneratorInterface $urlGenerator,
        #[Autowire('%app.redsys.currency%')]
        private readonly string $currency,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Inicia el pago del primer mes de una suscripción via redirección a Redsys.
     * Solicita tokenización para cobros futuros.
     *
     * @return array{payment: Payment, form: array}
     */
    public function createSubscriptionInitPayment(
        Usuario $usuario,
        Subscription $subscription,
        string $clientIp,
    ): array {
        $payment = new Payment(
            usuario: $usuario,
            type: PaymentType::SubscriptionInit,
            method: PaymentMethod::RedsysRedirect,
            amountCents: $subscription->getMonthlyAmountCents(),
            currency: $this->currency,
        );
        $payment->setSubscription($subscription);
        $payment->setClientIp($clientIp);

        $this->em->persist($payment);
        $this->em->flush();

        $form = $this->redsys->buildRedirectParams([
            'order'           => $payment->getRedsysOrder(),
            'amountCents'     => $payment->getAmountCents(),
            'currency'        => $payment->getCurrency(),
            'description'     => 'Cuota de socio - primer pago',
            'urlOk'           => $this->urlGenerator->generate('payment_ok', ['order' => $payment->getRedsysOrder()], UrlGeneratorInterface::ABSOLUTE_URL),
            'urlKo'           => $this->urlGenerator->generate('payment_ko', ['order' => $payment->getRedsysOrder()], UrlGeneratorInterface::ABSOLUTE_URL),
            'urlNotification' => $this->urlGenerator->generate('payment_notification', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'clientIp'        => $clientIp,
            'requestToken'    => true, // Solicitar tokenización
        ]);

        $this->logger->info('Subscription init payment created', [
            'paymentId'      => $payment->getId(),
            'redsysOrder'    => $payment->getRedsysOrder(),
            'subscriptionId' => $subscription->getId(),
        ]);

        return ['payment' => $payment, 'form' => $form];
    }

    /**
     * Crea un pago puntual de actividad.
     * Si hay token válido, usa MIT. Si no, redirige a Redsys.
     *
     * @return array{payment: Payment, form: array|null, requiresRedirect: bool}
     */
    public function createActivityPayment(
        Usuario $usuario,
        Inscripcion $inscripcion,
        int $amountCents,
        string $clientIp,
        bool $forceRedirect = false,
    ): array {
        $subscription = $forceRedirect ? null : $this->findActiveSubscriptionWithToken($usuario);
        $useToken     = $subscription !== null && $subscription->hasValidToken();

        $method  = $useToken ? PaymentMethod::RedsysToken : PaymentMethod::RedsysRedirect;
        $payment = new Payment(
            usuario: $usuario,
            type: PaymentType::ActivityPayment,
            method: $method,
            amountCents: $amountCents,
            currency: $this->currency,
        );
        $payment->setInscripcion($inscripcion);
        $payment->setClientIp($clientIp);

        if ($useToken && $subscription !== null) {
            $payment->setCofTransactionId($subscription->getCofTransactionId());
        }

        $this->em->persist($payment);
        $this->em->flush();

        if ($useToken) {
            // El cobro se ejecutará inmediatamente en el servicio de cobro
            $this->logger->info('Activity payment via token created', [
                'paymentId' => $payment->getId(),
                'inscripcionId' => $inscripcion->getId(),
            ]);

            return ['payment' => $payment, 'form' => null, 'requiresRedirect' => false];
        }

        // Sin token: generar formulario de redirección
        $form = $this->redsys->buildRedirectParams([
            'order'           => $payment->getRedsysOrder(),
            'amountCents'     => $payment->getAmountCents(),
            'currency'        => $payment->getCurrency(),
            'description'     => 'Pago de actividad',
            'urlOk'           => $this->urlGenerator->generate('payment_ok', ['order' => $payment->getRedsysOrder()], UrlGeneratorInterface::ABSOLUTE_URL),
            'urlKo'           => $this->urlGenerator->generate('payment_ko', ['order' => $payment->getRedsysOrder()], UrlGeneratorInterface::ABSOLUTE_URL),
            'urlNotification' => $this->urlGenerator->generate('payment_notification', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'clientIp'        => $clientIp,
        ]);

        $this->logger->info('Activity payment via redirect created', [
            'paymentId' => $payment->getId(),
            'inscripcionId' => $inscripcion->getId(),
        ]);

        return ['payment' => $payment, 'form' => $form, 'requiresRedirect' => true];
    }

    /**
     * Crea un pago MIT de renovación de suscripción.
     * Solo se llama desde el comando de cobro periódico.
     */
    public function createSubscriptionRenewalPayment(Subscription $subscription): Payment
    {
        if (!$subscription->hasValidToken()) {
            throw new \LogicException('Cannot create renewal payment: subscription has no valid token');
        }

        $payment = new Payment(
            usuario: $subscription->getUsuario(),
            type: PaymentType::Subscription,
            method: PaymentMethod::RedsysToken,
            amountCents: $subscription->getMonthlyAmountCents(),
            currency: $this->currency,
        );
        $payment->setSubscription($subscription);
        $payment->setCofTransactionId($subscription->getCofTransactionId());
        // Para MIT usamos la IP '127.0.0.1' o la última IP conocida del usuario
        $payment->setClientIp('127.0.0.1');

        $this->em->persist($payment);
        // No flush aquí — lo hace el caller para controlar la transacción

        return $payment;
    }

    private function findActiveSubscriptionWithToken(Usuario $usuario): ?Subscription
    {
        // Busca una suscripción activa con token del usuario
        // Implementar en SubscriptionRepository
        return $this->em->getRepository(Subscription::class)
            ->findOneBy([
                'usuario' => $usuario,
                'status'  => \App\Enum\SubscriptionStatus::Active,
            ]);
    }
}
