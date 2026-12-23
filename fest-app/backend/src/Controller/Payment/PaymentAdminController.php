<?php

declare(strict_types=1);

namespace App\Controller\Payment;

use App\Dto\Payment\EconomicSummaryDTO;
use App\Dto\Payment\PaymentDetailDTO;
use App\Dto\Payment\PaymentListItemDTO;
use App\Dto\Payment\PaymentStatusDTO;
use App\Entity\Subscription;
use App\Entity\Usuario;
use App\Enum\SubscriptionStatus;
use App\Event\SubscriptionCancelledEvent;
use App\Repository\PaymentMemberSearch;
use App\Repository\PaymentRepository;
use App\Repository\SubscriptionRepository;
use App\Service\Payment\RefundService;
use App\Service\Payment\PaymentProcessor;
use App\Service\Payment\PaymentFactory;
use Doctrine\ORM\EntityManagerInterface;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Endpoints del panel de contabilidad / administración.
 *
 * Seguridad:
 *   - ROLE_CONTABLE : GET (listado, detalle, status, resumen, export)
 *   - ROLE_CONTABLE : POST retry (reintento cobro)
 *   - ROLE_ADMIN_ENTIDAD    : POST refund (reembolso)
 *   - ROLE_ADMIN_ENTIDAD    : POST cancel-subscription
 *
 * El guard de Symfony valida en cada endpoint. El frontend también aplica
 * el contableGuard, pero la fuente de verdad es siempre el backend.
 */
#[Route('/api/admin/payments', name: 'api_admin_payment_')]
final class PaymentAdminController extends AbstractController
{
    private function entidadScope(): ?\App\Entity\Entidad
    {
        if ($this->security->isGranted('ROLE_SUPERADMIN')) {
            return null;
        }

        return $this->security->getUser()?->getEntidad()
            ?? throw $this->createAccessDeniedException('El usuario no tiene entidad asignada.');
    }

    private function canAccessOwner(\App\Entity\Usuario $owner): bool
    {
        $scope = $this->entidadScope();

        return $scope === null || $scope === $owner->getEntidad();
    }

    public function __construct(
        private readonly PaymentRepository        $paymentRepository,
        private readonly SubscriptionRepository   $subscriptionRepository,
        private readonly RefundService            $refundService,
        private readonly PaymentProcessor         $processor,
        private readonly PaymentFactory           $paymentFactory,
        private readonly EntityManagerInterface   $em,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly Security                 $security,
        private readonly LoggerInterface          $logger,
    ) {}

    // ─── Listado ──────────────────────────────────────────────────────────────

    /**
     * GET /api/admin/payments?status=paid&type=subscription&dateFrom=2025-01-01&...
     */
    #[Route('', name: 'list', methods: ['GET'])]
    #[IsGranted('ROLE_CONTABLE')]
    public function list(Request $request): JsonResponse
    {
        $page         = max(1, (int) $request->query->get('page', 1));
        $itemsPerPage = min(100, max(1, (int) $request->query->get('itemsPerPage', 30)));

        $filters = [
            'entidad' => $this->entidadScope(),
            'search' => trim($request->query->getString('search')),
        ] + array_filter([
            'userId'         => $request->query->get('user'),
            'subscriptionId' => $request->query->get('subscription'),
            'inscripcionId'  => $request->query->get('inscripcion'),
            'status'         => $request->query->get('status'),
            'type'           => $request->query->get('type'),
            'method'         => $request->query->get('method'),
            'dateFrom'       => $request->query->get('dateFrom'),
            'dateTo'         => $request->query->get('dateTo'),
            'amountMin'      => $request->query->get('amountMin'),
            'amountMax'      => $request->query->get('amountMax'),
        ]);

        [$payments, $total] = $this->paymentRepository->findByFilters($filters, $page, $itemsPerPage);

        $dtos = array_map(fn($p) => PaymentListItemDTO::fromEntity($p), $payments);

        return $this->json([
            'hydra:member'     => $dtos,
            'hydra:totalItems' => $total,
            'hydra:view'       => [
                'page'         => $page,
                'itemsPerPage' => $itemsPerPage,
                'totalPages'   => (int) ceil($total / $itemsPerPage),
                'hasNext'      => ($page * $itemsPerPage) < $total,
                'hasPrevious'  => $page > 1,
            ],
        ]);
    }

    // ─── Detalle ──────────────────────────────────────────────────────────────

    /**
     * GET /api/admin/payments/{id}
     * ROLE_CONTABLE ve el DTO sin redsysResponse.
     */
    #[Route('/{id}', name: 'detail', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    #[IsGranted('ROLE_CONTABLE')]
    public function detail(string $id): JsonResponse
    {
        $payment = $this->paymentRepository->find($id);

        if ($payment === null || !$this->canAccessOwner($payment->getUsuario())) {
            return $this->json(['error' => 'Pago no encontrado'], Response::HTTP_NOT_FOUND);
        }


        return $this->json(PaymentDetailDTO::fromEntity($payment, false));
    }

    // ─── Reembolso ────────────────────────────────────────────────────────────

    /**
     * POST /api/admin/payments/{id}/refund
     * Body: { "amountCents": 1500, "expectedRefundedCents": 0 }
     *
     * Solo ROLE_ADMIN_ENTIDAD puede reembolsar.
     */
    #[Route('/{id}/refund', name: 'refund', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN_ENTIDAD')]
    public function refund(string $id, Request $request): JsonResponse
    {
        $payment = $this->paymentRepository->find($id);

        if ($payment === null || !$this->canAccessOwner($payment->getUsuario())) {
            return $this->json(['error' => 'Pago no encontrado'], Response::HTTP_NOT_FOUND);
        }

        if (!$payment->isRefundable()) {
            return $this->json([
                'error' => sprintf(
                    'El pago no es reembolsable (estado: %s, reembolsable: %d cents)',
                    $payment->getStatus()->apiValue(),
                    $payment->getRefundableAmountCents(),
                ),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $body = json_decode($request->getContent(), true);
        $amountCents = $body['amountCents'] ?? null;
        $expected = $body['expectedRefundedCents'] ?? null;
        if (!is_int($amountCents) || $amountCents <= 0 || !is_int($expected) || $expected < 0) {
            return $this->json(['error' => 'Importes de devolución no válidos.'], Response::HTTP_BAD_REQUEST);
        }

        /** @var Usuario $admin */
        $admin = $this->security->getUser();

        try {
            $this->refundService->refund(
                payment:        $payment,
                amountCents:    $amountCents,
                refundedByUuid: (string) $admin->getId(),
                expectedRefundedCents: $expected,
            );
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (\RuntimeException $e) {
            $this->logger->error('Refund failed in admin controller', [
                'paymentId' => $id,
                'error'     => $e::class,
            ]);
            return $this->json(['error' => 'El reembolso no pudo completarse en Redsys.'], Response::HTTP_BAD_GATEWAY);
        }

        $this->logger->info('Payment refunded by admin', [
            'paymentId'   => $id,
            'amountCents' => $amountCents,
            'adminId'     => $admin->getId(),
        ]);

        return $this->json(PaymentDetailDTO::fromEntity($payment, false));
    }

    // ─── Reintentar cobro MIT ─────────────────────────────────────────────────

    /**
     * POST /api/admin/payments/{id}/retry
     *
     * Solo para pagos de suscripción fallidos.
     * ROLE_CONTABLE puede reintentar.
     */
    #[Route('/{id}/retry', name: 'retry', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    #[IsGranted('ROLE_CONTABLE')]
    public function retry(string $id, Request $request): JsonResponse
    {
        $payment = $this->paymentRepository->find($id);

        if ($payment === null || !$this->canAccessOwner($payment->getUsuario())) {
            return $this->json(['error' => 'Pago no encontrado'], Response::HTTP_NOT_FOUND);
        }

        if (!$payment->isFailed()) {
            return $this->json(['error' => 'Solo se pueden reintentar pagos fallidos'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($payment->getType() === \App\Enum\PaymentType::ActivityPayment) {
            return $this->json(['error' => 'Los pagos de actividad no se reintentan por admin'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $subscription = $payment->getSubscription();
        if (!$subscription || $payment->getType() !== \App\Enum\PaymentType::Subscription) {
            return $this->json(['error' => 'No es una renovación.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $payment = $this->em->wrapInTransaction(function () use ($subscription, $payment) {
            $this->em->refresh($subscription, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            $latest = $this->paymentRepository->findOneBy(['subscription' => $subscription], ['createdAt' => 'DESC', 'id' => 'DESC']);
            if ($latest !== $payment || !$subscription->isRetryDue() || !$subscription->hasValidToken()
                || !$subscription->hasRetriesLeft() || $this->paymentRepository->hasPendingForSubscription($subscription)) {
                return null;
            }
            $subscription->incrementRetryCount();
            return $this->paymentFactory->createSubscriptionRenewalPayment($subscription);
        });
        if (!$payment) {
            return $this->json(['error' => 'Reintento no disponible.'], Response::HTTP_CONFLICT);
        }
        $result = $this->processor->chargeWithToken($payment);
        if ($result['pending']) {
            return $this->json(['status' => 'pending', 'paymentId' => (string) $payment->getId(),
                'message' => 'Pendiente de conciliación.'], Response::HTTP_ACCEPTED);
        }

        $this->logger->info('Admin retry payment', [
            'paymentId' => $id,
            'success'   => $result['success'],
            'adminId'   => (string) $this->security->getUser()?->getId(),
        ]);

        return $this->json([
            'status'    => $payment->getStatus()->apiValue(),
            'paymentId' => (string) $payment->getId(),
            'message'   => $result['success'] ? 'Cobro reintentado con éxito.' : 'El reintento ha fallado.',
        ]);
    }

    #[Route('/subscriptions', name: 'unpaid_subscriptions', methods: ['GET'])]
    #[IsGranted('ROLE_CONTABLE')]
    public function unpaidSubscriptions(Request $request): JsonResponse
    {
        $page = max(1, $request->query->getInt('page', 1));
        $limit = min(100, max(1, $request->query->getInt('itemsPerPage', 30)));
        $query = $this->subscriptionRepository->createQueryBuilder('s')
            ->join('s.usuario', 'u')
            ->where('s.status = :status')
            ->setParameter('status', SubscriptionStatus::Unpaid);
        if ($entidad = $this->entidadScope()) {
            $query->andWhere('u.entidad = :entidad')->setParameter('entidad', $entidad);
        }
        PaymentMemberSearch::apply($query, $request->query->getString('search'));
        $total = (int) (clone $query)->select('COUNT(s.id)')->getQuery()->getSingleScalarResult();
        $items = $query->addSelect('u')->orderBy('s.createdAt', 'DESC')->addOrderBy('s.id', 'DESC')
            ->setFirstResult(($page - 1) * $limit)->setMaxResults($limit)->getQuery()->getResult();

        return $this->json([
            'hydra:totalItems' => $total,
            'hydra:view' => [
                'page' => $page,
                'itemsPerPage' => $limit,
                'totalPages' => (int) ceil($total / $limit),
                'hasNext' => $page * $limit < $total,
                'hasPrevious' => $page > 1,
            ],
            'hydra:member' => array_map(static fn($s) => [
                'id' => (string) $s->getId(),
                'userName' => $s->getUsuario()->getNombreCompleto(),
                'status' => $s->getStatus()->value,
                'monthlyAmountCents' => $s->getMonthlyAmountCents(),
                'failedAttempts' => $s->getFailedAttempts(),
                'maxFailedAttempts' => $s->getMaxFailedAttempts(),
                'retryCount' => $s->getRetryCount(),
                'nextRetryDate' => $s->getNextRetryDate()?->format('Y-m-d'),
                'definitivelyFailed' => $s->isDefinitivelyFailed(),
                'cardMaskDisplay' => $s->getCardMaskDisplay(),
                'hasValidToken' => $s->hasValidToken(),
            ], $items),
        ]);
    }

    // ─── Cancelar suscripción ─────────────────────────────────────────────────

    /**
     * POST /api/admin/payments/subscription/{id}/cancel
     * Body: { "reason": "..." }
     *
     * Solo ROLE_ADMIN_ENTIDAD puede cancelar suscripciones.
     */
    #[Route('/subscription/{id}/cancel', name: 'subscription_cancel', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN_ENTIDAD')]
    public function cancelSubscription(string $id, Request $request): JsonResponse
    {
        $subscription = $this->subscriptionRepository->find($id);

        if ($subscription === null || !$this->canAccessOwner($subscription->getUsuario())) {
            return $this->json(['error' => 'Suscripción no encontrada'], Response::HTTP_NOT_FOUND);
        }

        if ($subscription->getStatus() === SubscriptionStatus::Cancelled) {
            return $this->json(['error' => 'La suscripción ya está cancelada'], Response::HTTP_CONFLICT);
        }

        $body   = json_decode($request->getContent(), true) ?? [];
        $reason = (string) ($body['reason'] ?? 'admin');

        $subscription->cancel();
        $this->dispatcher->dispatch(new SubscriptionCancelledEvent($subscription, $reason));
        $this->em->flush();

        $this->logger->info('Subscription cancelled by admin', [
            'subscriptionId' => $id,
            'adminId'        => (string) $this->security->getUser()?->getId(),
        ]);

        return $this->json([
            'subscriptionId' => $id,
            'status'         => $subscription->getStatus()->value,
            'message'        => 'Suscripción cancelada.',
        ]);
    }

    // ─── Resumen económico ────────────────────────────────────────────────────

    /**
     * GET /api/admin/payments/summary?dateFrom=2025-01-01&dateTo=2025-01-31
     */
    #[Route('/summary', name: 'summary', methods: ['GET'])]
    #[IsGranted('ROLE_CONTABLE')]
    public function summary(Request $request): JsonResponse
    {
        $dateFrom = $request->query->get('dateFrom', date('Y-m-01'));
        $dateTo   = $request->query->get('dateTo',   date('Y-m-d'));

        $raw = $this->paymentRepository->getSummaryByPeriod($dateFrom, $dateTo, $this->entidadScope());
        $dto = EconomicSummaryDTO::fromRaw($raw, $dateFrom, $dateTo);

        return $this->json($dto);
    }

    // ─── Estado de un pago (polling frontend) ─────────────────────────────────

    /**
     * GET /api/payments/{paymentId}/status
     *
     * Accesible para:
     *   - El propio usuario (solo sus pagos)
     *   - ROLE_CONTABLE / ROLE_ADMIN_ENTIDAD (cualquier pago)
     *
     * Este endpoint debe estar en PaymentApiController para usuarios normales.
     * Aquí incluimos la versión para admin (sin restricción de usuario).
     */
    #[Route('/{id}/status', name: 'status', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    #[IsGranted('ROLE_CONTABLE')]
    public function status(string $id): JsonResponse
    {
        $payment = $this->paymentRepository->find($id);

        if ($payment === null || !$this->canAccessOwner($payment->getUsuario())) {
            return $this->json(['error' => 'Pago no encontrado'], Response::HTTP_NOT_FOUND);
        }

        return $this->json(PaymentStatusDTO::fromEntity($payment));
    }

    // ─── Exportación Excel ────────────────────────────────────────────────────

    /**
     * GET /api/admin/payments/export?status=paid&dateFrom=...
     *
     * Descarga un fichero .xlsx con todos los pagos filtrados.
     * Requiere PhpSpreadsheet: composer require phpoffice/phpspreadsheet
     */
    #[Route('/export', name: 'export', methods: ['GET'])]
    #[IsGranted('ROLE_CONTABLE')]
    public function export(Request $request): StreamedResponse
    {
        $filters = [
            'entidad' => $this->entidadScope(),
            'search' => trim($request->query->getString('search')),
        ] + array_filter([
            'status'   => $request->query->get('status'),
            'type'     => $request->query->get('type'),
            'dateFrom' => $request->query->get('dateFrom'),
            'dateTo'   => $request->query->get('dateTo'),
            'userId'   => $request->query->get('user'),
            'subscriptionId' => $request->query->get('subscription'),
        ]);

        $payments = $this->paymentRepository->findByFiltersAll($filters);

        $spreadsheet = new Spreadsheet();
        $sheet       = $spreadsheet->getActiveSheet();

        // Cabeceras
        $headers = [
            'ID', 'Fecha', 'Estado', 'Tipo', 'Método',
            'Importe (€)', 'Pedido Redsys', 'Intentos',
            'Cod. Autorización', 'Tarjeta (enmascarada)',
            'Pagado en', 'Fallido en', 'Reembolsado en', 'Importe Reembolsado (€)',
            'Usuario', 'Email',
        ];

        foreach ($headers as $col => $header) {
            $sheet->setCellValue([$col + 1, 1], $header);
        }

        $row = 2;
        foreach ($payments as $p) {
            $u = $p->getUsuario();
            $cols = [
                (string) $p->getId(),
                $p->getCreatedAt()->format('d/m/Y H:i'),
                $p->getStatus()->label(),
                $p->getType()->label(),
                $p->getMethod()->value,
                number_format($p->getAmountCents() / 100, 2, ',', '.'),
                $p->getRedsysOrder(),
                $p->getAttempts(),
                $p->getAuthorizationCode() ?? '',
                $p->getCardMaskDisplay() ?? '',   // ENMASCARADO
                $p->getPaidAt()?->format('d/m/Y H:i') ?? '',
                $p->getFailedAt()?->format('d/m/Y H:i') ?? '',
                $p->getRefundedAt()?->format('d/m/Y H:i') ?? '',
                $p->getRefundedAmountCents() !== null
                    ? number_format($p->getRefundedAmountCents() / 100, 2, ',', '.')
                    : '',
                trim($u->getNombre() . ' ' . $u->getApellidos()),
                $u->getEmail(),
            ];

            foreach ($cols as $col => $value) {
                $sheet->setCellValueExplicit([$col + 1, $row], (string) $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            }
            $row++;
        }

        $filename = 'pagos-' . date('Y-m-d') . '.xlsx';
        $writer   = new Xlsx($spreadsheet);

        $response = new StreamedResponse(function () use ($writer) {
            $writer->save('php://output');
        });

        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');
        $response->headers->set('Cache-Control', 'max-age=0');

        $this->logger->info('Payment export requested', [
            'count'   => count($payments),
            'adminId' => (string) $this->security->getUser()?->getId(),
        ]);

        return $response;
    }
}
