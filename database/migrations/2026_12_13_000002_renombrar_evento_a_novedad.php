<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * "Novedad" en todo el proyecto, también en la base (decisión 2026-12-13):
 * eventos → novedades, tipos_evento → tipos_novedad, grupos_evento →
 * grupos_novedad, la pivote y las columnas *_evento_id, la vista
 * eventos_vigentes → novedades_vigentes y los permisos eventos.* /
 * tipos_evento.*. En auditoria_accesos la columna `evento` (la acción
 * auditada, no una novedad) pasa a `accion`.
 *
 * Son renombres: no se copian datos y es rápido. En PostgreSQL también se
 * renombran constraints, índices y secuencias, para que las migraciones
 * futuras encuentren los nombres que arma Laravel.
 *
 * Antes de deployar hay que vaciar la cola: los jobs pendientes guardan las
 * clases viejas (EventoRegistrado, Evento) y no se podrían ejecutar.
 */
return new class extends Migration
{
    /** tabla vieja => tabla nueva */
    private const TABLAS = [
        'grupos_evento' => 'grupos_novedad',
        'tipos_evento' => 'tipos_novedad',
        'eventos' => 'novedades',
        'grupo_interesado_tipo_evento' => 'grupo_interesado_tipo_novedad',
    ];

    /** [tabla nueva, columna vieja, columna nueva] */
    private const COLUMNAS = [
        ['tipos_novedad', 'grupo_evento_id', 'grupo_novedad_id'],
        ['novedades', 'tipo_evento_id', 'tipo_novedad_id'],
        ['novedades', 'evento_referido_id', 'novedad_referida_id'],
        ['grupo_interesado_tipo_novedad', 'tipo_evento_id', 'tipo_novedad_id'],
        ['notificaciones', 'evento_id', 'novedad_id'],
        ['auditoria_accesos', 'evento', 'accion'],
    ];

    private const PERMISOS = [
        'eventos.registrar' => 'novedades.registrar',
        'eventos.consultar' => 'novedades.consultar',
        'tipos_evento.gestionar' => 'tipos_novedad.gestionar',
    ];

    public function up(): void
    {
        DB::statement('drop view if exists eventos_vigentes');

        foreach (self::TABLAS as $vieja => $nueva) {
            Schema::rename($vieja, $nueva);
        }

        foreach (self::COLUMNAS as [$tabla, $vieja, $nueva]) {
            Schema::table($tabla, fn (Blueprint $t) => $t->renameColumn($vieja, $nueva));
        }

        $this->renombrarObjetosPostgres(array_values(self::TABLAS), [
            'evento_referido_id' => 'novedad_referida_id',
            'eventos' => 'novedades',
            'evento' => 'novedad',
        ], 'evento', 'accion');

        $this->renombrarPermisos(self::PERMISOS);
        DB::table('auditoria_accesos')->where('accion', 'evento_registrado')->update(['accion' => 'novedad_registrada']);

        $this->crearVista(nueva: true);
    }

    public function down(): void
    {
        DB::statement('drop view if exists novedades_vigentes');

        DB::table('auditoria_accesos')->where('accion', 'novedad_registrada')->update(['accion' => 'evento_registrado']);
        $this->renombrarPermisos(array_flip(self::PERMISOS));

        foreach (self::COLUMNAS as [$tabla, $vieja, $nueva]) {
            Schema::table($tabla, fn (Blueprint $t) => $t->renameColumn($nueva, $vieja));
        }

        foreach (array_reverse(self::TABLAS, true) as $vieja => $nueva) {
            Schema::rename($nueva, $vieja);
        }

        $this->renombrarObjetosPostgres(array_keys(self::TABLAS), [
            'novedad_referida_id' => 'evento_referido_id',
            'novedades' => 'eventos',
            'novedad' => 'evento',
        ], 'accion', 'evento');

        $this->crearVista(nueva: false);
    }

    /**
     * @param  array<string, string>  $mapa
     */
    private function renombrarPermisos(array $mapa): void
    {
        $tabla = config('permission.table_names.permissions', 'permissions');

        if (! Schema::hasTable($tabla)) {
            return;
        }

        foreach ($mapa as $viejo => $nuevo) {
            DB::table($tabla)->where('name', $viejo)->update(['name' => $nuevo]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * PostgreSQL conserva los nombres viejos de constraints, índices y
     * secuencias al renombrar tablas y columnas: se renombran con el mismo
     * mapa. En auditoria_accesos solo cambia la columna de la acción.
     *
     * @param  list<string>  $tablas  tablas ya renombradas
     * @param  array<string, string>  $mapa
     */
    private function renombrarObjetosPostgres(array $tablas, array $mapa, string $auditoriaVieja, string $auditoriaNueva): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $nombre = fn (string $n) => strtr($n, $mapa);
        $auditoria = fn (string $n) => str_replace("_{$auditoriaVieja}_", "_{$auditoriaNueva}_", $n);
        $todas = [...$tablas, 'notificaciones'];

        // Constraints (PK, FK, UNIQUE y, desde PostgreSQL 18, NOT NULL; los
        // UNIQUE renombran también su índice).
        foreach (DB::select(
            'select c.conname, t.relname from pg_constraint c join pg_class t on t.oid = c.conrelid where t.relname = any(?)',
            ['{'.implode(',', [...$todas, 'auditoria_accesos']).'}'],
        ) as $c) {
            $nuevo = $c->relname === 'auditoria_accesos' ? $auditoria($c->conname) : $nombre($c->conname);
            if ($nuevo !== $c->conname) {
                DB::statement("alter table \"{$c->relname}\" rename constraint \"{$c->conname}\" to \"{$nuevo}\"");
            }
        }

        // Índices sueltos.
        foreach (DB::select(
            'select indexname, tablename from pg_indexes where schemaname = current_schema() and tablename = any(?)',
            ['{'.implode(',', [...$todas, 'auditoria_accesos']).'}'],
        ) as $i) {
            $nuevo = $i->tablename === 'auditoria_accesos' ? $auditoria($i->indexname) : $nombre($i->indexname);
            if ($nuevo !== $i->indexname) {
                DB::statement("alter index \"{$i->indexname}\" rename to \"{$nuevo}\"");
            }
        }

        // Secuencias de los id (eventos_id_seq → novedades_id_seq).
        foreach (DB::select("select relname from pg_class where relkind = 'S' and relname like '%\\_id\\_seq'") as $s) {
            $nuevo = $nombre($s->relname);
            if ($nuevo !== $s->relname && in_array(substr($nuevo, 0, -strlen('_id_seq')), $tablas, true)) {
                DB::statement("alter sequence \"{$s->relname}\" rename to \"{$nuevo}\"");
            }
        }
    }

    /**
     * Vista con los valores vigentes (las erratas legadas aplicadas), con los
     * nombres nuevos (novedades_vigentes) o los viejos (eventos_vigentes).
     */
    private function crearVista(bool $nueva): void
    {
        [$vista, $tabla, $tipo, $referida] = $nueva
            ? ['novedades_vigentes', 'novedades', 'tipo_novedad_id', 'novedad_referida_id']
            : ['eventos_vigentes', 'eventos', 'tipo_evento_id', 'evento_referido_id'];

        $tipos = DB::getDriverName() === 'pgsql'
            ? [
                $tipo => 'bigint',
                'punto_monitoreo_id' => 'bigint',
                'fecha_hora' => 'timestamp(0) without time zone',
                'timestamp_video' => 'time(0) without time zone',
                'descripcion' => 'text',
            ]
            // SQLite (tests): fechas y horas se guardan como texto.
            : [
                $tipo => 'integer',
                'punto_monitoreo_id' => 'integer',
                'fecha_hora' => 'text',
                'timestamp_video' => 'text',
                'descripcion' => 'text',
            ];

        $campos = collect($tipos)->map(function (string $tipoSql, string $campo) use ($tabla, $referida) {
            $ultima = "from {$tabla} r where r.{$referida} = e.id and r.campo_corregido = '{$campo}'";

            return "case when exists (select 1 {$ultima}) "
                ."then cast((select r.valor_nuevo {$ultima} order by r.id desc limit 1) as {$tipoSql}) "
                ."else e.{$campo} end as {$campo}";
        })->implode(",\n    ");

        DB::statement(<<<SQL
            create view {$vista} as
            select
                e.id,
                e.usuario_id,
                e.created_at,
                e.barrio_id,
                e.direccion,
                e.franja,
                e.grupo_guardia,
                e.{$referida},
                {$campos}
            from {$tabla} e
            SQL);
    }
};
