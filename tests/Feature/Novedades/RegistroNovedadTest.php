<?php

namespace Tests\Feature\Novedades;

use App\Events\NovedadRegistrada;
use App\Models\Barrio;
use App\Models\Novedad;
use App\Models\PuntoMonitoreo;
use App\Models\TipoNovedad;
use App\Models\User;
use App\Services\NovedadService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TipoNovedadSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\TestCase;

/**
 * US-003: registro de novedad con ubicación (Punto de Monitoreo).
 */
class RegistroNovedadTest extends TestCase
{
    use RefreshDatabase;

    private User $supervisor;

    private TipoNovedad $tipo;

    private PuntoMonitoreo $punto;

    private Novedad $apertura;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RoleSeeder::class, TipoNovedadSeeder::class]);
        $this->travelTo(Carbon::parse('2026-09-13 15:00:00'));

        $this->supervisor = User::factory()->create()->assignRole('Supervisor');
        $this->tipo = TipoNovedad::factory()->create(['requiere_ubicacion' => true]);
        $this->punto = PuntoMonitoreo::factory()->create();
        $this->apertura = Novedad::factory()->aperturaDeTurno()->create(['fecha_hora' => '2026-09-13 06:00:00']);
    }

    /**
     * Novedades registradas en el test (sin la Apertura de turno del setUp).
     *
     * @return Builder<Novedad>
     */
    private function registradas(): Builder
    {
        return Novedad::whereKeyNot($this->apertura->id);
    }

    private function cerrarTurno(): void
    {
        Novedad::factory()->create([
            'tipo_novedad_id' => TipoNovedad::interno(TipoNovedad::CIERRE_TURNO),
            'fecha_hora' => '2026-09-13 07:00:00',
        ]);
    }

    /**
     * @param  array<string, mixed>  $cambios
     * @return array<string, mixed>
     */
    private function datosValidos(array $cambios = []): array
    {
        return [
            'tipo_novedad_id' => $this->tipo->id,
            'fecha' => '2026-09-13',
            'hora' => '14:30:00',
            'punto_monitoreo_id' => $this->punto->id,
            // Solo los usa la Apertura de turno; en el resto se descartan.
            'franja' => 'tarde',
            'grupo_guardia' => 3,
            'descripcion' => 'Dos personas forcejean en la esquina.',
            ...$cambios,
        ];
    }

    public function test_el_supervisor_ve_el_formulario_con_tipos_y_puntos(): void
    {
        PuntoMonitoreo::factory()->count(2)->create();

        $this->actingAs($this->supervisor)
            ->get(route('novedades.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Novedades/Create')
                ->where('tipos', fn ($tipos) => collect($tipos)->contains('id', $this->tipo->id))
                ->has('puntos', 3)
                ->has('categorias', 3)
                ->where('turno.id', $this->apertura->id));
    }

    public function test_el_formulario_precarga_el_punto_de_monitoreo_elegido_en_el_mapa(): void
    {
        $this->actingAs($this->supervisor)
            ->get(route('novedades.create', ['punto_monitoreo_id' => $this->punto->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('puntoInicial', $this->punto->id));

        // Un PM inexistente se ignora.
        $this->actingAs($this->supervisor)
            ->get(route('novedades.create', ['punto_monitoreo_id' => 99999]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('puntoInicial', null));
    }

    public function test_solo_el_supervisor_puede_registrar_novedades(): void
    {
        foreach (['Administrativo', 'Administrador de sistema'] as $rol) {
            $usuario = User::factory()->create()->assignRole($rol);

            $this->actingAs($usuario)->get(route('novedades.create'))->assertForbidden();
            $this->actingAs($usuario)->post(route('novedades.store'), $this->datosValidos())->assertForbidden();
        }

        $this->assertSame(0, $this->registradas()->count());
    }

    public function test_un_invitado_es_redirigido_al_login(): void
    {
        $this->post(route('novedades.store'), $this->datosValidos())->assertRedirect(route('login'));
    }

    public function test_registra_la_novedad_con_punto_de_monitoreo_y_autor(): void
    {
        Event::fake([NovedadRegistrada::class]);

        $this->actingAs($this->supervisor)
            ->post(route('novedades.store'), $this->datosValidos())
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('novedades.create'));

        $novedad = $this->registradas()->sole();

        $this->assertSame($this->tipo->id, $novedad->tipo_novedad_id);
        $this->assertSame($this->punto->id, $novedad->punto_monitoreo_id);
        $this->assertSame($this->supervisor->id, $novedad->usuario_id);
        $this->assertSame('2026-09-13 14:30:00', $novedad->fecha_hora->format('Y-m-d H:i:s'));
        // El timestamp del video ya no se carga.
        $this->assertNull($novedad->timestamp_video);
        $this->assertSame('Dos personas forcejean en la esquina.', $novedad->descripcion);
        $this->assertNotNull($novedad->created_at);

        Event::assertDispatched(NovedadRegistrada::class, fn ($e) => $e->novedad->is($novedad));
    }

    public function test_confirma_el_registro_con_el_numero_de_la_novedad(): void
    {
        Event::fake([NovedadRegistrada::class]);

        $respuesta = $this->actingAs($this->supervisor)
            ->post(route('novedades.store'), $this->datosValidos());

        $novedad = $this->registradas()->sole();

        $respuesta->assertSessionHas('success', "Novedad #{$novedad->id} registrada correctamente.")
            ->assertSessionHas('novedadRegistrada', $novedad->id);
    }

    public function test_el_autor_no_se_puede_falsear_desde_el_request(): void
    {
        $otro = User::factory()->create();

        $this->actingAs($this->supervisor)
            ->post(route('novedades.store'), $this->datosValidos(['usuario_id' => $otro->id, 'turno_id' => 999]));

        $novedad = $this->registradas()->sole();
        $this->assertSame($this->supervisor->id, $novedad->usuario_id);
        $this->assertArrayNotHasKey('turno_id', $novedad->getAttributes());
    }

    public function test_valida_los_campos_obligatorios(): void
    {
        $this->actingAs($this->supervisor)
            ->post(route('novedades.store'), [])
            ->assertSessionHasErrors(['tipo_novedad_id', 'fecha', 'hora']);

        $this->assertSame(0, $this->registradas()->count());
    }

    public function test_el_punto_de_monitoreo_debe_existir(): void
    {
        $this->actingAs($this->supervisor)
            ->post(route('novedades.store'), $this->datosValidos(['punto_monitoreo_id' => 99999]))
            ->assertSessionHasErrors(['punto_monitoreo_id' => 'El punto de monitoreo seleccionado no existe.']);

        $this->assertSame(0, $this->registradas()->count());
    }

    public function test_el_tipo_de_novedad_debe_existir(): void
    {
        $this->actingAs($this->supervisor)
            ->post(route('novedades.store'), $this->datosValidos(['tipo_novedad_id' => 99999]))
            ->assertSessionHasErrors('tipo_novedad_id');
    }

    public function test_acepta_horas_sin_segundos_del_input_time(): void
    {
        $this->actingAs($this->supervisor)
            ->post(route('novedades.store'), $this->datosValidos(['hora' => '14:30']))
            ->assertSessionHasNoErrors();

        $this->assertSame('14:30:00', $this->registradas()->sole()->fecha_hora->format('H:i:s'));
    }

    public function test_el_tipo_que_requiere_ubicacion_sin_pm_exige_barrio_y_direccion(): void
    {
        $this->actingAs($this->supervisor)
            ->post(route('novedades.store'), $this->datosValidos(['punto_monitoreo_id' => null]))
            ->assertSessionHasErrors(['barrio_id', 'direccion']);

        $this->actingAs($this->supervisor)
            ->post(route('novedades.store'), $this->datosValidos([
                'punto_monitoreo_id' => null,
                'barrio_id' => Barrio::create(['nombre' => 'Barrio de prueba'])->id,
            ]))
            ->assertSessionHasErrors('direccion');

        $this->assertSame(0, $this->registradas()->count());
    }

    public function test_el_tipo_que_requiere_ubicacion_se_registra_con_barrio_y_direccion_sin_pm(): void
    {
        $this->seed(PermissionSeeder::class);
        $barrio = Barrio::create(['nombre' => 'Centro']);

        $this->actingAs($this->supervisor)
            ->post(route('novedades.store'), $this->datosValidos([
                'punto_monitoreo_id' => null,
                'barrio_id' => $barrio->id,
                'direccion' => '  San Martín 1234 ',
            ]))
            ->assertSessionHasNoErrors();

        $novedad = $this->registradas()->sole();
        $this->assertNull($novedad->punto_monitoreo_id);
        $this->assertNull($novedad->timestamp_video);
        $this->assertSame($barrio->id, $novedad->barrio_id);
        $this->assertSame('San Martín 1234', $novedad->direccion);
        $this->assertSame('San Martín 1234, barrio Centro', $novedad->ubicacion());

        // El detalle la muestra y el listado la usa como ubicación.
        $this->actingAs($this->supervisor)
            ->get(route('novedades.show', $novedad))
            ->assertInertia(fn (Assert $page) => $page
                ->where('novedad.barrio', 'Centro')
                ->where('novedad.direccion', 'San Martín 1234'));
        $this->actingAs($this->supervisor)
            ->get(route('novedades.index', ['barrio_id' => $barrio->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('novedades.total', 1)
                ->where('novedades.data.0.punto', 'San Martín 1234, barrio Centro'));
    }

    public function test_con_pm_se_descarta_el_barrio_y_se_guarda_la_direccion(): void
    {
        $this->actingAs($this->supervisor)
            ->post(route('novedades.store'), $this->datosValidos([
                'barrio_id' => Barrio::create(['nombre' => 'Barrio de prueba'])->id,
                'direccion' => 'San Martín 1234',
            ]))
            ->assertSessionHasNoErrors();

        $novedad = $this->registradas()->sole();
        $this->assertNull($novedad->barrio_id);
        $this->assertSame('San Martín 1234', $novedad->direccion);
        $this->assertStringEndsWith('(San Martín 1234)', $novedad->ubicacion());
    }

    public function test_con_pm_la_direccion_es_opcional_aunque_el_tipo_exija_ubicacion(): void
    {
        $this->actingAs($this->supervisor)
            ->post(route('novedades.store'), $this->datosValidos(['direccion' => '']))
            ->assertSessionHasNoErrors();

        $this->assertNull($this->registradas()->sole()->direccion);
    }

    public function test_tipo_con_ubicacion_opcional_acepta_barrio_y_direccion_opcionales(): void
    {
        $tipo = TipoNovedad::factory()->sinUbicacion()->create();

        $this->actingAs($this->supervisor)
            ->post(route('novedades.store'), $this->datosValidos([
                'tipo_novedad_id' => $tipo->id,
                'punto_monitoreo_id' => null,
                'direccion' => 'Ruta 9 km 560',
            ]))
            ->assertSessionHasNoErrors();

        $this->assertSame('Ruta 9 km 560', $this->registradas()->sole()->direccion);
        $this->assertNull($this->registradas()->sole()->barrio_id);
    }

    public function test_tipo_sin_ubicacion_se_registra_sin_punto_ni_timestamp(): void
    {
        $tipo = TipoNovedad::factory()->sinUbicacion()->create();

        $this->actingAs($this->supervisor)
            ->post(route('novedades.store'), $this->datosValidos([
                'tipo_novedad_id' => $tipo->id,
                'punto_monitoreo_id' => null,
                'timestamp_video' => '10:00:00',
            ]))
            ->assertSessionHasNoErrors();

        $novedad = $this->registradas()->sole();
        $this->assertNull($novedad->punto_monitoreo_id);
        $this->assertNull($novedad->timestamp_video);
    }

    public function test_la_fecha_y_hora_del_hecho_no_pueden_ser_futuras(): void
    {
        $this->actingAs($this->supervisor)
            ->post(route('novedades.store'), $this->datosValidos(['hora' => '15:30:00']))
            ->assertSessionHasErrors('fecha');

        $this->assertSame(0, $this->registradas()->count());
    }

    public function test_la_descripcion_es_obligatoria(): void
    {
        $this->actingAs($this->supervisor)
            ->post(route('novedades.store'), $this->datosValidos(['descripcion' => '']))
            ->assertSessionHasErrors(['descripcion' => 'La descripción no puede estar vacía.']);

        $this->assertSame(0, $this->registradas()->count());
    }

    public function test_sin_turno_abierto_no_se_registran_novedades(): void
    {
        $this->cerrarTurno();

        $this->actingAs($this->supervisor)
            ->post(route('novedades.store'), $this->datosValidos())
            ->assertSessionHasErrors(['tipo_novedad_id' => 'No hay un turno abierto: registrá primero la Apertura de turno.']);

        $this->assertSame(1, $this->registradas()->count());
    }

    public function test_sin_turno_abierto_se_puede_abrir_el_turno(): void
    {
        Event::fake([NovedadRegistrada::class]);
        $this->cerrarTurno();

        $this->actingAs($this->supervisor)
            ->post(route('novedades.store'), $this->datosValidos([
                'tipo_novedad_id' => TipoNovedad::interno(TipoNovedad::APERTURA_TURNO),
                'punto_monitoreo_id' => null,
            ]))
            ->assertSessionHasNoErrors();

        $this->assertSame(2, $this->registradas()->count());
        $apertura = $this->registradas()->latest('id')->first();
        $this->assertSame('tarde', $apertura->franja);
        $this->assertSame(3, $apertura->grupo_guardia);
        $this->assertSame('Tarde · Grupo 3', $apertura->guardia());
    }

    public function test_la_apertura_exige_turno_y_grupo_validos(): void
    {
        $this->cerrarTurno();
        $apertura = TipoNovedad::interno(TipoNovedad::APERTURA_TURNO);

        $this->actingAs($this->supervisor)
            ->post(route('novedades.store'), $this->datosValidos([
                'tipo_novedad_id' => $apertura,
                'franja' => '',
                'grupo_guardia' => '',
            ]))
            ->assertSessionHasErrors(['franja', 'grupo_guardia']);

        $this->actingAs($this->supervisor)
            ->post(route('novedades.store'), $this->datosValidos([
                'tipo_novedad_id' => $apertura,
                'franja' => 'madrugada',
                'grupo_guardia' => 5,
            ]))
            ->assertSessionHasErrors(['franja', 'grupo_guardia']);
    }

    public function test_las_novedades_que_no_abren_turno_no_guardan_turno_ni_grupo(): void
    {
        $this->actingAs($this->supervisor)
            ->post(route('novedades.store'), $this->datosValidos())
            ->assertSessionHasNoErrors();

        $novedad = $this->registradas()->sole();
        $this->assertNull($novedad->franja);
        $this->assertNull($novedad->grupo_guardia);
    }

    public function test_no_se_abre_un_turno_con_otro_abierto(): void
    {
        $this->actingAs($this->supervisor)
            ->post(route('novedades.store'), $this->datosValidos([
                'tipo_novedad_id' => TipoNovedad::interno(TipoNovedad::APERTURA_TURNO),
                'punto_monitoreo_id' => null,
            ]))
            ->assertSessionHasErrors('tipo_novedad_id');

        $this->assertSame(0, $this->registradas()->count());
    }

    public function test_el_hecho_no_puede_ser_anterior_a_la_apertura_del_turno(): void
    {
        $this->actingAs($this->supervisor)
            ->post(route('novedades.store'), $this->datosValidos(['hora' => '05:59:59']))
            ->assertSessionHasErrors('fecha');

        $this->assertSame(0, $this->registradas()->count());
    }

    public function test_las_constancias_no_se_registran_a_mano(): void
    {
        foreach ([TipoNovedad::ERRATA, TipoNovedad::AMPLIACION] as $nombre) {
            $constancia = TipoNovedad::interno($nombre);
            $this->assertNotNull($constancia);

            $this->actingAs($this->supervisor)
                ->get(route('novedades.create'))
                ->assertInertia(fn (Assert $page) => $page->where(
                    'tipos',
                    fn ($tipos) => collect($tipos)->pluck('id')->doesntContain($constancia),
                ));

            $this->actingAs($this->supervisor)
                ->post(route('novedades.store'), $this->datosValidos(['tipo_novedad_id' => $constancia, 'punto_monitoreo_id' => null]))
                ->assertSessionHasErrors('tipo_novedad_id');
        }

        $this->assertSame(0, $this->registradas()->count());
    }

    public function test_apertura_y_cierre_de_turno_se_registran_como_cualquier_novedad(): void
    {
        Event::fake([NovedadRegistrada::class]);

        foreach ([TipoNovedad::CIERRE_TURNO, TipoNovedad::APERTURA_TURNO] as $tipo) {
            $this->actingAs($this->supervisor)
                ->post(route('novedades.store'), $this->datosValidos([
                    'tipo_novedad_id' => TipoNovedad::interno($tipo),
                    'punto_monitoreo_id' => null,
                    'descripcion' => 'Personal presente: Juan y María.',
                ]))
                ->assertSessionHasNoErrors();
        }

        $this->assertSame(2, $this->registradas()->count());
        Event::assertDispatchedTimes(NovedadRegistrada::class, 2);
    }

    public function test_apertura_y_cierre_de_turno_no_llevan_punto_ni_timestamp(): void
    {
        Event::fake([NovedadRegistrada::class]);

        // Aunque lleguen un PM y un timestamp (o un timestamp inválido), se descartan.
        foreach ([TipoNovedad::CIERRE_TURNO, TipoNovedad::APERTURA_TURNO] as $tipo) {
            $this->actingAs($this->supervisor)
                ->post(route('novedades.store'), $this->datosValidos([
                    'tipo_novedad_id' => TipoNovedad::interno($tipo),
                    'timestamp_video' => 'x',
                ]))
                ->assertSessionHasNoErrors();
        }

        $this->assertSame(0, $this->registradas()->where(fn ($q) => $q->whereNotNull('punto_monitoreo_id')->orWhereNotNull('timestamp_video'))->count());

        $this->actingAs($this->supervisor)
            ->get(route('novedades.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('tipos', fn ($tipos) => collect($tipos)->firstWhere('nombre', TipoNovedad::APERTURA_TURNO)['sin_camara'] === true
                    && collect($tipos)->firstWhere('id', $this->tipo->id)['sin_camara'] === false));
    }

    public function test_la_nota_no_lleva_ubicacion_ni_cuenta_en_estadisticas(): void
    {
        Event::fake([NovedadRegistrada::class]);
        $nota = TipoNovedad::find(TipoNovedad::interno(TipoNovedad::NOTA));

        // Aunque lleguen un PM, barrio y dirección, se descartan.
        $this->actingAs($this->supervisor)
            ->post(route('novedades.store'), $this->datosValidos([
                'tipo_novedad_id' => $nota->id,
                'barrio_id' => Barrio::create(['nombre' => 'Centro'])->id,
                'direccion' => 'San Martín 1234',
            ]))
            ->assertSessionHasNoErrors();

        $novedad = $this->registradas()->sole();
        $this->assertNull($novedad->punto_monitoreo_id);
        $this->assertNull($novedad->barrio_id);
        $this->assertNull($novedad->direccion);
        $this->assertTrue($nota->sinCamara());
        $this->assertFalse($nota->es_cuantificable);
        Event::assertDispatched(NovedadRegistrada::class);
    }

    public function test_sin_turno_abierto_no_se_puede_cerrar_de_nuevo(): void
    {
        Novedad::factory()->create([
            'tipo_novedad_id' => TipoNovedad::interno(TipoNovedad::CIERRE_TURNO),
            'fecha_hora' => '2026-09-13 07:00:00',
        ]);

        $this->actingAs($this->supervisor)
            ->post(route('novedades.store'), $this->datosValidos([
                'tipo_novedad_id' => TipoNovedad::interno(TipoNovedad::CIERRE_TURNO),
                'punto_monitoreo_id' => null,
            ]))
            ->assertSessionHasErrors('tipo_novedad_id');
    }

    public function test_la_novedad_registrada_es_inmutable(): void
    {
        $novedad = Novedad::factory()->create();

        $this->expectException(LogicException::class);

        $novedad->update(['descripcion' => 'otra cosa']);
    }

    public function test_la_novedad_registrada_no_se_puede_eliminar(): void
    {
        $novedad = Novedad::factory()->create();

        $this->expectException(LogicException::class);

        $novedad->delete();
    }

    /**
     * Dos Aperturas enviadas a la vez pasan las dos la validación del
     * request: el service vuelve a chequear el turno bajo lock.
     */
    public function test_el_service_no_abre_un_turno_con_otro_abierto_aunque_pase_la_validacion(): void
    {
        try {
            app(NovedadService::class)->registrar([
                'tipo_novedad_id' => TipoNovedad::interno(TipoNovedad::APERTURA_TURNO),
                'fecha' => '2026-09-13',
                'hora' => '08:00:00',
                'descripcion' => 'Personal presente: Ana.',
            ], $this->supervisor);
            $this->fail('Se abrió un segundo turno.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('tipo_novedad_id', $e->errors());
        }

        $this->assertSame(0, $this->registradas()->count());
    }

    public function test_el_service_no_cierra_un_turno_que_no_esta_abierto(): void
    {
        $this->cerrarTurno();

        $this->expectException(ValidationException::class);

        app(NovedadService::class)->registrar([
            'tipo_novedad_id' => TipoNovedad::interno(TipoNovedad::CIERRE_TURNO),
            'fecha' => '2026-09-13',
            'hora' => '08:00:00',
            'descripcion' => 'Sin novedades pendientes.',
        ], $this->supervisor);
    }
}
