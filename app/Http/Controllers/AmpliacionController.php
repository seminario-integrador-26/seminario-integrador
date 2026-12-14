<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreAmpliacionRequest;
use App\Models\AuditoriaAcceso;
use App\Models\Novedad;
use App\Services\AmpliacionService;
use App\Services\Auth\AuditoriaAccesoService;
use App\Services\NovedadService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Web (Inertia). Ampliación de una novedad (Supervisor, ampliaciones.crear).
 * Controller fino: la lógica vive en AmpliacionService. Como la fe de errata,
 * el Supervisor amplía novedades de cualquier turno (auditado).
 */
class AmpliacionController extends Controller
{
    public function __construct(
        private readonly AmpliacionService $ampliaciones,
        private readonly NovedadService $novedades,
        private readonly AuditoriaAccesoService $auditoria,
    ) {}

    public function create(Request $request, Novedad $novedad): Response
    {
        abort_unless($this->novedades->puedeAmpliar($request->user()), 403);
        abort_if($this->novedades->esConstancia($novedad), 403);

        return Inertia::render('Ampliacion/Create', $this->novedades->formularioSobre($novedad));
    }

    public function store(StoreAmpliacionRequest $request, Novedad $novedad): RedirectResponse
    {
        abort_unless($this->novedades->puedeAmpliar($request->user()), 403);

        try {
            $this->ampliaciones->ampliar($novedad, $request->validated('detalle'), $request->user());
        } catch (DomainException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        $this->auditoria->registrarAccion(
            AuditoriaAcceso::ACCION_AMPLIACION,
            $request->user(),
            "Ampliación de la novedad #{$novedad->id}; cargada por {$novedad->usuario->name}.",
        );

        return redirect()->route('novedades.show', $novedad)
            ->with('success', 'Ampliación registrada.');
    }
}
