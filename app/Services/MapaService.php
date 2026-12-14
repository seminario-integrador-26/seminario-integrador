<?php

namespace App\Services;

use App\Models\Novedad;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * US-016 / US-017: datos del mapa de novedades y del mapa de calor.
 *
 * Se agrega por Punto de Monitoreo (las novedades se ubican en la posición de su
 * PM). Quedan afuera las novedades sin ubicación, los de PMs todavía sin
 * coordenadas (no hay dónde dibujarlos) y los tipos no cuantificables
 * (Informativos, RN4), igual que en las estadísticas.
 */
class MapaService
{
    /**
     * Período por defecto cuando no se elige uno.
     */
    public const DIAS_POR_DEFECTO = 30;

    /**
     * Máximo de marcadores individuales (US-016): más que esto vuelve lento
     * el navegador; el mapa de calor y los PMs siguen contando todo.
     */
    public const MAX_NOVEDADES = 2000;

    /**
     * @param  array<string, mixed>  $filtros
     * @return array{desde: string, hasta: string}
     */
    public function periodo(array $filtros): array
    {
        return [
            'desde' => $filtros['desde'] ?? now()->subDays(self::DIAS_POR_DEFECTO - 1)->toDateString(),
            'hasta' => $filtros['hasta'] ?? now()->toDateString(),
        ];
    }

    /**
     * Fecha de la primera novedad cuantificable (para "todo hasta la fecha");
     * hoy si todavía no hay ninguna.
     */
    public function primeraFecha(): string
    {
        $primera = Novedad::vigentes()
            ->join('tipos_novedad', 'tipos_novedad.id', '=', 'novedades.tipo_novedad_id')
            ->where('tipos_novedad.es_cuantificable', true)
            ->min('novedades.fecha_hora');

        return $primera ? Carbon::parse($primera)->toDateString() : now()->toDateString();
    }

    /**
     * Cantidad de novedades por PM en el período, con sus coordenadas.
     *
     * @param  array<string, mixed>  $filtros
     * @return array{puntos: list<array<string, mixed>>, total: int, sin_ubicacion: int, sin_coordenadas: int}
     */
    public function densidad(array $filtros): array
    {
        $periodo = $this->periodo($filtros);
        $base = fn () => $this->cuantificables($filtros, $periodo);

        $conPunto = fn () => $base()
            ->join('puntos_monitoreo', 'puntos_monitoreo.id', '=', 'novedades.punto_monitoreo_id');

        $puntos = $conPunto()
            ->join('tipos_punto_monitoreo', 'tipos_punto_monitoreo.id', '=', 'puntos_monitoreo.tipo_punto_monitoreo_id')
            ->where('tipos_punto_monitoreo.activo', true)
            // Sin coordenadas, (float) null daría 0 y el PM aparecería en (0, 0).
            ->whereNotNull('puntos_monitoreo.latitud')
            ->whereNotNull('puntos_monitoreo.longitud')
            ->groupBy(
                'puntos_monitoreo.id', 'puntos_monitoreo.codigo', 'puntos_monitoreo.nombre',
                'tipos_punto_monitoreo.codigo', 'tipos_punto_monitoreo.nombre',
                'puntos_monitoreo.latitud', 'puntos_monitoreo.longitud',
            )
            ->orderByDesc(DB::raw('count(*)'))
            ->get([
                'puntos_monitoreo.id',
                'puntos_monitoreo.codigo',
                'puntos_monitoreo.nombre',
                'tipos_punto_monitoreo.codigo as tipo',
                'tipos_punto_monitoreo.nombre as tipo_nombre',
                'puntos_monitoreo.latitud',
                'puntos_monitoreo.longitud',
                DB::raw('count(*) as cantidad'),
            ])
            ->map(fn ($p) => [
                'id' => $p->id,
                'codigo' => $p->codigo,
                'nombre' => $p->nombre,
                // Código de TipoPuntoMonitoreo (municipal | provincial).
                'tipo' => $p->tipo,
                'tipo_nombre' => $p->tipo_nombre,
                'latitud' => (float) $p->latitud,
                'longitud' => (float) $p->longitud,
                'cantidad' => (int) $p->cantidad,
            ])
            ->all();

        return [
            'puntos' => $puntos,
            'total' => array_sum(array_column($puntos, 'cantidad')),
            'sin_ubicacion' => $base()->whereNull('novedades.punto_monitoreo_id')->count(),
            // Novedades con PM, pero de un PM que todavía no tiene coordenadas.
            'sin_coordenadas' => $conPunto()
                ->where(fn (Builder $q) => $q
                    ->whereNull('puntos_monitoreo.latitud')
                    ->orWhereNull('puntos_monitoreo.longitud'))
                ->count(),
        ];
    }

    /**
     * US-016: un marcador por novedad, en la posición de su PM, del más
     * reciente al más antiguo (hasta MAX_NOVEDADES).
     *
     * @param  array<string, mixed>  $filtros
     * @return array{items: list<array<string, mixed>>, total: int, limite: int}
     */
    public function novedades(array $filtros): array
    {
        $periodo = $this->periodo($filtros);
        $consulta = fn () => $this->cuantificables($filtros, $periodo)
            ->join('puntos_monitoreo', 'puntos_monitoreo.id', '=', 'novedades.punto_monitoreo_id')
            ->join('tipos_punto_monitoreo', 'tipos_punto_monitoreo.id', '=', 'puntos_monitoreo.tipo_punto_monitoreo_id')
            ->where('tipos_punto_monitoreo.activo', true)
            ->whereNotNull('puntos_monitoreo.latitud')
            ->whereNotNull('puntos_monitoreo.longitud');

        $items = $consulta()
            ->orderByDesc('novedades.fecha_hora')
            ->orderByDesc('novedades.id')
            ->limit(self::MAX_NOVEDADES)
            ->get([
                'novedades.id',
                'novedades.fecha_hora',
                'novedades.descripcion',
                'tipos_novedad.nombre as tipo',
                'grupos_novedad.codigo as categoria',
                'grupos_novedad.nombre as categoria_nombre',
                'puntos_monitoreo.id as punto_id',
                'puntos_monitoreo.codigo as punto_codigo',
                'puntos_monitoreo.nombre as punto_nombre',
                'tipos_punto_monitoreo.codigo as tipo_punto',
                'puntos_monitoreo.latitud',
                'puntos_monitoreo.longitud',
            ])
            ->map(function ($e) {
                $fechaHora = Carbon::parse($e->fecha_hora);

                return [
                    'id' => $e->id,
                    'fecha' => $fechaHora->format('d/m/Y'),
                    'hora' => $fechaHora->format('H:i'),
                    'tipo' => $e->tipo,
                    // Código del GrupoNovedad: elige el color del marcador.
                    'categoria' => $e->categoria,
                    'categoria_nombre' => $e->categoria_nombre,
                    'descripcion' => $e->descripcion,
                    'punto_id' => $e->punto_id,
                    'punto' => "{$e->punto_codigo} — {$e->punto_nombre}",
                    // municipal | provincial: elige la forma del marcador.
                    'tipo_punto' => $e->tipo_punto,
                    'latitud' => (float) $e->latitud,
                    'longitud' => (float) $e->longitud,
                ];
            })
            ->all();

        return [
            'items' => $items,
            'total' => count($items) < self::MAX_NOVEDADES ? count($items) : $consulta()->count(),
            'limite' => self::MAX_NOVEDADES,
        ];
    }

    /**
     * @param  array<string, mixed>  $filtros
     * @param  array{desde: string, hasta: string}  $periodo
     * @return Builder<Novedad>
     */
    private function cuantificables(array $filtros, array $periodo): Builder
    {
        return Novedad::vigentes()
            ->join('tipos_novedad', 'tipos_novedad.id', '=', 'novedades.tipo_novedad_id')
            ->join('grupos_novedad', 'grupos_novedad.id', '=', 'tipos_novedad.grupo_novedad_id')
            ->where('tipos_novedad.es_cuantificable', true)
            ->where('novedades.fecha_hora', '>=', Carbon::parse($periodo['desde'])->startOfDay())
            ->where('novedades.fecha_hora', '<', Carbon::parse($periodo['hasta'])->addDay()->startOfDay())
            ->when($filtros['categorias'] ?? null, fn (Builder $q, array $c) => $q->whereIn('grupos_novedad.codigo', $c))
            ->when($filtros['tipo_novedad_id'] ?? null, fn (Builder $q, $id) => $q->where('novedades.tipo_novedad_id', (int) $id))
            // Tablero Mapa de calor: uno, varios o (vacío) todos los tipos.
            ->when($filtros['tipos'] ?? null, fn (Builder $q, array $ids) => $q->whereIn('novedades.tipo_novedad_id', array_map('intval', $ids)));
    }
}
