<?php

namespace App\Models;

use Database\Factories\NovedadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * Novedad detectada por videovigilancia. INMUTABLE tras su creación:
 * sin edición ni borrado; toda corrección va por Errata.
 *
 * Campos: tipo_novedad_id, punto_monitoreo_id (nullable, ver requiere_ubicacion),
 * usuario_id (Supervisor autor), fecha_hora (del hecho),
 * timestamp_video (hh:mm:ss; ya no se carga, solo novedades anteriores), descripcion, created_at.
 * Sin PM: barrio_id y direccion (obligatorios si el tipo exige ubicación).
 * Con PM: el barrio sale del PM; direccion opcional (dónde fue exactamente).
 * Solo la Apertura de turno: franja (manana/tarde/noche) y grupo_guardia (1 a 4).
 *
 * La fe de errata y la ampliación también son novedades (tipos internos
 * Errata y Ampliación, decisión 2026-12-13): novedad_referida_id apunta a la
 * novedad que corrigen o amplían, y la descripción guarda "Errata sobre
 * AT-…: <motivo>". Las erratas anteriores a 2026-10-23 corregían un campo:
 * campo_corregido, valor_anterior y valor_nuevo (solo en esas).
 */
#[Fillable([
    'tipo_novedad_id',
    'punto_monitoreo_id',
    'barrio_id',
    'direccion',
    'franja',
    'grupo_guardia',
    'usuario_id',
    'novedad_referida_id',
    'fecha_hora',
    'timestamp_video',
    'descripcion',
    'campo_corregido',
    'valor_anterior',
    'valor_nuevo',
])]
class Novedad extends Model
{
    /** @use HasFactory<NovedadFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /** Franjas del turno de guardia (código => etiqueta). */
    public const FRANJAS = ['manana' => 'Mañana', 'tarde' => 'Tarde', 'noche' => 'Noche'];

    /**
     * Campos que corregían las erratas anteriores a 2026-10-23 (columna => etiqueta).
     */
    public const CAMPOS_CORREGIDOS = [
        'tipo_novedad_id' => 'Tipo de novedad',
        'fecha_hora' => 'Fecha y horario de la novedad',
        'punto_monitoreo_id' => 'Punto de monitoreo',
        'timestamp_video' => 'Timestamp del video',
        'descripcion' => 'Descripción',
    ];

    /** Grupos de guardia que rotan en los turnos. */
    public const GRUPOS_GUARDIA = [1, 2, 3, 4];

    protected $table = 'novedades';

    protected function casts(): array
    {
        return [
            'fecha_hora' => 'datetime',
            'grupo_guardia' => 'integer',
        ];
    }

    /**
     * Regla de negocio 1: el original nunca se sobreescribe ni se elimina.
     */
    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Las novedades son inmutables: usar fe de errata.'));
        static::deleting(fn () => throw new LogicException('Las novedades no se eliminan: usar fe de errata.'));
    }

    /**
     * Consulta sobre los valores VIGENTES (original + fe de erratas), para
     * estadísticas, análisis, mapa, exportaciones y API. Lee la vista
     * novedades_vigentes con alias `novedades`, así las columnas calificadas
     * (novedades.fecha_hora) y las relaciones funcionan igual. Solo lectura:
     * los modelos que devuelve no se guardan (las novedades son inmutables).
     *
     * Con withCount() hay que poner antes ->select('novedades.*'): sin columnas,
     * withCount arma "<from>.*" y con el alias la consulta sale mal.
     *
     * @return Builder<static>
     */
    public static function vigentes(): Builder
    {
        return static::query()->from('novedades_vigentes', 'novedades');
    }

    /**
     * Código legible de la novedad: AT-<año>-<id con 4 dígitos>.
     */
    public function codigo(): string
    {
        return sprintf('AT-%s-%04d', $this->fecha_hora->format('Y'), $this->id);
    }

    public function tipoNovedad(): BelongsTo
    {
        return $this->belongsTo(TipoNovedad::class);
    }

    public function puntoMonitoreo(): BelongsTo
    {
        return $this->belongsTo(PuntoMonitoreo::class);
    }

    /** Barrio cargado a mano cuando la novedad no tiene PM. */
    public function barrio(): BelongsTo
    {
        return $this->belongsTo(Barrio::class);
    }

    /**
     * Ubicación legible: el PM ("PM-M-001 — Plaza", más la dirección si se
     * cargó: "PM-M-001 — Plaza (San Martín 123)") o, sin PM, la dirección y
     * el barrio cargados a mano ("San Martín 123, barrio Centro"). Null si no
     * tiene ninguno. Requiere cargadas las relaciones puntoMonitoreo y barrio.
     */
    public function ubicacion(): ?string
    {
        if ($this->puntoMonitoreo) {
            $pm = "{$this->puntoMonitoreo->codigo} — {$this->puntoMonitoreo->nombre}";

            return $this->direccion ? "{$pm} ({$this->direccion})" : $pm;
        }

        $partes = array_filter([
            $this->direccion,
            $this->barrio ? "barrio {$this->barrio->nombre}" : null,
        ]);

        return $partes ? implode(', ', $partes) : null;
    }

    /**
     * Franja y grupo de una Apertura de turno ("Mañana · Grupo 2"). Null en
     * los demás novedades.
     */
    public function guardia(): ?string
    {
        $partes = array_filter([
            $this->franja !== null ? (self::FRANJAS[$this->franja] ?? null) : null,
            $this->grupo_guardia ? "Grupo {$this->grupo_guardia}" : null,
        ]);

        return $partes ? implode(' · ', $partes) : null;
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }

    public function notificaciones(): HasMany
    {
        return $this->hasMany(Notificacion::class);
    }

    /**
     * Novedad que esta corrige (Errata) o amplía (Ampliación).
     */
    public function referido(): BelongsTo
    {
        return $this->belongsTo(self::class, 'novedad_referida_id');
    }

    /**
     * Fe de erratas: novedades de tipo Errata que refieren a esta.
     */
    public function erratas(): HasMany
    {
        return $this->sobreEsta(TipoNovedad::ERRATA);
    }

    /**
     * Ampliaciones: novedades de tipo Ampliación que refieren a esta
     * (información posterior que se suma sin tocarla).
     */
    public function ampliaciones(): HasMany
    {
        return $this->sobreEsta(TipoNovedad::AMPLIACION);
    }

    /**
     * Novedades de un tipo que refieren a esta. Es una relación de novedades
     * consigo misma, pero la consulta padre puede leer de la vista
     * novedades_vigentes (con alias `novedades`) y entonces Laravel no la detecta
     * como tal: sin forzarla, withCount() compararía novedades.id con
     * novedades.novedad_referida_id de la misma fila.
     */
    private function sobreEsta(string $tipo): HasMany
    {
        $query = (new self)->newQuery()
            ->whereIn('tipo_novedad_id', TipoNovedad::query()->select('id')->where('nombre', $tipo))
            ->orderBy('id');

        return new class($query, $this, 'novedades.novedad_referida_id', 'id') extends HasMany
        {
            public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*']): Builder
            {
                return $this->getRelationExistenceQueryForSelfRelation($query, $parentQuery, $columns);
            }
        };
    }

    /**
     * Motivo de una errata o detalle de una ampliación: la descripción sin
     * el "Errata sobre AT-2026-0012: " del principio.
     */
    public function textoSinReferencia(): string
    {
        return preg_replace('/^\S+ sobre AT-\d{4}-\d+: /u', '', (string) $this->descripcion);
    }

    /**
     * Valores vigentes de los campos corregibles: el original con las fe de
     * erratas aplicadas en orden. El registro original no se toca.
     *
     * @return array<string, mixed>
     */
    public function valoresVigentes(): array
    {
        $valores = [
            'tipo_novedad_id' => $this->tipo_novedad_id,
            'fecha_hora' => $this->fecha_hora->format('Y-m-d H:i:s'),
            'punto_monitoreo_id' => $this->punto_monitoreo_id,
            'timestamp_video' => $this->timestamp_video,
            'descripcion' => $this->descripcion,
        ];

        // Las erratas de solo motivo (sin campo) no cambian valores.
        foreach ($this->erratas->whereNotNull('campo_corregido') as $errata) {
            $valores[$errata->campo_corregido] = $errata->valor_nuevo;
        }

        return $valores;
    }
}
