# Sistema de Pagos Redsys — Guía de arquitectura

## Estructura de ficheros

```
src/
├── Entity/
│   ├── Payment.php              # Entidad central de pagos
│   └── Subscription.php         # Suscripción mensual de socio
├── Enum/
│   ├── PaymentStatus.php        # pending | paid | failed | cancelled | refunded
│   ├── PaymentType.php          # subscription_init | subscription | activity_payment
│   ├── PaymentMethod.php        # redsys_redirect | redsys_token
│   └── SubscriptionStatus.php   # pending_first_payment | active | unpaid | cancelled | expired
├── Service/Payment/
│   ├── RedsysService.php        # BAJO NIVEL: firma, formulario, REST MIT
│   ├── PaymentFactory.php       # Crea Payment entities e inicia flujos
│   ├── PaymentProcessor.php     # Procesa callbacks y cobra con token
│   └── SubscriptionRenewalService.php  # Batch de renovaciones
├── Controller/Payment/
│   ├── PaymentCallbackController.php   # /payment/notification, /ok, /ko
│   └── PaymentApiController.php        # API para iniciar pagos
├── Repository/
│   ├── PaymentRepository.php
│   └── SubscriptionRepository.php
└── Command/
    └── ChargeSubscriptionsCommand.php  # app:billing:charge-subscriptions
```

---

## Flujos de pago

### 1. Alta de socio (primer pago + tokenización)

```
Frontend                Backend                  Redsys
  │                        │                        │
  ├─ POST /api/payments/subscription/init ─────────>│
  │                        │                        │
  │<── form params ────────┤                        │
  │                        │                        │
  ├─ redirige a TPV ──────────────────────────────>│
  │                        │                        │
  │                        │<── POST /payment/notification ──┤
  │                        │    (firma + token Redsys)       │
  │                        │                        │
  │                        ├── validateNotification()        │
  │                        ├── processNotification()         │
  │                        │   ├── Payment.markAsPaid()      │
  │                        │   ├── Subscription.activate()   │
  │                        │   └── guardar cardToken         │
  │                        │                        │
  │<── GET /payment/ok ──────────────────────────<─┤
```

### 2. Pago de actividad (con token disponible)

```
Frontend                Backend                  Redsys
  │                        │                        │
  ├─ POST /api/payments/activity/{id} ────────────>│
  │                        │                        │
  │                        ├── hasValidToken? ─ SÍ  │
  │                        ├── chargeWithToken()     │
  │                        ├─── REST POST ─────────>│
  │                        │<─── {success: true} ───┤
  │                        ├── Payment.markAsPaid()  │
  │                        ├── inscripcion.confirmar()
  │                        │                        │
  │<── {status: "paid"} ───┤                        │
```

### 3. Cobro mensual automático (cron)

```
Cron: 0 7 * * *
  │
  ├── ChargeSubscriptionsCommand
  ├── SubscriptionRenewalService.processDueRenewals()
  │   └── para cada Subscription con nextBillingDate <= hoy:
  │       ├── createSubscriptionRenewalPayment()
  │       ├── chargeWithToken()
  │       │   ├── OK → Subscription.recordSuccessfulPayment() → nextBillingDate += 1 mes
  │       │   └── KO → Subscription.recordFailedAttempt()
  │       │              └── si failedAttempts >= max → status = 'unpaid'
  │       └── log resultado
```

---

## Idempotencia

### Nivel de callback Redsys
En `PaymentProcessor::processNotification()`:
```php
if ($payment->getStatus()->isTerminal()) {
    return ['processed' => true, 'alreadyProcessed' => true, ...];
}
```
Si Redsys llama dos veces (reintentos), el segundo se ignora sin modificar nada.

### Nivel de cobro de actividad
Antes de crear un Payment para una inscripción, verificar:
```php
if ($paymentRepository->hasPaidPaymentForInscripcion($inscripcionId)) {
    return; // ya pagado
}
```

### Nivel de renovación de suscripción
El lock de sistema de ficheros en el comando evita ejecuciones paralelas.
La transacción en `renewOne()` garantiza atomicidad: Payment + Subscription se
actualizan juntos o ninguno.

---

## Firma Redsys — cómo funciona

Redsys usa HMAC-SHA256 con **clave diversificada por pedido**:

```
clave_diversificada = 3DES(secretKey, numeroPedido)
firma = Base64(HMAC-SHA256(Ds_MerchantParameters, clave_diversificada))
```

El `secretKey` está en Base64 y se decodifica antes del 3DES.
La función está implementada en `RedsysService::diversifyKey()` y `sign()`.

**NUNCA** valides una notificación sin verificar la firma primero.

---

## Configuración Redsys necesaria en el portal del banco

Para que MIT/tokenización funcione, debes tener activado en tu terminal Redsys:

1. **Tokenización / Identificador de tarjeta**: para guardar y devolver el token.
2. **MIT - Merchant Initiated Transactions**: para cobrar sin presencia del titular.
3. **COF (Credential on File) - Recurring**: tipo `R` (recurrente).
4. **Pago directo REST**: para las peticiones MIT server-to-server.

Solicitar a tu banco la activación de estos módulos antes de ir a producción.

---

## Variables de entorno

```bash
# .env.local (nunca en VCS)
REDSYS_MERCHANT_CODE=999008881          # Pruebas: 999008881
REDSYS_MERCHANT_TERMINAL=001
REDSYS_SECRET_KEY=sq7HjrUOBfKmC576ILgskD5srU870gJ7  # Pruebas
REDSYS_ENDPOINT_URL=https://sis-t.redsys.es:25443/sis/realizarPago
REDSYS_REST_URL=https://sis-t.redsys.es:25443/sis/rest/trataPeticionREST
REDSYS_CURRENCY=978
```

---

## Comandos útiles

```bash
# Cobro manual (debug / recuperación)
php bin/console app:billing:charge-subscriptions --subscription-id=<uuid>

# Simulación sin cobrar
php bin/console app:billing:charge-subscriptions --dry-run

# Crear migración tras añadir entidades
php bin/console make:migration
php bin/console doctrine:migrations:migrate
```

---

## Extensiones recomendadas

- **Reembolsos**: añadir `Payment::markAsRefunded()` + llamada REST Redsys tipo `3` (devolución).
- **Notificaciones al usuario**: crear Symfony Event + listener que envíe email al confirmar/fallar pago.
- **Reintentos programados**: comando adicional que reintente suscripciones en estado `unpaid` con una lógica de backoff.
- **Panel admin**: endpoint ROLE_ADMIN para listar pagos, ver tokens (enmascarados), cancelar suscripciones.
- **Webhooks propios**: si el frontend necesita saber el resultado en tiempo real, añadir un endpoint de polling `GET /api/payments/{id}/status` o usar Mercure/Server-Sent Events.
