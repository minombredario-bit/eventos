<?php

declare(strict_types=1);

namespace App\Event;

use App\Entity\Payment;
use App\Enum\PaymentStatus;

final class PaymentStatusChangedEvent
{
    public function __construct(
        public readonly Payment $payment,
        public readonly PaymentStatus $oldStatus,
        public readonly PaymentStatus $newStatus,
    ) {}
}
