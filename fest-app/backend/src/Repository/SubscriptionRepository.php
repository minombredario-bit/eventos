<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Subscription;
use App\Enum\SubscriptionStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Subscription>
 */
class SubscriptionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Subscription::class);
    }

    /** @return Subscription[] */
    public function findDueForBilling(\DateTimeImmutable $asOf): array
    {
        return $this->createQueryBuilder('s')
            ->where('s.status = :status')
            ->andWhere('s.nextBillingDate IS NOT NULL')
            ->andWhere('s.nextBillingDate <= :asOf')
            ->andWhere('s.cardToken IS NOT NULL')
            ->setParameter('status', SubscriptionStatus::Active)
            ->setParameter('asOf', $asOf)
            ->orderBy('s.nextBillingDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function findActiveByUsuario(string $usuarioId): ?Subscription
    {
        return $this->createQueryBuilder('s')
            ->join('s.usuario', 'u')
            ->where('u.id = :usuarioId')
            ->andWhere('s.status = :status')
            ->setParameter('usuarioId', $usuarioId)
            ->setParameter('status', SubscriptionStatus::Active)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Suscripciones impagadas cuyo reintento toca hoy o antes.
     *
     * @return Subscription[]
     */
    public function findDueForRetry(\DateTimeImmutable $asOf): array
    {
        return $this->createQueryBuilder('s')
            ->where('s.status = :status')
            ->andWhere('s.nextRetryDate IS NOT NULL')
            ->andWhere('s.nextRetryDate <= :asOf')
            ->andWhere('s.definitivelyFailed = false')
            ->setParameter('status', SubscriptionStatus::Unpaid)
            ->setParameter('asOf', $asOf)
            ->orderBy('s.nextRetryDate', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
