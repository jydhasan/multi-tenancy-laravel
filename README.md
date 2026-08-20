# Laravel Multi-Tenancy (PostgreSQL Schema-Based, Domain Routing)

Single PostgreSQL database, separate **schema per tenant**, tenant identified by **domain**. Built with [stancl/tenancy](https://tenancyforlaravel.com) v3.

## Stack

- Laravel 12
- PHP 8.3+
- PostgreSQL 17
- `stancl/tenancy` ^3.10

## Architecture

- **Central (landlord) schema** — `public`. Holds the `tenants` and `domains` tables.
- **Tenant schema** — `tenant<id>` (e.g. `tenantdemo`). Holds tenant-specific `users`, `sessions`, `cache`, `jobs` tables.
- Incoming request domain (e.g. `demo.example.test`) → `InitializeTenancyByDomain` middleware → PostgreSQL connection switched to that tenant's schema.

---

## Setup From Scratch

### 1. Create project

```bash
composer create-project laravel/laravel .
```

### 2. Create the database

```sql
CREATE DATABASE your_db_name;
```

### 3. Configure `.env`

```env
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=your_db_name
DB_USERNAME=postgres
DB_PASSWORD=your_password

# Important: keeps tenant-creation jobs from silently sitting in a queue
QUEUE_CONNECTION=sync
```

Verify:
```bash
php artisan config:clear
php artisan tinker
>>> config('database.default'); // must be "pgsql"
```

### 4. Install the package

```bash
composer require stancl/tenancy
php artisan tenancy:install
```

Check `bootstrap/providers.php` — `App\Providers\TenancyServiceProvider::class` must be listed. Add it manually if `tenancy:install` didn't.

### 5. Create the Tenant model — `app/Models/Tenant.php`

```php
<?php

namespace App\Models;

use Stancl\Tenancy\Database\Models\Tenant as BaseTenant;
use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Stancl\Tenancy\Database\Concerns\HasDatabase;
use Stancl\Tenancy\Database\Concerns\HasDomains;

class Tenant extends BaseTenant implements TenantWithDatabase
{
    use HasDatabase, HasDomains;

    protected $fillable = ['id'];
}
```

### 6. Replace `config/tenancy.php`

```php
<?php

declare(strict_types=1);

use App\Models\Tenant;
use Stancl\Tenancy\Database\Models\Domain;

return [
    'tenant_model' => Tenant::class,
    'id_generator' => Stancl\Tenancy\UUIDGenerator::class,

    'domain_model' => Domain::class,

    'central_domains' => [
        '127.0.0.1',
        'localhost',
    ],

    // Only bootstrapper classes here — never middleware
    'bootstrappers' => [
        Stancl\Tenancy\Bootstrappers\DatabaseTenancyBootstrapper::class,
        Stancl\Tenancy\Bootstrappers\CacheTenancyBootstrapper::class,
        Stancl\Tenancy\Bootstrappers\FilesystemTenancyBootstrapper::class,
        Stancl\Tenancy\Bootstrappers\QueueTenancyBootstrapper::class,
    ],

    'database' => [
        'central_connection' => env('DB_CONNECTION', 'central'),
        'template_tenant_connection' => null,
        'prefix' => 'tenant',
        'suffix' => '',

        'managers' => [
            'sqlite' => Stancl\Tenancy\TenantDatabaseManagers\SQLiteDatabaseManager::class,
            'mysql' => Stancl\Tenancy\TenantDatabaseManagers\MySQLDatabaseManager::class,
            'mariadb' => Stancl\Tenancy\TenantDatabaseManagers\MySQLDatabaseManager::class,
            // Only ONE 'pgsql' key — schema separation, not separate databases
            'pgsql' => Stancl\Tenancy\TenantDatabaseManagers\PostgreSQLSchemaManager::class,
        ],
    ],

    'cache' => [
        'tag_base' => 'tenant',
    ],

    'filesystem' => [
        'suffix_base' => 'tenant',
        'disks' => ['local', 'public'],
        'root_override' => [
            'local' => '%storage_path%/app/',
            'public' => '%storage_path%/app/public/',
        ],
        'suffix_storage_path' => true,
        'asset_helper_tenancy' => true,
    ],

    'redis' => [
        'prefix_base' => 'tenant',
        'prefixed_connections' => [],
    ],

    'features' => [],

    'routes' => true,

    'migration_parameters' => [
        '--force' => true,
        '--path' => [database_path('migrations/tenant')],
        '--realpath' => true,
    ],

    'seeder_parameters' => [
        '--class' => 'DatabaseSeeder',
    ],
];
```

### 7. Run central migrations

```bash
php artisan migrate
```

### 8. Copy the migrations tenants need into `database/migrations/tenant/`

`tenancy:install` creates an empty `tenant/` folder — copy in whatever tenant schemas should have (at minimum `users`, `cache`, `jobs` — the `sessions` table lives inside `cache`/one of the defaults and is required if `SESSION_DRIVER=database`):

```bash
# Windows CMD
copy database\migrations\0001_01_01_000000_create_users_table.php database\migrations\tenant\
copy database\migrations\0001_01_01_000001_create_cache_table.php database\migrations\tenant\
copy database\migrations\0001_01_01_000002_create_jobs_table.php database\migrations\tenant\
```

```powershell
# PowerShell
Copy-Item database\migrations\0001_01_01_000000_create_users_table.php database\migrations\tenant\
Copy-Item database\migrations\0001_01_01_000001_create_cache_table.php database\migrations\tenant\
Copy-Item database\migrations\0001_01_01_000002_create_jobs_table.php database\migrations\tenant\
```

### 9. Add a route in `routes/tenant.php`

`tenancy:install` scaffolds this with the middleware group already applied — add your tenant routes inside it:

```php
<?php

use Illuminate\Support\Facades\Route;
use Stancl\Tenancy\Middleware\InitializeTenancyByDomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;

Route::middleware([
    'web',
    InitializeTenancyByDomain::class,
    PreventAccessFromCentralDomains::class,
])->group(function () {
    Route::get('/', fn () => 'This is your multi-tenant application.');

    // Debug route — confirms tenant + schema resolution
    Route::get('/whoami', function () {
        return response()->json([
            'tenant_id' => tenant('id'),
            'current_schema' => \DB::selectOne('SELECT current_schema()')->current_schema,
        ]);
    });
});
```

### 10. Create a tenant

```bash
php artisan tinker
```
```php
$tenant = \App\Models\Tenant::create(['id' => 'demo']);
$tenant->domains()->create(['domain' => 'demo.yourapp.test']);
```

### 11. Run tenant migrations

```bash
php artisan tenants:migrate
```

### 12. Point the domain locally

Edit `C:\Windows\System32\drivers\etc\hosts` **as Administrator**:

```
127.0.0.1  yourapp.test
127.0.0.1  demo.yourapp.test
```

Verify: `ping demo.yourapp.test` → should reply from `127.0.0.1`.

### 13. Serve and test

```bash
php artisan config:clear
php artisan route:clear
php artisan serve
```

Visit `http://demo.yourapp.test:8000/whoami` → expect:

```json
{"tenant_id":"demo","current_schema":"tenantdemo"}
```

---

## Verification Checklist

| Check | Command | Expect |
|---|---|---|
| DB driver is pgsql | `config('database.default')` | `"pgsql"` |
| Schema manager correct | `config('tenancy.database.managers.pgsql')` | `PostgreSQLSchemaManager` |
| Tenant model correct | `config('tenancy.tenant_model')` | `"App\\Models\\Tenant"` |
| Provider registered | check `bootstrap/providers.php` | `TenancyServiceProvider::class` present |
| Route has tenant middleware | `php artisan route:list --path=whoami -v` | `InitializeTenancyByDomain` listed |
| Schema exists | psql `\dn` | `tenant<id>` listed |
| Tenant tables exist | psql `SET search_path TO tenant<id>; \dt` | `users`, `sessions`, `cache`, `jobs` |

## Common Pitfalls (and fixes)

- **Left on SQLite by mistake** — schema separation only works on PostgreSQL. Set `DB_CONNECTION=pgsql` in `.env` before anything else.
- **Tenant created but no schema appears** — `QUEUE_CONNECTION` is not `sync`, so the creation job never processes. Set it to `sync` for local dev, or run a queue worker.
- **Duplicate `'pgsql'` key in `config/tenancy.php`** — PHP array literals silently let the *last* definition win; keep only the `PostgreSQLSchemaManager` line.
- **`tenant_model` points to the package's base `Tenant` class instead of yours** — make sure `config/tenancy.php` imports `App\Models\Tenant`, not `Stancl\Tenancy\Database\Models\Tenant`.
- **`InitializeTenancyByDomain` accidentally placed in the `bootstrappers` array** — it's a middleware, not a bootstrapper; it belongs only in `routes/tenant.php`'s middleware group.
- **`TenancyServiceProvider` missing from `bootstrap/providers.php`** (Laravel 11+ moved provider registration out of `config/app.php`) — without it, `routes/tenant.php` is never loaded.
- **`SQLSTATE[42P01]: relation "sessions" does not exist`** — the `database/migrations/tenant/` folder is empty; copy in the users/cache/jobs migrations (Step 8 above).
- **Config changes not taking effect** — stale cache in `bootstrap/cache/config.php`. Run `php artisan config:clear` (delete the file manually if needed) after every `config/tenancy.php` edit.

## Useful Commands

```bash
php artisan tenants:list                 # list all tenants
php artisan tenants:migrate               # migrate all tenant schemas
php artisan tenants:migrate --tenants=demo  # migrate one tenant
php artisan tenants:run "artisan:command" --tenants=demo  # run any command inside a tenant's context
```

## License

MIT
