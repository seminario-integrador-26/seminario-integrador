<?php

namespace Tests\Feature\Novedades;

use App\Models\Novedad;
use App\Models\PuntoMonitoreo;
use App\Models\TipoNovedad;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * US-010: detalle completo de una novedad (permiso novedades.consultar).
 */
class DetalleNovedadTest extends TestCase
{
    use RefreshDatabase;

    private User $supervisor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RoleSeeder::class, PermissionSeeder::class]);

        $this->supervisor = User::factory()->create(['name' => 'Ana Supervisora'])->assignRole('Supervisor');
    }

    /**
     * @param  array<string, mixed>  $atributos
     */
    private function novedad(array $atributos = []): Novedad
    {
        return Novedad::factory()->create([
            'usuario_id' => $this->supervisor->id,
            ...$atributos,
        ]);
    }

    public function test_muestra_todos_los_datos_de_una_novedad_con_ubicacion(): void
    {
        $tipo = TipoNovedad::factory()->delGrupo('policia')->create(['nombre' => 'Robo / hurto']);
        $punto = PuntoMonitoreo::factory()->delTipo('provincial')->create([
            'codigo' => 'PM-P-010',
            'nombre' => 'Ruta 9 y Av. Sabattini',
        ]);
        $novedad = $this->novedad([
            'tipo_novedad_id' => $tipo->id,
            'punto_monitoreo_id' => $punto->id,
            'fecha_hora' => '2026-10-10 22:15:30',
            'timestamp_video' => '22:15:12',
            'descripcion' => 'Sustracción de un celular.',
        ]);

        $this->actingAs(User::factory()->create()->assignRole('Administrativo'))
            ->get(route('novedades.show', $novedad))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Novedades/Show')
                ->where('novedad.id', $novedad->id)
                ->where('novedad.tipo', 'Robo / hurto')
                ->where('novedad.categoria', 'Policía')
                ->where('novedad.fecha', '10/10/2026')
                ->where('novedad.hora', '22:15:30')
                ->missing('novedad.timestamp_video')
                ->where('novedad.descripcion', 'Sustracción de un celular.')
                ->where('novedad.punto.codigo', 'PM-P-010')
                ->where('novedad.punto.tipo', 'Provincial')
                ->where('novedad.autor', 'Ana Supervisora')
                ->where('novedad.informativo', false)
                ->has('novedad.registrado')
                ->has('novedad.notificaciones', 0));
    }

    public function test_una_novedad_sin_ubicacion_lo_indica(): void
    {
        $informativo = TipoNovedad::factory()->sinUbicacion()->delGrupo('internos')->create([
            'es_cuantificable' => false,
        ]);
        $novedad = $this->novedad(['tipo_novedad_id' => $informativo->id]);

        $this->actingAs($this->supervisor)
            ->get(route('novedades.show', $novedad))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('novedad.punto', null)
                ->where('novedad.informativo', true)
                ->where('novedad.cuantificable', false));
    }

    public function test_un_usuario_sin_permiso_no_ve_el_detalle(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('novedades.show', $this->novedad()))
            ->assertForbidden();
    }

    public function test_una_novedad_inexistente_da_404(): void
    {
        $this->actingAs($this->supervisor)
            ->get(route('novedades.show', 9999))
            ->assertNotFound();
    }

    public function test_la_ruta_de_registro_no_se_confunde_con_el_detalle(): void
    {
        $this->actingAs($this->supervisor)
            ->get(route('novedades.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Novedades/Create'));
    }
}
