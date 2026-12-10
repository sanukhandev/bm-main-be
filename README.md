# Baithul Madeena Backend

Laravel REST API for the multi-branch Baithul Madeena ERP.

## Stack

- Laravel 12 (`laravel/framework` `^12.0`)
- PHP 8.2 or later (`php` `^8.2`)
- MySQL for the application database
- JSON API under `/api/v1`

## First-time setup

From this directory, install dependencies and create local configuration:

```bash
composer install
```

Copy `.env.example` to `.env` (PowerShell: `Copy-Item .env.example .env`), then configure the database connection and credentials. Start the configured database before running migrations. Generate the application key and apply migrations:

```bash
php artisan key:generate
php artisan migrate
```

Zaakiy's Gemini-backed features also require a valid `GEMINI_API_KEY`. See `.env.example` for the available model, fallback, rate-limit, session, and database settings. Keep local secrets in `.env`; do not commit them.

Zaakiy voice mode transcribes microphone recordings through the existing Gemini API key, directs answers to the detected input language, then plays Gemini 3.8 Flash TTS output in its default voice. Set `GEMINI_TTS_MODEL` to override the TTS model. Audio generation and transcription use Gemini API quota and may incur charges.

## Run locally

Run the API on port `8001` so it matches the frontend development proxy:

```bash
php artisan serve --host=127.0.0.1 --port=8001
```

The frontend proxies `/api` and `/sanctum` to this server. For Laravel's default server port `8000`, update `frontend/proxy.conf.json` to match.

## Implemented API areas

- Authentication, active-user checks, branch context, and permission-protected routes.
- Customers and customer profiles, identity document extraction, properties, and availability.
- Owner/tenant agreements, lifecycle actions, disputes, installments, and payments.
- Account transactions, petty cash, billing documents and payments, and financial reports.
- Work orders, maintenance vendors, inventory, and work-order payments.
- Branch/user/role/permission administration, dashboard metrics, audit logs, and activity logs.
- Zaakiy chat, threads, feedback, action proposals, and admin usage metrics; intelligent reports and PDF export.

## Backend verification commands

```bash
php artisan test
vendor/bin/phpunit -c phpunit.mysql.xml
vendor/bin/pint --test
```

The regular test suite and the MySQL-specific suite use separate configurations. The MySQL suite needs its configured test database available. CI runs both suites, Pint, and Composer's dependency audit before deployment.

See [project status](../docs/project-status.md) for the checked-in code snapshot and the scope of local verification.
