<?php

declare(strict_types=1);

namespace App\Service\Payment;

use Doctrine\DBAL\LockMode;
use App\Entity\Payment;
use App\Entity\Subscription;
use App\Enum\PaymentMethod;
use App\Event\SubscriptionMarkedUnpaidEvent;
use App\Enum\PaymentType;
use App\Enum\SubscriptionStatus;
use App\Event\PaymentConfirmedEvent;
use App\Event\PaymentFailedEvent;
use App\Repository\PaymentRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Procesa las confirmaciones de pago (callbacks de Redsys y respuestas MIT).
 *
 * Es el único lugar donde Payment transiciona de estado. Garantiza idempotencia:
 * si un Payment ya está en estado terminal, no se vuelve a procesar.
 */
final class PaymentProcessor
{
    public function __construct(
        private readonly RedsysService $redsys,
        private readonly EntityManagerInterface $em,
        private readonly PaymentRepository $paymentRepository,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** Solo para notificaciones cuya firma ya se ha verificado. */
    public function processNotification(array $decoded): array
    {
        return $this->em->wrapInTransaction(function () use ($decoded): array {
            $invalid = ['processed' => false, 'alreadyProcessed' => false, 'success' => false];
            $order = $decoded['Ds_Order'] ?? null;
            if (!is_string($order) || $order === '') {
                return $invalid;
            }
            $payment = $this->paymentRepository->findOneByRedsysOrder($order);
            if ($payment === null) {
                return $invalid;
            }
            $this->em->refresh($payment, LockMode::PESSIMISTIC_WRITE);
            if (!$this->redsys->matchesOperation($decoded, $payment->getRedsysOrder(), $payment->getAmountCents(), $payment->getCurrency(), '0')) {
                return $invalid;
            }
            if (!$payment->isPending()) {
                return ['processed' => true, 'alreadyProcessed' => true, 'success' => $payment->isPaid()];
            }
            $code = (string) $decoded['Ds_Response'];
            $success = $this->redsys->isSuccessResponse($code);
            $payment->incrementAttempts();
            $this->complete($payment, $success, $code, (string) ($decoded['Ds_AuthorisationCode'] ?? ''), $decoded, true);
            return ['processed' => true, 'alreadyProcessed' => false, 'success' => $success];
        });
    }

    /** @return array{success:bool,payment:Payment,requiresFallback:bool,pending:bool} */
    public function chargeWithToken(Payment $payment): array
    {
        if ($payment->getMethod() !== PaymentMethod::RedsysToken) {
            throw new \LogicException('Payment method is not token');
        }
        // Reservar el intento antes del envío. Una desconexión no autoriza volver a cobrar.
        $params = $this->em->wrapInTransaction(function () use ($payment): ?array {
            $this->em->refresh($payment, LockMode::PESSIMISTIC_WRITE);
            if (!$payment->isPending() || $payment->getAttempts() !== 0) {
                return null;
            }
            $subscription = $this->findActiveSubscriptionWithToken($payment);
            $payment->incrementAttempts();
            if ($subscription === null || !$subscription->hasValidToken()
                || $subscription->getUsuario()->getId() !== $payment->getUsuario()->getId()
                || !in_array($subscription->getStatus(), [SubscriptionStatus::Active, SubscriptionStatus::Unpaid], true)) {
                $this->complete($payment, false, 'no-token', '', [], false);
                return null;
            }
            return [
                'order' => $payment->getRedsysOrder(),
                'amountCents' => $payment->getAmountCents(),
                'currency' => $payment->getCurrency(),
                'description' => $this->buildDescription($payment),
                'cardToken' => $subscription->getCardToken(),
                'cofTransactionId' => $payment->getCofTransactionId() ?? $subscription->getCofTransactionId() ?? '',
                'clientIp' => $payment->getClientIp() ?? '127.0.0.1',
            ];
        });

        if ($params !== null) {
            $result = $this->redsys->chargeWithToken($params);
            if ($result['responseCode'] !== null) {
                $this->em->wrapInTransaction(function () use ($payment, $result, $params): void {
                    $this->em->refresh($payment, LockMode::PESSIMISTIC_WRITE);
                    if ($payment->isPending() && $payment->getRedsysOrder() === $params['order']) {
                        $this->complete($payment, $result['success'], $result['responseCode'], $result['authCode'] ?? '', $result['rawResponse'], false);
                    }
                });
            }
        }
        return [
            'success' => $payment->isPaid(),
            'payment' => $payment,
            'pending' => $payment->isPending(),
            'requiresFallback' => $payment->isFailed() && $payment->getType() === PaymentType::ActivityPayment,
        ];
    }

    private function complete(Payment $payment, bool $success, string $code, string $authCode, array $data, bool $notification): void
    {
        $subscription = $payment->getSubscription();
        $inscripcion = $payment->getInscripcion();
        $target = $payment->getType() === PaymentType::ActivityPayment ? $inscripcion : $subscription;
        if ($target === null) {
            throw new \LogicException('Payment target missing');
        }
        $this->em->refresh($target, LockMode::PESSIMISTIC_WRITE);
        if ($target->getUsuario()->getId() !== $payment->getUsuario()->getId()) {
            throw new \LogicException('Payment owner mismatch');
        }
        $payment->setRedsysResponse(array_intersect_key($data, array_flip(['Ds_Order', 'Ds_Amount', 'Ds_Currency', 'Ds_TransactionType', 'Ds_Response'])));
        if ($success) {
            $payment->markAsPaid($authCode);
            if ($inscripcion !== null) {
                if ($inscripcion->importePendienteCents() !== $payment->getAmountCents() || $inscripcion->estaPagada()) {
                    throw new \LogicException('Payment requires reconciliation with registration');
                }
                $inscripcion->confirmarPago($payment->getPaidAt());
            } elseif ($subscription !== null) {
                $next = (new \DateTimeImmutable('today'))->modify('+1 month');
                if ($payment->getType() === PaymentType::SubscriptionInit && $subscription->getStatus() === SubscriptionStatus::PendingFirstPayment) {
                    $this->saveCard($subscription, $payment, $data);
                    $subscription->activate($next);
                } elseif ($subscription->getStatus() === SubscriptionStatus::Unpaid) {
                    $subscription->reactivate($next);
                } elseif ($subscription->getStatus() === SubscriptionStatus::Active) {
                    $subscription->recordSuccessfulPayment($next);
                }
            }
            $this->dispatcher->dispatch(new PaymentConfirmedEvent($payment, $notification));
            return;
        }

        $reason = 'Redsys: '.$code;
        $payment->markAsFailed($reason);
        if ($subscription !== null && $payment->getType() === PaymentType::Subscription
            && $subscription->getStatus() === SubscriptionStatus::Active) {
            $subscription->recordFailedAttempt();
            if ($subscription->getStatus() === SubscriptionStatus::Unpaid) {
                $subscription->scheduleRetry();
                $this->dispatcher->dispatch(new SubscriptionMarkedUnpaidEvent($subscription, $subscription->getFailedAttempts()));
            }
        }
        // Al reservar el reintento, incrementRetryCount() consume la fecha prevista.
        if ($subscription !== null && $payment->getType() === PaymentType::Subscription
            && $subscription->isUnpaid() && !$subscription->isDefinitivelyFailed()
            && $subscription->getNextRetryDate() === null && $subscription->getRetryCount() > 0) {
            if ($subscription->hasRetriesLeft()) {
                $subscription->scheduleRetry();
            } else {
                $subscription->markDefinitivelyFailed();
                $this->dispatcher->dispatch(new \App\Event\SubscriptionDefinitivelyFailedEvent($subscription));
            }
        }
        $this->dispatcher->dispatch(new PaymentFailedEvent($payment, $reason, $notification));
    }

    private function saveCard(Subscription $subscription, Payment $payment, array $data): void
    {
        $token = $data['Ds_Merchant_Identifier'] ?? null;
        if (!is_string($token) || $token === '') {
            return;
        }
        $subscription->setCardToken($token);
        $digits = preg_replace('/\D/', '', (string) ($data['Ds_Card_Number'] ?? ''));
        if (strlen($digits) >= 4) {
            $mask = '****'.substr($digits, -4);
            $subscription->setCardMaskDisplay($mask);
            $payment->setCardMaskDisplay($mask);
        }
        $expiry = $data['Ds_ExpiryDate'] ?? null;
        if (is_string($expiry) && preg_match('/^\d{2}(0[1-9]|1[0-2])$/D', $expiry)) {
            $expiry = substr($expiry, 2).substr($expiry, 0, 2);
            $subscription->setCardExpiry($expiry);
            $payment->setCardExpiry($expiry);
        }
        $cof = $data['Ds_Merchant_Cof_Txnid'] ?? $data['Ds_Merchant_Cof_TxnId'] ?? null;
        if (is_string($cof) && $cof !== '') {
            $subscription->setCofTransactionId($cof);
            $payment->setCofTransactionId($cof);
        }
    }

    private function findActiveSubscriptionWithToken(Payment $payment): ?Subscription
    {
        // Primero intenta desde la suscripción directamente enlazada
        $subscription = $payment->getSubscription();
        if ($subscription !== null) {
            return $subscription;
        }

        // Para pagos de actividad, buscar suscripción activa del usuario
        return $this->em->getRepository(Subscription::class)->findOneBy([
            'usuario' => $payment->getUsuario(),
            'status'  => SubscriptionStatus::Active,
        ]);
    }

    private function buildDescription(Payment $payment): string
    {
        return match ($payment->getType()) {
            PaymentType::Subscription     => 'Cuota mensual de socio',
            PaymentType::SubscriptionInit => 'Cuota de socio - primer pago',
            PaymentType::ActivityPayment  => 'Pago de actividad',
        };
    }
}
