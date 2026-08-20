<?php

use Illuminate\Support\Facades\Route;
use Stancl\Tenancy\Middleware\InitializeTenancyByDomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;

Route::middleware([
    'web',
    InitializeTenancyByDomain::class,
    PreventAccessFromCentralDomains::class,
])->group(function () {
    Route::get('/', function () {
        return 'This is your multi-tenant application.';
    });

    Route::get('/whoami', function () {
        return response()->json([
            'tenant_id' => tenant('id'),
            'current_schema' => \DB::selectOne('SELECT current_schema()')->current_schema,
        ]);
    });
});