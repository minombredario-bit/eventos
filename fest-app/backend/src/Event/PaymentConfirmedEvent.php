<?php

declare(strict_types=1);

namespace App\Event;

use App\Entity\Payment;

/**
 * Evento: pago confirmado por Redsys.
 * Se dispara en PaymentProcessor::processNotification() y chargeWithToken()
 * SOLO cuando el pago transiciona de Pending → Paid por primera vez.
 */
final class PaymentConfirmedEvent
{
    public function __construct(
        public readonly Payment $payment,
        public readonly bool $fromRedsysNotification = false,
    ) {}
}
