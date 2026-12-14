<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreErrataRequest;
use App\Models\AuditoriaAcceso;
use App\Models\Novedad;
use App\Services\Auth\AuditoriaAccesoService;
use App\Services\ErrataService;
use App\Services\NovedadService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Web (Inertia). Alta de "fe de errata" sobre un Novedad (Supervisor,
 * erratas.crear). Controller fino: la lógica vive en ErrataService.
 *
 * Decisión del equipo (2026-10-15): el Supervisor corrige novedades de
 * cualquier turno, incluso de otros supervisores (auditado).
 */
class ErrataController extends Controller
{
    public function __construct(
        private readonly ErrataService $erratas,
        private readonly NovedadService $novedades,
        private readonly AuditoriaAccesoService $auditoria,
    ) {}

    public function create(Request $request, Novedad $novedad): Response
    {
        abort_unless($this->novedades->puedeCorregir($request->user()), 403);

        return Inertia::render('Errata/Create', $this->novedades->formularioSobre($novedad));
    }

    public function store(StoreErrataRequest $request, Novedad $novedad): RedirectResponse
    {
        abort_unless($this->novedades->puedeCorregir($request->user()), 403);

        try {
            $this->erratas->corregir($novedad, $request->validated('motivo'), $request->user());
        } catch (DomainException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        $this->auditoria->registrarAccion(
            AuditoriaAcceso::ACCION_ERRATA,
            $request->user(),
            // Autor de la novedad: deja a la vista correcciones sobre novedades
            // de otros supervisores.
            "Fe de errata sobre la novedad #{$novedad->id}; cargada por {$novedad->usuario->name}.",
        );

        return redirect()->route('novedades.show', $novedad)
            ->with('success', 'Fe de errata registrada.');
    }
}
