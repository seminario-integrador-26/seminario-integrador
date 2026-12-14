<?php

namespace App\Services;

use App\Models\Novedad;
use App\Models\TipoNovedad;
use App\Models\User;
use DomainException;

/**
 * Ampliación de una novedad: suma información posterior sin tocar la novedad
 * (inmutable, regla de negocio 1). Mismo circuito que la fe de errata: es
 * otra novedad (tipo interno Ampliación, decisión 2026-12-13) que
 * referencia a la original.
 *
 * SINGLE RESPONSIBILITY: registrar ampliaciones.
 */
class AmpliacionService
{
    public function __construct(
        private readonly NovedadService $novedades,
        private readonly LibroGuardiaService $libro,
    ) {}

    /**
     * Registra la novedad Ampliación, que referencia a la ampliada, queda en
     * el libro de guardia y se notifica según la matriz.
     *
     * @throws DomainException si la novedad es una constancia o no hay un
     *                         turno abierto (la constancia debe caer en uno).
     */
    public function ampliar(Novedad $novedad, string $detalle, User $autor): Novedad
    {
        if ($this->novedades->esConstancia($novedad)) {
            throw new DomainException('Las constancias las registra el sistema: no se amplían.');
        }

        if (! $this->libro->aperturaVigente()) {
            throw new DomainException('No hay un turno abierto: registrá primero la Apertura de turno.');
        }

        return $this->novedades->registrarConstancia(TipoNovedad::AMPLIACION, $this->constancia($novedad, $detalle), $autor, $novedad);
    }

    /**
     * "Ampliación sobre AT-2026-0012: la persona fue aprehendida en Bv. España y Santa Fe."
     */
    public function constancia(Novedad $novedad, string $detalle): string
    {
        return "Ampliación sobre {$novedad->codigo()}: {$detalle}";
    }
}
