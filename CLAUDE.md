# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

AdamRMS is a free, open-source Rental Management System for Theatre, AV & Broadcast. It is a PHP/MySQL web app with a Twig templating layer, jQuery/Bootstrap 4 frontend (served from `src/static-assets/npm`, committed — no build step), and S3-compatible file storage.

## Fork Conventions

This repo is a fork of [`adam-rms/adam-rms`](https://github.com/adam-rms/adam-rms). Whenever a change adds or alters behaviour that upstream does not have, add (or update) a one-line bullet in `docs/fork-improvements.md` — what it does, and the value it gives the user. Keep it to one or two lines, and merge into an existing bullet rather than adding a near-duplicate. The Readme only names the key advantages.

## The Guide

`docs/guide/` is what users read: every page's *Help* link opens it on GitHub. When a change alters what a page says or does, change its guide page (and screenshot) with it. A new page gets an entry in `src/common/libs/Help.php`; `e2e/authenticated/help-links.spec.ts` checks links, headings and pictures.

## Development Setup

The canonical dev environment is GitHub Codespaces / VS Code Dev Container (`.devcontainer/`), which automatically provisions PHP 8.3 + Apache, MySQL 8.0, a local S3 mock, phpMyAdmin, and Mailpit.

```bash
# Install PHP dependencies
composer update

# Run database migrations
php vendor/bin/phinx migrate

# Seed test data
php vendor/bin/phinx seed:run
```

Services exposed after starting the devcontainer:
- `http://localhost:8080` — App
- `http://localhost:8082` — phpMyAdmin
- `http://localhost:8083` — Mailpit (email capture)
- `localhost:1025` — SMTP (Mailpit)

There is **no automated test suite**. CI only validates Docker builds and docs.

## Front-end Libraries

Every library and font is served by the app itself, so it works without internet and the Content Security Policy allows no CDN. Never link to one. To add or update a library: change `package.json`, `npm install --ignore-scripts`, `npm run copy-libraries`, update the version in the templates' paths, commit all of it (see `scripts/copy-front-end-libraries.mjs`). `sweetalert2` stays at 8.19.0: 8.19.1 to 11.22.3 contain code that blocks pages for some visitors.

Error messages from the API arrive as safe HTML; anything else a script puts in HTML goes through `escapeHtml()`.

## Database Migrations

Migrations live in `db/migrations/` and are managed by Phinx (`phinx.php`).

```bash
php vendor/bin/phinx migrate -e production
php vendor/bin/phinx rollback -e production
php vendor/bin/phinx create MigrationName   # creates YYYYMMDDHHmmss_MigrationName.php
```

Use reversible `change()` methods. File names are timestamped automatically.

## Architecture

### Request Flow

- **Web pages**: `src/*.php` → `require headSecure.php` (auth + setup) → populate `$PAGEDATA` → render Twig template
- **API endpoints**: `src/api/**/*.php` → `require apiHeadSecure.php` (auth) → return JSON via `finish()`
- **Public pages** (login, signup): use `head.php` instead of `headSecure.php`

### Global Variables (set by bootstrap files)

| Variable | Purpose |
|---|---|
| `$DBLIB` | mysqli wrapper (MysqliDb) |
| `$AUTH` | Auth + permission checks |
| `$TWIG` | Twig environment |
| `$CONFIG` | Runtime config from DB |
| `$PAGEDATA` | Data passed to Twig |
| `$bCMS` | Business logic helpers |

### Multi-Tenancy

AdamRMS is multi-tenant ("instances" = businesses). **Every database query must be scoped** to the current instance:
```php
$DBLIB->where("tableName.instances_id", $AUTH->data['instance']['instances_id']);
```

### Soft Deletes

All entities use soft deletes. **Always include** `WHERE table_deleted = 0` in queries.

## Key Patterns

### Database Operations (`$DBLIB` — MysqliDb wrapper)

```php
$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects_deleted", 0);
$DBLIB->join("clients", "projects.clients_id=clients.clients_id", "LEFT");
$projects = $DBLIB->get("projects", null, ["projects_id", "projects_name"]);

$DBLIB->insert("tableName", ["col1" => $val1]);

$DBLIB->where("id", $id);
$DBLIB->update("tableName", ["col" => $newVal]);
```

Never concatenate SQL strings. Use `$DBLIB` methods for all queries.

### API Response

```php
finish(true, false, ["data" => $result]);           // success
finish(false, ["code" => "ERROR_CODE", "message" => "..."]);  // error
```

### Input Sanitization

- `$bCMS->sanitizeString($var)` — HTML escaping (display)
- `$bCMS->sanitizeStringMYSQL($var)` — SQL escaping for LIKE clauses

### Permission Checks

Two-tier system:
```php
// Server-level (global)
$AUTH->serverPermissionCheck("USERS:EDIT")

// Instance-level (per-business)
$AUTH->instancePermissionCheck("ASSETS:CREATE")
```

Defined in `src/common/libs/Auth/serverActions.php` and `instanceActions.php`. Format: `CATEGORY:SUBCATEGORY:ACTION`.

Gate pages like:
```php
if (!$AUTH->login) die($TWIG->render('404.twig', $PAGEDATA));
if (!$AUTH->instancePermissionCheck("ASSETS:CREATE")) die($TWIG->render('404.twig', $PAGEDATA));
```

### Twig Templates

All pages extend `assets/template.twig` and fill two blocks:
- `htmlIncludes` — extra CSS/JS
- `content` — page body

### Money

Use `moneyphp/money` for all currency handling:
```php
use Money\Currency;
use Money\Money;
$amount = new Money($valueInCents, new Currency($AUTH->data['instance']['instances_config_currency']));
```

## Naming Conventions

- **DB columns**: `snake_case` with table prefix — e.g., `projects_id`, `assetTypes_name`
- **PHP locals**: `camelCase`; **constants**: `UPPERCASE`
- **UI strings**: UK English — "organisation", "colour", etc.

## Deployment

Docker images are built on GitHub release (multi-arch: amd64/arm64) via `.github/workflows/dockerBuild.yml`. The container runs `migrate.sh` on startup, which applies pending migrations then starts Apache.

Key environment variables: `DB_HOSTNAME`, `DB_USERNAME`, `DB_PASSWORD`, `DB_DATABASE`, `DB_PORT`, `ROOTURL`, `DEV_MODE`.

Runtime configuration (email providers, S3, etc.) is stored in the `config` DB table. Structure defined in `src/common/libs/Config/configStructureArray.php`.

## Mobile API Compatibility

The JSON API is consumed by mobile apps. Do not break existing response shapes — only add fields, never remove or rename.
