<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Payment;
use App\Entity\Usuario;
use App\Enum\PaymentStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Payment>
 */
class PaymentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Payment::class);
    }

    public function findOneByRedsysOrder(string $redsysOrder): ?Payment
    {
        return $this->findOneBy(['redsysOrder' => $redsysOrder]);
    }

    public function hasPendingForSubscription(\App\Entity\Subscription $subscription): bool
    {
        return $this->findOneBy(['subscription' => $subscription, 'status' => PaymentStatus::Pending]) !== null;
    }

    public function findPendingForActivity(\App\Entity\Inscripcion $inscripcion): ?Payment
    {
        return $this->findOneBy(['inscripcion' => $inscripcion, 'status' => PaymentStatus::Pending]);
    }

    /**
     * @return Payment[]
     */
    public function findStalePending(int $minutes = 60): array
    {
        $threshold = new \DateTimeImmutable("-{$minutes} minutes");

        return $this->createQueryBuilder('p')
            ->where('p.status = :status')
            ->andWhere('p.createdAt < :threshold')
            ->setParameter('status', PaymentStatus::Pending)
            ->setParameter('threshold', $threshold)
            ->getQuery()
            ->getResult();
    }

    public function hasPaidPaymentForInscripcion(string $inscripcionId): bool
    {
        return (int) $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->join('p.inscripcion', 'i')
            ->where('i.id = :inscripcionId')
            ->andWhere('p.status = :status')
            ->setParameter('inscripcionId', $inscripcionId)
            ->setParameter('status', PaymentStatus::Paid)
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }

    /**
     * Historial de pagos de un usuario.
     *
     * @return array{0: Payment[], 1: int}
     */
    public function findByUsuario(Usuario $usuario, int $page = 1, int $itemsPerPage = 20, string $status = ''): array
    {
        $qb = $this->createQueryBuilder('p')
            ->andWhere('p.usuario = :usuario')
            ->setParameter('usuario', $usuario)
            ->orderBy('p.createdAt', 'DESC')
            ->addOrderBy('p.id', 'DESC');
        $this->applyStatusFilter($qb, $status);

        return $this->paginate($qb, $page, $itemsPerPage);
    }

    private function applyStatusFilter(QueryBuilder $qb, string $status): void
    {
        if ($status === '') {
            return;
        }

        if (in_array($status, ['refunded_full', 'refunded_partial'], true)) {
            $qb->andWhere('p.status = :status')->setParameter('status', PaymentStatus::Refunded)
                ->andWhere('p.refundedAmountCents > 0')
                ->andWhere($status === 'refunded_full'
                    ? 'p.refundedAmountCents >= p.amountCents'
                    : 'p.refundedAmountCents < p.amountCents');
        } else {
            $qb->andWhere('p.status = :status')->setParameter('status', PaymentStatus::fromApi($status)
                ?? throw new \Symfony\Component\HttpKernel\Exception\BadRequestHttpException('Estado no válido'));
        }
    }

    /**
     * Listado admin/contable con filtros.
     *
     * @param array<string, mixed> $filters
     * @return array{0: Payment[], 1: int}
     */
    public function findByFilters(array $filters, int $page = 1, int $itemsPerPage = 30): array
    {
        $qb = $this->buildFiltersQuery($filters)
            ->orderBy('p.createdAt', 'DESC');

        return $this->paginate($qb, $page, $itemsPerPage);
    }

    /**
     * Exportación sin paginar.
     *
     * @param array<string, mixed> $filters
     * @return Payment[]
     */
    public function findByFiltersAll(array $filters): array
    {
        return $this->buildFiltersQuery($filters)
            ->orderBy('p.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return array{byStatus: array<string, array{count:int,total:int}>, byType: array<string, array{count:int,total:int}>}
     */
    public function getSummaryByPeriod(string $dateFrom, string $dateTo, \App\Entity\Entidad $entidad): array
    {
        $from = new \DateTimeImmutable($dateFrom . ' 00:00:00');
        $to = new \DateTimeImmutable($dateTo . ' 23:59:59');

        $rowsByStatus = $this->createQueryBuilder('p')
            ->select('p.status AS status, COUNT(p.id) AS countPayments, COALESCE(SUM(p.amountCents), 0) AS totalAmount, COALESCE(SUM(p.refundedAmountCents), 0) AS refunded')
            ->join('p.usuario', 'owner')
            ->andWhere('owner.entidad = :entidad')->setParameter('entidad', $entidad)
            ->andWhere('p.createdAt BETWEEN :from AND :to')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->groupBy('p.status')
            ->getQuery()
            ->getArrayResult();

        $rowsByType = $this->createQueryBuilder('p')
            ->select('p.type AS type, COUNT(p.id) AS countPayments, COALESCE(SUM(p.amountCents), 0) AS totalAmount')
            ->join('p.usuario', 'owner')
            ->andWhere('owner.entidad = :entidad')->setParameter('entidad', $entidad)
            ->andWhere('p.createdAt BETWEEN :from AND :to')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->groupBy('p.type')
            ->getQuery()
            ->getArrayResult();

        $byStatus = [];
        foreach ($rowsByStatus as $row) {
            $status = ($row['status'] instanceof PaymentStatus ? $row['status'] : PaymentStatus::from($row['status']))->apiValue();
            $byStatus[$status] = [
                'refunded' => (int) $row['refunded'],
                'count' => (int) $row['countPayments'],
                'total' => (int) $row['totalAmount'],
            ];
        }

        $byType = [];
        foreach ($rowsByType as $row) {
            $type = is_object($row['type']) && property_exists($row['type'], 'value') ? $row['type']->value : (string) $row['type'];
            $byType[$type] = [
                'count' => (int) $row['countPayments'],
                'total' => (int) $row['totalAmount'],
            ];
        }

        return ['byStatus' => $byStatus, 'byType' => $byType];
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function buildFiltersQuery(array $filters): QueryBuilder
    {
        $qb = $this->createQueryBuilder('p')
            ->leftJoin('p.usuario', 'u')->addSelect('u')
            ->leftJoin('p.subscription', 's')->addSelect('s')
            ->leftJoin('p.inscripcion', 'i')->addSelect('i')
            ->andWhere('u.entidad = :entidad')->setParameter('entidad', $filters['entidad']);

        PaymentMemberSearch::apply($qb, $filters['search'] ?? '');
        if (!empty($filters['userId'])) {
            $qb->andWhere('u.id = :userId')->setParameter('userId', $filters['userId']);
        }
        if (!empty($filters['subscriptionId'])) {
            $qb->andWhere('s.id = :subscriptionId')->setParameter('subscriptionId', $filters['subscriptionId']);
        }
        if (!empty($filters['inscripcionId'])) {
            $qb->andWhere('i.id = :inscripcionId')->setParameter('inscripcionId', $filters['inscripcionId']);
        }
        $this->applyStatusFilter($qb, (string) ($filters['status'] ?? ''));
        if (!empty($filters['type'])) {
            $qb->andWhere('p.type = :type')->setParameter('type', \App\Enum\PaymentType::from((string) $filters['type']));
        }
        if (!empty($filters['method'])) {
            $qb->andWhere('p.method = :method')->setParameter('method', \App\Enum\PaymentMethod::from((string) $filters['method']));
        }
        if (!empty($filters['dateFrom'])) {
            $qb->andWhere('p.createdAt >= :dateFrom')->setParameter('dateFrom', new \DateTimeImmutable($filters['dateFrom'] . ' 00:00:00'));
        }
        if (!empty($filters['dateTo'])) {
            $qb->andWhere('p.createdAt <= :dateTo')->setParameter('dateTo', new \DateTimeImmutable($filters['dateTo'] . ' 23:59:59'));
        }
        if ($filters['amountMin'] ?? null) {
            $qb->andWhere('p.amountCents >= :amountMin')->setParameter('amountMin', (int) round(((float) $filters['amountMin']) * 100));
        }
        if ($filters['amountMax'] ?? null) {
            $qb->andWhere('p.amountCents <= :amountMax')->setParameter('amountMax', (int) round(((float) $filters['amountMax']) * 100));
        }

        return $qb;
    }

    /**
     * @return array{0: Payment[], 1: int}
     */
    private function paginate(QueryBuilder $qb, int $page, int $itemsPerPage): array
    {
        $countQb = clone $qb;
        $total = (int) $countQb
            ->resetDQLPart('orderBy')
            ->select('COUNT(DISTINCT p.id)')
            ->getQuery()
            ->getSingleScalarResult();

        $items = $qb
            ->setFirstResult(($page - 1) * $itemsPerPage)
            ->setMaxResults($itemsPerPage)
            ->getQuery()
            ->getResult();

        return [$items, $total];
    }
}
