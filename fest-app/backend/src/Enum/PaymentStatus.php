<?php

declare(strict_types=1);

namespace App\Enum;

enum PaymentStatus: string
{
    case Pending   = 'pending';
    case Paid      = 'paid';
    case Failed    = 'failed';
    case Cancelled = 'cancelled';
    case Refunded  = 'refunded';

    public function label(): string
    {
        return match($this) {
            self::Pending   => 'Pendiente',
            self::Paid      => 'Pagado',
            self::Failed    => 'Fallido',
            self::Cancelled => 'Cancelado',
            self::Refunded  => 'Devuelto',
        };
    }

    public function isTerminal(): bool
    {
        return match($this) {
            self::Paid, self::Failed, self::Cancelled, self::Refunded => true,
            self::Pending => false,
        };
    }
}
