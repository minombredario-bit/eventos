<?php

declare(strict_types=1);

namespace App\Event;

use App\Entity\Subscription;

/**
 * Evento: suscripción marcada como impagada.
 * Se dispara cuando failedAttempts >= maxFailedAttempts en Subscription::recordFailedAttempt().
 * El listener envía el email de aviso al usuario.
 */
final class SubscriptionMarkedUnpaidEvent
{
    public function __construct(
        public readonly Subscription $subscription,
        public readonly int $failedAttempts,
    ) {}
}
