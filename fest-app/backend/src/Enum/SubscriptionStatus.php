<?php

declare(strict_types=1);

namespace App\Enum;

enum SubscriptionStatus: string
{
    /** Creada, esperando primer pago */
    case PendingFirstPayment = 'pending_first_payment';
    /** Activa y al día */
    case Active = 'active';
    /** Impagada (demasiados intentos fallidos consecutivos) */
    case Unpaid = 'unpaid';
    /** Cancelada por el usuario o por el admin */
    case Cancelled = 'cancelled';
    /** Expirada (si tiene fecha de expiración) */
    case Expired = 'expired';

    public function label(): string
    {
        return match($this) {
            self::PendingFirstPayment => 'Pendiente de activación',
            self::Active              => 'Activa',
            self::Unpaid              => 'Impagada',
            self::Cancelled           => 'Cancelada',
            self::Expired             => 'Expirada',
        };
    }
}
