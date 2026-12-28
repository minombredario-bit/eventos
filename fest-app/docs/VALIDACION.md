# Validación de FestApp y gestión de secretos

## DEV

La aplicación de Docker usa Symfony Secrets en `secrets/dev/vault/dev`, montado en solo lectura en `config/secrets/dev`. PHP en el host usa `backend/config/secrets/dev`. Se verificaron 34 entradas por almacén con los valores originales. Se conservó la diferencia de APP_SECRET entre el host y Docker. Las claves de JWT existentes se montan desde `backend/config/jwt`. El archivo .env que genera Flex al instalar en la imagen coincide con la plantilla pública .env.dist.

Se archivaron `.env.dev`, `backend/.env` y `backend/.env.local` fuera del repositorio en `%LOCALAPPDATA%\FestApp\private-dev-20261221`. Se comprobó cada copia por SHA-256 antes de mover el original. La carpeta tiene permisos restringidos al usuario actual. Los antiguos `.env.prod` de Compose y backend se archivaron fuera del repositorio en `%LOCALAPPDATA%\FestApp\private-legacy-20261222`, con acceso restringido al usuario y copia verificada por SHA-256 de cada original. No se importaron al nuevo entorno. No compartir el archivo comprimido del proyecto con sus directorios privados.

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

La web escucha en localhost:8082, la API en localhost:8080, Adminer en localhost:8081 y Mailpit en localhost:8026. En DEV, PHP monta en solo lectura el código, la configuración, las plantillas y los tests de `backend`; Nginx monta el mismo directorio `backend/public`. Los cambios locales se reflejan en el contenedor sin sincronización SFTP. Los archivos montados son de solo lectura desde el contenedor: edítalos en el proyecto local.

Se conserva `fest-app_app_data_php85` para `vendor`, la caché y el código anterior oculto por los montajes; una reconstrucción no actualiza su contenido. `vendor` debe corresponder al `composer.lock` local. Los secretos y los archivos subidos siguen usando sus montajes independientes. El arranque DEV no modifica permisos ni inicializa archivos subidos o superadministradores automáticamente; para un entorno nuevo hay que preparar esas necesidades explícitamente.

Para desarrollar el frontend desde PhpStorm, ejecuta **FestApp · Frontend Docker** y abre `http://localhost:4250`. La primera ejecución construye una imagen Node con `npm ci`; las siguientes reutilizan la caché mientras no cambie el lock. La descarga valida TLS usando también los certificados raíz de confianza de Windows, suministrados temporalmente a Docker BuildKit sin incluirlos en la imagen. Angular recompila los cambios automáticamente y envía `/api` al backend ya iniciado en `localhost:8080`. Detener la ejecución en PhpStorm detiene el frontend; no arranca ni modifica Compose, la base de datos ni el frontend estático de `localhost:8082`. Si se había instalado anteriormente una PWA en `localhost:4250`, puede ser necesario desregistrar su service worker y recargar la página.

### Alta y rotación

1. En un equipo nuevo recuperar los almacenes y claves desde custodia privada. Si es un entorno nuevo sin claves, crear un almacén independiente en una copia de trabajo aislada con `php bin/console secrets:generate-keys --env=dev` o `--env=prod`. Usar `php bin/console secrets:set NOMBRE --env=dev` o `--env=prod` con entrada interactiva oculta. No incluir valores en argumentos, historial, capturas o CI. Usar backend/.env.example como inventario. FIXTURE_PASSWORD se proporciona solo al proceso de fixtures de prueba.
2. Suministrar la carpeta del vault del entorno en tiempo de ejecución, incluida la clave de descifrado obtenida por canal privado. Mantener el respaldo de la clave separado del respaldo cifrado. Restringir el acceso de host y garantizar lectura por www-data dentro del contenedor. Los montajes de Compose por archivo no cifran los originales del host.
3. En DEV colocar los cinco archivos de MySQL y SFTP en secrets/dev sin salto de línea final. Mantener el DSN de Symfony coherente con la cuenta del servidor. Para PRE y PROD usar instalaciones separadas con APP_ENV de Symfony en modo prod, directorios FEST_SECRETS_DIR distintos y redes, hosts, bases, dominios y credenciales independientes. Cada directorio requiere vault/prod, private.pem, public.pem y smtp_password. El último puede estar vacío para un SMTP sin autenticación. Usar .env.prod.example solo para opciones públicas. Verificar el alias de base de datos de Compose antes de cualquier arranque. No se generaron secretos PRE ni PROD.
4. Para rotar una entrada, respaldar, cambiarla en el proveedor autorizado, actualizar el vault y los archivos correspondientes de forma coordinada y reiniciar los servicios afectados. Para rotar claves del vault usar `secrets:generate-keys --rotate` en la copia aislada del entorno. Verificar acceso y conservar la opción de recuperación. No regenerar JWT en una instalación existente. Las credenciales históricas de Git requieren revisión y rotación autorizada fuera de esta intervención.

### Verificación de arranque

Desde fest-app, ejecutar `./scripts/dev-verify.ps1 -ConfigOnly` para comprobar los ficheros privados antes de levantar servicios. Con DEV activo, `./scripts/dev-verify.ps1` comprueba también la lectura de JWT y del almacén como www-data y ejecuta una consulta sin escrituras. Los scripts de preparación y arranque usan el perfil tools de Compose DEV. La preparación usa npm ci y ya no ejecuta migraciones, crea usuarios ni sustituye claves. En una instalación nueva hay que aprovisionar el esquema por separado.

Antes de validar PRE o PROD, definir en el proceso `FEST_DB_IP` para el alias db y `FEST_SECRETS_DIR` para el directorio privado de ese entorno. Se retiró la IP fija. Verificar que DATABASE_URL apunta a la base prevista. Esto también se aplica a los objetivos prod del Makefile. Ejecutar solo `docker compose -f docker-compose.prod.yml config --quiet` para comprobar la estructura. El arranque de la imagen de producción ejecuta migraciones y comprueba el superadministrador. No utilizarlo como prueba de configuración.

## Revalidación del 22 de diciembre de 2026

### Secrets, DEV y seguridad

- Las 34 entradas de cada almacén coincidieron con los originales archivados, incluida la diferencia de APP_SECRET. Los archivos MySQL de aplicación coincidieron con DB_NAME, DB_USER y DB_PASSWORD. Se confirmó que mysql_root y sftp_password proceden de la configuración Docker histórica. FTP_PASS es independiente de sftp_password.
- **Riesgo histórico**. Git conserva versiones de archivos de entorno y valores aún usados en DEV para MySQL root y SFTP. Restringir el acceso al historial y coordinar su rotación con los responsables. No se cambiaron contraseñas ni se reescribió Git.
- Compose DEV pasó la validación con siete servicios activos. La web respondió 200 y la API contable sin JWT devolvió 401. PRE y PROD pasaron la validación estructural con parámetros de prueba y directorios separados. No se arrancaron. Los scripts de inicio e instalación pasaron el análisis sintáctico. Solo se ejecutó el de verificación.
- El cotejo literal de 20 valores privados distintos no encontró coincidencias en los archivos revisados de Git y del árbol de trabajo, dist, logs locales, inspect, historial de imágenes y últimas 500 líneas por contenedor DEV. Se excluyeron archivos de 30 MB o más del recorrido del árbol y de logs locales. La comprobación no cubre valores transformados, capas binarias completas, registros externos ni archivos comprimidos antiguos. Se inspeccionaron también los archivos de /var/www, /etc y /usr/local/bin de la imagen PHP y /etc, /usr/share/nginx y /docker-entrypoint.d de Nginx backend en contenedores sin red ni volúmenes DEV. No hubo coincidencias con las 19 muestras de este segundo cotejo, incluido un fragmento de la clave JWT privada. No distribuir copias del árbol de trabajo.
- Nginx en frontend y backend DEV y PROD omite parámetros de consulta y Referer en el registro de acceso para evitar capturar enlaces de recuperación. Las cuatro configuraciones pasaron nginx -t y una petición con marcador sintético en ambos campos dentro de contenedores sin red. Se registró la petición sin el marcador. No se hallaron indicadores de tokens en parámetros en las últimas 2000 líneas de cada Nginx DEV. La medida no cubre registros de error o proxies externos. No se recargaron los servicios existentes. Aplicar los cambios al renovar los contenedores y verificar la configuración efectiva.
- Ofelia lee la contraseña SMTP desde el archivo montado y genera su INI en tmpfs. Una prueba de shell aislada con el proceso Ofelia simulado verificó permisos 0600 y contenido con archivo vacío y con contraseña sintética. No se conectó a un SMTP externo.
- Composer audit con los locks de raíz y backend terminó sin avisos. npm audit, también con desarrollo incluido, devolvió **un aviso bajo** en Quill 2.0.3. [El aviso de exportación HTML](https://github.com/advisories/GHSA-v3m3-f69x-jf25) no identifica versión parcheada. npm propone bajar a 2.0.2. Se mantiene la sanitización y se evita esa bajada sin garantía de corrección. Los seis avisos anteriores de Karma no se reprodujeron. El lock usa glob 7.2.3 y el [aviso revisado de glob](https://github.com/advisories/GHSA-c6wh-w8c3-cv3g) afecta a 14.0.0 hasta antes de 14.0.6. No se cambiaron dependencias.

### Backend e integración

- PHPUnit completo pasó **61 pruebas y 284 aserciones** sin omisiones en MySQL 8.0 desechable y JWT sintéticos. No se reprodujeron los 3 errores y 11 fallos. La comparación de ebb8c78 con e47d4ad muestra que los defectos de cálculo por actividad, validación y censo, resolución de alias de inscripción y desajustes de controladores precedían a la modernización. Las correcciones ya estaban en 5b3cf56. Sin una ejecución equivalente anterior no se puede atribuir individualmente cada fallo al runtime. No se cambiaron pruebas en esta revisión.
- Se comprobó persistencia, paso de pendiente a pagado, reembolso parcial de 500 sobre 1500 céntimos y saldo de 1000, cuota de 2500 céntimos, suscripciones, cancelación, familia y borrado forzado con permiso de superadministrador. Sin pasarela real.
- En otra red Docker interna, con usuario sintético, MySQL nuevo y Mailpit, el recurso contable devolvió 401 anónimo y 403 tras login de usuario ordinario. La recuperación devolvió 200, la cola entregó el enlace, el cambio respondió 200 y el segundo uso 400. La contraseña anterior dio 401 y la nueva 200.
- La imagen local antigua devolvió 401 en la recuperación hasta usar security.yaml del repositorio y limpiar caché. El archivo del volumen DEV activo coincide con el local. Antes de sembrar otro volumen, reconstruir la imagen desde fuentes actuales y comprobar también config.
- En Docker sin red, con fuentes y configuración locales, URL de base sintética y modo prod sin debug, pasaron lint:container, lint:yaml config --parse-tags, cache:clear y cache:warmup. No se usaron secretos de producción.

### Angular y pantallas privadas

- Pasaron **18 pruebas** en Chrome Headless y la compilación de producción. Se conservaron los filtros y controles compartidos y se añadieron roles de alerta y estado para errores, avisos y cargas en 15 plantillas de pagos. Sin cambios en la lógica de pagos.
- Chrome con API simulada cubrió Inicio, Mi cuota activa, Mis pagos, Listado de pagos e Impagadas a 360, 768, 960 y 1440 px. En las 20 combinaciones no se detectó desbordamiento del documento, errores de JavaScript ni avisos de consola. Tab alcanzó controles interactivos. El botón flotante de alta de usuario se solapaba con el aviso PWA. Se ajustó su posición solo mientras el aviso está visible y Chrome midió 22 px de separación en los cuatro anchos. La etiqueta larga del formulario de alta permite saltos de línea y se descartó desplazamiento horizontal interno en los cuatro anchos. Tras el ajuste pasaron otra vez las 18 pruebas y la compilación. No hubo coincidencias con las 19 muestras en los 160 archivos de dist. El service worker recargó Inicio sin conexión a 360 y 1440 px.
- Se añadieron edición de asociación, alta de evento y de usuario, censo, perfil, inscripciones y seguridad a los mismos cuatro anchos. En total se revisaron 12 pantallas y un modal. El diálogo compartido usa el elemento dialog y el formulario de evento gestiona la cancelación. En la eliminación de cargo, Enter abrió el diálogo con foco en Cancelar y Escape lo cerró y devolvió el foco en los cuatro anchos. No se verificaron todos los formularios, modales y rutas privadas, lectores de pantalla, navegación completa por teclado ni una comparación automática píxel a píxel. La disponibilidad de datos privados sin red sigue sin verificarse. En la ronda anterior dos consultas de eventos necesitaron conexión.

La prueba integrada adicional usó Chrome Headless, el dist de producción, un proxy efímero y Symfony con MySQL sintético. Se envió el formulario Angular, POST /api/login respondió 200, Angular navegó a /lopd y GET /api/entidad/lopd respondió 200 con autorización. No se detectaron errores de página. El service worker se desactivó solo para este recorrido.

### Agentes y pendientes

Se reutilizaron agentes de backend, integración y frontend, el índice de PhpStorm y las guías existentes. Se actualizó .claude/backend.md para PaymentStatus y el alcance de las migraciones. No se crearon agentes ni skills persistentes.

Esta revisión precede a los cambios de permisos y a los commits de pagos descritos al final. No se realizaron despliegues ni operaciones de pago reales.

La revisión automática bloqueó por política el borrado recursivo de la copia temporal %TEMP%\fest-check-0ad43000-1eb6-4056-ab4d-d9a21d63c346. Su .env coincide con .env.dist y se excluyeron los almacenes y JWT de la copia. Es independiente de los respaldos privados, que deben conservarse.

## Comprobación adicional del 22 de diciembre de 2026

Esta sección actualiza los resultados anteriores. Se trabajó con cambios concurrentes en Git. Las cifras corresponden a la copia de trabajo probada, sin atribuir todos los cambios a un commit. Los commits de cierre se detallan al final. No hubo push ni despliegue.

### Secrets y entorno

- El inventario y los procedimientos de alta y rotación de arriba siguen vigentes. Se cotejaron 34 entradas por vault y cinco archivos de Docker con la copia privada, respetando la diferencia de APP_SECRET entre host y Docker. Se conservaron los JWT. No se regeneraron credenciales ni se borraron originales. DEV funciona sin los antiguos archivos sensibles.
- Los siete servicios DEV seguían levantados. Lectura final de la base original con 255 usuarios, 13 eventos y 0 pagos. Las escrituras se hicieron con usuarios sintéticos en otra base dentro del MySQL existente. Se utilizó una copia aislada del backend dentro del contenedor PHP. El volumen servido por DEV no se actualizó con esta copia.
- Compose validó DEV y PROD con parámetros no sensibles de ejemplo para PROD. PRE y PROD necesitan almacenes y credenciales propios. No se probó el arranque en esos entornos. Sigue pendiente tratar las credenciales históricas de Git indicadas arriba.
- El cotejo literal de 12 muestras cubrió 606 archivos de trabajo, 79 del build, hasta 2000 líneas recientes de cada servicio, metadatos de contenedores e historial de imágenes. La única coincidencia fue MAILER_DSN en backend/.env.example, que apunta a Mailpit sin credenciales. Este muestreo no cubre todas las capas, codificaciones ni registros históricos.

### Backend y pagos

- PHPUnit pasó 75 pruebas con 394 aserciones, sin errores, fallos ni omisiones. Los 3 errores y 11 fallos históricos no se reprodujeron. El 409 registrado al intentar borrar un evento con inscripciones es el resultado esperado. Se corrigió una colisión al repetir la prueba de sanitización LOPD y se comprobó la caducidad de tarjeta.
- Pasaron lint de contenedor, 20 YAML, 12 plantillas Twig de correo, caché de producción con configuración sintética y validación del mapeo Doctrine. Esta última omitió sincronización de esquema. Composer audit sin avisos. npm audit reprodujo solo el aviso bajo de Quill ya documentado. Sin actualizaciones de versiones.
- Se corrigió el modo de simulación de facturación y la dependencia ausente de Lock. Ambos comandos se ejecutaron en modo de simulación. Con una cuota vencida no se creó otro pago. Se reservan órdenes antes de contactar con la pasarela y se bloquean órdenes pendientes. El cobro de actividades se calcula sobre el saldo del servidor. Se conserva la cuota inicial existente, pendiente de definir su configuración por entidad.
- Se separaron estados de API y persistencia y se corrigió el saldo neto tras una devolución parcial. La API de devoluciones requiere amountCents y expectedRefundedCents enteros, en céntimos. El segundo es el total devuelto conocido por el cliente. Un resultado incierto conserva refund_pending_cents. Conciliar con la pasarela antes de liberar la reserva. No repetir el envío a ciegas.
- Las pruebas locales con Redsys simulado incluyen firma, importe y pedido discordantes, aprobación, rechazo, duplicados, reintentos, devolución parcial, exceso de devolución y timeout. No hubo pagos reales. La concurrencia entre procesos queda pendiente. Solo tendrá sentido probar la pasarela externa cuando esté contratada.
- Se probaron las migraciones Version20260609150237, Version20260609151657 y Version20261222090000 en copias de esquema MySQL con registros sintéticos. Se comprobaron relaciones, rechazo de duplicados y segunda ejecución. No se migró la base DEV. Confirmar la versión del esquema y los índices antes de activar la nueva aplicación.
- Con JWT de prueba, un contable obtuvo 200 en listado, detalle, impagadas y resumen, y 403 en devolución. Un usuario normal obtuvo 403 en administración y 200 en su pago. Otro usuario recibió 403 al consultar ese pago. La autorización se limita al área económica y se filtra por entidad. Falta probar todas las combinaciones entre entidades.
- Los eventos de pago y suscripción usan la cola de correo con plantilla común. Una confirmación duplicada creó un solo mensaje. Mailpit recibió la confirmación y se procesó la recuperación mediante el endpoint de Angular. El token se aceptó una vez, se rechazó al reutilizarlo y el login posterior devolvió 200. No se verificaron SMTP externo, TLS, recepción externa ni todos los tipos de correo en PRE.

### Frontend y alcance pendiente

- Build de producción correcto y 23 pruebas Angular superadas con Node del host. Karma avisó al cerrar Chrome Headless. Se conectó la lista de impagadas al endpoint contable y el pago pendiente al seguimiento de estado. Se mantuvieron los ajustes compartidos de filtros, diálogos y avisos.
- Chrome con API simulada cubrió Mis pagos, Listado de pagos, Impagadas, Mi cuota e Inicio a 360, 768, 960 y 1440 px. En las 20 combinaciones Tab alcanzó controles, sin desbordamiento del documento ni incidencias de consola detectadas. Inicio recargó sin red con el service worker activo. No se certifican datos privados offline, lectores de pantalla, todas las pantallas ni la integración de cobro de extremo a extremo.
- Se reutilizaron el índice de PhpStorm, agentes y guías existentes. No se crearon agentes ni skills persistentes adicionales. Las pruebas sobre la copia sintética y los perfiles de navegador temporales no forman parte del repo. Revisar el índice y el árbol de trabajo antes de cualquier commit porque hubo ediciones y commits concurrentes.

## Cierre de pagos y commits locales

Estos resultados corresponden al cierre de esta ronda y sustituyen las cifras parciales anteriores. FestApp no tiene contratados Redsys ni SMTP. Las pruebas de Redsys utilizan un transporte simulado en memoria, sin peticiones al proveedor. Los envíos de prueba se dirigen exclusivamente a Mailpit.

### Resultado final

- **75 pruebas PHPUnit y 394 aserciones** en Docker, con un MySQL 8.0 nuevo sin puertos expuestos. Se ejecutaron las tres migraciones de pagos sobre el esquema sintético previo a pagos, se verificaron los mapeos y se comprobó la sincronización de Doctrine. Pasaron el lint del contenedor, 20 YAML y la plantilla de pagos.
- La prueba de reintento rechazado reprodujo el bloqueo de la renovación. El intento reservado ya había consumido la fecha prevista. Ahora el rechazo programa el siguiente cobro a tres o siete días y el último marca el fallo definitivo. Los callbacks repetidos conservan el contador.
- Se probaron respuestas firmadas simuladas, cobro aprobado y denegado, importe o pedido distinto, firma inválida, devolución y timeout. La devolución incierta se reserva para conciliación. En la validación con Mailpit hubo exactamente dos mensajes, uno de confirmación y otro de rechazo, pese a repetir los avisos.
- El retorno y el webhook usan /api/payment/ok, /api/payment/ko y /api/payment/notification para atravesar el proxy de la aplicación. En HTTP aislado los retornos respondieron 302 y el POST sin firma devolvió 400. ROLE_CONTABLE y ROLE_ADMIN obtuvieron 200 en listado e impagadas. El contable recibió 403 al devolver o cancelar. Con identificadores inexistentes, el administrador pasó autorización y recibió 404 sin efectuar escrituras.
- **25 pruebas Angular** en Chrome Headless y build de producción correctos. Con API simulada se verificaron cuota inexistente, impagadas y transición 202 a estado confirmado en cuatro anchos. Los parámetros de retorno por sí solos no confirman el pago.
- Los siete servicios DEV seguían activos. Consulta MySQL de comprobación correcta, web 200 y API contable anónima 401. El volumen PHP de DEV conserva otra versión de PaymentProcessor. No se sincronizó el volumen ni se migró la base existente.

### Historial por funcionalidad

| Commit | Alcance |
| --- | --- |
| 175a450 | Verificación de Secrets y separación de entornos |
| 8a78fe8 | Protección de registros de acceso Nginx |
| e8a6bc6 | Aislamiento del test LOPD |
| 73bd3ff | Estados, entidades y migraciones de pagos |
| 4aa1872 | Respuestas firmadas y simulación REST de Redsys |
| 2e25143 | Eventos, cola y correos de pagos |
| eef9445 | Foco de diálogos y botones móviles |
| 0f2b3aa | Angular de pagos, cuotas y contabilidad |
| 5560edd | Reserva de intentos, renovaciones y reintentos |
| ebb79df | API contable, permisos, devoluciones y callbacks |
| c80ac0c | Filtros de exportación de usuarios |

### Activación futura y límites

Cuando se contraten los servicios, cargar en el vault propio de cada entorno REDSYS_MERCHANT_CODE, REDSYS_MERCHANT_TERMINAL, REDSYS_SECRET_KEY, REDSYS_ENDPOINT_URL, REDSYS_REST_URL y REDSYS_CURRENCY. Configurar DEFAULT_URI, MAILER_DSN y MAILER_FROM mediante Symfony Secrets. Para las alertas de Ofelia usar el Docker Secret smtp_password. Seguir el procedimiento de rotación anterior. Mantener Mailpit en pruebas y no ejecutar cobros reales para verificar la configuración.

No se validaron servicios externos. Quedan la prueba de concurrencia entre procesos, la definición de cuota por entidad y la revisión del esquema existente antes de cualquier migración autorizada. Se conservaron los componentes Angular previos sin ruta activa. Los cambios personales de .idea quedan fuera de los commits.
