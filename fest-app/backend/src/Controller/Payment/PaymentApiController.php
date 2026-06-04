<?php

declare(strict_types=1);

namespace App\Controller\Payment;

use App\Entity\Inscripcion;
use App\Entity\Subscription;
use App\Entity\Usuario;
use App\Enum\SubscriptionStatus;
use App\Repository\InscripcionRepository;
use App\Repository\SubscriptionRepository;
use App\Service\Payment\PaymentFactory;
use App\Service\Payment\PaymentProcessor;
use App\Service\Payment\RedsysService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * API endpoints para iniciar pagos desde el frontend.
 */
#[Route('/api/payments', name: 'api_payment_')]
#[IsGranted('ROLE_USER')]
final class PaymentApiController extends AbstractController
{
    public function __construct(
        private readonly PaymentFactory $paymentFactory,
        private readonly PaymentProcessor $processor,
        private readonly RedsysService $redsys,
        private readonly Security $security,
        private readonly SubscriptionRepository $subscriptionRepository,
        private readonly InscripcionRepository $inscripcionRepository,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Inicia el proceso de alta como socio (primer pago de suscripción).
     * Devuelve los parámetros para el formulario de redirección a Redsys.
     *
     * POST /api/payments/subscription/init
     */
    #[Route('/subscription/init', name: 'subscription_init', methods: ['POST'])]
    public function initSubscription(Request $request): JsonResponse
    {
        /** @var Usuario $user */
        $user = $this->security->getUser();

        // Verificar que no tiene ya una suscripción activa
        $existing = $this->subscriptionRepository->findOneBy([
            'usuario' => $user,
            'status'  => SubscriptionStatus::Active,
        ]);

        if ($existing !== null) {
            return $this->json(['error' => 'Ya tienes una suscripción activa'], Response::HTTP_CONFLICT);
        }

        // TODO: obtener importe mensual desde configuración de la entidad
        $monthlyAmountCents = 1500; // 15,00 EUR

        $subscription = new Subscription($user, $monthlyAmountCents);
        // Persistir suscripción antes de crear el pago
        // Em disponible via factory, pero mejor explícito aquí
        // $this->em->persist($subscription);

        ['payment' => $payment, 'form' => $form] = $this->paymentFactory->createSubscriptionInitPayment(
            usuario: $user,
            subscription: $subscription,
            clientIp: $request->getClientIp() ?? '0.0.0.0',
        );

        return $this->json([
            'paymentId'          => (string) $payment->getId(),
            'redsysEndpointUrl'  => $this->redsys->getEndpointUrl(),
            'redsysParams'       => $form,
        ]);
    }

    /**
     * Inicia el pago de una actividad (inscripción).
     * Si hay token válido, cobra directamente. Si no, devuelve formulario Redsys.
     *
     * POST /api/payments/activity/{inscripcionId}
     */
    #[Route('/activity/{inscripcionId}', name: 'activity', methods: ['POST'])]
    public function payActivity(string $inscripcionId, Request $request): JsonResponse
    {
        /** @var Usuario $user */
        $user = $this->security->getUser();

        $inscripcion = $this->inscripcionRepository->find($inscripcionId);

        if ($inscripcion === null) {
            return $this->json(['error' => 'Inscripción no encontrada'], Response::HTTP_NOT_FOUND);
        }

        // Verificar que la inscripción pertenece al usuario
        if ($inscripcion->getUsuario()?->getId() !== $user->getId()) {
            return $this->json(['error' => 'Sin acceso'], Response::HTTP_FORBIDDEN);
        }

        if ($inscripcion->estaPagada()) {
            return $this->json(['error' => 'Esta inscripción ya está pagada'], Response::HTTP_CONFLICT);
        }

        $amountCents = $inscripcion->getTotalCents();

        $result = $this->paymentFactory->createActivityPayment(
            usuario: $user,
            inscripcion: $inscripcion,
            amountCents: $amountCents,
            clientIp: $request->getClientIp() ?? '0.0.0.0',
        );

        $payment = $result['payment'];

        // Si hay token: cobrar inmediatamente
        if (!$result['requiresRedirect']) {
            $chargeResult = $this->processor->chargeWithToken($payment);

            if ($chargeResult['success']) {
                return $this->json([
                    'status'   => 'paid',
                    'paymentId' => (string) $payment->getId(),
                ]);
            }

            // Fallo del token: fallback a redirección
            if ($chargeResult['requiresFallback']) {
                // Crear un nuevo payment de redirección para la misma inscripción
                $fallbackResult = $this->paymentFactory->createActivityPayment(
                    usuario: $user,
                    inscripcion: $inscripcion,
                    amountCents: $amountCents,
                    clientIp: $request->getClientIp() ?? '0.0.0.0',
                );

                // Forzar redirección en fallback ignorando el token
                // (La factory detectará que el payment anterior falló y usará redirect)
                return $this->json([
                    'status'             => 'redirect_required',
                    'paymentId'          => (string) $fallbackResult['payment']->getId(),
                    'redsysEndpointUrl'  => $this->redsys->getEndpointUrl(),
                    'redsysParams'       => $fallbackResult['form'],
                ]);
            }

            return $this->json([
                'status' => 'failed',
                'error'  => 'El pago no pudo procesarse',
            ], Response::HTTP_PAYMENT_REQUIRED);
        }

        // Sin token: devolver formulario de redirección
        return $this->json([
            'status'             => 'redirect_required',
            'paymentId'          => (string) $payment->getId(),
            'redsysEndpointUrl'  => $this->redsys->getEndpointUrl(),
            'redsysParams'       => $result['form'],
        ]);
    }

    /**
     * Estado de un pago (polling desde el frontend mientras espera el webhook).
     *
     * GET /api/payments/{paymentId}/status
     */
    #[Route('/{paymentId}/status', name: 'status', methods: ['GET'])]
    public function status(string $paymentId): JsonResponse
    {
        /** @var Usuario $user */
        $user = $this->security->getUser();

        $payment = $this->paymentFactory // TODO: inject repository
            // placeholder — inject PaymentRepository
            ->createSubscriptionInitPayment; // <-- esto es un placeholder

        // Implementar con PaymentRepository
        return $this->json(['status' => 'pending']);
    }
}
