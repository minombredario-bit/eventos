<?php

declare(strict_types=1);

namespace App\Event;

use App\Entity\Subscription;

/**
 * Evento: suscripción definitivamente fallida (reintentos agotados).
 * Se dispara en RetryUnpaidSubscriptionsCommand tras agotar todos los reintentos.
 */
final class SubscriptionDefinitivelyFailedEvent
{
    public function __construct(
        public readonly Subscription $subscription,
    ) {}
}
