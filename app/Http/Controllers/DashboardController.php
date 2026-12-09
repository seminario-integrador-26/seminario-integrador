<?php

namespace App\Http\Controllers;

use App\Models\Parametro;
use App\Services\DashboardService;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Web (Inertia). Controller FINO: la foto de situación la arma DashboardService.
 */
class DashboardController extends Controller
{
    public function __construct(private readonly DashboardService $dashboard) {}

    /**
     * Consola táctica de monitoreo: turno vigente, feed de eventos y cartografía.
     */
    public function index(): Response
    {
        $apertura = $this->dashboard->aperturaVigente();
        $eventos = $this->dashboard->eventosRecientes($apertura);

        return Inertia::render('Dashboard', [
            'turno' => $this->dashboard->turnoVigente($apertura),
            'diasPanel' => Parametro::valor(Parametro::PANEL_DIAS),
            'eventos' => $eventos,
            'conteoPorCategoria' => $this->dashboard->conteoPorCategoria($eventos),
            'puntosMonitoreo' => $this->dashboard->puntosMonitoreo(),
        ]);
    }
}
