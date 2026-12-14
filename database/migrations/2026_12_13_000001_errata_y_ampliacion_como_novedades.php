<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La fe de errata y la ampliación son novedades (tipos internos Errata y
 * Ampliación), no entidades aparte (decisión 2026-12-13). Cada una pasa a
 * ser una fila de `eventos` que apunta a la novedad que corrige o amplía
 * (`evento_referido_id`); el motivo o el detalle quedan en la descripción
 * ("Errata sobre AT-2026-0012: <motivo>"), como ya guardaba la constancia.
 *
 * Las erratas anteriores a 2026-10-23 corregían un campo: `campo_corregido`,
 * `valor_anterior` y `valor_nuevo` pasan a `eventos` (solo en esas) y siguen
 * aplicando en la vista `eventos_vigentes`.
 *
 * Datos: cada errata/ampliación se une a su constancia (mismo autor, misma
 * referencia y mismo texto). Si no la tiene (erratas de antes de que
 * existieran las constancias, o las del seeder de demo), se crea la novedad
 * con la fecha y hora de la errata. Después se borran `erratas` y
 * `ampliaciones`.
 */
return new class extends Migration
{
    /** Tabla vieja => [tipo interno, columna con el texto]. */
    private const TABLAS = [
        'erratas' => ['Errata', 'motivo'],
        'ampliaciones' => ['Ampliación', 'detalle'],
    ];

    public function up(): void
    {
        DB::statement('drop view if exists eventos_vigentes');

        Schema::table('eventos', function (Blueprint $table) {
            $table->foreignId('evento_referido_id')->nullable()->after('usuario_id')
                ->constrained('eventos')->restrictOnDelete();
            $table->string('campo_corregido', 40)->nullable()->after('descripcion');
            $table->text('valor_anterior')->nullable()->after('campo_corregido');
            $table->text('valor_nuevo')->nullable()->after('valor_anterior');
            $table->index(['evento_referido_id', 'campo_corregido', 'id']);
        });

        foreach (self::TABLAS as $tabla => [$tipo, $columna]) {
            $this->trasladar($tabla, $tipo, $columna);
        }

        Schema::dropIfExists('ampliaciones');
        Schema::dropIfExists('erratas');

        $this->crearVista(
            "from eventos r where r.evento_referido_id = e.id and r.campo_corregido = '%s'",
            conReferido: true,
        );
    }

    public function down(): void
    {
        DB::statement('drop view if exists eventos_vigentes');

        Schema::create('erratas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('evento_id')->constrained('eventos');
            $table->foreignId('usuario_id')->constrained('users');
            $table->string('campo_corregido', 40)->nullable();
            $table->text('valor_anterior')->nullable();
            $table->text('valor_nuevo')->nullable();
            $table->text('motivo');
            $table->timestamp('created_at')->index();
            $table->index(['evento_id', 'campo_corregido', 'id']);
        });

        Schema::create('ampliaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('evento_id')->constrained('eventos');
            $table->foreignId('usuario_id')->constrained('users');
            $table->text('detalle');
            $table->timestamp('created_at')->index();
        });

        // Las novedades Errata/Ampliación quedan en eventos como constancias.
        foreach (self::TABLAS as $tabla => [$tipo, $columna]) {
            $tipoId = $this->tipoInterno($tipo);
            if (! $tipoId) {
                continue;
            }

            DB::table('eventos')->where('tipo_evento_id', $tipoId)->whereNotNull('evento_referido_id')
                ->orderBy('id')
                ->each(function (object $e) use ($tabla, $tipo, $columna) {
                    $fila = [
                        'evento_id' => $e->evento_referido_id,
                        'usuario_id' => $e->usuario_id,
                        $columna => $this->textoSinReferencia($tipo, $e->descripcion),
                        'created_at' => $e->created_at,
                    ];
                    if ($tabla === 'erratas') {
                        $fila += [
                            'campo_corregido' => $e->campo_corregido,
                            'valor_anterior' => $e->valor_anterior,
                            'valor_nuevo' => $e->valor_nuevo,
                        ];
                    }
                    DB::table($tabla)->insert($fila);
                });
        }

        Schema::table('eventos', function (Blueprint $table) {
            $table->dropIndex(['evento_referido_id', 'campo_corregido', 'id']);
            $table->dropConstrainedForeignId('evento_referido_id');
            $table->dropColumn(['campo_corregido', 'valor_anterior', 'valor_nuevo']);
        });

        $this->crearVista(
            "from erratas r where r.evento_id = e.id and r.campo_corregido = '%s'",
            conReferido: false,
        );
    }

    /**
     * Pasa las filas de la tabla vieja a novedades del tipo interno.
     */
    private function trasladar(string $tabla, string $tipo, string $columna): void
    {
        if (! Schema::hasTable($tabla) || ! DB::table($tabla)->exists()) {
            return;
        }

        $tipoId = $this->tipoInterno($tipo)
            ?? throw new RuntimeException("Falta el tipo interno {$tipo}: correr TipoEventoSeeder antes de migrar.");

        $usadas = [];

        foreach (DB::table($tabla)->orderBy('id')->get() as $fila) {
            $legado = $tabla === 'erratas' ? [
                'campo_corregido' => $fila->campo_corregido,
                'valor_anterior' => $fila->valor_anterior,
                'valor_nuevo' => $fila->valor_nuevo,
            ] : [];

            $constancia = $this->constancia($tipoId, $tipo, $fila, $fila->{$columna}, $usadas);

            if ($constancia) {
                $usadas[] = $constancia;
                DB::table('eventos')->where('id', $constancia)
                    ->update(['evento_referido_id' => $fila->evento_id] + $legado);

                continue;
            }

            $referido = DB::table('eventos')->where('id', $fila->evento_id)->value('fecha_hora');
            $codigo = sprintf('AT-%s-%04d', Carbon::parse($referido)->format('Y'), $fila->evento_id);

            $usadas[] = DB::table('eventos')->insertGetId([
                'tipo_evento_id' => $tipoId,
                'usuario_id' => $fila->usuario_id,
                'evento_referido_id' => $fila->evento_id,
                'fecha_hora' => Carbon::parse($fila->created_at)->startOfSecond(),
                'descripcion' => "{$tipo} sobre {$codigo}: {$fila->{$columna}}",
                'created_at' => $fila->created_at,
            ] + $legado);
        }
    }

    /**
     * Id de la constancia que dejó en el libro la errata/ampliación: mismo
     * autor, misma referencia y mismo texto; si hay varias, la más cercana en
     * el tiempo.
     *
     * @param  list<int>  $usadas
     */
    private function constancia(int $tipoId, string $tipo, object $fila, string $texto, array $usadas): ?int
    {
        $patron = '/^'.preg_quote($tipo, '/').' sobre AT-\d{4}-0*'.$fila->evento_id.': /u';
        $creada = Carbon::parse($fila->created_at);

        return DB::table('eventos')
            ->where('tipo_evento_id', $tipoId)
            ->where('usuario_id', $fila->usuario_id)
            ->whereNull('evento_referido_id')
            ->whereNotIn('id', $usadas)
            ->get(['id', 'descripcion', 'created_at'])
            ->filter(fn (object $e) => preg_match($patron, $e->descripcion)
                && $this->textoSinReferencia($tipo, $e->descripcion) === $texto)
            ->sortBy(fn (object $e) => abs(Carbon::parse($e->created_at)->diffInSeconds($creada)))
            ->first()?->id;
    }

    private function textoSinReferencia(string $tipo, string $descripcion): string
    {
        return preg_replace('/^'.preg_quote($tipo, '/').' sobre AT-\d{4}-\d+: /u', '', $descripcion);
    }

    private function tipoInterno(string $nombre): ?int
    {
        return DB::table('tipos_evento')
            ->join('grupos_evento', 'grupos_evento.id', '=', 'tipos_evento.grupo_evento_id')
            ->where('grupos_evento.codigo', 'internos')
            ->where('tipos_evento.nombre', $nombre)
            ->value('tipos_evento.id');
    }

    /**
     * Vista con los valores vigentes: el original con las correcciones de
     * las erratas legadas (campo/valor) aplicadas, la última de cada campo.
     *
     * @param  string  $fuente  from/where de las correcciones, con %s para el campo
     */
    private function crearVista(string $fuente, bool $conReferido): void
    {
        $tipos = DB::getDriverName() === 'pgsql'
            ? [
                'tipo_evento_id' => 'bigint',
                'punto_monitoreo_id' => 'bigint',
                'fecha_hora' => 'timestamp(0) without time zone',
                'timestamp_video' => 'time(0) without time zone',
                'descripcion' => 'text',
            ]
            // SQLite (tests): fechas y horas se guardan como texto.
            : [
                'tipo_evento_id' => 'integer',
                'punto_monitoreo_id' => 'integer',
                'fecha_hora' => 'text',
                'timestamp_video' => 'text',
                'descripcion' => 'text',
            ];

        $campos = collect($tipos)->map(function (string $tipo, string $campo) use ($fuente) {
            $ultima = sprintf($fuente, $campo);

            return "case when exists (select 1 {$ultima}) "
                ."then cast((select r.valor_nuevo {$ultima} order by r.id desc limit 1) as {$tipo}) "
                ."else e.{$campo} end as {$campo}";
        })->implode(",\n    ");

        $referido = $conReferido ? 'e.evento_referido_id,' : '';

        DB::statement(<<<SQL
            create view eventos_vigentes as
            select
                e.id,
                e.usuario_id,
                e.created_at,
                e.barrio_id,
                e.direccion,
                e.franja,
                e.grupo_guardia,
                {$referido}
                {$campos}
            from eventos e
            SQL);
    }
};
