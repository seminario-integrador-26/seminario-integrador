<?php

namespace Database\Factories;

use App\Models\Novedad;
use App\Models\TipoNovedad;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Novedad>
 */
class NovedadFactory extends Factory
{
    public function definition(): array
    {
        return [
            'tipo_novedad_id' => TipoNovedad::factory()->sinUbicacion(),
            'punto_monitoreo_id' => null,
            'usuario_id' => User::factory(),
            'fecha_hora' => now()->subHour(),
            'timestamp_video' => null,
            'descripcion' => fake()->sentence(),
        ];
    }

    /**
     * Apertura de turno (requiere TipoNovedadSeeder): sin ella no se registran
     * novedades.
     */
    public function aperturaDeTurno(): static
    {
        return $this->state(fn () => [
            'tipo_novedad_id' => TipoNovedad::interno(TipoNovedad::APERTURA_TURNO),
            'franja' => 'manana',
            'grupo_guardia' => 1,
        ]);
    }

    /**
     * Fe de errata sobre otra novedad (requiere TipoNovedadSeeder). Con
     * `$legado` (campo_corregido, valor_anterior, valor_nuevo), una errata
     * de las anteriores a 2026-10-23 que corregían un campo.
     *
     * @param  array{campo_corregido?: string, valor_anterior?: ?string, valor_nuevo?: ?string}  $legado
     */
    public function errataSobre(Novedad $novedad, string $motivo = 'Motivo de la errata.', array $legado = []): static
    {
        return $this->state(fn () => [
            'tipo_novedad_id' => TipoNovedad::interno(TipoNovedad::ERRATA),
            'novedad_referida_id' => $novedad->id,
            'fecha_hora' => now()->startOfSecond(),
            'descripcion' => "Errata sobre {$novedad->codigo()}: {$motivo}",
            ...$legado,
        ]);
    }
}
