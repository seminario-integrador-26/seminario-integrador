<?php

namespace App\Services;

use App\Models\Novedad;
use App\Models\PuntoMonitoreo;
use App\Models\TipoNovedad;
use App\Models\User;
use DomainException;
use Illuminate\Support\Carbon;

/**
 * Único mecanismo de corrección permitido sobre un Novedad (regla de negocio 1).
 *
 * SINGLE RESPONSIBILITY: crear registros de "fe de errata".
 * REGLA DE NEGOCIO: el Novedad original NUNCA se sobreescribe y sus datos
 * quedan bloqueados. La errata es otra novedad (tipo interno Errata,
 * decisión 2026-12-13) que referencia a la original y guarda el motivo y
 * quién la hizo.
 */
class ErrataService
{
    public function __construct(
        private readonly NovedadService $novedades,
        private readonly LibroGuardiaService $libro,
    ) {}

    /**
     * Fe de errata desde la UI: registra la novedad Errata, que referencia a
     * la corregida, queda en el libro de guardia y se notifica según la
     * matriz.
     *
     * También se le hace errata a una constancia (Errata o Ampliación), por
     * ejemplo si el motivo quedó mal escrito (decisión 2026-11-11).
     *
     * @throws DomainException si no hay un turno abierto (la constancia
     *                         debe caer en uno).
     */
    public function corregir(Novedad $novedad, string $motivo, User $autor): Novedad
    {
        if (! $this->libro->aperturaVigente()) {
            throw new DomainException('No hay un turno abierto: registrá primero la Apertura de turno.');
        }

        return $this->novedades->registrarConstancia(TipoNovedad::ERRATA, $this->constancia($novedad, $motivo), $autor, $novedad);
    }

    /**
     * "Errata sobre AT-2026-0012: se cargó el PM equivocado; fue en la esquina de enfrente."
     */
    public function constancia(Novedad $novedad, string $motivo): string
    {
        return "Errata sobre {$novedad->codigo()}: {$motivo}";
    }

    /**
     * Valor legible de un campo para mostrar en pantalla.
     */
    public function legible(string $campo, ?string $valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        return match ($campo) {
            'tipo_novedad_id' => TipoNovedad::find($valor)?->nombre ?? "#{$valor}",
            'punto_monitoreo_id' => ($p = PuntoMonitoreo::find($valor)) ? "{$p->codigo} — {$p->nombre}" : "#{$valor}",
            'fecha_hora' => Carbon::parse($valor)->format('d/m/Y H:i:s'),
            default => $valor,
        };
    }
}
