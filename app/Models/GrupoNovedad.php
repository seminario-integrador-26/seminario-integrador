<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Agrupa los tipos de novedad (la "categoría" del registro de intervenciones):
 * Policía, Guardia Local, Internos.
 * `codigo` es la clave estable que usan filtros y frontend.
 */
#[Fillable(['codigo', 'nombre', 'descripcion'])]
class GrupoNovedad extends Model
{
    /** Novedades internas del libro de guardia (apertura, cierre, notas, erratas). */
    public const INTERNOS = 'internos';

    protected $table = 'grupos_novedad';

    public function tiposNovedad(): HasMany
    {
        return $this->hasMany(TipoNovedad::class);
    }

    /**
     * Opciones para selects y filtros: [codigo => nombre].
     *
     * @return array<string, string>
     */
    public static function opciones(): array
    {
        return static::orderBy('id')->pluck('nombre', 'codigo')->all();
    }
}
