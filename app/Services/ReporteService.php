<?php

namespace App\Services;

use App\Models\Novedad;
use App\Models\TipoNovedad;
use App\Models\User;
use App\Services\Exportadores\XlsExportador;
use DomainException;
use Illuminate\Support\Carbon;

/**
 * Arma los datos de los reportes (US-012 Libro de guardia en PDF, US-013 planilla de
 * novedades) y delega la generación del archivo en ExportacionService, que no
 * sabe nada del dominio.
 */
class ReporteService
{
    public function __construct(
        private readonly ExportacionService $exportacion,
        private readonly NovedadService $novedades,
        private readonly LibroGuardiaService $libro,
    ) {}

    /**
     * US-012: Libro de guardia en PDF. Se elige una Apertura de turno y el PDF
     * incluye todo lo registrado hasta el Cierre de turno siguiente (valores
     * vigentes, con fe de errata). El personal presente y las novedades van
     * en la descripción de la apertura y del cierre.
     *
     * @return array{nombre: string, contenido: string}
     *
     * @throws DomainException si la novedad no es una apertura o el turno sigue abierto.
     */
    public function pdfDeGuardia(Novedad $apertura, User $generadoPor): array
    {
        if ($apertura->tipo_novedad_id !== TipoNovedad::interno(TipoNovedad::APERTURA_TURNO)) {
            throw new DomainException('El reporte se genera a partir de una Apertura de turno.');
        }

        $cierre = $this->libro->cierreSiguiente($apertura)
            ?? throw new DomainException('El turno sigue abierto: el reporte se genera al registrar el Cierre de turno.');

        $apertura->loadMissing('usuario:id,name');
        $cierre->loadMissing('usuario:id,name');

        $novedades = $this->libro->novedadesDe($apertura, $cierre)
            ->with(['tipoNovedad:id,nombre,grupo_novedad_id', 'tipoNovedad.grupoNovedad:id,nombre', 'puntoMonitoreo:id,codigo,nombre', 'barrio:id,nombre'])
            ->orderBy('fecha_hora')
            ->orderBy('id')
            ->get();

        $fecha = $apertura->fecha_hora->format('d/m/Y');

        $contenido = $this->exportacion->exportar('pdf', [
            'vista' => 'reportes.turno',
            'titulo' => "Libro de guardia #{$apertura->id}",
            'turno' => [
                'id' => $apertura->id,
                'fecha' => $fecha,
                'inicio' => $apertura->fecha_hora->format('H:i'),
                'fin' => ($cierre->fecha_hora->format('d/m/Y') !== $fecha
                    ? $cierre->fecha_hora->format('d/m/Y').' '
                    : '').$cierre->fecha_hora->format('H:i'),
                'supervisor' => $apertura->usuario?->name,
                'guardia' => $apertura->guardia(),
                'supervisor_cierre' => $cierre->usuario?->name,
                'apertura' => $apertura->descripcion,
                'cierre' => $cierre->descripcion,
            ],
            'novedades' => $novedades->map(fn (Novedad $e) => [
                'id' => $e->id,
                'hora' => $e->fecha_hora->format('H:i:s'),
                'fecha' => $e->fecha_hora->format('d/m/Y'),
                'tipo' => $e->tipoNovedad->nombre,
                'categoria' => $e->tipoNovedad->grupoNovedad->nombre,
                'descripcion' => $e->descripcion,
                'punto' => $e->ubicacion(),
            ])->all(),
            'resumen' => $novedades
                ->groupBy(fn (Novedad $e) => $e->tipoNovedad->nombre)
                ->map(fn ($grupo, $tipo) => [
                    'tipo' => $tipo,
                    'categoria' => $grupo->first()->tipoNovedad->grupoNovedad->nombre,
                    'cantidad' => $grupo->count(),
                ])
                ->sortByDesc('cantidad')
                ->values()
                ->all(),
            'generado' => [
                'por' => $generadoPor->name,
                'fecha' => now()->format('d/m/Y H:i'),
            ],
        ]);

        return [
            'nombre' => sprintf('Libro_Guardia_%d_%s.pdf', $apertura->id, $apertura->fecha_hora->format('d-m-Y')),
            'contenido' => $contenido,
        ];
    }

    /**
     * US-013: planilla con TODOS las novedades que coinciden con los filtros
     * (sin límite), fechas DD/MM/AAAA y columna de novedad informativa / sin
     * ubicación. Formato .xlsx (UTF-8, Datos Abiertos) o .xls (el que pide
     * el doc); el equipo decidió ofrecer ambos.
     *
     * @param  array<string, mixed>  $filtros
     * @param  'xlsx'|'xls'  $formato
     * @return array{nombre: string, contenido: string, cantidad: int}
     *
     * @throws DomainException si las novedades no entran en una hoja .xls.
     */
    public function planillaDeNovedades(array $filtros, User $consultante, string $formato = 'xlsx'): array
    {
        $novedades = $this->novedades->paraExportar($filtros, $consultante);

        if ($formato === 'xls' && $novedades->count() > XlsExportador::MAX_FILAS) {
            throw new DomainException(
                "Son {$novedades->count()} novedades y el formato .xls admite hasta ".XlsExportador::MAX_FILAS
                .'. Exportá a .xlsx o acotá los filtros.'
            );
        }

        $filas = $novedades->map(fn (Novedad $e) => [
            $e->id,
            $e->fecha_hora->format('d/m/Y'),
            $e->fecha_hora->format('H:i:s'),
            $e->tipoNovedad->grupoNovedad->nombre,
            $e->tipoNovedad->nombre,
            $e->puntoMonitoreo?->codigo,
            $e->puntoMonitoreo?->nombre,
            $e->puntoMonitoreo?->tipoPuntoMonitoreo->nombre,
            $e->puntoMonitoreo?->barrio?->nombre ?? $e->barrio?->nombre,
            $e->direccion,
            $e->descripcion,
            $e->usuario?->name,
            $this->observacion($e),
        ])->all();

        [$desde, $hasta] = $this->rangoDelArchivo($filtros, $novedades);

        return [
            'nombre' => "Novedades_CMU_{$desde}_{$hasta}.{$formato}",
            'cantidad' => count($filas),
            'contenido' => $this->exportacion->exportar($formato, [
                'titulo' => 'Novedades CMU',
                'columnas' => [
                    'ID', 'Fecha', 'Horario', 'Categoría', 'Tipo', 'PM código', 'PM nombre',
                    'Tipo PM', 'Barrio', 'Dirección', 'Descripción', 'Registró', 'Observación',
                ],
                'filas' => $filas,
            ]),
        ];
    }

    private function observacion(Novedad $novedad): ?string
    {
        if (! $novedad->tipoNovedad->es_cuantificable) {
            return 'Novedad informativa';
        }

        if ($novedad->punto_monitoreo_id) {
            return null;
        }

        return $novedad->barrio_id || $novedad->direccion ? 'Novedad sin PM' : 'Novedad sin ubicación';
    }

    /**
     * Fechas del nombre del archivo: las del filtro o, si no hay, las de los
     * novedades exportadas.
     *
     * @return array{0: string, 1: string}
     */
    private function rangoDelArchivo(array $filtros, $novedades): array
    {
        $formato = fn ($fecha) => Carbon::parse($fecha)->format('d-m-Y');
        $fechas = $novedades->pluck('fecha_hora');

        return [
            $formato($filtros['desde'] ?? $fechas->min() ?? now()),
            $formato($filtros['hasta'] ?? $fechas->max() ?? now()),
        ];
    }
}
