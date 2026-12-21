# Validación de FestApp y gestión de secretos

## DEV

La aplicación de Docker usa Symfony Secrets en `secrets/dev/vault/dev`, montado en solo lectura en `config/secrets/dev`. PHP en el host usa `backend/config/secrets/dev`. Se verificaron 34 entradas por almacén con los valores originales. Se conservó la diferencia de APP_SECRET entre el host y Docker. Las claves de JWT existentes se montan desde `backend/config/jwt`. El archivo .env que genera Flex al instalar en la imagen coincide con la plantilla pública .env.dist.

Se archivaron `.env.dev`, `backend/.env` y `backend/.env.local` fuera del repositorio en `%LOCALAPPDATA%\FestApp\private-dev-20261221`. Se comprobó cada copia por SHA-256 antes de mover el original. La carpeta tiene permisos restringidos al usuario actual. Los ficheros de producción previos no se modificaron ni se necesitan para el arranque. No compartir el archivo comprimido del proyecto con sus directorios privados.

### Inventario

- Symfony usa APP_SECRET, DATABASE_URL, DB_NAME, DB_USER, DB_PASSWORD, DB_HOST, DB_PORT, DB_SERVER_VERSION, DEFAULT_URI, PUBLIC_ASSET_URI, JWT_PASSPHRASE, MAILER_DSN, MAILER_FROM, SUPERADMIN_EMAIL y SUPERADMIN_PASSWORD.
- Se preservaron WEB_PUSH_PUBLIC_KEY, WEB_PUSH_PRIVATE_KEY, WEB_PUSH_SUBJECT, REDSYS_MERCHANT_CODE, REDSYS_MERCHANT_TERMINAL, REDSYS_SECRET_KEY, REDSYS_ENDPOINT_URL, REDSYS_REST_URL y REDSYS_CURRENCY.
- También se conservaron APP_VERSION, FTP_HOST, FTP_PORT, FTP_USER, FTP_PASS, OFELIA_SMTP_HOST, OFELIA_SMTP_PORT, OFELIA_SMTP_USER, OFELIA_SMTP_PASSWORD y OFELIA_MAIL_FROM. Compose necesita las opciones no sensibles de infraestructura en el proceso que lo invoca. No lee variables del vault de Symfony.
- Los Docker Secrets de DEV son mysql_database, mysql_user, mysql_password, mysql_root, sftp_password, jwt_private y jwt_public. Los valores de MySQL root y SFTP proceden de la configuración DEV anterior. MySQL conserva su volumen. Cambiar archivos de inicialización no modifica las cuentas de una base ya inicializada.

### Arranque

Desde fest-app, con Docker Desktop activo, comprobar y arrancar con los siguientes comandos.

```sh
docker compose -f docker-compose.dev.yml --profile tools config --quiet
docker compose -f docker-compose.dev.yml --profile tools up -d
docker compose -f docker-compose.dev.yml --profile tools ps
```

La web escucha en localhost:8082, la API en localhost:8080, Adminer en localhost:8081 y Mailpit en localhost:8026. Se conserva el volumen de código anterior. DEV usa fest-app_app_data_php85 con PHP 8.5 para que vendor y el código anterior no oculten la actualización. Para incorporar cambios posteriores, sincronizar el código por SFTP sin copiar secretos, cachés ni uploads. Una reconstrucción no reemplaza los archivos de un volumen existente.

### Alta y rotación

1. En un equipo nuevo recuperar los almacenes y claves desde custodia privada. Si es un entorno nuevo sin claves, crear un almacén independiente en una copia de trabajo aislada con `php bin/console secrets:generate-keys --env=dev` o `--env=prod`. Usar `php bin/console secrets:set NOMBRE --env=dev` o `--env=prod` con entrada interactiva oculta. No incluir valores en argumentos, historial, capturas o CI. Usar backend/.env.example como inventario. FIXTURE_PASSWORD se proporciona solo al proceso de fixtures de prueba.
2. Suministrar la carpeta del vault del entorno en tiempo de ejecución, incluida la clave de descifrado obtenida por canal privado. Mantener el respaldo de la clave separado del respaldo cifrado. Restringir el acceso de host y garantizar lectura por www-data dentro del contenedor. Los montajes de Compose por archivo no cifran los originales del host.
3. En DEV colocar los cinco archivos de MySQL y SFTP en secrets/dev sin salto de línea final. Mantener el DSN de Symfony coherente con la cuenta del servidor. Para PRE y PROD usar instalaciones separadas con APP_ENV de Symfony en modo prod, directorios FEST_SECRETS_DIR distintos y redes, hosts, bases, dominios y credenciales independientes. Cada directorio requiere vault/prod, private.pem, public.pem y smtp_password. El último puede estar vacío para un SMTP sin autenticación. Usar .env.prod.example solo para opciones públicas. Verificar el alias de base de datos de Compose antes de cualquier arranque. No se generaron secretos PRE ni PROD.
4. Para rotar una entrada, respaldar, cambiarla en el proveedor autorizado, actualizar el vault y los archivos correspondientes de forma coordinada y reiniciar los servicios afectados. Para rotar claves del vault usar `secrets:generate-keys --rotate` en la copia aislada del entorno. Verificar acceso y conservar la opción de recuperación. No regenerar JWT en una instalación existente. Las credenciales históricas de Git requieren revisión y rotación autorizada fuera de esta intervención.

## Resultados

- DEV respondió con siete servicios activos. La base existente devolvió 255 usuarios y 13 eventos. Se verificaron la conexión mediante Symfony Secrets, la web y la denegación de acceso sin JWT. Las pruebas que escriben usaron bases sintéticas independientes.
- PHPUnit completo en MySQL aislado pasó 61 pruebas y 284 aserciones. Se corrigieron los dobles y llamadas obsoletas de controladores, la resolución de alias de inscripción, el precio según actividad, validación y censo, la carga de UUID, las restricciones de índices y la transacción de borrado forzado ya reservada al superadministrador. Se probaron persistencia, estado de pago, reembolso parcial y saldo, suscripciones, cancelación, permisos y relaciones familiares. No hubo pagos externos.
- Se probaron login correcto e incorrecto, cuenta desactivada, cambio de perfil, eventos, acceso al panel según rol, envío de correo a Mailpit y recuperación. El enlace se usó una sola vez. Se rechazó el segundo uso y la contraseña anterior. Se permitió el POST público de recuperación de Angular. El arranque de PHP ya prepara la caché con permisos para www-data.
- Los dos Compose pasaron la validación. Pasaron el lint del contenedor Symfony, la preparación de caché en modo prod aislado y las auditorías de Composer en raíz y backend. El escaneo buscó coincidencias con once valores privados en archivos, dist, inspecciones, registros recientes e historial de construcción. No encontró coincidencias. Su alcance no garantiza ausencia de secretos en Git histórico, otras capas o copias externas.
- Angular pasó 15 pruebas en Chrome Headless y la compilación de producción. npm conserva seis avisos moderados de desarrollo por [glob y Karma](https://github.com/advisories/GHSA-c6wh-w8c3-cv3g) y uno bajo de [Quill](https://github.com/advisories/GHSA-v3m3-f69x-jf25). No se encontró un parche compatible dentro de estas ramas. Se retiraron registros sensibles de notificaciones. Se mantuvo la sanitización de Angular.
- Se probaron siete pantallas privadas con API simulada en Chrome a 360, 768, 960 y 1440 px. Se unificaron los filtros contables, se corrigieron rutas y se evitó que el aviso PWA tapase la navegación. Se comprobó Tab y Enter. Las 28 comprobaciones en línea terminaron sin errores ni avisos. El service worker recuperó Inicio sin conexión. Dos peticiones de eventos necesitaron red. No se almacenaron respuestas privadas en caché para ocultar esa limitación.
- Se reutilizaron los agentes de backend, frontend y revisión y las skills existentes. Se corrigieron las guías de proyecto. No se incorporaron agentes persistentes nuevos.

## Límites

No se ejecutaron despliegues ni migraciones destructivas. Revisar duplicados antes de introducir índices en una base existente y conciliar las migraciones locales de pagos. La autorización del área contable sigue exigiendo acceso al módulo de administración. No se amplió el acceso para ROLE_CONTABLE aislado. Las pruebas visuales simuladas y las comprobaciones HTTP de integración cubren capas distintas. Queda validar la pasarela y el servicio de correo externos en PRE con credenciales de pruebas.
