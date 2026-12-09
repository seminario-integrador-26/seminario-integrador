<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Tipo de Punto de Monitoreo: Municipal, Provincial, Alarma comunitaria.
 * Reemplaza a la vieja columna `jurisdiccion`.
 *
 * `activo` = false oculta el tipo y sus PMs en todo el sistema (alarmas
 * comunitarias: fuera del alcance, decisión 2026-12-09).
 */
#[Fillable(['codigo', 'nombre', 'descripcion', 'activo'])]
class TipoPuntoMonitoreo extends Model
{
    protected $table = 'tipos_punto_monitoreo';

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    /**
     * Ids de los tipos activos, como subconsulta para filtrar PMs.
     */
    public static function idsActivos(): Builder
    {
        return static::query()->select('id')->where('activo', true);
    }

    public function puntosMonitoreo(): HasMany
    {
        return $this->hasMany(PuntoMonitoreo::class);
    }

    /**
     * Opciones para selects y filtros: [codigo => nombre]. Solo tipos activos.
     *
     * @return array<string, string>
     */
    public static function opciones(): array
    {
        return static::where('activo', true)->orderBy('id')->pluck('nombre', 'codigo')->all();
    }
}
