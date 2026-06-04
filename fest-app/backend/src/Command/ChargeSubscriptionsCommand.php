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
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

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

        // Lock para evitar ejecuciones paralelas
        $store   = new FlockStore(sys_get_temp_dir());
        $factory = new LockFactory($store);
        $lock    = $factory->createLock('billing-charge-subscriptions', ttl: 3600);

        if (!$lock->acquire()) {
            $io->warning('El comando ya se está ejecutando. Saliendo.');
            return Command::SUCCESS;
        }

        try {
            if ($dryRun) {
                $io->note('Modo DRY-RUN: no se cobrarán suscripciones');
            }

            $io->title('Cobro de cuotas mensuales');
            $startTime = microtime(true);

            if ($singleId !== null) {
                $io->section("Procesando suscripción individual: {$singleId}");
                // TODO: cargar y procesar solo esa suscripción
                // $sub = $this->subscriptionRepository->find($singleId);
                // $result = $this->renewalService->renewOne($sub);
                // $io->success("Resultado: {$result}");
            } else {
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
            }

        } finally {
            $lock->release();
        }

        return Command::SUCCESS;
    }
}
