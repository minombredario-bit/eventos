<?php

declare(strict_types=1);

namespace App\Service\Payment;

use App\Entity\Payment;
use App\Event\PaymentRefundedEvent;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class RefundService
{
    public function __construct(
        private readonly RedsysService $redsysService,
        private readonly EntityManagerInterface $em,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly LoggerInterface $logger,
    ) {}

    public function refund(
        Payment $payment,
        int $amountCents,
        string $refundedByUuid,
        int $expectedRefundedCents,
    ): void {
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

        $response = $this->redsysService->refund([
            'originalOrder' => $payment->getRedsysOrder(),
            'amountCents' => $amountCents,
            'currency' => $payment->getCurrency(),
            'authorizationCode' => $payment->getAuthorizationCode(),
        ]);
        if (($response['responseCode'] ?? null) === null) {
            $this->logger->warning('Refund awaiting reconciliation', ['paymentId' => (string) $payment->getId()]);
            throw new \RuntimeException('Devolución pendiente de conciliación.');
        }

        $this->em->wrapInTransaction(function () use ($payment, $amountCents, $response, $refundedByUuid): void {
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
            $this->dispatcher->dispatch(new PaymentRefundedEvent(
                $payment, $amountCents, $payment->getRefundableAmountCents() > 0,
            ));
        });
        if (!$response['success']) {
            throw new \RuntimeException('Devolución rechazada.');
        }
    }
}
