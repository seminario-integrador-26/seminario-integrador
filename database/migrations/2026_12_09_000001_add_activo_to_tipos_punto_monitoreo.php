<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Las alarmas comunitarias no están en el alcance (decisión 2026-12-09): su
 * tipo de PM queda inactivo y sus puntos dejan de verse (selectores, mapas,
 * estadísticas, ABM). Los datos se conservan: reactivarlo es volver
 * `activo` a true.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tipos_punto_monitoreo', function (Blueprint $table) {
            $table->boolean('activo')->default(true)->after('descripcion');
        });

        DB::table('tipos_punto_monitoreo')->where('codigo', 'alarma')->update(['activo' => false]);
    }

    public function down(): void
    {
        Schema::table('tipos_punto_monitoreo', function (Blueprint $table) {
            $table->dropColumn('activo');
        });
    }
};
