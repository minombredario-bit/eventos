<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Payment\SubscriptionRenewalService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Comando para cobrar las cuotas mensuales de socios.
 *
 * Uso:
 *   php bin/console app:billing:charge-subscriptions
 *   php bin/console app:billing:charge-subscriptions --dry-run
 *
 * Programar en cron (ej. cada día a las 7h):
 *   0 7 * * * /usr/bin/php /var/www/bin/console app:billing:charge-subscriptions >> /var/log/billing.log 2>&1
 *
 * El comando usa un lock de sistema de ficheros para garantizar que no se
 * ejecuta en paralelo (evitar doble cobro si el cron tarda o se solapa).
 */
#[AsCommand(
    name: 'app:billing:charge-subscriptions',
    description: 'Cobra las cuotas mensuales de socios con suscripción activa vencida',
)]
final class ChargeSubscriptionsCommand extends Command
{
    public function __construct(
        private readonly \App\Repository\SubscriptionRepository $subscriptions,
        private readonly SubscriptionRenewalService $renewalService,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Simular cobros sin ejecutarlos')
            ->addOption('subscription-id', null, InputOption::VALUE_REQUIRED, 'Procesar solo esta suscripción (para tests o recuperación manual)')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $dryRun = $input->getOption('dry-run');
        $singleId = $input->getOption('subscription-id');

        $lock = fopen(sys_get_temp_dir().'/'.strtr(self::class, '\\', '-').'.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            $io->warning('El comando ya se está ejecutando. Saliendo.');
            return Command::SUCCESS;
        }

        try {
            if ($singleId !== null) {
                if (!\Symfony\Component\Uid\Uuid::isValid($singleId) || !($sub = $this->subscriptions->find($singleId))) {
                    $io->error('Suscripción no encontrada.');
                    return Command::FAILURE;
                }
                if ($dryRun) {
                    $io->note($sub->isBillingDue() ? 'DRY-RUN: cuota vencida' : 'DRY-RUN: cuota no vencida');
                    return Command::SUCCESS;
                }
                $result = $this->renewalService->renewOne($sub);
                $io->writeln($result);
                return $result === 'failed' ? Command::FAILURE : Command::SUCCESS;
            }

            if ($dryRun) {
                $due = $this->subscriptions->findDueForBilling(new \DateTimeImmutable('today'));
                $io->note(sprintf('DRY-RUN: %d cuotas vencidas. No se realizan cobros.', count($due)));
                return Command::SUCCESS;
            }

            $io->title('Cobro de cuotas mensuales');
            $startTime = microtime(true);
            $stats = $this->renewalService->processDueRenewals();

            $io->definitionList(
                ['Procesadas'  => $stats['processed']],
                ['Exitosas'    => $stats['succeeded']],
                ['Fallidas'    => $stats['failed']],
                ['Omitidas'    => $stats['skipped']],
            );

            $elapsed = round(microtime(true) - $startTime, 2);
            $io->success("Proceso completado en {$elapsed}s");

            $this->logger->info('Billing command completed', array_merge($stats, ['elapsed' => $elapsed]));

            if ($stats['failed'] > 0) {
                $io->warning("{$stats['failed']} suscripciones fallidas — revisa los logs");
            }
        } finally {
            fclose($lock);
        }

        return Command::SUCCESS;
    }
}
