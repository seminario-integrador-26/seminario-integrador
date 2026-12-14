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
 * Ampliación: suma información posterior a una novedad sin tocarla (regla de
 * negocio 1) y deja constancia en el libro de guardia, como la fe de errata.
 */
class AmpliacionTest extends TestCase
{
    use RefreshDatabase;

    private const DETALLE = 'La persona fue aprehendida por el móvil 12 en Bv. España y Santa Fe.';

    private User $supervisor;

    private Novedad $novedad;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RoleSeeder::class, PermissionSeeder::class, TipoNovedadSeeder::class]);
        $this->travelTo(Carbon::parse('2026-11-11 15:00:00'));

        $this->supervisor = User::factory()->create(['name' => 'Ana Supervisora'])->assignRole('Supervisor');
        $robo = TipoNovedad::factory()->create(['nombre' => 'Robo', 'requiere_ubicacion' => true]);
        $plaza = PuntoMonitoreo::factory()->create(['codigo' => 'PM-M-001', 'nombre' => 'Plaza']);

        Novedad::factory()->aperturaDeTurno()->create(['fecha_hora' => '2026-11-11 06:00:00']);
        $this->novedad = Novedad::factory()->create([
            'tipo_novedad_id' => $robo->id,
            'punto_monitoreo_id' => $plaza->id,
            'usuario_id' => $this->supervisor->id,
            'fecha_hora' => '2026-11-11 10:00:00',
            'descripcion' => 'Arrebato de celular.',
        ]);
    }

    public function test_el_formulario_muestra_la_novedad_bloqueada(): void
    {
        $this->actingAs($this->supervisor)
            ->get(route('ampliaciones.create', $this->novedad))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Ampliacion/Create')
                ->where('novedad.hora', '10:00:00')
                ->where('novedad.descripcion', 'Arrebato de celular.'));
    }

    public function test_registra_la_ampliacion_sin_tocar_la_novedad(): void
    {
        $this->actingAs($this->supervisor)
            ->post(route('ampliaciones.store', $this->novedad), ['detalle' => self::DETALLE, 'descripcion' => 'Otra cosa'])
            ->assertRedirect(route('novedades.show', $this->novedad))
            ->assertSessionHas('success');

        // La ampliación es una novedad de tipo Ampliación que refiere a la ampliada.
        $ampliacion = $this->novedad->ampliaciones()->sole();
        $this->assertSame(TipoNovedad::interno(TipoNovedad::AMPLIACION), $ampliacion->tipo_novedad_id);
        $this->assertSame($this->novedad->id, $ampliacion->novedad_referida_id);
        $this->assertSame($this->supervisor->id, $ampliacion->usuario_id);
        $this->assertSame(self::DETALLE, $ampliacion->textoSinReferencia());

        $this->assertSame('Arrebato de celular.', $this->novedad->fresh()->descripcion);
        $this->assertSame('Arrebato de celular.', Novedad::vigentes()->find($this->novedad->id)->descripcion);
        $this->assertSame(0, $this->novedad->erratas()->count());

        $this->assertDatabaseHas('auditoria_accesos', [
            'accion' => AuditoriaAcceso::ACCION_AMPLIACION,
            'user_id' => $this->supervisor->id,
        ]);
    }

    public function test_deja_una_constancia_en_el_libro_y_se_notifica(): void
    {
        Event::fake([NovedadRegistrada::class]);

        $this->actingAs($this->supervisor)
            ->post(route('ampliaciones.store', $this->novedad), ['detalle' => self::DETALLE]);

        $constancia = Novedad::where('tipo_novedad_id', TipoNovedad::interno(TipoNovedad::AMPLIACION))->sole();
        $this->assertSame($this->supervisor->id, $constancia->usuario_id);
        $this->assertNull($constancia->punto_monitoreo_id);
        $this->assertSame('2026-11-11 15:00:00', $constancia->fecha_hora->format('Y-m-d H:i:s'));
        $this->assertSame(
            sprintf('Ampliación sobre AT-2026-%04d: %s', $this->novedad->id, self::DETALLE),
            $constancia->descripcion,
        );

        Event::assertDispatched(NovedadRegistrada::class, fn ($e) => $e->novedad->is($constancia));
    }

    public function test_el_detalle_muestra_las_ampliaciones(): void
    {
        $this->actingAs($this->supervisor)
            ->post(route('ampliaciones.store', $this->novedad), ['detalle' => self::DETALLE]);

        $this->actingAs($this->supervisor)
            ->get(route('novedades.show', $this->novedad))
            ->assertInertia(fn (Assert $page) => $page
                ->has('novedad.ampliaciones', 1)
                ->where('novedad.ampliaciones.0.detalle', self::DETALLE)
                ->where('novedad.ampliaciones.0.autor', 'Ana Supervisora')
                ->where('puedeAmpliar', true));
    }

    public function test_el_detalle_es_obligatorio(): void
    {
        foreach (['', 'algo'] as $detalle) {
            $this->actingAs($this->supervisor)
                ->post(route('ampliaciones.store', $this->novedad), ['detalle' => $detalle])
                ->assertSessionHasErrors('detalle');
        }

        $this->assertSame(0, Novedad::whereNotNull('novedad_referida_id')->count());
    }

    public function test_solo_el_supervisor_puede_ampliar(): void
    {
        foreach (['Administrativo', 'Administrador de sistema'] as $rol) {
            $usuario = User::factory()->create()->assignRole($rol);

            $this->actingAs($usuario)->get(route('ampliaciones.create', $this->novedad))->assertForbidden();
            $this->actingAs($usuario)
                ->post(route('ampliaciones.store', $this->novedad), ['detalle' => self::DETALLE])
                ->assertForbidden();
            $this->actingAs($usuario)
                ->get(route('novedades.show', $this->novedad))
                ->assertInertia(fn (Assert $page) => $page->where('puedeAmpliar', false));
        }

        $this->assertSame(0, Novedad::whereNotNull('novedad_referida_id')->count());
    }

    public function test_sin_turno_abierto_no_se_amplia(): void
    {
        Novedad::factory()->create([
            'tipo_novedad_id' => TipoNovedad::interno(TipoNovedad::CIERRE_TURNO),
            'usuario_id' => $this->supervisor->id,
            'fecha_hora' => '2026-11-11 14:00:00',
        ]);

        $this->actingAs($this->supervisor)
            ->post(route('ampliaciones.store', $this->novedad), ['detalle' => self::DETALLE])
            ->assertSessionHas('error');

        $this->assertSame(0, Novedad::whereNotNull('novedad_referida_id')->count());
    }

    public function test_a_una_constancia_no_se_le_hace_ampliacion(): void
    {
        $constancia = Novedad::factory()->create([
            'tipo_novedad_id' => TipoNovedad::interno(TipoNovedad::AMPLIACION),
            'usuario_id' => $this->supervisor->id,
        ]);

        $this->actingAs($this->supervisor)->get(route('ampliaciones.create', $constancia))->assertForbidden();
        $this->actingAs($this->supervisor)
            ->post(route('ampliaciones.store', $constancia), ['detalle' => self::DETALLE])
            ->assertSessionHas('error');
        $this->actingAs($this->supervisor)
            ->get(route('novedades.show', $constancia))
            ->assertInertia(fn (Assert $page) => $page
                ->where('puedeAmpliar', false)
                // Sí admite fe de errata (ErrataTest).
                ->where('puedeCorregir', true));

        $this->assertSame(0, Novedad::whereNotNull('novedad_referida_id')->count());
    }

    public function test_la_ampliacion_es_inmutable(): void
    {
        $ampliacion = Novedad::factory()->create([
            'tipo_novedad_id' => TipoNovedad::interno(TipoNovedad::AMPLIACION),
            'usuario_id' => $this->supervisor->id,
            'novedad_referida_id' => $this->novedad->id,
            'descripcion' => "Ampliación sobre {$this->novedad->codigo()}: prueba",
        ]);

        $this->expectException(LogicException::class);
        $ampliacion->update(['descripcion' => 'otro']);
    }
}
