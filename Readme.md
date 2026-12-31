# AdamRMS – H&B Branch

[![Release](https://img.shields.io/github/v/release/jogaxell/adam-rms)](https://github.com/jogaxell/adam-rms/releases)
[![License](https://img.shields.io/github/license/jogaxell/adam-rms)](LICENSE)

## What the H&B Branch adds

A fork of [adam-rms/adam-rms](https://github.com/adam-rms/adam-rms) for hire businesses that plan, pack and invoice their jobs in one place.

![Material list, scanner, dashboard, label designer and availability in the H&B Branch](docs/images/h-and-b-branch.png)

**Planning**

- **Booking by quantity:** "25× XLR cable" is one line. Which 25 go out is decided when they are scanned.
- **Shortages you see early:** what is booked against what you own, on a timeline, with alternatives and sub-hire to fill the gap.
- **Quotes that don't block stock:** each job status decides whether it reserves, books or gives back.
- **Crew and vehicles:** roles with day rates, open places people can apply for, drivers and clashes on one timeline.
- **Main jobs and sub-jobs:** shared periods, crew, documents and payments.
- **Crewmail:** one PDF with schedule, contacts and notes, sent to the whole crew.

**Warehouse**

- **Scanner page:** check out and check in on a handheld, phone or tablet, with a packing list, sounds and undo.
- **Asset Dispatch:** what is picked, out, back or missing, line by line, and where it is.
- **Cases, packages and accessories:** book one thing and everything that belongs to it comes along.
- **Label designer:** your own labels, with several codes per asset down to Micro QR.
- **Inspections:** recurring checks such as DGUV V3, with records and due dates.
- **Maintenance:** faults block a unit before it goes out again.

**Money and documents**

- **Margin of each job:** crew, transport and sub-hire costs next to the price.
- **Documents with your own texts:** quotes, invoices, delivery notes and picking lists, with a live preview.
- **Day rate multipliers:** longer hires cost less per day.

**Running it**

- **Several businesses on one server:** book from each other's stock.
- **Only what you need:** switch off modules, and choose roles made for hire businesses.
- **Backups and updates in the browser:** a backup is made before every update.
- **Your look:** own logo, colours and login page, a dashboard you arrange yourself and a true black dark mode.
- **Works without the internet:** every library and font comes from your own server.
- **A guide for every page:** the *Help* link opens it.

→ [Everything in detail](docs/fork-improvements.md) · [Guide with screenshots](docs/guide/README.md)

> The H&B Branch is developed with the help of [Claude Code](https://claude.com/claude-code).

## About AdamRMS

AdamRMS Open Source is a free rental management system for theatre, AV and broadcast, which you run on your own server. It helps hire businesses track assets, manage projects, handle client relationships and bill for their work, all from one web-based platform.

> **Looking for hosted AdamRMS?** Create an account at [adam-rms.com](https://adam-rms.com).

## Self-hosting with Docker

The [guide](docs/guide/README.md) has it step by step: [installation](docs/guide/install/docker.md), [address, https and Cloudflare](docs/guide/install/https.md), [updating](docs/guide/install/updating.md) and [backups](docs/guide/install/backups.md). In short:

```sh
cp .env.example .env                           # set DB_PASSWORD and DB_ROOT_PASSWORD, and CONFIG_ROOTURL if it isn't http://localhost:8080
cp docker-compose.example.yml docker-compose.yml   # your own copy (git ignores it), to change as you like
docker compose up -d                           # app on port 8080, MySQL 8, uploaded files on a volume
```

To keep files in an S3 bucket (MinIO, included: Pigsty's maintained `pgsty/silo` build, with bucket versioning) instead, also set the `MINIO_` passwords and run `docker compose -f docker-compose.yml -f docker-compose.s3.example.yml up -d`. If browsers aren't on the same machine, set `CONFIG_AWS_S3_BROWSER_ENDPOINT` to an address of port 9000 that they can reach (HTTPS if the app uses HTTPS).

- The database is migrated on every start.
- Sign in as `test@example.com` with the password `password!` and change both straight away.
- [`.env.example`](.env.example) lists every setting, including email (SMTP and others). Set `CONFIG_AUTH_JWTKey` there (and `CONFIG_ROOTURL`) to skip the first-run setup form.
- The image is built from this repository; `docker-compose.example.yml` shows how to use `ghcr.io/jogaxell/adam-rms:latest` instead.

> **License note**: AdamRMS is licensed under AGPLv3, which means any changes you make to the source code must be kept open source.

## About this project

From 2019 to 2026 this codebase ran two things: the hosted AdamRMS service, and the installations people hosted themselves. The hosted service now runs on a new version of AdamRMS at [adam-rms.com](https://adam-rms.com), which is a separate product built on different code. This repository carries on as AdamRMS Open Source.

- **Self-hosted.** You install it on your own server from a pre-built Docker image. See the [installation guide](docs/guide/install/docker.md).
- **Maintained by its community.** Fixes, features and documentation come from the people who use it. See [Contributing](#contributing).
- **Questions and bugs.** Use the [issues of this repository](https://github.com/jogaxell/adam-rms/issues) for anything about the H&B Branch. The original project doesn't support it.
- **Free and open source**, under the [AGPLv3](LICENSE).

The `main` branch is AdamRMS Open Source. The [`dash.adam-rms.com`](https://github.com/adam-rms/adam-rms/tree/dash.adam-rms.com) branch is the version that ran the hosted service, kept while its customers move to the new version.

🌐 **Website**: [open-source.adam-rms.com](https://open-source.adam-rms.com) · 📖 **Docs**: [Guide](docs/guide/README.md) · 📊 **Usage Stats**: [Telemetry Dashboard](https://telemetry.bithell.studio/projects/adam-rms)

## Key Features

- **Asset Management** — Track equipment with barcode/QR code scanning support, categorisation, and maintenance scheduling
- **Project Management** — Plan and manage rental projects, assign assets, and track their dispatch status
- **Client Management** — Maintain client records and associate them with projects
- **Crew & Training** — Manage crew assignments and training records
- **Multi-tenancy** — Support for multiple independent business instances on a single deployment
- **CMS** — Built-in content management for custom dashboard pages
- **Search** — Global search across projects, clients, locations, users, and CMS pages
- **File Storage** — documents and images kept on the server, or in S3-compatible cloud storage
- **Email Providers** — Pluggable email via SendGrid, Mailgun, Postmark, or SMTP
- **API** — RESTful JSON API with [OpenAPI documentation](https://open-source.adam-rms.com/api)

## Technology Stack

| Layer | Technology |
|---|---|
| **Backend** | PHP 8.3, Apache |
| **Templating** | Twig v3.31 |
| **Database** | MySQL 8.0 |
| **File Storage** | Local folder, or AWS S3 (or S3-compatible) |
| **Containerisation** | Docker (multi-arch: amd64, arm64) |
| **Dependency Management** | Composer |
| **Database Migrations** | Phinx |
| **Website & Docs** | Docusaurus v3, React |
| **CI/CD** | GitHub Actions |
| **Error Tracking** | Sentry |

## Project Structure

```
├── src/                    # Application source code
│   ├── api/                #   RESTful API endpoints (JSON)
│   ├── common/             #   Shared utilities & initialisation
│   │   ├── head.php        #     Public page bootstrap (config, DB, Twig)
│   │   ├── headSecure.php  #     Authenticated page bootstrap
│   │   └── libs/           #     Auth, Config, Email, Search, Telemetry
│   ├── assets/             #   Asset management module
│   ├── project/            #   Project management module
│   ├── clients/            #   Client management module
│   ├── maintenance/        #   Maintenance & service tracking
│   ├── instances/          #   Multi-tenant instance configuration
│   ├── login/              #   Authentication (including OAuth)
│   ├── server/             #   Server administration
│   └── ...                 #   CMS, training, locations, etc.
├── db/
│   ├── migrations/         #   Phinx database migrations
│   └── seeds/              #   Database seed data
├── website/                # Docusaurus website & documentation
│   ├── docs/               #   User guide, self-hosting, contributor docs
│   └── src/                #   React components & custom pages
├── .devcontainer/          # VS Code / Codespaces dev environment
├── Dockerfile              # Production Docker image definition
└── composer.json           # PHP dependencies
```

## Architecture Overview

AdamRMS follows a server-rendered architecture with a JSON API layer:

1. **Web Pages**: PHP controller → `headSecure.php` (auth & setup) → Twig template rendering
2. **API Endpoints**: PHP handler → `apiHeadSecure.php` (auth) → JSON response via `finish()`
3. **Multi-tenancy**: All data is scoped to an "instance" (business), and users can belong to multiple instances with different permissions in each
4. **Permissions**: Two-tier system — *server permissions* (global admin actions) and *instance permissions* (per-business actions)
5. **Database**: All entities use soft deletes (`*_deleted` flags) rather than hard deletes

## Contributing

[![Open in GitHub Codespaces](https://github.com/codespaces/badge.svg)](https://github.com/codespaces/new?ref=main&repo=217888995)

Contributions are very welcome! Please see the [contributing guide](https://open-source.adam-rms.com/contributing) for full details.

### Development Environment

This repo includes a pre-configured [devcontainer](https://code.visualstudio.com/docs/devcontainers/tutorial) that sets up everything you need:

| Service | Port | Purpose |
|---|---|---|
| PHP/Apache | 8080 | Application server |
| MySQL 8.0 | 3306 | Database |
| S3 Mock | 8081 | Local file storage emulation |
| phpMyAdmin | 8082 | Database admin UI |
| Mailpit | 8083 | Email testing (captures all outbound mail) |

**Getting started:**

1. **GitHub Codespaces** (recommended) — click the badge above to launch a ready-to-use cloud environment
2. **VS Code** — clone the repo, open it in VS Code, and use the "Reopen in Container" command

The devcontainer will automatically install dependencies, run database migrations, and seed test data.

## License

AdamRMS is licensed under the [GNU Affero General Public License v3.0](LICENSE).

The H&B Branch, including the scan sounds made by [jogaxell](https://github.com/jogaxell) (`src/static-assets/sounds`), is under the same licence.
