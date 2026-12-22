<?php

declare(strict_types=1);

namespace App\Event;

use App\Entity\Subscription;

/**
 * Evento: suscripción cancelada.
 * Se dispara en PaymentAdminController cuando el admin cancela una suscripción,
 * o en Subscription::cancel() si se cancela automáticamente.
 */
final class SubscriptionCancelledEvent
{
    public function __construct(
        public readonly Subscription $subscription,
        public readonly string $reason = 'admin',
    ) {}
}
