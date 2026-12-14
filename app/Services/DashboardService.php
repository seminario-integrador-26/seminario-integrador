<?php

namespace App\Services;

use App\Models\GrupoNovedad;
use App\Models\Novedad;
use App\Models\Parametro;
use App\Models\PuntoMonitoreo;
use App\Models\TipoNovedad;
use Illuminate\Support\Collection;

/**
 * Datos de la consola táctica (Dashboard): estado del turno vigente, feed de
 * novedades de los últimos días y capa cartográfica.
 *
 * SINGLE RESPONSIBILITY: sólo arma la foto de situación para la UI; no registra
 * ni modifica nada. Las estadísticas mensuales/anuales (RN-07) van aparte, en
 * EstadisticaCalculadorInterface.
 */
class DashboardService
{
    public function __construct(private readonly LibroGuardiaService $libro) {}

    /**
     * Turno vigente: la última Apertura de turno sin Cierre posterior.
     */
    public function aperturaVigente(): ?Novedad
    {
        return $this->libro->aperturaVigente()?->load('usuario:id,name');
    }

    /**
     * Turno vigente aplanado para la UI; `id` es el número de la novedad de apertura.
     *
     * `franja` es la etiqueta ("Mañana") y `grupo_guardia` el grupo de 1 a 4;
     * los dos los indica el Supervisor al abrir (null en aperturas viejas).
     *
     * @return array{id: int, fecha: string, hora_inicio: string, supervisor: ?string, transcurrido: string, franja: ?string, grupo_guardia: ?int}|null
     */
    public function turnoVigente(?Novedad $apertura): ?array
    {
        if (! $apertura) {
            return null;
        }

        return [
            'id' => $apertura->id,
            'fecha' => $apertura->fecha_hora->format('d/m/Y'),
            'hora_inicio' => $apertura->fecha_hora->format('H:i'),
            'supervisor' => $apertura->usuario?->name,
            'transcurrido' => $this->transcurrido($apertura),
            'franja' => Novedad::FRANJAS[$apertura->franja] ?? null,
            'grupo_guardia' => $apertura->grupo_guardia,
        ];
    }

    /**
     * Novedades de los últimos N días (parámetro PANEL_DIAS), del más reciente
     * al más antiguo, ya aplanadas para la UI. No se limita al turno vigente:
     * cada turno consulta el libro de guardia completo (pedido 2026-12-09).
     * Si el turno vigente empezó antes de esa ventana, se incluye entero.
     * `en_turno` marca las del turno vigente.
     *
     * @return array<int, array<string, mixed>>
     */
    public function novedadesRecientes(?Novedad $apertura): array
    {
        $constancias = TipoNovedad::constanciaIds();
        $desde = now()->subDays(Parametro::valor(Parametro::PANEL_DIAS))->startOfDay();

        if ($apertura && $apertura->fecha_hora->lt($desde)) {
            $desde = $apertura->fecha_hora;
        }

        return Novedad::vigentes()
            ->where('fecha_hora', '>=', $desde)
            ->with([
                'tipoNovedad:id,nombre,grupo_novedad_id,es_cuantificable',
                'tipoNovedad.grupoNovedad:id,nombre',
                'puntoMonitoreo:id,codigo,nombre,latitud,longitud',
                'barrio:id,nombre',
                'usuario:id,name',
            ])
            ->orderByDesc('fecha_hora')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Novedad $e) => [
                'id' => $e->id,
                'codigo' => $e->codigo(),
                // Errata o Ampliación: se le hace errata, pero no ampliación.
                'constancia' => in_array($e->tipo_novedad_id, $constancias, true),
                'categoria' => $e->tipoNovedad->grupoNovedad->nombre,
                'es_cuantificable' => $e->tipoNovedad->es_cuantificable,
                'tipo' => $e->tipoNovedad->nombre,
                'ubicacion' => $e->ubicacion(),
                'latitud' => $e->puntoMonitoreo?->latitud,
                'longitud' => $e->puntoMonitoreo?->longitud,
                'fecha' => $e->fecha_hora->format('d/m/Y'),
                'hora' => $e->fecha_hora->format('H:i:s'),
                'descripcion' => $e->descripcion,
                'autor' => $e->usuario?->name,
                'en_turno' => $apertura !== null && $e->fecha_hora->gte($apertura->fecha_hora),
            ])
            ->all();
    }

    /**
     * Desglose por grupo de novedad. Los tipos no cuantificables (RN-04)
     * quedan fuera del conteo estadístico.
     *
     * @param  array<int, array<string, mixed>>  $novedades
     * @return array<string, int>
     */
    public function conteoPorCategoria(array $novedades): array
    {
        $conteo = array_fill_keys(array_values(GrupoNovedad::opciones()), 0);

        foreach ($novedades as $novedad) {
            if (! $novedad['es_cuantificable']) {
                continue;
            }

            $conteo[$novedad['categoria']] = ($conteo[$novedad['categoria']] ?? 0) + 1;
        }

        return $conteo;
    }

    /**
     * Capa cartográfica: puntos de monitoreo georreferenciados.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function puntosMonitoreo(): Collection
    {
        return PuntoMonitoreo::paraMapa();
    }

    /**
     * Tiempo transcurrido desde la apertura del turno, en formato "04h 12m".
     */
    private function transcurrido(Novedad $apertura): string
    {
        $minutos = max(0, (int) $apertura->fecha_hora->diffInMinutes(now()));

        return sprintf('%02dh %02dm', intdiv($minutos, 60), $minutos % 60);
    }
}
