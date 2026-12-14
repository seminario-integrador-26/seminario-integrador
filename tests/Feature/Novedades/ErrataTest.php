<?php

namespace Tests\Feature\Novedades;

use App\Events\NovedadRegistrada;
use App\Models\AuditoriaAcceso;
use App\Models\Novedad;
use App\Models\PuntoMonitoreo;
use App\Models\TipoNovedad;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TipoNovedadSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\TestCase;

/**
 * Regla de negocio 1: las novedades se corrigen por fe de errata, que registra
 * solo el motivo; los datos de la novedad quedan bloqueados.
 */
class ErrataTest extends TestCase
{
    use RefreshDatabase;

    private User $supervisor;

    private TipoNovedad $robo;

    private PuntoMonitoreo $plaza;

    private Novedad $novedad;

    private Novedad $apertura;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RoleSeeder::class, PermissionSeeder::class, TipoNovedadSeeder::class]);
        $this->travelTo(Carbon::parse('2026-10-15 15:00:00'));

        $this->supervisor = User::factory()->create(['name' => 'Ana Supervisora'])->assignRole('Supervisor');
        $this->robo = TipoNovedad::factory()->create(['nombre' => 'Robo', 'requiere_ubicacion' => true]);
        $this->plaza = PuntoMonitoreo::factory()->create(['codigo' => 'PM-M-001', 'nombre' => 'Plaza']);

        $this->apertura = Novedad::factory()->aperturaDeTurno()->create(['fecha_hora' => '2026-10-15 06:00:00']);
        $this->novedad = Novedad::factory()->create([
            'tipo_novedad_id' => $this->robo->id,
            'punto_monitoreo_id' => $this->plaza->id,
            'usuario_id' => $this->supervisor->id,
            'fecha_hora' => '2026-10-15 10:00:00',
            'timestamp_video' => '09:59:30',
            'descripcion' => 'Arrebato de celular.',
        ]);
    }

    private const MOTIVO = 'Se cargó mal el PM: fue en la Terminal (PM-M-002).';

    public function test_el_formulario_muestra_los_datos_vigentes(): void
    {
        $this->actingAs($this->supervisor)
            ->get(route('erratas.create', $this->novedad))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Errata/Create')
                ->where('novedad.hora', '10:00:00')
                ->where('novedad.punto_monitoreo_id', $this->plaza->id)
                ->where('novedad.descripcion', 'Arrebato de celular.'));
    }

    public function test_registra_solo_el_motivo_sin_tocar_la_novedad(): void
    {
        $this->actingAs($this->supervisor)
            ->post(route('erratas.store', $this->novedad), ['motivo' => self::MOTIVO])
            ->assertRedirect(route('novedades.show', $this->novedad))
            ->assertSessionHas('success');

        // La errata es una novedad de tipo Errata que refiere a la corregida.
        $errata = $this->novedad->erratas()->sole();
        $this->assertSame(TipoNovedad::interno(TipoNovedad::ERRATA), $errata->tipo_novedad_id);
        $this->assertSame($this->novedad->id, $errata->novedad_referida_id);
        $this->assertSame($this->novedad->id, $errata->referido->id);
        $this->assertSame($this->supervisor->id, $errata->usuario_id);
        $this->assertSame(self::MOTIVO, $errata->textoSinReferencia());
        $this->assertNull($errata->campo_corregido);
        $this->assertNull($errata->valor_anterior);
        $this->assertNull($errata->valor_nuevo);

        // La novedad no cambia, ni el original ni los valores vigentes.
        $this->assertSame($this->plaza->id, $this->novedad->fresh()->punto_monitoreo_id);
        $this->assertSame($this->plaza->id, Novedad::vigentes()->find($this->novedad->id)->punto_monitoreo_id);

        $this->assertDatabaseHas('auditoria_accesos', [
            'accion' => AuditoriaAcceso::ACCION_ERRATA,
            'user_id' => $this->supervisor->id,
        ]);
    }

    public function test_los_datos_de_la_novedad_quedan_bloqueados(): void
    {
        $otroPunto = PuntoMonitoreo::factory()->create();

        $this->actingAs($this->supervisor)
            ->post(route('erratas.store', $this->novedad), [
                'motivo' => self::MOTIVO,
                'punto_monitoreo_id' => $otroPunto->id,
                'descripcion' => 'Otra cosa',
            ])
            ->assertSessionHasNoErrors();

        $this->assertNull($this->novedad->erratas()->sole()->campo_corregido);
        $this->assertSame('Arrebato de celular.', Novedad::vigentes()->find($this->novedad->id)->descripcion);
    }

    public function test_el_detalle_muestra_el_motivo_en_el_historial(): void
    {
        $this->actingAs($this->supervisor)
            ->post(route('erratas.store', $this->novedad), ['motivo' => self::MOTIVO]);

        $this->actingAs($this->supervisor)
            ->get(route('novedades.show', $this->novedad))
            ->assertInertia(fn (Assert $page) => $page
                ->where('novedad.descripcion', 'Arrebato de celular.')
                ->has('novedad.erratas', 1)
                ->where('novedad.erratas.0.campo', null)
                ->where('novedad.erratas.0.motivo', self::MOTIVO)
                ->where('novedad.erratas.0.autor', 'Ana Supervisora')
                ->where('puedeCorregir', true));

        $this->actingAs($this->supervisor)
            ->get(route('novedades.index', ['tipo_novedad_id' => $this->robo->id]))
            ->assertInertia(fn (Assert $page) => $page->where('novedades.data.0.corregido', true));
    }

    public function test_el_historial_muestra_las_erratas_anteriores_con_valores(): void
    {
        $otroPunto = PuntoMonitoreo::factory()->create(['codigo' => 'PM-M-002', 'nombre' => 'Terminal']);
        Novedad::factory()->errataSobre($this->novedad, 'Errata anterior al cambio.', [
            'campo_corregido' => 'punto_monitoreo_id',
            'valor_anterior' => (string) $this->plaza->id,
            'valor_nuevo' => (string) $otroPunto->id,
        ])->create(['usuario_id' => $this->supervisor->id]);

        $this->actingAs($this->supervisor)
            ->get(route('novedades.show', $this->novedad))
            ->assertInertia(fn (Assert $page) => $page
                ->where('novedad.erratas.0.campo', 'Punto de monitoreo')
                ->where('novedad.erratas.0.anterior', 'PM-M-001 — Plaza')
                ->where('novedad.erratas.0.nuevo', 'PM-M-002 — Terminal')
                ->where('novedad.punto.codigo', 'PM-M-002'));
    }

    public function test_el_motivo_es_obligatorio(): void
    {
        $this->actingAs($this->supervisor)
            ->post(route('erratas.store', $this->novedad), ['motivo' => ''])
            ->assertSessionHasErrors('motivo');

        $this->actingAs($this->supervisor)
            ->post(route('erratas.store', $this->novedad), ['motivo' => 'mal'])
            ->assertSessionHasErrors('motivo'); // mínimo 5 caracteres

        $this->assertSame(0, $this->novedad->erratas()->count());
        $this->assertSame(1, Novedad::whereKeyNot($this->apertura->id)->count());
    }

    public function test_solo_el_supervisor_puede_corregir(): void
    {
        foreach (['Administrativo', 'Administrador de sistema'] as $rol) {
            $usuario = User::factory()->create()->assignRole($rol);

            $this->actingAs($usuario)
                ->get(route('erratas.create', $this->novedad))
                ->assertForbidden();

            $this->actingAs($usuario)
                ->post(route('erratas.store', $this->novedad), ['motivo' => self::MOTIVO])
                ->assertForbidden();
        }

        $this->assertSame(0, $this->novedad->erratas()->count());
    }

    public function test_otro_supervisor_corrige_una_novedad_y_queda_auditado(): void
    {
        $otroSupervisor = User::factory()->create()->assignRole('Supervisor');

        $this->actingAs($otroSupervisor)
            ->get(route('erratas.create', $this->novedad))
            ->assertOk();

        $this->actingAs($otroSupervisor)
            ->post(route('erratas.store', $this->novedad), ['motivo' => self::MOTIVO])
            ->assertRedirect(route('novedades.show', $this->novedad));

        $this->assertDatabaseHas('novedades', [
            'tipo_novedad_id' => TipoNovedad::interno(TipoNovedad::ERRATA),
            'novedad_referida_id' => $this->novedad->id,
            'usuario_id' => $otroSupervisor->id,
        ]);

        $auditoria = AuditoriaAcceso::where('accion', AuditoriaAcceso::ACCION_ERRATA)->latest('id')->firstOrFail();
        $this->assertSame($otroSupervisor->id, $auditoria->user_id);
        $this->assertStringContainsString('cargada por Ana Supervisora', $auditoria->descripcion);

        $this->actingAs($otroSupervisor)
            ->get(route('novedades.show', $this->novedad))
            ->assertOk();
    }

    public function test_otro_supervisor_ve_la_novedad_en_el_listado(): void
    {
        $otroSupervisor = User::factory()->create()->assignRole('Supervisor');

        $this->actingAs($otroSupervisor)
            ->get(route('novedades.index'))
            ->assertOk()
            // La novedad y la Apertura de turno.
            ->assertInertia(fn (Assert $page) => $page->where('novedades.total', 2));
    }

    // --- Constancia en el libro de guardia (novedad interna Errata) ----------

    public function test_la_fe_de_errata_deja_una_constancia_en_el_libro_y_se_notifica(): void
    {
        Event::fake([NovedadRegistrada::class]);

        $this->actingAs($this->supervisor)
            ->post(route('erratas.store', $this->novedad), ['motivo' => self::MOTIVO])
            ->assertRedirect(route('novedades.show', $this->novedad));

        $constancia = Novedad::where('tipo_novedad_id', TipoNovedad::interno(TipoNovedad::ERRATA))->sole();
        $this->assertSame($this->supervisor->id, $constancia->usuario_id);
        $this->assertNull($constancia->punto_monitoreo_id);
        $this->assertSame('2026-10-15 15:00:00', $constancia->fecha_hora->format('Y-m-d H:i:s'));
        $this->assertSame(
            sprintf('Errata sobre AT-2026-%04d: %s', $this->novedad->id, self::MOTIVO),
            $constancia->descripcion,
        );

        Event::assertDispatched(NovedadRegistrada::class, fn ($e) => $e->novedad->is($constancia));
    }

    public function test_a_una_constancia_tambien_se_le_hace_errata(): void
    {
        // Una errata con el motivo mal escrito se corrige con otra errata.
        $this->actingAs($this->supervisor)
            ->post(route('erratas.store', $this->novedad), ['motivo' => self::MOTIVO]);
        $constancia = Novedad::where('tipo_novedad_id', TipoNovedad::interno(TipoNovedad::ERRATA))->sole();

        $this->actingAs($this->supervisor)
            ->get(route('novedades.show', $constancia))
            ->assertInertia(fn (Assert $page) => $page
                ->where('puedeCorregir', true)
                ->where('puedeAmpliar', false));
        // El formulario muestra el tipo de la constancia (bloqueado).
        $this->actingAs($this->supervisor)
            ->get(route('erratas.create', $constancia))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where(
                'tipos',
                fn ($tipos) => collect($tipos)->pluck('id')->contains($constancia->tipo_novedad_id),
            ));

        $motivo = 'El PM correcto es PM-M-003, no PM-M-002.';
        $this->actingAs($this->supervisor)
            ->post(route('erratas.store', $constancia), ['motivo' => $motivo])
            ->assertRedirect(route('novedades.show', $constancia));

        $this->assertSame($constancia->id, Novedad::latest('id')->value('novedad_referida_id'));
        $this->assertSame(
            sprintf('Errata sobre AT-2026-%04d: %s', $constancia->id, $motivo),
            Novedad::where('tipo_novedad_id', TipoNovedad::interno(TipoNovedad::ERRATA))->latest('id')->value('descripcion'),
        );
    }

    public function test_la_errata_es_inmutable(): void
    {
        $errata = Novedad::factory()->errataSobre($this->novedad, 'prueba')
            ->create(['usuario_id' => $this->supervisor->id]);

        $this->expectException(LogicException::class);
        $errata->update(['descripcion' => 'otro']);
    }
}
