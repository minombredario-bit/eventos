<?php

declare(strict_types=1);

namespace App\Dto\Payment;

use App\Entity\Payment;
use App\Enum\PaymentStatus;

final class PaymentListItemDTO
{
    public function __construct(
        public readonly string  $id,
        public readonly string  $status,
        public readonly string  $statusLabel,
        public readonly string  $type,
        public readonly string  $typeLabel,
        public readonly string  $method,
        public readonly int     $amountCents,
        public readonly string  $amountFormatted,
        public readonly string  $currency,
        public readonly string  $redsysOrder,
        public readonly int     $attempts,
        public readonly ?string $cardMaskDisplay,   // NUNCA el token completo
        public readonly string  $createdAt,
        public readonly ?string $paidAt,
        public readonly ?string $failedAt,
        public readonly ?string $refundedAt,
        public readonly ?int    $refundedAmountCents,
        public readonly ?string $userName,
        public readonly ?string $userEmail,
    ) {}

    public static function fromEntity(Payment $p): self
    {
        $u = $p->getUsuario();
        return new self(
            id:                  (string) $p->getId(),
            status:              $p->getStatus()->apiValue(),
            statusLabel:         $p->getStatus()->label(),
            type:                $p->getType()->value,
            typeLabel:           $p->getType()->label(),
            method:              $p->getMethod()->value,
            amountCents:         $p->getAmountCents(),
            amountFormatted:     number_format($p->getAmountCents() / 100, 2, ',', '.') . ' €',
            currency:            $p->getCurrency(),
            redsysOrder:         $p->getRedsysOrder(),
            attempts:            $p->getAttempts(),
            cardMaskDisplay:     $p->getCardMaskDisplay(),
            createdAt:           $p->getCreatedAt()->format(\DateTimeInterface::ATOM),
            paidAt:              $p->getPaidAt()?->format(\DateTimeInterface::ATOM),
            failedAt:            $p->getFailedAt()?->format(\DateTimeInterface::ATOM),
            refundedAt:          $p->getRefundedAt()?->format(\DateTimeInterface::ATOM),
            refundedAmountCents: $p->getRefundedAmountCents(),
            userName:            trim($u->getNombre() . ' ' . $u->getApellidos()),
            userEmail:           $u->getEmail(),
        );
    }
}

// ─── Detalle completo de un pago ─────────────────────────────────────────────
