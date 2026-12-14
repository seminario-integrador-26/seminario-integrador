<?php

use App\Http\Controllers\Api\V1\EstadisticaApiController;
use App\Http\Controllers\Api\V1\NovedadApiController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rutas API pública — Datos Abiertos, SOLO LECTURA, versionada
|--------------------------------------------------------------------------
| Consumo externo (Gobierno Abierto). Distinta del frontend Inertia.
| Auth: token personal de Sanctum con la habilidad 'datos-abiertos:leer'
| (se emite con `php artisan api:token`). Límite: 60 pedidos por minuto.
*/

Route::prefix('v1')
    ->middleware(['auth:sanctum', 'abilities:datos-abiertos:leer', 'throttle:60,1'])
    ->name('api.v1.')
    ->group(function () {
        Route::get('novedades', [NovedadApiController::class, 'index'])->name('novedades.index');
        Route::get('novedades/{novedad}', [NovedadApiController::class, 'show'])->whereNumber('novedad')->name('novedades.show');
        // Rutas viejas (antes de 2026-12-13): siguen respondiendo igual para
        // no romper a quien ya consume la API. Deprecadas: usar /novedades.
        Route::get('eventos', [NovedadApiController::class, 'index'])->name('eventos.index');
        Route::get('eventos/{novedad}', [NovedadApiController::class, 'show'])->whereNumber('novedad')->name('eventos.show');
        Route::get('estadisticas/mensual/{anio}/{mes}', [EstadisticaApiController::class, 'mensual'])
            ->whereNumber(['anio', 'mes'])->name('estadisticas.mensual');
        Route::get('estadisticas/anual/{anio}', [EstadisticaApiController::class, 'anual'])
            ->whereNumber('anio')->name('estadisticas.anual');
    });
