<?php

declare(strict_types=1);

namespace App\Enum;

enum PaymentType: string
{
    /** Cuota mensual de socio */
    case Subscription = 'subscription';

    /** Primer pago de una suscripción (crea el token) */
    case SubscriptionInit = 'subscription_init';

    /** Pago puntual de actividad/inscripción */
    case ActivityPayment = 'activity_payment';

    public function label(): string
    {
        return match ($this) {
            self::Subscription => 'Cuota mensual',
            self::SubscriptionInit => 'Alta de cuota',
            self::ActivityPayment => 'Pago de actividad',
        };
    }
}
