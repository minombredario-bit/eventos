#!/bin/sh
set -e

# Check bind mount permissions before touching volumes or running migrations.
if ! su -s /bin/sh -c 'cd /var/www/html && test -r config/secrets/prod/prod.decrypt.private.php && test -s config/secrets/prod/prod.list.php && test -s config/jwt/private.pem && test -r config/jwt/private.pem && test -s config/jwt/public.pem && test -r config/jwt/public.pem' www-data; then
    echo "[entrypoint] Missing or unreadable Symfony configuration or JWT files for www-data" >&2
    exit 1
fi

echo "[entrypoint] Iniciando en modo producción..."

cd /var/www/html

UPLOADS_DIR=/var/www/html/public/uploads
LEGACY_UPLOADS_DIR=/legacy-uploads

mkdir -p "$UPLOADS_DIR"

if [ -d "$LEGACY_UPLOADS_DIR" ]; then
    HAS_UPLOADS=$(find "$UPLOADS_DIR" -mindepth 1 -maxdepth 1 ! -name entidades -print -quit 2>/dev/null || true)
    if [ -z "$HAS_UPLOADS" ]; then
        echo "[entrypoint] Migrando uploads antiguos al volumen Docker..."
        cp -a "$LEGACY_UPLOADS_DIR/." "$UPLOADS_DIR/" 2>/dev/null || true
    fi
fi

mkdir -p "$UPLOADS_DIR/entidades"

chown -R www-data:www-data "$UPLOADS_DIR"
chmod 2775 "$UPLOADS_DIR" "$UPLOADS_DIR/entidades"
find "$UPLOADS_DIR" -type d -exec chmod 2775 {} +
find "$UPLOADS_DIR" -type f -exec chmod 0664 {} +

run_as_www_data() {
    su -s /bin/sh -c "cd /var/www/html && $*" www-data
}

MAX_WAIT=30
WAITED=0
while [ ! -f bin/console ]; do
    if [ "$WAITED" -ge "$MAX_WAIT" ]; then
        echo "[entrypoint] ERROR: bin/console no encontrado tras ${MAX_WAIT}s. Abortando."
        exit 1
    fi
    echo "[entrypoint] Esperando código... (${WAITED}s)"
    sleep 2
    WAITED=$((WAITED + 2))
done

echo "[fix-var] Fijando permisos de var/..."
mkdir -p var/cache/prod var/log
chown -R www-data:www-data var/
find var/ -type d -exec chmod 2775 {} +
find var/ -type f -exec chmod 0664 {} +
echo "[fix-var] Permisos OK"

echo "[entrypoint] Calentando cache de Symfony..."
if ! run_as_www_data 'php bin/console cache:warmup --env=prod --no-debug' >/dev/null 2>&1; then
    echo "[entrypoint] Symfony cache:warmup failed" >&2
    exit 1
fi
echo "[entrypoint] Cache OK"

# ── Migraciones ───────────────────────────────────────────────
echo "[entrypoint] Ejecutando migraciones..."
set +e
run_as_www_data 'php bin/console doctrine:migrations:migrate --no-interaction --env=prod' >/dev/null 2>&1
MIGRATION_EXIT=$?
set -e
if [ $MIGRATION_EXIT -ne 0 ]; then
    echo "[entrypoint] AVISO: migraciones fallaron (exit $MIGRATION_EXIT) — continuando"
fi

echo "[entrypoint] Verificando superadmin..."
set +e
run_as_www_data 'php bin/console app:ensure-superadmin --no-interaction' >/dev/null 2>&1
SUPERADMIN_EXIT=$?
set -e
if [ $SUPERADMIN_EXIT -ne 0 ]; then
    echo "[entrypoint] AVISO: ensure-superadmin falló (exit $SUPERADMIN_EXIT) — continuando"
fi

echo "[entrypoint] Arrancando proceso principal: $*"
exec "$@"
