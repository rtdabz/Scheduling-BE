# Production Demo Access

The production Laravel installation serves `/api` for university workspaces and `/demo-api/api` for public demo workspaces. The React demo remains at `https://tccsched.site/demo`. Both Laravel entry points use the existing production `.env`, with `APP_ENV=production`.

## Files

| Area | Files |
| --- | --- |
| Environment and database | `.env.example`, `config/database.php`, `config/demo.php`, `app/Support/DemoDatabase.php`, `storage/framework/.gitignore` |
| Runtime and access | `app/Support/DemoRuntime.php`, `app/Support/DemoAccess.php`, `public/index.php`, `bootstrap/app.php`, `routes/api.php`, `app/Http/Middleware/RejectUnavailableDemo.php`, `app/Http/Middleware/RequireDemoApiAccess.php`, `app/Http/Middleware/EnsureUserIsActive.php`, `app/Providers/AppServiceProvider.php` |
| Initialization and worker entry | `artisan`, `app/Console/Commands/ResetDemoDatabase.php`, `app/Console/Commands/ProvisionDemoAccess.php`, `app/Console/Commands/SyncDemoRoster.php` |
| Verification | `tests/Feature/ProductionDemoSafetyTest.php` and existing demo provisioning and roster tests |
| Frontend repository | `src/lib/demoAccess.ts`, `src/lib/pdfPreview.ts`, `src/lib/sameSiteDemo.test.ts`, `README.md`, and rebuilt `dist/` |

## Database and isolation

Create an empty database and a new database user in the hosting database panel. Grant that user migration and application privileges on the demo schema only. The preflight verifies the selected schema, authenticated account, and grants. It rejects reused production database details. Reset refuses an existing schema it did not initialize. Repeat resets of an initialized demo require `--force`.

The demo bootstrap provides Laravel with only the dedicated demo connection. Demo authentication, cache, files, and queued jobs use their own storage. It suppresses outgoing mail and real-time broadcasts. The reset parent reads the eligible appointment roster from production and passes the private roster export to an isolated Artisan child. That child can migrate and seed only the demo schema. The roster transfers roles and department or program scope and generates anonymous labels in the demo. Production names, credentials, and tokens stay in their original database.

## Deploy in order

1. Upload the updated backend through the existing Scheduling-BE deployment. Preserve the production `.env` and `storage/`. Verify that the regular API still responds at `https://api.tccsched.site/up`. The API host must pass `/demo-api/api/*` to Laravel’s `public/index.php` through its standard rewrite.
2. Create the dedicated empty MySQL schema and user. In the existing Laravel `.env`, set the four variables below. The demo can use the same database server and port. Override them with `DB_DEMO_HOST` and `DB_DEMO_PORT` only if the schema is on a different server or port.

```ini
DEMO_ENABLED=true
DB_DEMO_DATABASE=<dedicated schema>
DB_DEMO_USERNAME=<dedicated user>
DB_DEMO_PASSWORD=<dedicated password>
```

3. From the deployed Laravel project directory, refresh configuration and run the read-only check. Continue to initialization once the check passes.

```sh
php artisan config:clear
php artisan config:cache
php artisan demo:reset --check
php artisan demo:reset
```

If the host disallows PHP subprocesses, the supported two-step alternative after the check is:

```sh
php artisan demo:sync-roster --export
WICARS_DEMO_RUNTIME=1 php artisan demo:reset
```

4. Verify the directory and sessions on the API host before pushing Scheduling-FE. `GET https://api.tccsched.site/demo-api/api/demo/workspaces` should return JSON with eligible Deans, Secretaries, and Program Heads. Verify a demo token with `GET /demo-api/api/me` and check that the same token receives `401` at `/api/me`. Verify a regular production sign-in separately. Use the browser at `https://tccsched.site/demo` after the frontend deployment. Keep database credentials in Laravel only.
5. For background demo scheduling, use an isolated worker. On shared hosting, schedule a bounded worker in Cron after initialization.

```sh
WICARS_DEMO_RUNTIME=1 php artisan queue:work --queue=scheduling,default --stop-when-empty --tries=1
```

For a subsequent roster refresh, use `php artisan demo:sync-roster --export` and then `WICARS_DEMO_RUNTIME=1 php artisan demo:sync-roster`. Initialization or reset replaces the demo’s contents with sample data and the current roster. Retain `storage/framework/demo-db.owned` and `storage/framework/demo-db.ready` across deployments so the host can recognize its initialized schema.

## Verification before release

A demo initialized by a release that copied real names stays offline until the isolated schema is rebuilt. After confirming the demo data can be discarded, run the read-only check followed by `php artisan demo:reset --force`. The reset removes the old demo history and replaces the roster export with data that excludes names.

- Verified locally with separate MariaDB schemas and restricted users. Initialization and reset preserved the regular records. A demo-only write was removed by the demo reset.
- Verified locally with cached Laravel routes and configuration. The three registered roles opened their respective demo workspaces, demo and regular tokens were rejected across environments, and regular authentication remained available.
- On Hostinger, verify the schema grants, role accounts, browser sign-in, and scheduling worker before using the public demo.
