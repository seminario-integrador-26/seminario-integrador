<?php

namespace App\Http\Controllers;

use App\Models\GrupoNovedad;
use App\Models\TipoPuntoMonitoreo;
use App\Services\MapaService;
use App\Services\NovedadService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * US-016 / US-017: mapa de novedades y mapa de calor (permiso dashboards.ver).
 */
class MapaController extends Controller
{
    public function __construct(
        private readonly MapaService $mapa,
        private readonly NovedadService $novedades,
    ) {}

    public function index(Request $request): Response
    {
        $filtros = $request->validate([
            'categorias' => ['nullable', 'array'],
            'categorias.*' => ['string', 'exists:grupos_novedad,codigo'],
            'tipo_novedad_id' => ['nullable', 'integer', 'exists:tipos_novedad,id'],
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:desde'],
        ]);

        return Inertia::render('Mapa/Index', [
            'filtros' => [...$filtros, ...$this->mapa->periodo($filtros)],
            'densidad' => $this->mapa->densidad($filtros),
            // US-016: un marcador por novedad.
            'novedades' => $this->mapa->novedades($filtros),
            // Capa de referencia: todos los PMs, con o sin novedades.
            'puntos' => $this->novedades->puntosMonitoreo(),
            'tipos' => $this->novedades->tiposNovedad(),
            'categorias' => GrupoNovedad::opciones(),
            'tiposPunto' => TipoPuntoMonitoreo::opciones(),
        ]);
    }
}
