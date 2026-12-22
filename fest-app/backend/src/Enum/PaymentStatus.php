<?php

declare(strict_types=1);

namespace App\Enum;

enum PaymentStatus: string
{
    case Pending   = 'pendiente';

    /**
     * Pago parcial.
     * Útil si más adelante permites pagos fraccionados.
     */
    case Partial   = 'parcial';

    case Paid      = 'pagado';

    /**
     * Fallo Redsys o MIT.
     */
    case Failed    = 'fallo';

    /**
     * Reembolso total o parcial.
     */
    case Refunded  = 'reembolso';

    case Cancelled = 'cancelado';

    /**
     * Casos donde la inscripción no requiere pago.
     */
    case NoPaymentRequired = 'no_requiere_pago';

    public function apiValue(): string
    {
        return lcfirst($this->name);
    }

    public static function fromApi(string $value): ?self
    {
        foreach (self::cases() as $status) {
            if ($value === $status->apiValue() || $value === $status->value) {
                return $status;
            }
        }
        return null;
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending           => 'Pendiente',
            self::Partial           => 'Pago parcial',
            self::Paid              => 'Pagado',
            self::Failed            => 'Fallido',
            self::Refunded          => 'Devuelto',
            self::Cancelled         => 'Cancelado',
            self::NoPaymentRequired => 'No requiere pago',
        };
    }

    public function isTerminal(): bool
    {
        return match ($this) {
            self::Paid,
            self::Failed,
            self::Refunded,
            self::Cancelled,
            self::NoPaymentRequired => true,

            self::Pending,
            self::Partial => false,
        };
    }

    public function isPaid(): bool
    {
        return $this === self::Paid;
    }

    public function isPartial(): bool
    {
        return $this === self::Partial;
    }

    public function isFailed(): bool
    {
        return $this === self::Failed;
    }

    public function isRefunded(): bool
    {
        return $this === self::Refunded;
    }

    public function isCancelled(): bool
    {
        return $this === self::Cancelled;
    }

    public function isPending(): bool
    {
        return $this === self::Pending;
    }

    public function isCompleted(): bool
    {
        return match ($this) {
            self::Paid,
            self::NoPaymentRequired => true,
            default => false,
        };
    }

    public function canRefund(): bool
    {
        return match ($this) {
            self::Paid,
            self::Refunded => true,
            default => false,
        };
    }

    public function requiresPayment(): bool
    {
        return $this !== self::NoPaymentRequired;
    }
}
