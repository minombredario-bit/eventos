# FestApp – Infraestructura Docker

## Arquitectura

Compose construye las imágenes desde fest-app. DEV sirve frontend/dist/frontend/browser con Nginx y comparte uploads entre el frontend, el backend y PHP. MySQL, Mailpit y Adminer son locales. PROD emplea una BD externa, Nginx para cada aplicación y un contenedor Ofelia para tareas programadas.

## Requisitos

Docker Compose v2 reciente con soporte de secretos desde variables, PHP 8.5 con Composer 2 y Node 24 LTS con npm 12.2.3 para las operaciones locales. Consulta [Modernización](docs/VALIDACION.md) antes de usar los comandos.

## Desarrollo

### 1. Preparar los secretos

Consulta [el procedimiento por entorno](docs/VALIDACION.md). El proyecto usa Symfony Secrets y Docker Secrets. Los ejemplos son inventarios sin credenciales.

### 2. Preparar DEV

Consulta [la configuración de entornos](docs/VALIDACION.md) antes de arrancar. Instala Composer y las dependencias en backend. Solo para un DEV nuevo, ejecuta `make jwt-keys` en el host desde fest-app antes de `make dev-up`.

### 3. Sincronizar cambios

Usa SFTP en localhost, puerto 2223, con el usuario sftpuser y la clave de secrets/dev/sftp_password. Sincroniza el código en /var/www/html, excluyendo archivos .env, claves, uploads, caches y logs.

### 4. Instalar dependencias

Ejecuta `composer install` dentro de `make dev-shell` tras sincronizar el lock. Revisa las migraciones antes de aplicarlas a una base de desarrollo desechable.

### 5. Acceder

- **API Symfony:** http://localhost:8080
- **API Platform UI:** http://localhost:8080/api
- **Adminer** (opcional): `make dev-tools` → http://localhost:8081

---

## Producción

Seguir [la guía de entornos](docs/VALIDACION.md). El código de producción se incorpora al construir las imágenes. Configurar TLS en el proxy externo y revisar las rutas de docker/backend/nginx y docker/frontend/nginx. Los puertos se publican en loopback. El arranque de PHP aplica migraciones y requiere las claves existentes.

## Comandos útiles

```bash
make help           # lista todos los comandos
make dev-up         # arrancar dev
make dev-down       # parar dev
make dev-logs       # ver logs
make dev-shell      # entrar al contenedor PHP
make ftp-info       # datos de acceso SFTP dev
make migrate        # ejecutar migraciones (dev)
make cache-clear    # limpiar caché Symfony (dev)
make jwt-keys       # generar claves JWT ausentes (dev)
```

---
