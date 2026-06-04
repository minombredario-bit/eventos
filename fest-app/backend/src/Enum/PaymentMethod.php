<?php

declare(strict_types=1);

namespace App\Enum;

enum PaymentMethod: string
{
    /** Pago por redirección a TPV Redsys (formulario) */
    case RedsysRedirect = 'redsys_redirect';
    /** Pago con token/referencia almacenada (MIT - Merchant Initiated Transaction) */
    case RedsysToken = 'redsys_token';
}
