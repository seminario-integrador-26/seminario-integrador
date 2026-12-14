<?php

namespace Tests\Feature\Dashboard;

use App\Models\Novedad;
use App\Models\Parametro;
use App\Models\PuntoMonitoreo;
use App\Models\TipoNovedad;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TipoNovedadSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Consola táctica (Dashboard): turno vigente, feed de novedades y cartografía.
 * El turno vigente es la última Apertura de turno sin Cierre posterior.
 */
class ConsolaTacticaTest extends TestCase
{
    use RefreshDatabase;

    private User $supervisor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RoleSeeder::class, PermissionSeeder::class, TipoNovedadSeeder::class]);
        $this->travelTo(Carbon::parse('2026-10-23 12:00:00'));

        $this->supervisor = User::factory()->create()->assignRole('Supervisor');
    }

    /**
     * @param  array<string, mixed>  $atributos
     */
    private function novedad(string $fechaHora, array $atributos = []): Novedad
    {
        return Novedad::factory()->create([
            'usuario_id' => $this->supervisor->id,
            'fecha_hora' => $fechaHora,
            ...$atributos,
        ]);
    }

    private function interno(string $tipo, string $fechaHora): Novedad
    {
        return $this->novedad($fechaHora, ['tipo_novedad_id' => TipoNovedad::interno($tipo)]);
    }

    public function test_el_invitado_no_accede_al_panel(): void
    {
        $this->get(route('dashboard'))->assertRedirect(route('login'));
    }

    public function test_el_panel_muestra_la_apertura_vigente(): void
    {
        $apertura = $this->novedad('2026-10-23 06:00:00', [
            'tipo_novedad_id' => TipoNovedad::interno(TipoNovedad::APERTURA_TURNO),
            'franja' => 'manana',
            'grupo_guardia' => 2,
        ]);

        $this->actingAs($this->supervisor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('turno.id', $apertura->id)
                ->where('turno.franja', 'Mañana')
                ->where('turno.grupo_guardia', 2)
                ->where('turno.hora_inicio', '06:00')
                ->where('turno.supervisor', $this->supervisor->name)
                ->where('turno.transcurrido', '06h 00m')
            );
    }

    public function test_con_un_cierre_posterior_no_hay_turno_vigente(): void
    {
        $this->interno(TipoNovedad::APERTURA_TURNO, '2026-10-23 06:00:00');
        $this->interno(TipoNovedad::CIERRE_TURNO, '2026-10-23 11:00:00');

        $this->actingAs($this->supervisor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('turno', null));
    }

    /**
     * El Panel muestra todo el libro de guardia reciente (últimos 14 días por
     * defecto), no solo el turno vigente; `en_turno` marca las del turno.
     */
    public function test_el_feed_trae_las_novedades_de_los_ultimos_dias_y_no_solo_del_turno(): void
    {
        $this->novedad('2026-10-08 23:00:00'); // fuera de la ventana de 14 días
        $this->interno(TipoNovedad::APERTURA_TURNO, '2026-10-22 22:00:00');
        $deOtroTurno = $this->novedad('2026-10-23 01:00:00');
        $this->interno(TipoNovedad::CIERRE_TURNO, '2026-10-23 05:59:00');

        $apertura = $this->interno(TipoNovedad::APERTURA_TURNO, '2026-10-23 06:00:00');
        $delTurno = $this->novedad('2026-10-23 08:00:00');

        $this->actingAs($this->supervisor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('diasPanel', 14)
                ->has('novedades', 5)
                ->where('novedades.0.id', $delTurno->id)
                ->where('novedades.0.en_turno', true)
                ->where('novedades.1.id', $apertura->id)
                ->where('novedades.1.en_turno', true)
                ->where('novedades.3.id', $deOtroTurno->id)
                ->where('novedades.3.en_turno', false)
                ->missing('novedades.0.turno_id')
            );
    }

    public function test_la_ventana_del_panel_es_configurable(): void
    {
        Parametro::create(['clave' => Parametro::PANEL_DIAS, 'valor' => 1]);
        $this->novedad('2026-10-21 23:00:00');
        $this->novedad('2026-10-22 09:00:00');

        $this->actingAs($this->supervisor)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('diasPanel', 1)->has('novedades', 1));
    }

    public function test_sin_turno_vigente_el_feed_trae_las_ultimas_novedades(): void
    {
        $this->novedad('2026-10-23 08:00:00');
        $this->novedad('2026-10-23 09:00:00');

        $this->actingAs($this->supervisor)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('turno', null)
                ->has('novedades', 2)
                ->where('novedades.0.en_turno', false));
    }

    /**
     * RN-04: los tipos no cuantificables no entran en estadísticas.
     */
    public function test_los_no_cuantificables_quedan_fuera_del_conteo(): void
    {
        $this->interno(TipoNovedad::APERTURA_TURNO, '2026-10-23 06:00:00');

        $cuantificable = TipoNovedad::factory()->delGrupo('policia')->create(['es_cuantificable' => true]);
        $this->novedad('2026-10-23 08:00:00', ['tipo_novedad_id' => $cuantificable->id]);
        $this->interno('Nota', '2026-10-23 09:00:00');

        $this->actingAs($this->supervisor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('novedades', 3)
                ->where('conteoPorCategoria.Policía', 1)
                ->where('conteoPorCategoria.Internos', 0)
            );
    }

    public function test_el_panel_expone_los_puntos_de_monitoreo_para_el_mapa(): void
    {
        PuntoMonitoreo::factory()->delTipo('municipal')->create();
        PuntoMonitoreo::factory()->count(2)->delTipo('provincial')->create();

        $this->actingAs($this->supervisor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('puntosMonitoreo', 3)
                ->missing('resumenPuntos')
            );
    }
}
