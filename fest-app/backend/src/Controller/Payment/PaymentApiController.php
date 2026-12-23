<?php

declare(strict_types=1);

namespace App\Controller\Payment;

use App\Dto\Payment\PaymentStatusDTO;
use App\Entity\Inscripcion;
use App\Entity\Subscription;
use App\Entity\Usuario;
use App\Enum\SubscriptionStatus;
use App\Repository\InscripcionRepository;
use App\Repository\PaymentRepository;
use App\Repository\SubscriptionRepository;
use App\Service\Payment\PaymentFactory;
use App\Service\Payment\PaymentProcessor;
use App\Service\Payment\RedsysService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * API endpoints para el frontend de usuario.
 *
 * Versión completa con los TODOs resueltos:
 *   - status()         → polling real desde PaymentRepository
 *   - mySubscription() → estado de suscripción del usuario
 *   - myPayments()     → historial paginado
 */
#[Route('/api/payments', name: 'api_payment_')]
#[IsGranted('ROLE_USER')]
final class PaymentApiController extends AbstractController
{
    public function __construct(
        private readonly PaymentFactory          $paymentFactory,
        private readonly PaymentProcessor        $processor,
        private readonly RedsysService           $redsys,
        private readonly Security                $security,
        private readonly PaymentRepository       $paymentRepository,
        private readonly SubscriptionRepository  $subscriptionRepository,
        private readonly InscripcionRepository   $inscripcionRepository,
        private readonly EntityManagerInterface  $em,
        private readonly LoggerInterface         $logger,
    ) {}

    // ─── Alta de suscripción ──────────────────────────────────────────────────

    /**
     * POST /api/payments/subscription/init
     */
    #[Route('/subscription/init', name: 'subscription_init', methods: ['POST'])]
    public function initSubscription(Request $request): JsonResponse
    {
        /** @var Usuario $user */
        $user = $this->security->getUser();

        $result = $this->em->wrapInTransaction(function () use ($user, $request) {
            $this->em->refresh($user, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            $existing = $this->subscriptionRepository->findOneBy([
                'usuario' => $user,
                'status' => [SubscriptionStatus::Active, SubscriptionStatus::Unpaid],
            ]);
            if ($existing || $this->paymentRepository->findOneBy([
                'usuario' => $user,
                'type' => \App\Enum\PaymentType::SubscriptionInit,
                'status' => \App\Enum\PaymentStatus::Pending,
            ])) {
                return null;
            }
            // Se mantiene la cuota vigente hasta definir su configuración por entidad.
            $subscription = new Subscription($user, 1500);
            $this->em->persist($subscription);
            return $this->paymentFactory->createSubscriptionInitPayment(
                $user, $subscription, $request->getClientIp() ?? '0.0.0.0',
            );
        });
        if ($result === null) {
            return $this->json(['error' => 'Ya existe una suscripción activa o pendiente.'], Response::HTTP_CONFLICT);
        }
        ['payment' => $payment, 'form' => $form] = $result;

        return $this->json([
            'paymentId'         => (string) $payment->getId(),
            'redsysEndpointUrl' => $this->redsys->getEndpointUrl(),
            'redsysParams'      => $form,
        ]);
    }

    // ─── Estado de suscripción del usuario ────────────────────────────────────

    /**
     * GET /api/payments/subscription/my
     *
     * Devuelve el estado de la suscripción activa del usuario.
     * Nunca expone cardToken — solo cardMaskDisplay.
     */
    #[Route('/subscription/my', name: 'subscription_my', methods: ['GET'])]
    public function mySubscription(): JsonResponse
    {
        /** @var Usuario $user */
        $user = $this->security->getUser();

        // Buscar primera suscripción no cancelada (puede estar activa, unpaid, etc.)
        $subscription = $this->subscriptionRepository->findOneBy(
            ['usuario' => $user],
            ['createdAt' => 'DESC'],
        );

        if ($subscription === null) {
            return $this->json(null, Response::HTTP_NOT_FOUND);
        }

        return $this->json($this->serializeSubscription($subscription));
    }

    // ─── Historial de pagos del usuario ───────────────────────────────────────

    /**
     * GET /api/payments/my?page=1&itemsPerPage=20
     */
    #[Route('/my', name: 'my_payments', methods: ['GET'])]
    public function myPayments(Request $request): JsonResponse
    {
        /** @var Usuario $user */
        $user         = $this->security->getUser();
        $page         = max(1, (int) $request->query->get('page', 1));
        $itemsPerPage = min(50, max(1, (int) $request->query->get('itemsPerPage', 20)));

        [$payments, $total] = $this->paymentRepository->findByUsuario(
            $user, $page, $itemsPerPage, [
                'status' => $request->query->getString('status'),
                'type' => $request->query->getString('type'),
                'dateFrom' => $request->query->getString('dateFrom'),
                'dateTo' => $request->query->getString('dateTo'),
            ],
        );

        $totalPages = (int) ceil($total / $itemsPerPage);

        return $this->json([
            'hydra:member'     => array_map(fn($p) => $this->serializePaymentSummary($p), $payments),
            'hydra:totalItems' => $total,
            'hydra:view'       => [
                'page'         => $page,
                'itemsPerPage' => $itemsPerPage,
                'totalPages'   => $totalPages,
                'hasNext'      => $page < $totalPages,
                'hasPrevious'  => $page > 1,
            ],
        ]);
    }

    // ─── Pago de actividad ────────────────────────────────────────────────────

    /**
     * POST /api/payments/activity/{inscripcionId}
     */
    #[Route('/activity/{inscripcionId}', name: 'activity', methods: ['POST'])]
    public function payActivity(string $inscripcionId, Request $request): JsonResponse
    {
        /** @var Usuario $user */
        $user        = $this->security->getUser();
        $inscripcion = $this->inscripcionRepository->find($inscripcionId);

        if ($inscripcion === null) {
            return $this->json(['error' => 'Inscripción no encontrada'], Response::HTTP_NOT_FOUND);
        }

        if ($inscripcion->getUsuario()?->getId() !== $user->getId()) {
            return $this->json(['error' => 'Sin acceso'], Response::HTTP_FORBIDDEN);
        }

        if ($inscripcion->estaPagada()) {
            return $this->json(['error' => 'Esta inscripción ya está pagada'], Response::HTTP_CONFLICT);
        }

        $reserve = function (bool $forceRedirect = false) use ($user, $inscripcion, $request): array {
            $this->em->refresh($inscripcion, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            if ($inscripcion->getUsuario()?->getId() !== $user->getId()
                || $inscripcion->getEstadoInscripcion() === \App\Enum\EstadoInscripcionEnum::CANCELADA
                || $inscripcion->estaPagada() || $inscripcion->importePendienteCents() <= 0
                || $this->paymentRepository->findPendingForActivity($inscripcion) !== null) {
                throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException('Inscripción no disponible para un nuevo pago.');
            }
            return $this->paymentFactory->createActivityPayment(
                $user, $inscripcion, $inscripcion->importePendienteCents(),
                $request->getClientIp() ?? '0.0.0.0', $forceRedirect,
            );
        };
        $result = $this->em->wrapInTransaction(fn() => $reserve());

        $payment = $result['payment'];

        if (!$result['requiresRedirect']) {
            $chargeResult = $this->processor->chargeWithToken($payment);

            if ($chargeResult['success']) {
                return $this->json(['status' => 'paid', 'paymentId' => (string) $payment->getId()]);
            }

            if ($chargeResult['pending']) {
                return $this->json(['status' => 'pending', 'paymentId' => (string) $payment->getId()], Response::HTTP_ACCEPTED);
            }
            if ($chargeResult['requiresFallback']) {
                $fallback = $this->em->wrapInTransaction(fn() => $reserve(true));

                return $this->json([
                    'status'            => 'redirect_required',
                    'paymentId'         => (string) $fallback['payment']->getId(),
                    'redsysEndpointUrl' => $this->redsys->getEndpointUrl(),
                    'redsysParams'      => $fallback['form'],
                ]);
            }

            return $this->json(
                ['status' => 'failed', 'error' => 'El pago no pudo procesarse'],
                Response::HTTP_PAYMENT_REQUIRED,
            );
        }

        return $this->json([
            'status'            => 'redirect_required',
            'paymentId'         => (string) $payment->getId(),
            'redsysEndpointUrl' => $this->redsys->getEndpointUrl(),
            'redsysParams'      => $result['form'],
        ]);
    }

    // ─── Estado de un pago (polling) ──────────────────────────────────────────

    /**
     * GET /api/payments/{paymentId}/status
     *
     * El usuario solo puede consultar sus propios pagos.
     * ROLE_CONTABLE/ROLE_ADMIN ven cualquier pago (via PaymentAdminController).
     */
    #[Route('/{paymentId}/status', name: 'status', methods: ['GET'])]
    public function status(string $paymentId): JsonResponse
    {
        /** @var Usuario $user */
        $user    = $this->security->getUser();
        $payment = $this->paymentRepository->find($paymentId);

        if ($payment === null) {
            return $this->json(['error' => 'Pago no encontrado'], Response::HTTP_NOT_FOUND);
        }

        // Seguridad: el usuario solo puede ver sus propios pagos
        if ((string) $payment->getUsuario()->getId() !== (string) $user->getId()) {
            return $this->json(['error' => 'Sin acceso'], Response::HTTP_FORBIDDEN);
        }

        return $this->json(PaymentStatusDTO::fromEntity($payment));
    }

    // ─── Serializers privados ─────────────────────────────────────────────────

    private function serializeSubscription(\App\Entity\Subscription $s): array
    {
        return [
            'id'                => (string) $s->getId(),
            'status'            => $s->getStatus()->value,
            'statusLabel'       => $s->getStatus()->label(),
            'monthlyAmountCents'=> $s->getMonthlyAmountCents(),
            'nextBillingDate'   => $s->getNextBillingDate()?->format('Y-m-d'),
            'expiresAt'         => $s->getExpiresAt()?->format('Y-m-d'),
            'hasValidToken'     => $s->hasValidToken(),
            'cardMaskDisplay'   => $s->getCardMaskDisplay(),  // NUNCA cardToken
            'cardExpiry'        => $s->getCardExpiry(),
            'failedAttempts'    => $s->getFailedAttempts(),
            'maxFailedAttempts' => $s->getMaxFailedAttempts(),
            'retryCount'        => $s->getRetryCount(),
            'nextRetryDate'     => $s->getNextRetryDate()?->format('Y-m-d'),
            'definitivelyFailed'=> $s->isDefinitivelyFailed(),
            'createdAt'         => $s->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'activatedAt'       => $s->getActivatedAt()?->format(\DateTimeInterface::ATOM),
            'cancelledAt'       => $s->getCancelledAt()?->format(\DateTimeInterface::ATOM),
        ];
    }

    private function serializePaymentSummary(\App\Entity\Payment $p): array
    {
        return [
            'id'                => (string) $p->getId(),
            'status'            => $p->getStatus()->apiValue(),
            'statusLabel'       => $p->getStatus()->label(),
            'type'              => $p->getType()->value,
            'typeLabel'         => $p->getType()->label(),
            'method'            => $p->getMethod()->value,
            'amountCents'       => $p->getAmountCents(),
            'currency'          => $p->getCurrency(),
            'redsysOrder'       => $p->getRedsysOrder(),
            'attempts'          => $p->getAttempts(),
            'cardMaskDisplay'   => $p->getCardMaskDisplay(),
            'createdAt'         => $p->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'paidAt'            => $p->getPaidAt()?->format(\DateTimeInterface::ATOM),
            'failedAt'          => $p->getFailedAt()?->format(\DateTimeInterface::ATOM),
            'refundedAt'        => $p->getRefundedAt()?->format(\DateTimeInterface::ATOM),
            'refundedAmountCents' => $p->getRefundedAmountCents(),
        ];
    }
}
