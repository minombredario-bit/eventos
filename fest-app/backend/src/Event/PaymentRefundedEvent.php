<?php

declare(strict_types=1);

namespace App\Event;

use App\Entity\Payment;

/**
 * Evento: pago reembolsado.
 * Se dispara en RefundService::refund() tras confirmación de Redsys.
 */
final class PaymentRefundedEvent
{
    public function __construct(
        public readonly Payment $payment,
        public readonly int $refundedAmountCents,
        public readonly bool $partial = false,
    ) {}
}
