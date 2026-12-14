<?php

namespace App\Http\Controllers;

use App\Http\Requests\BuscarNovedadesRequest;
use App\Http\Requests\StoreNovedadRequest;
use App\Models\AuditoriaAcceso;
use App\Models\Barrio;
use App\Models\Cuadrante;
use App\Models\GrupoNovedad;
use App\Models\Notificacion;
use App\Models\Novedad;
use App\Models\PuntoMonitoreo;
use App\Models\TipoNovedad;
use App\Models\TipoPuntoMonitoreo;
use App\Services\Auth\AuditoriaAccesoService;
use App\Services\ErrataService;
use App\Services\LibroGuardiaService;
use App\Services\NovedadService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Web (Inertia). Controller FINO: sólo orquesta, la lógica vive en NovedadService.
 * REGLA DE NEGOCIO: no hay update() -> las novedades son inmutables (usar Errata).
 */
class NovedadController extends Controller
{
    public function __construct(
        private readonly NovedadService $novedades,
        private readonly AuditoriaAccesoService $auditoria,
        private readonly ErrataService $erratasLegibles,
    ) {}

    /**
     * CU04: consulta de novedades registradas con filtros (novedades.consultar).
     */
    public function index(BuscarNovedadesRequest $request): Response
    {
        $filtros = $request->validated();

        $novedades = $this->novedades->buscar($filtros, $request->user())->through(fn (Novedad $e) => [
            'id' => $e->id,
            'fecha_hora' => $e->fecha_hora->format('d/m/Y H:i:s'),
            'tipo' => $e->tipoNovedad->nombre,
            'categoria' => $e->tipoNovedad->grupoNovedad->nombre,
            'informativo' => ! $e->tipoNovedad->es_cuantificable,
            // PM o, sin PM, dirección y barrio cargados a mano.
            'punto' => $e->ubicacion(),
            'descripcion' => $e->descripcion,
            'autor' => $e->usuario?->name,
            'notificaciones' => $this->notificaciones($e),
            'corregido' => $e->erratas_count > 0,
        ]);

        return Inertia::render('Novedades/Index', [
            'novedades' => $novedades,
            'filtros' => (object) $filtros,
            'tipos' => $this->novedades->tiposNovedad(),
            'categorias' => GrupoNovedad::opciones(),
            'puntos' => $this->novedades->puntosMonitoreo(),
            'tiposPunto' => TipoPuntoMonitoreo::opciones(),
            'barrios' => Barrio::orderBy('nombre')->get(['id', 'nombre']),
            'cuadrantes' => Cuadrante::orderBy('nombre')->get(['id', 'nombre']),
        ]);
    }

    /**
     * US-003: formulario de registro de novedad (Supervisor).
     */
    public function create(Request $request, LibroGuardiaService $libro): Response
    {
        // Sin turno abierto solo se puede registrar la Apertura de turno.
        $apertura = $libro->aperturaVigente();
        $puntos = $this->novedades->puntosMonitoreo();

        // Registro desde un PM del mapa: ?punto_monitoreo_id=X precarga la ubicación.
        // Un id inexistente se ignora (el form arranca sin PM).
        $puntoInicial = $puntos->firstWhere('id', $request->integer('punto_monitoreo_id'))['id'] ?? null;

        return Inertia::render('Novedades/Create', [
            'tipos' => $this->novedades->tiposNovedad(cargables: true),
            'categorias' => GrupoNovedad::opciones(),
            'puntos' => $puntos,
            'puntoInicial' => $puntoInicial,
            'tiposPunto' => TipoPuntoMonitoreo::opciones(),
            'barrios' => Barrio::orderBy('nombre')->get(['id', 'nombre']),
            'turno' => $apertura ? [
                'id' => $apertura->id,
                'desde' => $apertura->fecha_hora->format('d/m/Y H:i'),
                'guardia' => $apertura->guardia(),
            ] : null,
            'franjas' => Novedad::FRANJAS,
            'gruposGuardia' => Novedad::GRUPOS_GUARDIA,
        ]);
    }

    public function store(StoreNovedadRequest $request): RedirectResponse
    {
        $novedad = $this->novedades->registrar($request->validated(), $request->user());

        $this->auditoria->registrarAccion(
            AuditoriaAcceso::ACCION_REGISTRO_NOVEDAD,
            $request->user(),
            "Novedad #{$novedad->id} registrada ({$novedad->tipoNovedad->nombre}).",
        );

        return redirect()->route('novedades.create')
            ->with('success', "Novedad #{$novedad->id} registrada correctamente.")
            ->with('novedadRegistrada', $novedad->id);
    }

    /**
     * US-010: detalle completo de una novedad (novedades.consultar).
     */
    public function show(Request $request, Novedad $novedad): Response
    {
        abort_unless($this->novedades->puedeVerDetalle($request->user(), $novedad), 403);

        $novedad = $this->novedades->detalle($novedad);

        // Se muestran los valores VIGENTES (original + fe de erratas); el
        // registro original queda en el historial de correcciones.
        $vigentes = $novedad->valoresVigentes();
        $tipo = TipoNovedad::with('grupoNovedad:id,nombre')->find($vigentes['tipo_novedad_id']);
        $punto = $vigentes['punto_monitoreo_id']
            ? PuntoMonitoreo::with(['tipoPuntoMonitoreo:id,nombre', 'barrio:id,nombre', 'cuadrante:id,nombre'])->find($vigentes['punto_monitoreo_id'])
            : null;
        $fechaHora = Carbon::parse($vigentes['fecha_hora']);

        return Inertia::render('Novedades/Show', [
            // A una constancia se le hace errata, pero no ampliación.
            'puedeCorregir' => $this->novedades->puedeCorregir($request->user()),
            'puedeAmpliar' => $this->novedades->puedeAmpliar($request->user()) && ! $this->novedades->esConstancia($novedad),
            'novedad' => [
                'id' => $novedad->id,
                'tipo' => $tipo->nombre,
                'categoria' => $tipo->grupoNovedad->nombre,
                'informativo' => ! $tipo->es_cuantificable,
                'cuantificable' => $tipo->es_cuantificable,
                'fecha' => $fechaHora->format('d/m/Y'),
                'hora' => $fechaHora->format('H:i:s'),
                'descripcion' => $vigentes['descripcion'],
                'guardia' => $novedad->guardia(),
                'punto' => $punto ? [
                    'codigo' => $punto->codigo,
                    'nombre' => $punto->nombre,
                    'tipo' => $punto->tipoPuntoMonitoreo->nombre,
                    'barrio' => $punto->barrio?->nombre,
                    'cuadrante' => $punto->cuadrante?->nombre,
                    'latitud' => $punto->latitud,
                    'longitud' => $punto->longitud,
                ] : null,
                // Sin PM: lo cargado a mano.
                'barrio' => $novedad->barrio?->nombre,
                'direccion' => $novedad->direccion,
                // Fe de erratas y ampliaciones: novedades que refieren a esta.
                'erratas' => $novedad->erratas->map(fn (Novedad $e) => [
                    'id' => $e->id,
                    // Solo las erratas anteriores a 2026-10-23 corrigen un campo.
                    'campo' => $e->campo_corregido ? (Novedad::CAMPOS_CORREGIDOS[$e->campo_corregido] ?? $e->campo_corregido) : null,
                    'anterior' => $e->campo_corregido ? $this->erratasLegibles->legible($e->campo_corregido, $e->valor_anterior) : null,
                    'nuevo' => $e->campo_corregido ? $this->erratasLegibles->legible($e->campo_corregido, $e->valor_nuevo) : null,
                    'motivo' => $e->textoSinReferencia(),
                    'autor' => $e->usuario?->name,
                    'fecha' => $e->created_at?->format('d/m/Y H:i:s'),
                ]),
                'ampliaciones' => $novedad->ampliaciones->map(fn (Novedad $a) => [
                    'id' => $a->id,
                    'detalle' => $a->textoSinReferencia(),
                    'autor' => $a->usuario?->name,
                    'fecha' => $a->created_at?->format('d/m/Y H:i:s'),
                ]),
                'autor' => $novedad->usuario?->name,
                'registrado' => $novedad->created_at?->format('d/m/Y H:i:s'),
                'notificaciones' => $this->notificaciones($novedad),
            ],
        ]);
    }

    /**
     * US-006/US-007: resultado del envío a cada grupo.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function notificaciones(Novedad $novedad): Collection
    {
        return $novedad->notificaciones->map(fn (Notificacion $n) => [
            'id' => $n->id,
            'grupo' => $n->grupoInteresado?->nombre,
            'estado' => $n->estado,
            'intentos' => $n->intentos,
            'error' => $n->error,
        ]);
    }
}
