<?php

declare(strict_types=1);

namespace App\Service\Payment;

use App\Entity\Inscripcion;
use App\Entity\Payment;
use App\Entity\Subscription;
use App\Enum\PaymentMethod;
use App\Enum\PaymentStatus;
use App\Enum\PaymentType;
use App\Enum\SubscriptionStatus;
use App\Repository\PaymentRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Procesa las confirmaciones de pago (callbacks de Redsys y respuestas MIT).
 *
 * Es el único lugar donde Payment transiciona de estado. Garantiza idempotencia:
 * si un Payment ya está en estado terminal, no se vuelve a procesar.
 */
final class PaymentProcessor
{
    public function __construct(
        private readonly RedsysService $redsys,
        private readonly EntityManagerInterface $em,
        private readonly PaymentRepository $paymentRepository,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Procesa una notificación entrante de Redsys (webhook/callback).
     *
     * Debe llamarse SOLO después de validar la firma. Idempotente.
     *
     * @param array $decoded Parámetros ya decodificados de Ds_MerchantParameters
     * @return array{processed: bool, alreadyProcessed: bool, success: bool}
     */
    public function processNotification(array $decoded): array
    {
        $redsysOrder  = $decoded['Ds_Order'] ?? '';
        $responseCode = (string) ($decoded['Ds_Response'] ?? '9999');
        $authCode     = (string) ($decoded['Ds_AuthorisationCode'] ?? '');
        $token        = $decoded['Ds_Merchant_Identifier'] ?? null; // Token de tarjeta
        $cardNumber   = $decoded['Ds_Card_Number'] ?? null;          // Número enmascarado
        $cardExpiry   = $decoded['Ds_ExpiryDate'] ?? null;
        $cofTxnId     = $decoded['Ds_Merchant_Cof_Txnid'] ?? null;   // ID serie MIT

        if (empty($redsysOrder)) {
            $this->logger->error('Redsys notification missing Ds_Order');
            return ['processed' => false, 'alreadyProcessed' => false, 'success' => false];
        }

        $payment = $this->paymentRepository->findOneByRedsysOrder($redsysOrder);

        if ($payment === null) {
            $this->logger->error('Payment not found for Redsys order', ['order' => $redsysOrder]);
            return ['processed' => false, 'alreadyProcessed' => false, 'success' => false];
        }

        // IDEMPOTENCIA: si ya está en estado terminal, devolver OK sin reprocesar
        if ($payment->getStatus()->isTerminal()) {
            $this->logger->info('Payment already processed (idempotent skip)', [
                'order'  => $redsysOrder,
                'status' => $payment->getStatus()->value,
            ]);
            return ['processed' => true, 'alreadyProcessed' => true, 'success' => $payment->isPaid()];
        }

        $payment->setRedsysResponse($decoded);
        $success = $this->redsys->isSuccessResponse($responseCode);

        if ($success) {
            $payment->markAsPaid($authCode);

            // Guardar token si Redsys lo devuelve (primer pago con tokenización)
            $this->handleTokenFromNotification($payment, $token, $cardNumber, $cardExpiry, $cofTxnId);

            // Acciones post-pago según tipo
            $this->handlePostPaymentSuccess($payment);

        } else {
            $payment->markAsFailed("Redsys: {$responseCode}");
            $this->handlePostPaymentFailure($payment);
        }

        $this->em->flush();

        $this->logger->info('Redsys notification processed', [
            'order'        => $redsysOrder,
            'success'      => $success,
            'responseCode' => $responseCode,
            'type'         => $payment->getType()->value,
        ]);

        return ['processed' => true, 'alreadyProcessed' => false, 'success' => $success];
    }

    /**
     * Ejecuta el cobro con token MIT directamente (síncrono).
     * Usado para actividades con token y renovaciones de suscripción.
     *
     * @return array{success: bool, payment: Payment, requiresFallback: bool}
     */
    public function chargeWithToken(Payment $payment): array
    {
        if ($payment->getMethod() !== PaymentMethod::RedsysToken) {
            throw new \LogicException('Payment method is not token');
        }

        // Obtener token desde la suscripción del usuario
        $subscription = $this->findActiveSubscriptionWithToken($payment);
        if ($subscription === null || !$subscription->hasValidToken()) {
            return ['success' => false, 'payment' => $payment, 'requiresFallback' => true];
        }

        $payment->incrementAttempts();

        $result = $this->redsys->chargeWithToken([
            'order'            => $payment->getRedsysOrder(),
            'amountCents'      => $payment->getAmountCents(),
            'currency'         => $payment->getCurrency(),
            'description'      => $this->buildDescription($payment),
            'cardToken'        => $subscription->getCardToken(),
            'cofTransactionId' => $payment->getCofTransactionId() ?? $subscription->getCofTransactionId() ?? '',
            'clientIp'         => $payment->getClientIp() ?? '127.0.0.1',
        ]);

        if ($result['success']) {
            $payment->markAsPaid($result['authCode'] ?? '');
            $payment->setRedsysResponse($result['rawResponse']);
            $this->handlePostPaymentSuccess($payment);
            $this->em->flush();

            return ['success' => true, 'payment' => $payment, 'requiresFallback' => false];
        }

        // Fallo del token: marcar como failed y señalizar para fallback si es actividad
        $payment->markAsFailed($result['errorMessage'] ?? 'Token charge failed');
        $payment->setRedsysResponse($result['rawResponse']);

        $isFallbackable = $payment->getType() === PaymentType::ActivityPayment;

        if (!$isFallbackable) {
            // Para suscripciones, registrar intento fallido
            $this->handlePostPaymentFailure($payment);
        }

        $this->em->flush();

        $this->logger->warning('Token charge failed', [
            'paymentId'        => $payment->getId(),
            'order'            => $payment->getRedsysOrder(),
            'requiresFallback' => $isFallbackable,
            'error'            => $result['errorMessage'],
        ]);

        return ['success' => false, 'payment' => $payment, 'requiresFallback' => $isFallbackable];
    }

    // -------------------------------------------------------------------------
    // Handlers post-pago
    // -------------------------------------------------------------------------

    private function handlePostPaymentSuccess(Payment $payment): void
    {
        match ($payment->getType()) {
            PaymentType::SubscriptionInit => $this->activateSubscription($payment),
            PaymentType::Subscription     => $this->renewSubscription($payment),
            PaymentType::ActivityPayment  => $this->confirmInscripcion($payment),
        };
    }

    private function handlePostPaymentFailure(Payment $payment): void
    {
        if ($payment->getType() === PaymentType::Subscription
            || $payment->getType() === PaymentType::SubscriptionInit) {
            $subscription = $payment->getSubscription();
            if ($subscription !== null) {
                $subscription->recordFailedAttempt();
            }
        }
    }

    private function activateSubscription(Payment $payment): void
    {
        $subscription = $payment->getSubscription();
        if ($subscription === null) {
            $this->logger->error('No subscription linked to SubscriptionInit payment', [
                'paymentId' => $payment->getId(),
            ]);
            return;
        }

        // Siguiente cobro: mismo día del mes siguiente
        $nextBilling = (new \DateTimeImmutable('today'))->modify('+1 month');
        $subscription->activate($nextBilling);

        $this->logger->info('Subscription activated', [
            'subscriptionId' => $subscription->getId(),
            'nextBilling'    => $nextBilling->format('Y-m-d'),
        ]);
    }

    private function renewSubscription(Payment $payment): void
    {
        $subscription = $payment->getSubscription();
        if ($subscription === null) {
            return;
        }

        $nextBilling = (new \DateTimeImmutable('today'))->modify('+1 month');
        $subscription->recordSuccessfulPayment($nextBilling);

        $this->logger->info('Subscription renewed', [
            'subscriptionId' => $subscription->getId(),
            'nextBilling'    => $nextBilling->format('Y-m-d'),
        ]);
    }

    private function confirmInscripcion(Payment $payment): void
    {
        $inscripcion = $payment->getInscripcion();
        if ($inscripcion === null) {
            $this->logger->error('No inscripcion linked to activity payment', [
                'paymentId' => $payment->getId(),
            ]);
            return;
        }

        // Confirmar todas las líneas de la inscripción
        // La lógica exacta depende de tu modelo de Inscripcion
        $inscripcion->confirmarPago($payment->getPaidAt());

        $this->logger->info('Inscripcion confirmed after payment', [
            'inscripcionId' => $inscripcion->getId(),
            'paymentId'     => $payment->getId(),
        ]);
    }

    // -------------------------------------------------------------------------
    // Token handling
    // -------------------------------------------------------------------------

    private function handleTokenFromNotification(
        Payment $payment,
        ?string $token,
        ?string $cardNumber,
        ?string $cardExpiry,
        ?string $cofTxnId,
    ): void {
        if ($token === null) {
            return; // Este pago no llevaba tokenización
        }

        $payment->setRedsysToken($token);
        $payment->setCardMaskDisplay($cardNumber);
        $payment->setCardExpiry($cardExpiry);
        $payment->setCofTransactionId($cofTxnId);

        // Propagar el token a la suscripción asociada
        $subscription = $payment->getSubscription();
        if ($subscription !== null) {
            $subscription->setCardToken($token);
            $subscription->setCardMaskDisplay($cardNumber);
            $subscription->setCardExpiry($cardExpiry);
            if ($cofTxnId !== null) {
                $subscription->setCofTransactionId($cofTxnId);
            }

            $this->logger->info('Card token saved to subscription', [
                'subscriptionId' => $subscription->getId(),
                'cardMask'       => $cardNumber,
            ]);
        }
    }

    private function findActiveSubscriptionWithToken(Payment $payment): ?Subscription
    {
        // Primero intenta desde la suscripción directamente enlazada
        $subscription = $payment->getSubscription();
        if ($subscription !== null && $subscription->hasValidToken()) {
            return $subscription;
        }

        // Para pagos de actividad, buscar suscripción activa del usuario
        return $this->em->getRepository(Subscription::class)->findOneBy([
            'usuario' => $payment->getUsuario(),
            'status'  => SubscriptionStatus::Active,
        ]);
    }

    private function buildDescription(Payment $payment): string
    {
        return match ($payment->getType()) {
            PaymentType::Subscription     => 'Cuota mensual de socio',
            PaymentType::SubscriptionInit => 'Cuota de socio - primer pago',
            PaymentType::ActivityPayment  => 'Pago de actividad',
        };
    }
}
