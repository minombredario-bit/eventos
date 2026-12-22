<?php

declare(strict_types=1);

namespace App\Dto\Payment;

use App\Entity\Payment;
use App\Enum\PaymentStatus;

final class PaymentStatusDTO
{
    public function __construct(
        public readonly string  $id,
        public readonly string  $status,
        public readonly string  $type,
        public readonly string  $method,
        public readonly int     $amountCents,
        public readonly string  $currency,
        public readonly string  $redsysOrder,
        public readonly int     $attempts,
        public readonly ?string $lastErrorMessage,
        public readonly ?string $authorizationCode,
        public readonly ?string $cardMaskDisplay,
        public readonly ?string $cardExpiry,
        public readonly string  $createdAt,
        public readonly ?string $paidAt,
        public readonly ?string $failedAt,
        public readonly ?string $refundedAt,
        public readonly ?int    $refundedAmountCents,
        // Mensaje legible para mostrar al usuario final
        public readonly string  $userMessage,
    ) {}

    public static function fromEntity(Payment $p): self
    {
        return new self(
            id:                  (string) $p->getId(),
            status:              $p->getStatus()->apiValue(),
            type:                $p->getType()->value,
            method:              $p->getMethod()->value,
            amountCents:         $p->getAmountCents(),
            currency:            $p->getCurrency(),
            redsysOrder:         $p->getRedsysOrder(),
            attempts:            $p->getAttempts(),
            lastErrorMessage:    $p->getLastErrorMessage(),
            authorizationCode:   $p->getAuthorizationCode(),
            cardMaskDisplay:     $p->getCardMaskDisplay(),
            cardExpiry:          $p->getCardExpiry(),
            createdAt:           $p->getCreatedAt()->format(\DateTimeInterface::ATOM),
            paidAt:              $p->getPaidAt()?->format(\DateTimeInterface::ATOM),
            failedAt:            $p->getFailedAt()?->format(\DateTimeInterface::ATOM),
            refundedAt:          $p->getRefundedAt()?->format(\DateTimeInterface::ATOM),
            refundedAmountCents: $p->getRefundedAmountCents(),
            userMessage:         self::buildUserMessage($p),
        );
    }

    private static function buildUserMessage(Payment $p): string
    {
        return match ($p->getStatus()) {
            PaymentStatus::Partial, PaymentStatus::NoPaymentRequired => $p->getStatus()->label(),
            PaymentStatus::Pending  => 'Tu pago está siendo procesado.',
            PaymentStatus::Paid     => '✅ Pago confirmado.',
            PaymentStatus::Failed   => '⚠️ El pago no pudo completarse.',
            PaymentStatus::Cancelled => 'El pago fue cancelado.',
            PaymentStatus::Refunded => '↩️ El pago ha sido reembolsado.',
        };
    }
}

// ─── Resumen económico ────────────────────────────────────────────────────────
