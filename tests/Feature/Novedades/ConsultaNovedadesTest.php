<?php

namespace Tests\Feature\Novedades;

use App\Models\Barrio;
use App\Models\Cuadrante;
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
 * CU04: consulta de novedades registradas (permiso novedades.consultar).
 */
class ConsultaNovedadesTest extends TestCase
{
    use RefreshDatabase;

    private User $supervisor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RoleSeeder::class, PermissionSeeder::class]);

        $this->supervisor = User::factory()->create()->assignRole('Supervisor');
    }

    private function usuarioConRol(string $rol): User
    {
        return User::factory()->create()->assignRole($rol);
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

    public function test_el_administrativo_ve_el_listado_de_novedades(): void
    {
        $this->novedad();
        $this->novedad();

        $this->actingAs($this->usuarioConRol('Administrativo'))
            ->get(route('novedades.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Novedades/Index')
                ->has('novedades.data', 2)
                ->has('novedades.data.0', fn (Assert $e) => $e
                    ->hasAll(['id', 'fecha_hora', 'tipo', 'categoria', 'informativo', 'punto', 'descripcion', 'autor', 'notificaciones', 'corregido'])));
    }

    public function test_el_supervisor_tambien_consulta_novedades(): void
    {
        $this->actingAs($this->usuarioConRol('Supervisor'))
            ->get(route('novedades.index'))
            ->assertOk();
    }

    public function test_un_usuario_sin_permiso_no_consulta_el_listado(): void
    {
        // Sin el permiso novedades.consultar (usuario sin rol) -> 403.
        $this->actingAs(User::factory()->create())
            ->get(route('novedades.index'))
            ->assertForbidden();
    }

    public function test_un_invitado_es_redirigido_al_login(): void
    {
        $this->get(route('novedades.index'))->assertRedirect(route('login'));
    }

    public function test_las_novedades_se_listan_del_mas_reciente_al_mas_antiguo(): void
    {
        $viejo = $this->novedad(['fecha_hora' => '2026-09-01 10:00:00']);
        $nuevo = $this->novedad(['fecha_hora' => '2026-09-10 10:00:00']);

        $this->actingAs($this->usuarioConRol('Administrativo'))
            ->get(route('novedades.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('novedades.data.0.id', $nuevo->id)
                ->where('novedades.data.1.id', $viejo->id));
    }

    public function test_filtra_por_tipo_categoria_y_punto(): void
    {
        $robo = TipoNovedad::factory()->delGrupo('policia')->create();
        $ruido = TipoNovedad::factory()->delGrupo('guardia_local')->create();
        $punto = PuntoMonitoreo::factory()->create();

        $conPunto = $this->novedad(['tipo_novedad_id' => $robo->id, 'punto_monitoreo_id' => $punto->id, 'timestamp_video' => '10:00:00']);
        $this->novedad(['tipo_novedad_id' => $robo->id]);
        $this->novedad(['tipo_novedad_id' => $ruido->id]);

        $admin = $this->usuarioConRol('Administrativo');

        $this->actingAs($admin)
            ->get(route('novedades.index', ['tipo_novedad_id' => $robo->id]))
            ->assertInertia(fn (Assert $page) => $page->has('novedades.data', 2));

        $this->actingAs($admin)
            ->get(route('novedades.index', ['categorias' => ['guardia_local']]))
            ->assertInertia(fn (Assert $page) => $page->has('novedades.data', 1));

        $this->actingAs($admin)
            ->get(route('novedades.index', ['punto_monitoreo_id' => $punto->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('novedades.data', 1)
                ->where('novedades.data.0.id', $conPunto->id)
                ->where('filtros.punto_monitoreo_id', (string) $punto->id));
    }

    public function test_filtra_por_rango_de_fechas_incluyendo_el_dia_hasta(): void
    {
        $this->novedad(['fecha_hora' => '2026-09-01 23:59:00']);
        $dentro = $this->novedad(['fecha_hora' => '2026-09-05 08:00:00']);
        $borde = $this->novedad(['fecha_hora' => '2026-09-07 23:30:00']);
        $this->novedad(['fecha_hora' => '2026-09-08 00:00:00']);

        $this->actingAs($this->usuarioConRol('Administrativo'))
            ->get(route('novedades.index', ['desde' => '2026-09-02', 'hasta' => '2026-09-07']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('novedades.data', 2)
                ->where('novedades.data.0.id', $borde->id)
                ->where('novedades.data.1.id', $dentro->id));
    }

    public function test_rechaza_un_rango_de_fechas_invertido(): void
    {
        $this->actingAs($this->usuarioConRol('Administrativo'))
            ->from(route('novedades.index'))
            ->get(route('novedades.index', ['desde' => '2026-09-10', 'hasta' => '2026-09-01']))
            ->assertSessionHasErrors('hasta');
    }

    // --- US-008: filtros combinables --------------------------------------

    /**
     * @return list<int>
     */
    private function idsListados(array $parametros): array
    {
        $ids = [];

        $this->actingAs($this->usuarioConRol('Administrativo'))
            ->get(route('novedades.index', $parametros))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$ids) {
                $ids = collect($page->toArray()['props']['novedades']['data'])->pluck('id')->sort()->values()->all();
            });

        return $ids;
    }

    public function test_filtra_por_varias_categorias_a_la_vez(): void
    {
        $policia = $this->novedad(['tipo_novedad_id' => TipoNovedad::factory()->delGrupo('policia')->create()->id]);
        $oficio = $this->novedad(['tipo_novedad_id' => TipoNovedad::factory()->delGrupo('internos')->create()->id]);
        $this->novedad(['tipo_novedad_id' => TipoNovedad::factory()->delGrupo('guardia_local')->create()->id]);

        $this->assertSame(
            [$policia->id, $oficio->id],
            $this->idsListados(['categorias' => ['policia', 'internos']]),
        );
    }

    public function test_filtra_por_franja_horaria_incluyendo_el_minuto_final(): void
    {
        $this->novedad(['fecha_hora' => '2026-09-10 07:59:59']);
        $adentro = $this->novedad(['fecha_hora' => '2026-09-10 08:00:00']);
        $borde = $this->novedad(['fecha_hora' => '2026-09-11 12:00:45']);
        $this->novedad(['fecha_hora' => '2026-09-11 12:01:00']);

        $this->assertSame(
            [$adentro->id, $borde->id],
            $this->idsListados(['hora_desde' => '08:00', 'hora_hasta' => '12:00']),
        );
    }

    public function test_una_franja_horaria_puede_cruzar_la_medianoche(): void
    {
        $noche = $this->novedad(['fecha_hora' => '2026-09-10 23:30:00']);
        $madrugada = $this->novedad(['fecha_hora' => '2026-09-11 05:10:00']);
        $this->novedad(['fecha_hora' => '2026-09-11 14:00:00']);

        $this->assertSame(
            [$noche->id, $madrugada->id],
            $this->idsListados(['hora_desde' => '22:00', 'hora_hasta' => '06:00']),
        );
    }

    public function test_busca_texto_en_la_descripcion_sin_distinguir_mayusculas(): void
    {
        $moto = $this->novedad(['descripcion' => 'Dos personas en una MOTO sin patente.']);
        $this->novedad(['descripcion' => 'Ruidos molestos en la plaza.']);

        $this->assertSame([$moto->id], $this->idsListados(['texto' => 'moto']));
    }

    public function test_el_texto_buscado_no_se_interpreta_como_comodin(): void
    {
        $this->novedad(['descripcion' => 'Sin porcentaje']);
        $conPorcentaje = $this->novedad(['descripcion' => 'Subió un 50% el tránsito']);

        $this->assertSame([$conPorcentaje->id], $this->idsListados(['texto' => '%']));
    }

    public function test_filtra_por_tipo_de_punto(): void
    {
        $municipal = $this->novedad(['punto_monitoreo_id' => PuntoMonitoreo::factory()->delTipo('municipal')->create()->id]);
        $this->novedad(['punto_monitoreo_id' => PuntoMonitoreo::factory()->delTipo('provincial')->create()->id]);
        $this->novedad();

        $this->assertSame([$municipal->id], $this->idsListados(['tipo_punto' => 'municipal']));
    }

    public function test_filtra_por_barrio_y_cuadrante_del_punto(): void
    {
        $centro = Barrio::create(['nombre' => 'Centro']);
        $norte = Cuadrante::create(['nombre' => 'Norte']);
        $enCentro = $this->novedad(['punto_monitoreo_id' => PuntoMonitoreo::factory()->create(['barrio_id' => $centro->id])->id]);
        $enNorte = $this->novedad(['punto_monitoreo_id' => PuntoMonitoreo::factory()->create(['cuadrante_id' => $norte->id])->id]);
        $this->novedad(['punto_monitoreo_id' => PuntoMonitoreo::factory()->create()->id]);

        $this->assertSame([$enCentro->id], $this->idsListados(['barrio_id' => $centro->id]));
        $this->assertSame([$enNorte->id], $this->idsListados(['cuadrante_id' => $norte->id]));
    }

    // --- US-011: informativos y sin ubicación ---------------------------------

    public function test_filtra_novedades_informativas_y_sin_ubicacion(): void
    {
        $cuantificable = TipoNovedad::factory()->create();
        $informativo = TipoNovedad::factory()->sinUbicacion()->create(['es_cuantificable' => false]);
        $punto = PuntoMonitoreo::factory()->create();

        $conUbicacion = $this->novedad(['tipo_novedad_id' => $cuantificable->id, 'punto_monitoreo_id' => $punto->id]);
        $sinUbicacion = $this->novedad(['tipo_novedad_id' => $cuantificable->id, 'punto_monitoreo_id' => null]);
        $infoSinUbicacion = $this->novedad(['tipo_novedad_id' => $informativo->id, 'punto_monitoreo_id' => null]);
        $infoConUbicacion = $this->novedad(['tipo_novedad_id' => $informativo->id, 'punto_monitoreo_id' => $punto->id]);

        $this->assertSame([$conUbicacion->id, $infoConUbicacion->id], $this->idsListados(['alcance' => 'con_ubicacion']));
        $this->assertSame([$sinUbicacion->id, $infoSinUbicacion->id], $this->idsListados(['alcance' => 'sin_ubicacion']));
        $this->assertSame([$infoSinUbicacion->id, $infoConUbicacion->id], $this->idsListados(['alcance' => 'informativos']));
        $this->assertSame([$conUbicacion->id, $sinUbicacion->id], $this->idsListados(['alcance' => 'sin_informativos']));
        $this->assertCount(4, $this->idsListados([]));
    }

    public function test_rechaza_un_alcance_desconocido(): void
    {
        $this->actingAs($this->usuarioConRol('Administrativo'))
            ->get(route('novedades.index', ['alcance' => 'todo']))
            ->assertSessionHasErrors('alcance');
    }

    public function test_la_tabla_marca_las_novedades_informativas(): void
    {
        $this->novedad(['tipo_novedad_id' => TipoNovedad::factory()->create(['es_cuantificable' => false])->id]);

        $this->actingAs($this->usuarioConRol('Administrativo'))
            ->get(route('novedades.index'))
            ->assertInertia(fn (Assert $page) => $page->where('novedades.data.0.informativo', true));
    }

    public function test_la_exportacion_respeta_el_filtro_de_informativos(): void
    {
        $this->novedad(['tipo_novedad_id' => TipoNovedad::factory()->create()->id]);
        $this->novedad(['tipo_novedad_id' => TipoNovedad::factory()->create(['es_cuantificable' => false])->id]);

        $this->actingAs($this->usuarioConRol('Administrativo'))
            ->get(route('reportes.novedades.planilla', ['formato' => 'xlsx', 'alcance' => 'informativos']))
            ->assertOk()
            ->assertHeader('X-Cantidad-Novedades', '1');
    }

    public function test_los_filtros_se_combinan(): void
    {
        $tipo = TipoNovedad::factory()->delGrupo('policia')->create();
        $buscado = $this->novedad(['tipo_novedad_id' => $tipo->id, 'fecha_hora' => '2026-09-10 09:00:00', 'descripcion' => 'Moto sospechosa']);
        $this->novedad(['tipo_novedad_id' => $tipo->id, 'fecha_hora' => '2026-09-10 20:00:00', 'descripcion' => 'Moto sospechosa']);
        $this->novedad(['tipo_novedad_id' => $tipo->id, 'fecha_hora' => '2026-09-10 09:30:00', 'descripcion' => 'Auto mal estacionado']);

        $this->assertSame([$buscado->id], $this->idsListados([
            'categorias' => ['policia'],
            'hora_desde' => '08:00',
            'hora_hasta' => '10:00',
            'texto' => 'moto',
        ]));
    }

    // --- US-009: orden por columna -------------------------------------------

    public function test_ordena_por_columna_en_ambas_direcciones(): void
    {
        $zeta = $this->novedad(['tipo_novedad_id' => TipoNovedad::factory()->create(['nombre' => 'Zona liberada'])->id]);
        $alfa = $this->novedad(['tipo_novedad_id' => TipoNovedad::factory()->create(['nombre' => 'Accidente'])->id]);

        $admin = $this->usuarioConRol('Administrativo');

        $this->actingAs($admin)
            ->get(route('novedades.index', ['orden' => 'tipo', 'direccion' => 'asc']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('novedades.data.0.id', $alfa->id)
                ->where('novedades.data.1.id', $zeta->id));

        $this->actingAs($admin)
            ->get(route('novedades.index', ['orden' => 'tipo', 'direccion' => 'desc']))
            ->assertInertia(fn (Assert $page) => $page->where('novedades.data.0.id', $zeta->id));

        $this->actingAs($admin)
            ->get(route('novedades.index', ['orden' => 'id', 'direccion' => 'asc']))
            ->assertInertia(fn (Assert $page) => $page->where('novedades.data.0.id', $zeta->id));
    }

    public function test_rechaza_un_orden_desconocido(): void
    {
        $this->actingAs($this->usuarioConRol('Administrativo'))
            ->from(route('novedades.index'))
            ->get(route('novedades.index', ['orden' => 'password']))
            ->assertSessionHasErrors('orden');
    }

    // --- Alcance: todos ven el libro completo (2026-10-23) ------------------

    public function test_todos_los_roles_ven_las_novedades_de_cualquier_supervisor(): void
    {
        $this->novedad();
        $otro = $this->usuarioConRol('Supervisor');
        $this->novedad(['usuario_id' => $otro->id]);

        foreach (['Supervisor', 'Administrativo', 'Administrador de sistema'] as $rol) {
            $this->actingAs($this->usuarioConRol($rol))
                ->get(route('novedades.index'))
                ->assertInertia(fn (Assert $page) => $page
                    ->has('novedades.data', 2)
                    ->missing('alcanceTurno'));
        }
    }

    public function test_el_supervisor_abre_el_detalle_de_una_novedad_ajena(): void
    {
        $ajeno = $this->novedad(['usuario_id' => $this->usuarioConRol('Supervisor')->id]);

        $this->actingAs($this->supervisor)
            ->get(route('novedades.show', $ajeno))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('puedeCorregir', true));
    }
}
