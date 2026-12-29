# Estado de implementación de seguridad

## Lote: pagos y cancelación de suscripciones

Este documento recoge únicamente el lote revisado. No se encontró un estado
anterior en esta ruta ni se identificó inequívocamente una revalidación previa
de Codex. La limitación sobre pagos entre entidades figuraba en
`docs/VALIDACION.md`, en la comprobación adicional del 22 de diciembre de 2026.

| Estado | Recurso y operación | Capa y riesgo | Evidencia |
|---|---|---|---|
| CONFIRMED_PROTECTED | GET `/api/admin/payments/{id}` | `PaymentAdminController::canAccessOwner`: lectura de un pago ajeno. | Con JWT y Doctrine, admin A recibe 200 para su pago y 404 para el de B. |
| CONFIRMED_PROTECTED | GET `/api/admin/payments` | Ámbito aplicado por el controlador y el repositorio: exposición en colecciones o mediante filtros. | Admin A ve su único pago; el filtro `user` con el identificador de B devuelve cero resultados. |
| CONFIRMED_GAP_FIXED | POST `/api/admin/payments/{id}/refund` | El requisito de `ROLE_ADMIN_ENTIDAD` impedía indebidamente al contable gestionar devoluciones. | Antes el contable recibía 403. Ahora se exige `ROLE_CONTABLE`: el contable A reembolsa su pago, con importe y autor persistidos. |
| CONFIRMED_PROTECTED | POST `/api/admin/payments/{id}/refund` | `IsGranted` y alcance por entidad: reembolso de un pago ajeno o por un usuario sin permiso. | Admin y contable A reciben 404 para B; un usuario ordinario recibe 403. Tras limpiar el EntityManager, estado, importe, reembolso pendiente y propietario no cambian. |
| CONFIRMED_PROTECTED | POST `/api/admin/payments/{id}/refund` | Mantenimiento del acceso legítimo y de las asociaciones ante payload manipulado. | Admin B reembolsa su pago, incluso si se incluye un `usuario` ajeno en el cuerpo, sin cambiar el propietario. Superadmin reembolsa un pago de B. Ambos cambios se comprueban tras recargar. |
| CONFIRMED_GAP_FIXED | POST `/api/admin/payments/subscription/{id}/cancel` | El requisito de `ROLE_ADMIN_ENTIDAD` impedía indebidamente al contable cancelar suscripciones. | Antes el contable recibía 403. Ahora se exige `ROLE_CONTABLE`, con el mismo alcance de entidad. |
| CONFIRMED_PROTECTED | POST `/api/admin/payments/subscription/{id}/cancel` | Cancelación de una suscripción ajena o por un usuario sin permiso. | Contable A recibe 404 para B y un usuario ordinario recibe 403; ambas suscripciones permanecen activas y no se encola correo. Contable A y admin B cancelan las propias y se encola una notificación por operación. |
| NOT_EVALUATED | DELETE y otros recursos, rutas, filtros y relaciones | Fuera de este lote. | No se han inventariado ni probado; no se afirma que estén protegidos. |

Prueba reproducible: `backend/tests/Functional/PaymentRefundAuthorizationTest.php`
(1 test, 62 aserciones), en el contenedor existente:

```shell
docker exec -e APP_ENV=test -e APP_DEBUG=0 -e PHP_INI_SCAN_DIR= festapp2-php php vendor/bin/phpunit -c phpunit.dist.xml tests/Functional/PaymentRefundAuthorizationTest.php
```

La variable `PHP_INI_SCAN_DIR` evita la carga duplicada de Xdebug observada en
este contenedor. La prueba usa el kernel HTTP y autenticación JWT con claves
temporales de prueba, entidades sintéticas y SQLite en memoria. Redsys está
aislado por un transporte simulado que no debe recibir llamadas; los reembolsos
positivos utilizan explícitamente el modo simulado de desarrollo. Las
notificaciones de cancelación se encolan solo en la base en memoria. No se
usan las claves existentes, la base de datos del proyecto ni la pasarela real.
Las claves foráneas de SQLite están desactivadas para crear solo las tablas
necesarias, por lo que la prueba no verifica integridad referencial de la base
de producción. Tampoco verifica red externa, despliegue o la integración real
con Redsys.

La restricción excesiva se reprodujo antes de cambiar el permiso y se verificó
después con las mismas entidades aisladas. La autorización del contable sigue
limitada a su entidad. El resto del sistema de autorización y las relaciones no
cubiertas siguen sin evaluar.
