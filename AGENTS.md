# AGENTS.md — Entidades Festivas App

Este archivo describe el proyecto y cómo trabajar en él con Codex, Claude Code y OpenCode.

## Descripción del proyecto

Aplicación PWA para gestión de comidas y eventos de entidades festivas y sociales. Stack: **Symfony 7.4 LTS + API Platform 4** en backend, **Angular 22 + PWA** en frontend.

## Estructura del repositorio

```
fest-app/
├── backend/          → API REST (Symfony)
├── frontend/         → App Angular PWA
└── docs/             → Documentación
    └── REQUIREMENTS.md  → Requisitos completos
.claude/
    ├── CLAUDE.md     → Guía de trabajo
    ├── backend.md    → Skill detallado del backend
    └── frontend.md   → Skill detallado del frontend
```

## Cómo usar las skills

Cuando trabajes en el backend, lee siempre `.claude/backend.md` antes de generar código.
Cuando trabajes en el frontend, lee siempre `.claude/frontend.md` antes de generar código.

Los requisitos funcionales completos están en `fest-app/docs/REQUIREMENTS.md`. Consúltalo ante cualquier duda sobre reglas de negocio, entidades o flujos.

## Comandos habituales

### Backend

```bash
cd fest-app/backend
composer install
php bin/console lint:container
php vendor/bin/phpunit tests/Unit
php bin/console lexik:jwt:generate-keypair --skip-if-exists
symfony server:start --no-tls
```

### Frontend

```bash
cd fest-app/frontend
npm ci
npm start
npm run build
```

## Entornos

Consulta `fest-app/docs/MODERNIZACION.md` y los ejemplos sin credenciales. Usa los locks de `fest-app/backend` y `fest-app/frontend`. Las guías .claude están en la raíz del repositorio. Solo ejecuta fixtures y migraciones sobre una base desechable identificada expresamente. No imprimas configuraciones resueltas ni generes claves sobre las existentes.

## Convenciones generales

- nombres de clase en PascalCase, propiedades en camelCase
- endpoints en snake_case siguiendo API Platform
- todos los enums son PHP backed enums en `src/Enum/`
- los tests van en `backend/tests/` con PHPUnit
- los mensajes de commit en inglés, imperativo: `Add entidad censo import endpoint`
