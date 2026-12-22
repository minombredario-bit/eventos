<?php

declare(strict_types=1);

namespace App\Service\Payment;

use App\Entity\Subscription;
use App\Repository\SubscriptionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Gestiona las renovaciones periódicas de suscripciones.
 * Llamado desde el comando Symfony de cobros mensuales.
 */
final class SubscriptionRenewalService
{
    public function __construct(
        private readonly \App\Repository\PaymentRepository $payments,
        private readonly PaymentFactory $paymentFactory,
        private readonly PaymentProcessor $processor,
        private readonly SubscriptionRepository $subscriptionRepository,
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Procesa todas las suscripciones con cobro pendiente para hoy.
     *
     * @return array{processed: int, succeeded: int, failed: int, skipped: int}
     */
    public function processDueRenewals(?\DateTimeImmutable $asOf = null): array
    {
        $asOf ??= new \DateTimeImmutable('today');

        $dueSubs = $this->subscriptionRepository->findDueForBilling($asOf);

        $stats = ['processed' => 0, 'succeeded' => 0, 'failed' => 0, 'skipped' => 0];

        foreach ($dueSubs as $subscription) {
            $result = $this->renewOne($subscription);

            $stats['processed']++;
            $stats[$result]++;
        }

        $this->logger->info('Subscription renewal batch completed', $stats);

        return $stats;
    }

    /**
     * Renueva una sola suscripción.
     *
     * @return 'succeeded'|'failed'|'skipped'
     */
    public function renewOne(Subscription $subscription): string
    {
        $payment = $this->em->wrapInTransaction(function () use ($subscription) {
            $this->em->refresh($subscription, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            if (!$subscription->isBillingDue() || $this->payments->hasPendingForSubscription($subscription)) {
                return null;
            }
            if (!$subscription->hasValidToken()) {
                $subscription->recordFailedAttempt();
                if ($subscription->isUnpaid()) {
                    $subscription->scheduleRetry();
                }
                return false;
            }

            return $this->paymentFactory->createSubscriptionRenewalPayment($subscription);
        });

        if ($payment === null) {
            return 'skipped';
        }
        if ($payment === false) {
            return 'failed';
        }

        // La orden debe quedar persistida incluso si la pasarela agota el tiempo.
        $result = $this->processor->chargeWithToken($payment);
        return $result['success'] ? 'succeeded' : ($result['pending'] ? 'skipped' : 'failed');
    }
}
