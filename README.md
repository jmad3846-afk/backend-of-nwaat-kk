# Nwaat workshop API

Laravel 13.39, Sanctum 4.3, MySQL, and an Arabic/English Next.js client in `../nwaat`.
Sanctum issues opaque bearer tokens (not JWTs), valid for eight hours. All workshop data is persisted on the server; the frontend stores only its token in localStorage.

## Local setup

Use PHP 8.3+ with PDO MySQL, OpenSSL, mbstring, fileinfo, DOM, ctype, curl, and XML. Node 20.9+ is required by the updated frontend. This workspace includes a checksum-verified portable PHP 8.5 runtime at `../.tools/php/php.exe`, because XAMPP's PHP is 8.2. The portable runtime does not modify XAMPP.

1. Run `composer install` using PHP 8.3+. A compatible lock file is included.
2. Copy `.env.example` to `.env` if absent. Set `DB_HOST`, `DB_PORT`, `DB_DATABASE=nwaat`, `DB_USERNAME`, and `DB_PASSWORD`. Use a dedicated database account. Set `ADMIN_EMAIL` and `ADMIN_PASSWORD` (minimum 12 characters). No shared/default administrator password is shipped.
3. Create the `nwaat` MySQL database. Alternatively set `MYSQL_ROOT_PASSWORD` as well and run `docker compose up -d mysql`; the compose service binds port 3306 to localhost and uses a persistent volume.
4. Run:

```powershell
php artisan key:generate
php artisan migrate
php artisan db:seed
php artisan serve --host=127.0.0.1 --port=8000
```

When using the workspace runtime, replace `php` with `& '../.tools/php/php.exe'`. `./start-api.ps1` selects the portable runtime automatically.

In `../nwaat`, copy `.env.example` to `.env.local` and run:

```powershell
npm ci
npm run dev
```

The API defaults to `http://localhost:8000/api`, frontend to `http://localhost:3000`. Internal customer-page previews always use the current dashboard origin. QR links use the Center Settings `public_track_base_url`, then `PUBLIC_TRACK_BASE_URL` (or legacy `PUBLIC_TRACK_URL`); if neither is configured, the request Origin is used. For phones/tablets, set the base URL to a reachable LAN/HTTPS frontend URL, set `NEXT_PUBLIC_API_URL` to a reachable API URL, and explicitly configure `CORS_ALLOWED_ORIGINS`. To expose the dev frontend on Wi-Fi, run `next dev -H 0.0.0.0 -p 3000` and allow Node.js/port 3000 through Windows Firewall. Rebuild the frontend after changing its public environment variable.

Sign in with your seeded administrator. Create desks, then staff accounts. Each active technician must have an active desk; each desk has at most one active technician. After seeding, remove `ADMIN_PASSWORD` from deployment environment configuration. Reseeding does not overwrite existing administrator credentials.

## Seed accounts by role

`database/seeders/UserSeeder.php` reads the account list in `config/seed_users.php`. Configure each account's email and password (at least 12 characters) in `.env`; an empty email skips that account. The config supports up to five technicians, each with a separate desk:

```dotenv
ADMIN_EMAIL=admin@example.com
ADMIN_PASSWORD="your-unique-admin-password"
RECEPTION_EMAIL=reception@example.com
RECEPTION_PASSWORD="your-unique-reception-password"
DIAGNOSIS_EMAIL=diagnosis@example.com
DIAGNOSIS_PASSWORD="your-unique-diagnosis-password"
TECHNICIAN_EMAIL=technician@example.com
TECHNICIAN_PASSWORD="your-unique-technician-password"
TECHNICIAN_DESK_NAME="Desk 1"
TECHNICIAN_2_EMAIL=technician2@example.com
TECHNICIAN_2_PASSWORD="your-unique-technician-2-password"
TECHNICIAN_2_DESK_NAME="Desk 2"
```

Numbered technician variables continue through `TECHNICIAN_5_*`; names and desk names default to `Technician N` and `Desk N`. Use unique credentials; these example values are placeholders. Run from the backend directory after migrating:

```powershell
php artisan config:clear
php artisan db:seed --class=UserSeeder
```

`php artisan db:seed` also calls this seeder. With this workspace's portable PHP:

```powershell
& '../.tools/php/php.exe' artisan config:clear
& '../.tools/php/php.exe' artisan db:seed --class=UserSeeder
```

The technician's desk is created automatically if missing. Existing desks must be active and unoccupied. To add more accounts, append entries in `config/seed_users.php`, using a new environment-variable name for each email/password and a distinct desk for each active technician. Valid roles are `ADMIN`, `RECEPTION`, `DIAGNOSIS_DESK`, and `TECHNICIAN_DESK`.

Rerunning the seeder preserves existing accounts, passwords, archive state, and desk assignments. A different role for an existing email is rejected; change existing accounts through administrator user management. Invalid entries roll back the whole batch. Remove passwords from the environment after successful seeding and clear/rebuild any configuration cache containing them. Never commit real credentials.

## Role permissions

| Role | Allowed operations |
| --- | --- |
| ADMIN | All API operations, staff/users, settings, inventory and desks |
| RECEPTION | Intake, ticket/queue viewing, record customer approval, route approved jobs, delivery checkout, read inventory/desks, active technician directory |
| DIAGNOSIS_DESK | Read tickets/inventory/desks, diagnose/quote, request approval, consume parts during diagnosis |
| TECHNICIAN_DESK | Only tickets assigned to both their desk and user ID; own desk; read inventory; verify the receipt code, repair updates, timers and parts usage after unlocking |

Archived accounts and inactive desks are rejected on every protected request. Changing a staff member's password, role, active state, or desk revokes their tokens. Staff and desks with open jobs cannot be archived or reassigned.

## API contract

Send `Accept: application/json`, `Content-Type: application/json`, and `Authorization: Bearer <token>` for protected requests. Lists use Laravel pagination (`data`, `current_page`, `next_page_url`, `total`), 100 rows per page. `?page=2` fetches the next page. Error codes: 401 unauthenticated, 403 forbidden, 404 missing or inaccessible ticket, 409 workflow/stock conflict, 422 validation, 429 rate limited. Validation errors include an `errors` field.

| Method | Path under `/api` | Request body / behavior |
| --- | --- | --- |
| POST | `/auth/login` | `email`, `password`; returns `token`, `user`, `role`, `desk_id` |
| GET | `/auth/me` | Current user |
| POST | `/auth/logout` | Revokes current token |
| GET | `/tickets` | Optional `status`, `search`, `page`; technician scoped |
| POST | `/tickets` | Intake body below; returns `ticket`, `part_a`, `part_b`, `qr_token` |
| GET | `/tickets/{id}` | Detail; device passcode only visible to technician after verification |
| GET | `/tickets/diagnosis-queue` | `count`, `alert.active` when count >10, paginated `tickets` |
| GET | `/tickets/ready-for-delivery` | Paginated ready tickets |
| PUT | `/tickets/{id}/status` | Validated fields and transitions below |
| PUT | `/tickets/{id}/route-desk` | `desk_id`, `technician_id`; requires recorded approval |
| POST | `/tickets/{id}/verify-code` | `code` as string; unlocks assigned ticket and enters repair |
| POST | `/tickets/{id}/consume-parts` | `parts: [{inventory_item_id, quantity}]`; atomic batch |
| PUT | `/tickets/{id}/checkout` | Ready → delivered, timestamps and audit event |
| GET | `/inventory` | Active parts, paginated |
| POST | `/inventory` | `name`, `sku`, `category`, `stock_quantity`, `minimum_warning_limit`, `unit_cost` |
| PUT | `/inventory/{id}` | Same complete fields as creation |
| DELETE | `/inventory/{id}` | Archives item; usage history retained |
| GET/POST | `/desks` | List / create with `name`, optional `active` |
| PUT | `/desks/{id}` | Optional `name`, `active` |
| DELETE | `/desks/{id}` | Archive desk |
| GET | `/staff?type=current` | Current staff; `type=former` for archive |
| GET | `/technicians` | Active technician IDs/names and desk IDs for reception routing |
| POST | `/users` | `name`, `email`, `password`, `role`, optional `desk_id`, `phone`, `specialty`, `active` |
| PUT | `/users/{id}` | Any validated user fields; password optional |
| DELETE | `/users/{id}` | Archive staff; cannot archive your own administrator account |
| GET/PUT | `/settings` | Admin workshop `name`, optional `phone`, `address` |
| GET | `/public/track/{qr_token}` | Public: reference, device, status, cost, due time, remaining seconds, update time |

Intake example:

```json
{
  "customer_name": "Customer Name",
  "customer_phone": "+963991234567",
  "brand": "Apple",
  "model": "iPhone 13",
  "serial_imei": "optional",
  "reported_issue": "Screen damaged",
  "device_passcode": "optional device unlock pattern",
  "repair_type": "standard"
}
```

`repair_type` is chosen after diagnosis and customer approval (`instant` or `standard`); intake may omit it. Standard defaults to 24 hours and instant defaults to 4 hours, configurable with `STANDARD_REPAIR_MINUTES` and `INSTANT_REPAIR_MINUTES`. The four-character alphanumeric desk security code is distinct from the customer's device passcode and is printed on both receipt halves. It is returned **once**, in `part_b.security_code`, for the internal receipt; print/save the receipt before closing it. The database keeps only a hash plus an encrypted reprint value. Part A contains a public tracking URL. Device passcodes are encrypted with `APP_KEY`; preserve this key securely across releases and backups.

The QR token contains 256 random bits. Public tracking deliberately omits customer identity, phone, IMEI, notes, staff, and security credentials. Anyone holding the printed tracking URL can see its limited status and estimate. Treat the receipt as private.

## Repair workflow

1. Reception creates a ticket: `pending_diagnosis`.
2. Diagnosis submits `PUT status` with `diagnosis`, `estimated_cost`, `status: "awaiting_customer_approval"`. Optional `services: [{name,price}]` and `requested_parts: [{inventory_item_id,quantity}]` store quote detail. Planned parts are priced from inventory but are not deducted.
3. Reception selects Standard or Instant, records actual customer consent with `{ "approved": true }`, then routes to a matching active desk and technician. If a planned part is unavailable or insufficient, routing sets `awaiting_parts`; the missing part names are returned and the timer stays paused.
4. The assigned technician submits the four-character security code from receipt B. This unlocks the job without starting the timer. Before Start Repair, technicians cannot consume stock or update repair state.
5. The technician clicks Start Repair and confirms planned part usage in the same request. The API locks inventory rows, checks every quantity, deducts and logs them in one transaction, then starts the repair timer. Awaiting-parts jobs start with the configured Standard/Instant duration after the stock is replenished. The technician updates `notes` and can move to `ready_for_delivery`. Countdown timestamps are stored in UTC. The frontend displays a live seconds countdown; public tracking refreshes every 15 seconds. Remaining time is an estimate.
7. The frontend offers a prefilled WhatsApp link. This opens WhatsApp for the operator to send; it does not use the WhatsApp Business API or send messages without operator action.
8. Reception checks out: `delivered`. Administrators can cancel open jobs. Terminal jobs reject further updates.

Stock batches lock the ticket and inventory rows in deterministic order, validate every line, store cost snapshots and actor IDs, and roll back the whole batch when any item is unavailable. Repeated item IDs and nonpositive quantities are rejected. Ticket events retain actor/action/status/timestamp history.

## Verification

```powershell
php artisan test
php vendor/bin/pint --test
php artisan route:list --path=api
composer audit
```

The feature suite uses isolated in-memory SQLite. It covers the workflow, roles, desk isolation, approval invalidation, atomic inventory rollback, public data minimization, token revocation, archiving, and throttling. SQLite tests do not prove MySQL's concurrent lock behavior. No MySQL service was running in the supplied environment; configure MySQL and run migration/integration checks before deploying. A separate `phpunit.mysql.xml` forces the database name to `nwaat_test`: create that dedicated test database, grant your test user access, then run `php artisan test --configuration=phpunit.mysql.xml`. These tests reset the test schema. Never point tests at production data.

Frontend checks: `npm run lint` (TypeScript), `npm run build`, `npm audit`. Builds use webpack because the default bundler omitted the dynamic tracking route on this Windows environment. The verified webpack output includes `/track/[token]`.

## Deployment

Use HTTPS; set `APP_ENV=production`, `APP_DEBUG=false`, production `APP_URL`, `FRONTEND_URL`, and explicit frontend CORS origins. Point the web root at `public/`; never expose `.env`, source, vendor, storage logs or database ports publicly. Use a least-privilege DB user, persistent shared cache for rate limiting across API replicas, and backups that include the encryption key and database. The default database cache requires migrations before API traffic.

Deploy with `composer install --no-dev --optimize-autoloader`, `php artisan migrate --force`, `php artisan config:cache`, `php artisan route:cache`, and `npm ci && npm run build` in the frontend. Run `php artisan schedule:run` every minute to prune expired Sanctum tokens daily. With database cache, `optimize:clear` needs a working database; `config:clear` and `route:clear` do not.

The frontend uses the requested localStorage bearer-token option and validates sessions with `/auth/me`. Do not inject untrusted HTML or third-party scripts into the authenticated app. An HttpOnly-cookie deployment would require a separate Sanctum SPA-session/CSRF integration; do not simply move these bearer tokens into an unprotected cookie.

Framework references: [Laravel 13 requirements](https://github.com/laravel/docs/blob/13.x/deployment.md), [Sanctum token authentication](https://github.com/laravel/docs/blob/13.x/sanctum.md).
