# CLI Administration (`zenbase:admin` Artisan Command)

Zenbase provides a dedicated Artisan console command (`php artisan zenbase:admin`) to manage administrator accounts directly from the server:

- reset the password of an existing administrator account;
- set a new administrator email and password (or create the initial administrator if none exists yet);
- create a new administrator account.

### 1. Required `.env` Authorization (Security)

For security reasons, the `zenbase:admin` command is **disabled by default**. Before running it, you must explicitly enable it in your `.env` file:

```dotenv
ZENBASE_ADMIN_CLI_ENABLED=true
```

> If your Laravel configuration is cached in production, clear it after editing `.env`:
>
> ```bash
> php artisan config:clear
> ```

**Security best practice:** immediately set `ZENBASE_ADMIN_CLI_ENABLED=false` back in your `.env` file (and run `php artisan config:cache` in production) as soon as you finish.

### 2. Usage

#### Interactive Mode

```bash
php artisan zenbase:admin
```

#### Reset an Existing Administrator's Password

```bash
php artisan zenbase:admin \
  --action=reset-password \
  --email=admin@zenbase.local \
  --password="NewSecurePassword123!"
```

#### Set a New Administrator Email and Password

Updates an existing administrator (or automatically creates one if no administrator account exists yet):

```bash
php artisan zenbase:admin \
  --action=set-credentials \
  --email=admin@zenbase.local \
  --new-email=admin@yourdomain.com \
  --password="NewSecurePassword123!"
```

#### Create a New Administrator Account

```bash
php artisan zenbase:admin \
  --action=create \
  --name="Super Admin" \
  --email=root@yourdomain.com \
  --password="NewSecurePassword123!"
```

### Available Options

| Option        | Description                                                                                          |
| :------------ | :--------------------------------------------------------------------------------------------------- |
| `--action`    | Operation to run: `reset-password`, `set-credentials`, or `create`.                                  |
| `--email`     | Email address of the existing administrator account (or new email for `create`).                     |
| `--new-email` | New administrator email address to set (for `set-credentials`).                                      |
| `--password`  | New password (minimum 8 characters). In interactive mode, it is prompted securely with confirmation. |
| `--name`      | Full name of the administrator account (optional).                                                   |

---

## Key Environment Variables

| Variable                    | Default                 | Description                                                                                           |
| :-------------------------- | :---------------------- | :---------------------------------------------------------------------------------------------------- |
| `APP_NAME`                  | `Zenbase`               | Display name of the instance.                                                                         |
| `APP_URL`                   | `http://localhost:8000` | Public URL of the platform (used for API, Storage, MCP, and email links).                             |
| `DB_CONNECTION`             | `sqlite`                | Central platform database connection.                                                                 |
| `MAIL_MAILER` / `MAIL_*`    | `log`                   | SMTP configuration for OTP codes, Web Functions (`$context->mail`), and client support notifications. |
| `ZENBASE_ADMIN_CLI_ENABLED` | `false`                 | Temporarily authorizes `php artisan zenbase:admin` when set to `true`.                                |

---

## API, SDKs & Documentation

The universal REST gateway is served at `/api/v1` using the `X-Zenbase-Api-Key` header (`zb_pub_...` or `zb_sec_...`) and a consistent `{ data, error, meta }` JSON envelope.

- **Built-in Documentation Portal**: `/docs` ([`docs/README.md`](./docs/README.md))
- **PHP Web Functions Guide**: [`docs/web-functions.md`](./docs/web-functions.md)
- **MCP Server Guide (AI Agents)**: [`docs/mcp-server.md`](./docs/mcp-server.md)
- **JavaScript / TypeScript SDK (`@hacp0012/zenbase-sdk`)**: [`sdks/js-ts/README.md`](./sdks/js-ts/README.md)
- **Pure Dart & Flutter SDK (`zenbase_sdk`)**: [`sdks/dart/README.md`](./sdks/dart/README.md)

---
