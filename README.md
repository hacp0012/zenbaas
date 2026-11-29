<div align="center">

<img src="public/favicon.svg" alt="Zenbase Logo" width="96" height="96" />

# Zenbase

**Multi-Tenant Backend-as-a-Service (BaaS) Platform powered by Laravel & SQLite JSON1**

_Instant NoSQL APIs · JWT & OTP Authentication · Isolated Storage · Serverless PHP Web Functions · Native MCP Server_

<p>
  <img src="https://img.shields.io/badge/Laravel-13-FF2D20?style=flat-square&logo=laravel&logoColor=white" alt="Laravel 13" />
  <img src="https://img.shields.io/badge/PHP-8.3%2B-777BB4?style=flat-square&logo=php&logoColor=white" alt="PHP 8.3+" />
  <img src="https://img.shields.io/badge/React-19-61DAFB?style=flat-square&logo=react&logoColor=111111" alt="React 19" />
  <img src="https://img.shields.io/badge/Inertia.js-v3-9553E9?style=flat-square&logo=inertia&logoColor=white" alt="Inertia v3" />
  <img src="https://img.shields.io/badge/SQLite-JSON1-003B57?style=flat-square&logo=sqlite&logoColor=white" alt="SQLite JSON1" />
  <img src="https://img.shields.io/badge/MCP-Streamable%20HTTP-059669?style=flat-square" alt="MCP Server" />
</p>

<p>
  <a href="#key-features">Features</a> ·
  <a href="#architecture">Architecture</a> ·
  <a href="#installation--quick-start">Installation</a> ·
  <a href="#cli-administration-zenbaseadmin-artisan-command">CLI Administration</a> ·
  <a href="#api-sdks--documentation">API &amp; SDKs</a> ·
  <a href="#testing--code-quality">Testing &amp; Quality</a>
</p>

</div>

---

## Overview

**Zenbase** is a self-hostable **Backend-as-a-Service (BaaS)** platform that gives every client application a complete, strictly isolated backend environment. Each application automatically provisions its own document-oriented **SQLite** database (`storage/app/tenants/app_{id}.sqlite`), isolated file storage directory, API keys, dynamic CORS rules, serverless PHP Web Functions, and a dedicated **MCP** endpoint for AI coding assistants.

---

## Key Features

### NoSQL Database (SQLite JSON1)

- **Collections & JSON Documents**: dynamic collections, filtered queries via `json_extract`, sorting, pagination, and full-text search.
- **Optional Validation Schemas**: typed fields (`string`, `number`, `boolean`, `object`, `array`, `blob`), required fields, default values, and strict or schema-less modes.
- **Selective Import & Export**: export selected collections to JSON (with or without validation schemas) and import backups with **pre-import duplicate inspection** (detecting existing collections, schema field overlaps/conflicts, and duplicate records by ID, user-selected unique fields, or identical JSON content).

### End-User Authentication

- End users are stored inside each application's isolated SQLite database (`auth_users`).
- Sign-up and sign-in via **email + password** or **6-digit email OTP code**, access token management, user blocking/unblocking, and password resets from the developer console.

### Isolated File Storage

- Uploads, logical folder organization, previews, MIME-type filtering, and batch deletion.
- Physical per-application isolation (`tenants/{app_id}/`) with **per-user storage quotas** and a global platform storage cap.

### Serverless PHP Web Functions

- Built-in IDE powered by **Monaco Editor** with downloadable local IDE autocomplete stubs (`zenbase-stubs.php`) and a live test runner.
- Sandboxed PHP execution (`FunctionRunnerService`), per-app `.env` variables, outbound email (`$context->mail`), and SSRF-protected outbound HTTPS calls (`$context->http`) with dedicated quotas.

### Native MCP Server & Agent Skills (AI)

- **Model Context Protocol** endpoint (`POST /mcp`) ready for **Cursor, Claude Code, VS Code, and Antigravity**.
- Granular per-application permissions (read-only / read-write, functions, auth management, storage writes) and downloadable **Agent Skills** bundles.

### Security, Supervision & Client Support

- **Dual API keys**: public key (`zb_pub_...`, enforced by CORS origins) and secret/service key (`zb_sec_...`, server-side only).
- **Granular Rate Limiting** per application or per IP across every module (`API`, `Auth`, `Functions`, `Storage`, `MCP`, `Mail`).
- **Unified Activity Logs** per application, filterable and exportable as JSON.
- **Global Admin Console**: client account supervision, app/storage quotas, account expiration dates, system diagnostics, **configurable support email address**, and a **native internal messaging inbox** (receiving, filtering, status tracking, and replying with optional email notifications).

---

## Architecture

Zenbase enforces strict separation between central platform metadata and per-application tenant data:

| Layer                         | Location                                          | Contents                                                                                                                                                                                                                                                     |
| :---------------------------- | :------------------------------------------------ | :----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Central Database**          | `database/database.sqlite`                        | Developer/admin accounts (`users`), applications (`apps`), CORS (`app_cors`), files (`app_files`), functions (`app_functions`), logs (`app_logs`), global settings (`platform_settings`), support messaging (`support_messages`, `support_message_replies`). |
| **Isolated Tenant Databases** | `storage/app/tenants/app_{id}.sqlite`             | Per-app collections (`collections`), JSON documents (`records`), and end users (`auth_users`).                                                                                                                                                               |
| **Domain Modules**            | `app/Modules/{Auth,Database,Functions,Storage}`   | NoSQL engine, database import/export service, auth manager, PHP sandbox, and storage manager.                                                                                                                                                                |
| **MCP Server**                | `app/Mcp/` & `routes/ai.php`                      | MCP server, 19 tools, 8 resources, and 8 guided prompts.                                                                                                                                                                                                     |
| **SPA Frontend**              | `resources/js/pages/{admin,client,docs,settings}` | React 19 + Inertia v3 + Tailwind CSS v4 pages using type-safe Laravel Wayfinder actions (`@/actions`, `@/routes`).                                                                                                                                           |

---

## Installation & Quick Start

### Prerequisites

- **PHP 8.3+** (recommended: PHP 8.5) with the `pdo_sqlite` extension (JSON1 enabled)
- **Composer 2+**
- **Node.js 20+** & **npm**

### Automated Setup

```bash
composer run setup
```

### Manual Setup (with Demo Seed Data)

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
npm run build
```

### Start the Development Environment

Runs the Laravel server, queue listener, and Vite dev server concurrently:

```bash
composer run dev
```

#### Demo Accounts Created by `php artisan migrate --seed`

| Role                    | Email                  | Password   |
| :---------------------- | :--------------------- | :--------- |
| **Super Administrator** | `admin@zenbase.local`  | `password` |
| **Client / Developer**  | `client@zenbase.local` | `password` |

> In production, change these credentials immediately or use the `php artisan zenbase:admin` command below.

---

## CLI Administration (`zenbase:admin` Artisan Command)

Zenbase provides a dedicated Artisan console command (`php artisan zenbase:admin`) to manage administrator accounts directly from the server:
[Admin secure CLI](./admin_secure.md)

---

## Testing & Code Quality

| Command                                      | Purpose                                                                      |
| :------------------------------------------- | :--------------------------------------------------------------------------- |
| `php artisan test`                           | Run the **Pest v5** test suite.                                              |
| `vendor/bin/phpstan analyse`                 | Run **Larastan / PHPStan Level 7** static analysis.                          |
| `vendor/bin/pint`                            | Format PHP code with **Laravel Pint**.                                       |
| `php artisan wayfinder:generate --with-form` | Regenerate type-safe **Wayfinder** TypeScript actions and routes.            |
| `npm run types:check`                        | Run TypeScript type checking (`tsc --noEmit`).                               |
| `npm run check`                              | Lint and format frontend files (**Vite+ / Oxlint / Oxfmt**).                 |
| `npm run build`                              | Build production frontend assets and the Vite manifest.                      |
| `composer run ci:check`                      | Run the full CI pipeline (frontend checks, TypeScript, Pint, PHPStan, Pest). |

---

## License

This project is open-sourced software licensed under the **MIT license**.
