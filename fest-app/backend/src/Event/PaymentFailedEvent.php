<?php

declare(strict_types=1);

namespace App\Event;

use App\Entity\Payment;

/**
 * Evento: cobro fallido (redirect o MIT).
 * Se dispara cuando un pago transiciona a Failed.
 * NO se dispara en reintentos de suscripción (usa SubscriptionMarkedUnpaidEvent).
 */
final class PaymentFailedEvent
{
    public function __construct(
        public readonly Payment $payment,
        public readonly string $reason = '',
        public readonly bool $fromRedsysNotification = false,
    ) {}
}
