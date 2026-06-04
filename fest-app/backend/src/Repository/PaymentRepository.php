<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Payment;
use App\Enum\PaymentStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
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

    /**
     * Buscar pagos pendientes más antiguos que $minutes minutos.
     * Útil para detectar pagos abandonados.
     *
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

    /**
     * Verificar si ya existe un pago exitoso para una inscripción (idempotencia).
     */
    public function hasPaidPaymentForInscripcion(string $inscripcionId): bool
    {
        return (bool) $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->join('p.inscripcion', 'i')
            ->where('i.id = :inscripcionId')
            ->andWhere('p.status = :status')
            ->setParameter('inscripcionId', $inscripcionId)
            ->setParameter('status', PaymentStatus::Paid)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
