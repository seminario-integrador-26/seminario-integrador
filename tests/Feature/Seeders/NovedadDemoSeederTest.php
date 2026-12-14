<?php

namespace Tests\Feature\Seeders;

use App\Events\NovedadRegistrada;
use App\Models\Novedad;
use App\Models\TipoNovedad;
use App\Services\LibroGuardiaService;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\NovedadDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class NovedadDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_siembra_turnos_cerrados_y_novedades_validas_sin_notificar(): void
    {
        $this->seed(DatabaseSeeder::class);
        Event::fake([NovedadRegistrada::class]);

        $this->seed(NovedadDemoSeeder::class);

        // Cada turno tiene su Apertura y su Cierre; ninguno queda abierto.
        $turnos = NovedadDemoSeeder::DIAS * 3 - 1;
        $this->assertSame($turnos, Novedad::where('tipo_novedad_id', TipoNovedad::interno(TipoNovedad::APERTURA_TURNO))->count());
        $this->assertSame($turnos, Novedad::where('tipo_novedad_id', TipoNovedad::interno(TipoNovedad::CIERRE_TURNO))->count());
        $this->assertNull(app(LibroGuardiaService::class)->aperturaVigente());
        // Algunas fe de erratas: novedades Errata que refieren a la corregida.
        $erratas = Novedad::where('tipo_novedad_id', TipoNovedad::interno(TipoNovedad::ERRATA))->get();
        $this->assertGreaterThan(0, $erratas->count());
        $this->assertSame(0, $erratas->whereNull('novedad_referida_id')->count());
        $this->assertGreaterThan(1000, Novedad::count());

        // Ubicación condicional; el timestamp del video ya no se carga.
        $this->assertSame(0, Novedad::whereHas('tipoNovedad', fn ($q) => $q->where('requiere_ubicacion', true))->whereNull('punto_monitoreo_id')->count());
        $this->assertSame(0, Novedad::whereNotNull('timestamp_video')->count());
        $this->assertSame(0, Novedad::where('fecha_hora', '>=', today())->count());

        Event::assertNotDispatched(NovedadRegistrada::class);
    }

    public function test_no_siembra_si_ya_hay_novedades(): void
    {
        $this->seed(DatabaseSeeder::class);
        Novedad::factory()->create();

        $this->seed(NovedadDemoSeeder::class);

        $this->assertSame(1, Novedad::count());
    }
}
