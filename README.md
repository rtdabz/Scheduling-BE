<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## WICARS demo access

For a production deployment that shares the main Laravel install and `.env`, use the [dedicated MySQL demo runbook](docs/demo-production-deployment.md). The SQLite instructions below remain available for a standalone local demo.

The demo uses a separate SQLite database with synthetic accounts matching the active institutional appointments, a snapshot of the academic catalog, and the existing room inventory. It provides five sample sections per year level in each academic department, distributed across its programs, and synthetic instructors for scheduling practice. Movement Competency Training and the BSIT practicum use the shared FIELD room in the demo. NSTP is represented as a teaching office with its existing Director scope.

From the backend directory, set up a fresh local demo. The provisioning command also displays generated passwords for credential-based access to the demo API.

```powershell
Copy-Item .env.demo.example .env.demo
New-Item -ItemType File storage/app/wicars-demo.sqlite
$env:APP_CONFIG_CACHE = 'bootstrap/cache/wicars-demo-config.php'
php artisan key:generate --env=demo
php artisan migrate --env=demo --no-interaction
php artisan demo:provision --env=demo
```

Start the demo API from the backend directory. Use this command for an existing demo database as well.

```powershell
$env:APP_ENV = 'demo'
$env:APP_CONFIG_CACHE = 'bootstrap/cache/wicars-demo-config.php'
php -S 127.0.0.1:8010 -t public public/index.php
```

From the frontend directory in a separate terminal, start the dedicated demo frontend.

```powershell
$env:VITE_API_BASE_URL = 'http://127.0.0.1:8010/api'
npm run dev -- --mode demo --host 127.0.0.1 --port 5175
```

Open [the demo workspace picker](http://127.0.0.1:5175/demo), select a role and any available department and account options, then open the workspace. The regular frontend running on port 5173 links there from **Demo access** beside **Login**. For background schedule generation, open another backend terminal, set the same `APP_CONFIG_CACHE` value, and run `php artisan queue:work --env=demo --queue=scheduling,default --tries=1`.

For standalone demo hosting, set `VITE_DEMO_URL` on the regular frontend to the demo picker URL. Build the separate demo frontend with `npm run build -- --mode demo`, `VITE_API_BASE_URL` pointing at its demo API, and `VITE_PRIMARY_LOGIN_URL` pointing at the regular sign-in page. Set `APP_URL`, `FRONTEND_URL`, and `CORS_ALLOWED_ORIGINS` for those hosts. Run the standalone backend under `APP_ENV=demo` with its own SQLite database and application key. Demo visitors share the sample data and receive separate one-hour sessions.

The campus snapshot provisions starter accounts, 13 curricula, and 43 rooms. The picker groups the accounts by role, department, and program, including the Education majors. Departments with program-specific curricula use one active curriculum per program. Departments with a shared curriculum use one active department-wide version. The demo keeps the latest active Business Administration version and omits GEE 15 and MATH 1 from first-semester BSIT. The snapshot files live under `database/seeders/fixtures/`.

The registered roster replaces starter Deans, Secretaries, and Program Heads with demo-only accounts scoped to the registered academic assignments. Accounts use labels such as DEMO Secretary (Department) and DEMO VPAA. The roster excludes real names, passwords, email addresses, and production sessions. Inactive or archived appointments stop appearing and their demo sessions are revoked after the next sync.

For an initial refresh in a shared local checkout, run `php artisan demo:sync-roster --export` from the regular environment, then `php artisan demo:sync-roster --env=demo` from the demo environment. Both commands default to the private file under `storage/app/private/`. For continuous refreshes on a hosted deployment, set `DEMO_ROSTER_PATH` to a shared private file accessible by the two schedulers and run Laravel's scheduler in both environments. The regular scheduler exports the display roster every five minutes and the demo scheduler imports it. The demo API does not need a production database connection.

To refresh an older demo to the campus catalog snapshot, provision a separate SQLite file and keep the previous demo file as a backup.

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework. You can also check out [Laravel Learn](https://laravel.com/learn), where you will be guided through building a modern Laravel application.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the [Laravel Partners program](https://partners.laravel.com).

### Premium Partners

- **[Vehikl](https://vehikl.com)**
- **[Tighten Co.](https://tighten.co)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Curotec](https://www.curotec.com/services/technologies/laravel)**
- **[DevSquad](https://devsquad.com/hire-laravel-developers)**
- **[Redberry](https://redberry.international/laravel-development)**
- **[Active Logic](https://activelogic.com)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
