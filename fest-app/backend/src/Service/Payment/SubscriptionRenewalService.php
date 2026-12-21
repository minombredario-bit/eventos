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
        private readonly RedsysService $redsys,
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
        $subscriptionId = (string) $subscription->getId();

        if (!$subscription->isActive()) {
            $this->logger->debug('Skipping renewal: subscription not active', [
                'subscriptionId' => $subscriptionId,
                'status'         => $subscription->getStatus()->value,
            ]);
            return 'skipped';
        }

        if (!$subscription->hasValidToken()) {
            // Sin token: no podemos cobrar automáticamente.
            // Marcar como impagada para que el admin/usuario actúe.
            $subscription->recordFailedAttempt();
            $this->em->flush();

            $this->logger->warning('Cannot renew: no valid token', [
                'subscriptionId' => $subscriptionId,
            ]);

            return 'failed';
        }

        $this->em->beginTransaction();

        try {
            $payment = $this->paymentFactory->createSubscriptionRenewalPayment($subscription);
            $this->em->flush(); // Persistir payment antes de cobrar (para tener ID en caso de error)

            $result = $this->processor->chargeWithToken($payment);

            if ($result['success']) {
                $this->em->commit();

                $this->logger->info('Subscription renewal succeeded', [
                    'subscriptionId' => $subscriptionId,
                    'paymentId'      => $payment->getId(),
                    'nextBilling'    => $subscription->getNextBillingDate()?->format('Y-m-d'),
                ]);

                return 'succeeded';
            }

            // Fallo: la suscripción ya registró el intento fallido en chargeWithToken
            $this->em->commit();

            $this->logger->warning('Subscription renewal failed', [
                'subscriptionId' => $subscriptionId,
                'paymentId'      => $payment->getId(),
                'attempts'       => $subscription->getFailedAttempts(),
                'status'         => $subscription->getStatus()->value,
            ]);

            return 'failed';

        } catch (\Throwable $e) {
            $this->em->rollback();

            $this->logger->error('Exception during subscription renewal', [
                'subscriptionId' => $subscriptionId,
                'error'          => $e->getMessage(),
                'trace'          => $e->getTraceAsString(),
            ]);

            return 'failed';
        }
    }
}
