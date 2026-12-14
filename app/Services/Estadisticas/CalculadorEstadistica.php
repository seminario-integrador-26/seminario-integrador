<?php

namespace App\Services\Estadisticas;

use App\Contracts\EstadisticaCalculadorInterface;
use App\Models\GrupoNovedad;
use App\Models\Novedad;
use App\Models\TipoPuntoMonitoreo;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * US-014: agregados comunes a cualquier período (TEMPLATE METHOD sobre el
 * STRATEGY EstadisticaCalculadorInterface). Cada período concreto define solo
 * cómo se agrupa la evolución temporal (semanas para un mes, meses para un año).
 *
 * Reglas de negocio:
 *  - RN4: los tipos no cuantificables (Informativos) no cuentan; se informa
 *    aparte cuántos hubo.
 *  - Las novedades sin ubicación cuentan en el total y por tipo, pero no en la
 *    distribución por ubicación.
 *  - RN11: se distingue PM municipal de provincial.
 *
 * Informativo = tipo no cuantificable (decisión del equipo, docs/backlog.md).
 * // TODO: confirmar con el equipo qué tipos son no cuantificables; el doc
 * //       los incluye en total y por tipo.
 */
abstract class CalculadorEstadistica implements EstadisticaCalculadorInterface
{
    /**
     * Cantidad de PMs en el ranking.
     */
    public const TOP_PUNTOS = 10;

    /**
     * Tramos de la evolución temporal: [clave, etiqueta, desde, hasta (excluido)].
     *
     * @return list<array{0: string, 1: string, 2: Carbon, 3: Carbon}>
     */
    abstract protected function tramos(Carbon $desde, Carbon $hasta): array;

    public function calcular(DateTimeInterface $desde, DateTimeInterface $hasta): array
    {
        $desde = Carbon::instance($desde);
        $hasta = Carbon::instance($hasta);

        $total = $this->cuantificables($desde, $hasta)->count();
        $sinUbicacion = $this->cuantificables($desde, $hasta)->whereNull('punto_monitoreo_id')->count();

        return [
            'total' => $total,
            'sin_ubicacion' => $sinUbicacion,
            'con_ubicacion' => $total - $sinUbicacion,
            'no_cuantificables' => $this->enPeriodo($desde, $hasta)
                ->whereHas('tipoNovedad', fn (Builder $q) => $q->where('es_cuantificable', false))
                ->count(),
            'por_categoria' => $this->porCategoria($desde, $hasta),
            'por_tipo' => $this->porTipo($desde, $hasta),
            'por_tipo_punto' => $this->porTipoPunto($desde, $hasta),
            'por_punto' => $this->porPunto($desde, $hasta),
            'evolucion' => $this->evolucion($desde, $hasta),
        ];
    }

    /**
     * @return Builder<Novedad>
     */
    private function enPeriodo(Carbon $desde, Carbon $hasta): Builder
    {
        return Novedad::vigentes()
            ->where('novedades.fecha_hora', '>=', $desde)
            ->where('novedades.fecha_hora', '<', $hasta);
    }

    /**
     * @return Builder<Novedad>
     */
    private function cuantificables(Carbon $desde, Carbon $hasta): Builder
    {
        return $this->enPeriodo($desde, $hasta)
            ->join('tipos_novedad', 'tipos_novedad.id', '=', 'novedades.tipo_novedad_id')
            ->join('grupos_novedad', 'grupos_novedad.id', '=', 'tipos_novedad.grupo_novedad_id')
            ->where('tipos_novedad.es_cuantificable', true);
    }

    /**
     * Por GrupoNovedad; todos los grupos aparecen, aunque tengan 0.
     *
     * @return list<array{clave: string, nombre: string, cantidad: int}>
     */
    private function porCategoria(Carbon $desde, Carbon $hasta): array
    {
        $conteo = $this->cuantificables($desde, $hasta)
            ->groupBy('grupos_novedad.codigo')
            ->selectRaw('grupos_novedad.codigo as clave, count(*) as cantidad')
            ->pluck('cantidad', 'clave');

        return collect(GrupoNovedad::opciones())
            ->map(fn ($nombre, $clave) => [
                'clave' => $clave,
                'nombre' => $nombre,
                'cantidad' => (int) ($conteo[$clave] ?? 0),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array{nombre: string, categoria: string, cantidad: int}>
     */
    private function porTipo(Carbon $desde, Carbon $hasta): array
    {
        return $this->cuantificables($desde, $hasta)
            ->groupBy('tipos_novedad.id', 'tipos_novedad.nombre', 'grupos_novedad.nombre')
            ->orderByDesc(DB::raw('count(*)'))
            ->orderBy('tipos_novedad.nombre')
            ->get(['tipos_novedad.nombre', 'grupos_novedad.nombre as categoria', DB::raw('count(*) as cantidad')])
            ->map(fn ($fila) => [
                'nombre' => $fila->nombre,
                'categoria' => $fila->categoria,
                'cantidad' => (int) $fila->cantidad,
            ])
            ->all();
    }

    /**
     * RN11: por tipo de PM activo — municipal, provincial (solo novedades con ubicación).
     *
     * @return list<array{clave: string, nombre: string, cantidad: int}>
     */
    private function porTipoPunto(Carbon $desde, Carbon $hasta): array
    {
        $conteo = $this->cuantificables($desde, $hasta)
            ->join('puntos_monitoreo', 'puntos_monitoreo.id', '=', 'novedades.punto_monitoreo_id')
            ->join('tipos_punto_monitoreo', 'tipos_punto_monitoreo.id', '=', 'puntos_monitoreo.tipo_punto_monitoreo_id')
            ->where('tipos_punto_monitoreo.activo', true)
            ->groupBy('tipos_punto_monitoreo.codigo')
            ->selectRaw('tipos_punto_monitoreo.codigo as clave, count(*) as cantidad')
            ->pluck('cantidad', 'clave');

        return collect(TipoPuntoMonitoreo::opciones())
            ->map(fn ($nombre, $clave) => [
                'clave' => $clave,
                'nombre' => $nombre,
                'cantidad' => (int) ($conteo[$clave] ?? 0),
            ])
            ->values()
            ->all();
    }

    /**
     * Ranking de PMs con más novedades.
     *
     * @return array{puntos_con_novedades: int, ranking: list<array<string, mixed>>}
     */
    private function porPunto(Carbon $desde, Carbon $hasta): array
    {
        $consulta = fn () => $this->cuantificables($desde, $hasta)
            ->join('puntos_monitoreo', 'puntos_monitoreo.id', '=', 'novedades.punto_monitoreo_id')
            ->join('tipos_punto_monitoreo', 'tipos_punto_monitoreo.id', '=', 'puntos_monitoreo.tipo_punto_monitoreo_id')
            ->where('tipos_punto_monitoreo.activo', true);

        return [
            'puntos_con_novedades' => $consulta()->distinct()->count('novedades.punto_monitoreo_id'),
            'ranking' => $consulta()
                ->groupBy('puntos_monitoreo.id', 'puntos_monitoreo.codigo', 'puntos_monitoreo.nombre', 'tipos_punto_monitoreo.nombre')
                ->orderByDesc(DB::raw('count(*)'))
                ->orderBy('puntos_monitoreo.codigo')
                ->limit(self::TOP_PUNTOS)
                ->get([
                    'puntos_monitoreo.id',
                    'puntos_monitoreo.codigo',
                    'puntos_monitoreo.nombre',
                    'tipos_punto_monitoreo.nombre as tipo_punto',
                    DB::raw('count(*) as cantidad'),
                ])
                ->map(fn ($fila) => [
                    'id' => $fila->id,
                    'codigo' => $fila->codigo,
                    'nombre' => $fila->nombre,
                    'tipo_punto' => $fila->tipo_punto,
                    'cantidad' => (int) $fila->cantidad,
                ])
                ->all(),
        ];
    }

    /**
     * Cantidad por tramo y por categoría. Se agrupa en PHP para no depender de
     * funciones de fecha de un motor en particular (PostgreSQL en producción,
     * SQLite en los tests).
     *
     * @return list<array<string, mixed>>
     */
    private function evolucion(Carbon $desde, Carbon $hasta): array
    {
        $tramos = $this->tramos($desde, $hasta);
        $categorias = array_keys(GrupoNovedad::opciones());

        $filas = array_map(fn (array $t) => [
            'clave' => $t[0],
            'etiqueta' => $t[1],
            'total' => 0,
            ...array_fill_keys($categorias, 0),
        ], $tramos);

        $this->cuantificables($desde, $hasta)
            ->select(['novedades.fecha_hora', 'grupos_novedad.codigo as categoria'])
            ->orderBy('novedades.id')
            ->cursor()
            ->each(function ($novedad) use ($tramos, &$filas) {
                $fecha = Carbon::parse($novedad->fecha_hora);

                foreach ($tramos as $i => [, , $inicio, $fin]) {
                    if ($fecha->gte($inicio) && $fecha->lt($fin)) {
                        $filas[$i]['total']++;
                        $filas[$i][$novedad->categoria]++;

                        return;
                    }
                }
            });

        return $filas;
    }
}
