<?php

namespace Database\Seeders;

use App\Models\GrupoNovedad;
use App\Models\Novedad;
use App\Models\PuntoMonitoreo;
use App\Models\TipoNovedad;
use App\Models\User;
use App\Services\ErrataService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * SOLO DESARROLLO / DEMO: turnos cerrados y novedades de prueba de los últimos
 * 12 meses, para probar estadísticas, análisis, mapa, heatmap, Excel, Libro de
 * guardia en PDF y API con datos. No está en DatabaseSeeder ni en deploy.sh.
 *
 * Uso (después de `php artisan migrate:fresh --seed`):
 *   php artisan db:seed --class=NovedadDemoSeeder
 *
 * - 3 turnos por día (06–14, 14–22, 22–06 que cruza la medianoche), cada uno
 *   con su novedad Apertura de turno y Cierre de turno; el turno de hoy lo
 *   abre el Supervisor registrando la apertura.
 * - Más novedades de tarde/noche y en un puñado de PMs "calientes", para que el
 *   ranking, la franja horaria y el heatmap muestren algo.
 * - Las novedades se crean sin pasar por NovedadService: no disparan
 *   NovedadRegistrada, así que no se envían notificaciones.
 * - Algunos novedades llevan fe de errata (solo el motivo), para ver el
 *   historial en el detalle.
 */
class NovedadDemoSeeder extends Seeder
{
    public const DIAS = 365;

    /** [hora_inicio, hora_fin, peso de novedades del turno] */
    private const TURNOS = [
        ['06:00:00', '14:00:00', 0.8, 'manana'],
        ['14:00:00', '22:00:00', 1.4, 'tarde'],
        ['22:00:00', '06:00:00', 1.1, 'noche'],
    ];

    private const DESCRIPCIONES = [
        'Se observa la situación por cámara y se da aviso.',
        'Se sigue la novedad por cámara hasta que sale de cuadro.',
        'Se informa a la guardia y se realiza seguimiento visual.',
        'Detectado en recorrida de cámaras.',
        'Aviso recibido por llamada; se verifica por cámara.',
        'Se constata la novedad; sin novedades posteriores.',
        'Se deja constancia para su registro.',
    ];

    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('NovedadDemoSeeder es solo para desarrollo: no se corre en producción.');

            return;
        }

        if (Novedad::query()->exists()) {
            $this->command?->warn('Ya hay novedades cargadas: no se siembran las de prueba. Usá `php artisan migrate:fresh --seed` y volvé a correr este seeder.');

            return;
        }

        $supervisores = User::role('Supervisor')->get();
        $apertura = TipoNovedad::interno(TipoNovedad::APERTURA_TURNO);
        $cierre = TipoNovedad::interno(TipoNovedad::CIERRE_TURNO);
        // Al azar, solo los tipos que se cargan a mano durante la guardia.
        $tipos = TipoNovedad::whereDoesntHave('grupoNovedad', fn ($q) => $q->where('codigo', GrupoNovedad::INTERNOS))
            ->orWhereNotIn('nombre', TipoNovedadSeeder::INTERNOS_NO_CUANTIFICABLES)
            ->get();
        $puntos = PuntoMonitoreo::pluck('id');

        if ($supervisores->isEmpty() || $tipos->isEmpty() || $puntos->isEmpty() || ! $apertura || ! $cierre) {
            $this->command?->error('Faltan supervisores, tipos de novedad o PMs: corré primero `php artisan db:seed`.');

            return;
        }

        // ~25 PMs concentran la mitad de las novedades con ubicación.
        $calientes = $puntos->shuffle()->take(25)->values();

        $errata = TipoNovedad::interno(TipoNovedad::ERRATA);

        DB::transaction(function () use ($supervisores, $tipos, $puntos, $calientes, $apertura, $cierre, $errata) {
            $total = 0;
            $turnos = 0;
            $hoy = Carbon::today();

            for ($d = self::DIAS; $d >= 1; $d--) {
                $dia = $hoy->copy()->subDays($d);
                // Más movimiento los fines de semana.
                $factorDia = $dia->isWeekend() ? 1.3 : 1.0;

                foreach (self::TURNOS as $i => [$inicio, $fin, $peso, $franja]) {
                    $cruza = $fin < $inicio;
                    if ($cruza && $d === 1) {
                        continue; // terminaría hoy: el turno de hoy lo abre el Supervisor.
                    }
                    $supervisor = $supervisores[($d * 3 + $i) % $supervisores->count()];

                    $desde = Carbon::parse("{$dia->toDateString()} {$inicio}");
                    $hasta = Carbon::parse(($cruza ? $dia->copy()->addDay() : $dia)->toDateString()." {$fin}");

                    $this->interno($apertura, $supervisor, $desde, 'Personal presente: Operador '
                        .(($d + $i) % 6 + 1).', Operador '.(($d + $i + 3) % 6 + 1).'.', [
                            'franja' => $franja,
                            // Los 4 grupos rotan por los turnos.
                            'grupo_guardia' => ($d * 3 + $i) % 4 + 1,
                        ]);
                    $turnos++;

                    $cantidad = $this->poisson(3 * $peso * $factorDia);

                    for ($n = 0; $n < $cantidad; $n++) {
                        $novedad = $this->crearNovedad($supervisor, $tipos, $puntos, $calientes, $desde);
                        $total++;

                        if ($errata && mt_rand(1, 50) === 1) {
                            $this->corregir($errata, $novedad, $supervisor, $hasta);
                        }
                    }

                    $this->interno($cierre, $supervisor, $hasta->copy()->subSecond(), mt_rand(1, 10) === 1
                        ? 'Novedades pendientes: cámara con imagen intermitente; se avisó a mantenimiento.'
                        : 'Sin novedades pendientes.');
                }
            }

            $this->command?->info("Novedades de prueba: {$total} en {$turnos} turnos cerrados.");
        });
    }

    /**
     * Apertura o cierre de turno (novedad interna, sin ubicación). La Apertura
     * lleva además franja y grupo de guardia.
     *
     * @param  array{franja?: string, grupo_guardia?: int}  $guardia
     */
    private function interno(int $tipoId, User $autor, Carbon $fechaHora, string $descripcion, array $guardia = []): void
    {
        Novedad::create([
            'tipo_novedad_id' => $tipoId,
            'usuario_id' => $autor->id,
            'fecha_hora' => $fechaHora,
            'descripcion' => $descripcion,
            ...$guardia,
        ]);
    }

    /**
     * @param  Collection<int, TipoNovedad>  $tipos
     * @param  Collection<int, int>  $puntos
     * @param  Collection<int, int>  $calientes
     */
    private function crearNovedad(User $autor, Collection $tipos, Collection $puntos, Collection $calientes, Carbon $desde): Novedad
    {
        $tipo = $tipos->random();
        // Dentro de las 8 h del turno, sesgado hacia la segunda mitad.
        $minutos = (int) round(480 * sqrt(mt_rand() / mt_getrandmax()));
        $fechaHora = $desde->copy()->addMinutes(min($minutos, 479))->addSeconds(mt_rand(0, 59));

        $puntoId = null;
        if ($tipo->requiere_ubicacion) {
            $puntoId = mt_rand(0, 1) ? $calientes->random() : $puntos->random();
        }

        return Novedad::create([
            'tipo_novedad_id' => $tipo->id,
            'punto_monitoreo_id' => $puntoId,
            'usuario_id' => $autor->id,
            'fecha_hora' => $fechaHora,
            'descripcion' => self::DESCRIPCIONES[array_rand(self::DESCRIPCIONES)],
        ]);
    }

    /**
     * Fe de errata de ejemplo (novedad Errata que refiere a la corregida),
     * unos minutos después y dentro del mismo turno. Se crea directo (sin
     * ErrataService) para no notificar.
     */
    private function corregir(int $tipoId, Novedad $novedad, User $autor, Carbon $hasta): void
    {
        $motivo = mt_rand(0, 1) === 1
            ? 'Se cargó con el tipo equivocado: correspondía a otro de la misma categoría.'
            : 'Faltaba un dato en la descripción: intervino personal policial.';

        Novedad::create([
            'tipo_novedad_id' => $tipoId,
            'usuario_id' => $autor->id,
            'novedad_referida_id' => $novedad->id,
            'fecha_hora' => $novedad->fecha_hora->copy()->addMinutes(mt_rand(1, 20))->min($hasta->copy()->subSeconds(2)),
            'descripcion' => app(ErrataService::class)->constancia($novedad, $motivo),
        ]);
    }

    private function poisson(float $media): int
    {
        $limite = exp(-$media);
        $k = 0;
        $p = 1.0;

        do {
            $k++;
            $p *= mt_rand() / mt_getrandmax();
        } while ($p > $limite);

        return $k - 1;
    }
}
