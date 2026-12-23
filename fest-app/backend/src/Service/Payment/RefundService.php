<?php

declare(strict_types=1);

namespace App\Service\Payment;

use App\Entity\Payment;
use App\Event\PaymentRefundedEvent;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class RefundService
{
    public function __construct(
        private readonly RedsysService $redsysService,
        private readonly EntityManagerInterface $em,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly LoggerInterface $logger,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment = 'prod',
    ) {}

    public function refund(
        Payment $payment,
        int $amountCents,
        string $refundedByUuid,
        int $expectedRefundedCents,
    ): void {
        // Las referencias SIMU son exclusivas de pruebas locales y nunca se envían a Redsys.
        $simulated = str_starts_with($payment->getRedsysOrder(), 'SIMU');
        if ($simulated && ($this->environment !== 'dev' || $payment->getAuthorizationCode() !== 'SIMDEV'
            || $payment->getSubscription() !== null || $payment->getInscripcion() !== null)) {
            throw new \InvalidArgumentException('Este pago de prueba solo admite devoluciones simuladas en desarrollo.');
        }

        // La reserva debe sobrevivir a un timeout o a un fallo de persistencia posterior.
        $this->em->wrapInTransaction(function () use ($payment, $amountCents, $expectedRefundedCents): void {
            $this->em->refresh($payment, LockMode::PESSIMISTIC_WRITE);
            if (!$payment->isRefundable() || ($payment->getRefundedAmountCents() ?? 0) !== $expectedRefundedCents) {
                throw new \InvalidArgumentException('Actualiza el pago antes de solicitar otra devolución.');
            }
            if ($amountCents <= 0 || $amountCents > $payment->getRefundableAmountCents() || !$payment->getAuthorizationCode()) {
                throw new \InvalidArgumentException('Importe o autorización no válidos.');
            }
            $payment->setRefundPendingCents($amountCents);
        });

        $response = $simulated ? [
            'success' => true,
            'responseCode' => '0900',
            'authCode' => 'SIMREF',
            'refundOrder' => $payment->getRedsysOrder(),
            'rawResponse' => ['simulated' => true, 'amountCents' => $amountCents],
        ] : $this->redsysService->refund([
            'originalOrder' => $payment->getRedsysOrder(),
            'amountCents' => $amountCents,
            'currency' => $payment->getCurrency(),
            'authorizationCode' => $payment->getAuthorizationCode(),
        ]);
        if (($response['responseCode'] ?? null) === null) {
            $this->logger->warning('Refund awaiting reconciliation', ['paymentId' => (string) $payment->getId()]);
            throw new \RuntimeException('Devolución pendiente de conciliación.');
        }

        $this->em->wrapInTransaction(function () use ($payment, $amountCents, $response, $refundedByUuid, $simulated): void {
            $this->em->refresh($payment, LockMode::PESSIMISTIC_WRITE);
            if ($payment->getRefundPendingCents() !== $amountCents) {
                throw new \RuntimeException('Reserva de devolución modificada.');
            }
            $payment->setRefundPendingCents(null);
            if (!$response['success']) {
                return;
            }
            $payment->markAsRefunded(
                $amountCents, (string) $response['authCode'], $response['refundOrder'],
                $response['rawResponse'], $refundedByUuid,
            );
            $registration = $payment->getInscripcion();
            if ($registration !== null) {
                $this->em->refresh($registration, LockMode::PESSIMISTIC_WRITE);
                $registration->registrarReembolso($amountCents);
            }
            if ($simulated) {
                return; // No enviar correos de devolución por operaciones de prueba.
            }
            $this->dispatcher->dispatch(new PaymentRefundedEvent(
                $payment, $amountCents, $payment->getRefundableAmountCents() > 0,
            ));
        });
        if (!$response['success']) {
            throw new \RuntimeException('Devolución rechazada.');
        }
    }
}
