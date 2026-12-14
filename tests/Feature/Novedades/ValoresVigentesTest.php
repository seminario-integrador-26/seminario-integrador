<?php

namespace Tests\Feature\Novedades;

use App\Models\Novedad;
use App\Models\PuntoMonitoreo;
use App\Models\TipoNovedad;
use App\Models\User;
use App\Services\EstadisticaService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TipoNovedadSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Decisión del equipo (2026-10-15): estadísticas, análisis, mapa, Excel, API
 * y la consulta de novedades usan los valores CORREGIDOS por fe de errata
 * (vista novedades_vigentes); el original en `novedades` no cambia.
 */
class ValoresVigentesTest extends TestCase
{
    use RefreshDatabase;

    private User $administrativo;

    private TipoNovedad $robo;

    private TipoNovedad $ruidos;

    private PuntoMonitoreo $plaza;

    private PuntoMonitoreo $ruta;

    private Novedad $novedad;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RoleSeeder::class, PermissionSeeder::class, TipoNovedadSeeder::class]);
        $this->travelTo(Carbon::parse('2026-10-20 12:00:00'));

        $this->administrativo = User::factory()->create()->assignRole('Administrativo');
        $this->robo = TipoNovedad::factory()->delGrupo('policia')->create(['nombre' => 'Robo']);
        $this->ruidos = TipoNovedad::factory()->delGrupo('guardia_local')->create(['nombre' => 'Ruidos']);
        $this->plaza = PuntoMonitoreo::factory()->delTipo('municipal')->create(['codigo' => 'PM-M-001']);
        $this->ruta = PuntoMonitoreo::factory()->delTipo('provincial')->create(['codigo' => 'PM-P-001']);

        // Se cargó como Robo en la Plaza el 30/09; en realidad fue Ruidos en
        // la Ruta el 02/10.
        $this->novedad = Novedad::factory()->create([
            'tipo_novedad_id' => $this->robo->id,
            'punto_monitoreo_id' => $this->plaza->id,
            'fecha_hora' => '2026-09-30 23:00:00',
            'timestamp_video' => '22:59:00',
            'descripcion' => 'Original',
        ]);

        // Erratas anteriores a 2026-10-23 (con campo y valores): siguen
        // aplicando en los valores vigentes.
        $supervisor = User::factory()->create()->assignRole('Supervisor');
        foreach ([
            'tipo_novedad_id' => [$this->robo->id, $this->ruidos->id],
            'fecha_hora' => ['2026-09-30 23:00:00', '2026-10-02 01:00:00'],
            'punto_monitoreo_id' => [$this->plaza->id, $this->ruta->id],
            'timestamp_video' => ['22:59:00', '00:59:00'],
            'descripcion' => ['Original', 'Corregida'],
        ] as $campo => [$anterior, $nuevo]) {
            Novedad::factory()->errataSobre($this->novedad, 'Se cargó mal en la guardia.', [
                'campo_corregido' => $campo,
                'valor_anterior' => (string) $anterior,
                'valor_nuevo' => (string) $nuevo,
            ])->create(['usuario_id' => $supervisor->id]);
        }

        // Una errata de solo motivo no cambia nada.
        Novedad::factory()->errataSobre($this->novedad, 'Nota posterior.')
            ->create(['usuario_id' => $supervisor->id]);
    }

    public function test_el_original_no_cambia(): void
    {
        $original = Novedad::find($this->novedad->id);

        $this->assertSame($this->robo->id, $original->tipo_novedad_id);
        $this->assertSame('2026-09-30 23:00:00', $original->fecha_hora->format('Y-m-d H:i:s'));
        $this->assertSame('Original', $original->descripcion);
    }

    public function test_las_estadisticas_cuentan_el_valor_corregido(): void
    {
        $setiembre = app(EstadisticaService::class)->mensual(2026, 9);
        $octubre = app(EstadisticaService::class)->mensual(2026, 10);

        $this->assertSame(0, $setiembre['total']);
        $this->assertSame(1, $octubre['total']);
        $this->assertSame([['nombre' => 'Ruidos', 'categoria' => 'Guardia Local', 'cantidad' => 1]], $octubre['por_tipo']);
    }

    public function test_el_mapa_ubica_la_novedad_en_el_pm_corregido(): void
    {
        $this->actingAs($this->administrativo)
            ->get(route('mapa.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('densidad.total', 1)
                ->where('densidad.puntos.0.codigo', 'PM-P-001'));
    }

    public function test_la_consulta_lista_y_filtra_por_el_valor_corregido(): void
    {
        $this->actingAs($this->administrativo)
            ->get(route('novedades.index', ['tipo_novedad_id' => $this->ruidos->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('novedades.data', 1)
                ->where('novedades.data.0.tipo', 'Ruidos')
                ->where('novedades.data.0.descripcion', 'Corregida')
                ->where('novedades.data.0.corregido', true));

        $this->actingAs($this->administrativo)
            ->get(route('novedades.index', ['tipo_novedad_id' => $this->robo->id]))
            ->assertInertia(fn (Assert $page) => $page->has('novedades.data', 0));
    }

    public function test_el_excel_exporta_el_valor_corregido(): void
    {
        $this->actingAs($this->administrativo)
            // Hasta el 19/10: las erratas son novedades del 20/10 y quedan afuera.
            ->get(route('reportes.novedades.planilla', ['formato' => 'xlsx', 'desde' => '2026-10-01', 'hasta' => '2026-10-19']))
            ->assertOk()
            ->assertHeader('X-Cantidad-Novedades', '1');
    }

    public function test_la_api_publica_devuelve_el_valor_corregido(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['datos-abiertos:leer']);

        $this->getJson('/api/v1/novedades')
            ->assertOk()
            ->assertJsonPath('data.0.fecha', '2026-10-02')
            ->assertJsonPath('data.0.tipo', 'Ruidos')
            ->assertJsonPath('data.0.punto_monitoreo.codigo', 'PM-P-001')
            ->assertJsonPath('data.0.corregido', true);

        $this->getJson("/api/v1/novedades/{$this->novedad->id}")
            ->assertOk()
            ->assertJsonPath('data.tipo', 'Ruidos');
    }
}
