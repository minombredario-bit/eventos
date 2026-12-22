<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Subscription;
use App\Event\SubscriptionDefinitivelyFailedEvent;
use App\Repository\SubscriptionRepository;
use App\Service\Payment\PaymentFactory;
use App\Service\Payment\PaymentProcessor;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Comando de reintentos programados para suscripciones impagadas.
 *
 * Backoff:
 *   Reintento 0 (primer reintento) → +1 día tras marcarse como unpaid
 *   Reintento 1                    → +3 días
 *   Reintento 2                    → +7 días
 *   Tras 3 reintentos fallidos     → markDefinitivelyFailed() + email final
 *
 * Uso:
 *   php bin/console app:billing:retry-unpaid-subscriptions
 *   php bin/console app:billing:retry-unpaid-subscriptions --dry-run
 *   php bin/console app:billing:retry-unpaid-subscriptions --subscription-id=<uuid>
 */
#[AsCommand(
    name:        'app:billing:retry-unpaid-subscriptions',
    description: 'Reintenta el cobro de suscripciones impagadas con backoff exponencial',
)]
final class RetryUnpaidSubscriptionsCommand extends Command
{
    public function __construct(
        private readonly SubscriptionRepository   $subscriptionRepository,
        private readonly \App\Repository\PaymentRepository $payments,
        private readonly PaymentFactory           $paymentFactory,
        private readonly PaymentProcessor         $processor,
        private readonly EntityManagerInterface   $em,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly LoggerInterface          $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE,
                'Simular sin ejecutar cobros ni modificar estados')
            ->addOption('subscription-id', null, InputOption::VALUE_REQUIRED,
                'Procesar solo una suscripción concreta por UUID');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $subId  = $input->getOption('subscription-id');

        $lock = fopen(sys_get_temp_dir().'/'.strtr(self::class, '\\', '-').'.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            $io->warning('El proceso ya está en ejecución. Saliendo.');
            return Command::FAILURE;
        }

        if ($dryRun) {
            $io->note('[DRY-RUN] No se ejecutarán cobros ni se modificarán estados.');
        }

        // ── Obtener suscripciones a procesar ─────────────────────────────────
        if ($subId !== null) {
            $subscription = \Symfony\Component\Uid\Uuid::isValid($subId) ? $this->subscriptionRepository->find($subId) : null;
            if ($subscription === null) {
                $io->error("Suscripción {$subId} no encontrada.");
                fclose($lock);
                return Command::FAILURE;
            }
            $subscriptions = [$subscription];
        } else {
            // Busca las unpaid con nextRetryDate <= hoy y que no estén definitivamente fallidas
            $subscriptions = $this->subscriptionRepository->findDueForRetry(new \DateTimeImmutable('today'));
        }

        $io->section(sprintf('Procesando %d suscripción(es) para reintento', count($subscriptions)));

        $stats = ['processed' => 0, 'succeeded' => 0, 'failed' => 0, 'skipped' => 0, 'definitively_failed' => 0];

        foreach ($subscriptions as $subscription) {
            $result = $this->retryOne($subscription, $dryRun, $io);
            $stats['processed']++;
            $stats[$result]++;
        }

        fclose($lock);

        $io->success(sprintf(
            'Completado: %d procesadas, %d exitosas, %d fallidas, %d definitivamente fallidas, %d omitidas.',
            $stats['processed'],
            $stats['succeeded'],
            $stats['failed'],
            $stats['definitively_failed'],
            $stats['skipped'],
        ));

        $this->logger->info('Retry unpaid subscriptions batch completed', $stats);

        return Command::SUCCESS;
    }

    private function retryOne(
        Subscription  $subscription,
        bool          $dryRun,
        SymfonyStyle  $io,
    ): string {
        $subId = (string) $subscription->getId();

        // ── Validaciones ─────────────────────────────────────────────────────

        if (!$subscription->isUnpaid()) {
            $io->writeln(" <comment>SKIP</comment> {$subId} — no está en estado unpaid ({$subscription->getStatus()->value})");
            return 'skipped';
        }

        if ($subscription->isDefinitivelyFailed()) {
            $io->writeln(" <comment>SKIP</comment> {$subId} — marcada como definitivamente fallida");
            return 'skipped';
        }

        if (!$subscription->isRetryDue()) {
            $io->writeln(" <comment>SKIP</comment> {$subId} — reintento no programado para hoy ({$subscription->getNextRetryDate()?->format('Y-m-d')})");
            return 'skipped';
        }

        if ($dryRun) {
            $io->writeln(" [DRY-RUN] {$subId}");
            return 'skipped';
        }

        $payment = $this->em->wrapInTransaction(function () use ($subscription, $io) {
            $this->em->refresh($subscription, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            if (!$subscription->isRetryDue() || $this->payments->hasPendingForSubscription($subscription)) {
                return null;
            }
            $subscription->incrementRetryCount();
            if (!$subscription->hasValidToken()) {
                $this->scheduleNextRetryOrFail($subscription, false, $io);
                return false;
            }
            return $this->paymentFactory->createSubscriptionRenewalPayment($subscription);
        });
        if ($payment === null) {
            return 'skipped';
        }
        if ($payment !== false) {
            $result = $this->processor->chargeWithToken($payment);
            if ($result['success']) {
                return 'succeeded';
            }
            if ($result['pending']) {
                return 'skipped';
            }
        }
        return $subscription->isDefinitivelyFailed() ? 'definitively_failed' : 'failed';
    }

    /**
     * Programa el siguiente reintento con backoff o marca como definitivamente fallida.
     */
    private function scheduleNextRetryOrFail(
        Subscription $subscription,
        bool         $dryRun,
        SymfonyStyle $io,
    ): void {
        if ($dryRun) {
            return;
        }

        if ($subscription->hasRetriesLeft()) {
            $subscription->scheduleRetry();
            $io->writeln(sprintf(
                '   → Próximo reintento: %s',
                $subscription->getNextRetryDate()?->format('Y-m-d') ?? 'N/A',
            ));
        } else {
            $subscription->markDefinitivelyFailed();

            // Evento → email final al usuario
            $this->dispatcher->dispatch(new SubscriptionDefinitivelyFailedEvent($subscription));

            $io->writeln('   → Sin más reintentos disponibles. Marcada como definitivamente fallida.');
            $this->logger->warning('Subscription definitively failed', [
                'subscriptionId' => $subscription->getId(),
                'retryCount'     => $subscription->getRetryCount(),
            ]);
        }
    }
}
