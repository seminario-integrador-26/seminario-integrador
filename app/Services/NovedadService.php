<?php

namespace App\Services;

use App\Events\NovedadRegistrada;
use App\Models\GrupoNovedad;
use App\Models\Novedad;
use App\Models\PuntoMonitoreo;
use App\Models\TipoNovedad;
use App\Models\TipoPuntoMonitoreo;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Lógica de negocio del registro y consulta de novedades.
 *
 * SINGLE RESPONSIBILITY: sólo novedades. Correcciones -> ErrataService.
 * OBSERVER: NO notifica de forma directa. Al persistir un Novedad dispara el
 * novedad de dominio NovedadRegistrada y un Listener en cola se encarga de la
 * notificación (si WhatsApp falla, la novedad igual queda guardada).
 *
 * REGLA DE NEGOCIO: las novedades son INMUTABLES. Este service NO expone update().
 */
class NovedadService
{
    /**
     * Columnas por las que se puede ordenar la consulta (US-009).
     */
    public const ORDENES = ['id', 'fecha_hora', 'tipo', 'punto', 'autor'];

    /**
     * Valores del filtro de US-011 (novedades informativas / sin ubicación).
     */
    public const ALCANCES = ['con_ubicacion', 'sin_ubicacion', 'informativos', 'sin_informativos'];

    /**
     * US-003: registra una novedad a nombre de su autor. Que haya un turno
     * abierto lo valida StoreNovedadRequest: abrir y cerrar el turno también
     * son novedades (Apertura de turno / Cierre de turno, ver LibroGuardiaService).
     *
     * @param  array{tipo_novedad_id: int, fecha: string, hora: string, punto_monitoreo_id?: int|null, franja?: string|null, grupo_guardia?: int|null, descripcion?: string|null}  $datos
     */
    public function registrar(array $datos, User $autor): Novedad
    {
        $novedad = DB::transaction(function () use ($datos, $autor) {
            $this->bloquearTurno((int) $datos['tipo_novedad_id']);

            return $this->crear($datos, $autor);
        });

        // El listener en cola notifica (Observer).
        NovedadRegistrada::dispatch($novedad);

        return $novedad;
    }

    /**
     * Dos supervisores pueden enviar la Apertura (o el Cierre) a la vez y los
     * dos pasar la validación. Con el lock sobre el tipo, el segundo espera al
     * primero y vuelve a chequear el turno.
     */
    private function bloquearTurno(int $tipoId): void
    {
        $tipo = TipoNovedad::whereKey($tipoId)->lockForUpdate()->first();

        if (! $tipo?->esDeTurno()) {
            return;
        }

        $abierto = app(LibroGuardiaService::class)->aperturaVigente() !== null;

        if ($tipo->nombre === TipoNovedad::APERTURA_TURNO && $abierto) {
            throw ValidationException::withMessages([
                'tipo_novedad_id' => 'Ya hay un turno abierto: registrá el Cierre de turno antes de abrir otro.',
            ]);
        }

        if ($tipo->nombre === TipoNovedad::CIERRE_TURNO && ! $abierto) {
            throw ValidationException::withMessages([
                'tipo_novedad_id' => 'No hay un turno abierto para cerrar.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    private function crear(array $datos, User $autor): Novedad
    {
        $puntoMonitoreoId = $datos['punto_monitoreo_id'] ?? null;

        return Novedad::create([
            'tipo_novedad_id' => $datos['tipo_novedad_id'],
            'punto_monitoreo_id' => $puntoMonitoreoId,
            // Con PM, el barrio sale del PM; la dirección se guarda igual (opcional).
            'barrio_id' => $puntoMonitoreoId ? null : ($datos['barrio_id'] ?? null),
            'direccion' => ($datos['direccion'] ?? null) ?: null,
            // Solo la Apertura de turno (lo filtra la validación).
            'franja' => $datos['franja'] ?? null,
            'grupo_guardia' => $datos['grupo_guardia'] ?? null,
            'usuario_id' => $autor->id,
            'fecha_hora' => Carbon::createFromFormat('Y-m-d H:i:s', "{$datos['fecha']} {$datos['hora']}"),
            'descripcion' => $datos['descripcion'] ?? null,
        ]);
    }

    /**
     * Novedad interna que registra el sistema (la constancia de una fe de
     * errata o de una ampliación): con la hora actual, sin ubicación, y se
     * notifica como cualquier otro según la matriz de Notificaciones.
     */
    public function registrarConstancia(string $tipo, string $descripcion, User $autor, ?Novedad $referido = null): Novedad
    {
        $novedad = Novedad::create([
            'tipo_novedad_id' => TipoNovedad::interno($tipo),
            'usuario_id' => $autor->id,
            'novedad_referida_id' => $referido?->id,
            'fecha_hora' => Carbon::now()->startOfSecond(),
            'descripcion' => $descripcion,
        ]);

        NovedadRegistrada::dispatch($novedad);

        return $novedad;
    }

    /**
     * Las constancias (novedades internas Errata y Ampliación) las crea el
     * sistema: no se cargan a mano ni se amplían (sí se les hace errata).
     */
    public function esConstancia(Novedad $novedad): bool
    {
        return in_array($novedad->tipo_novedad_id, TipoNovedad::constanciaIds(), true);
    }

    /**
     * Tipos para selects; `categoria` es el código de su GrupoNovedad. Con
     * `$cargables`, sin las constancias Errata y Ampliación (no se cargan a mano).
     *
     * @return Collection<int, array{id: int, nombre: string, categoria: string, requiere_ubicacion: bool}>
     */
    public function tiposNovedad(bool $cargables = false): Collection
    {
        return TipoNovedad::with('grupoNovedad:id,codigo')
            ->when($cargables, fn (Builder $q) => $q->whereKeyNot(TipoNovedad::constanciaIds()))
            ->orderBy('nombre')
            ->get(['id', 'nombre', 'grupo_novedad_id', 'requiere_ubicacion'])
            ->map(fn (TipoNovedad $t) => [
                'id' => $t->id,
                'nombre' => $t->nombre,
                'categoria' => $t->grupoNovedad->codigo,
                'requiere_ubicacion' => $t->requiere_ubicacion,
                'sin_camara' => $t->sinCamara(),
            ])
            ->toBase();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function puntosMonitoreo(): Collection
    {
        return PuntoMonitoreo::paraMapa();
    }

    /**
     * US-010: novedad con todo lo necesario para mostrar su detalle.
     */
    public function detalle(Novedad $novedad): Novedad
    {
        return $novedad->load([
            'tipoNovedad:id,nombre,grupo_novedad_id,requiere_ubicacion,es_cuantificable',
            'tipoNovedad.grupoNovedad:id,codigo,nombre',
            'puntoMonitoreo:id,codigo,nombre,tipo_punto_monitoreo_id,barrio_id,cuadrante_id,latitud,longitud',
            'puntoMonitoreo.tipoPuntoMonitoreo:id,codigo,nombre',
            'puntoMonitoreo.barrio:id,nombre',
            'puntoMonitoreo.cuadrante:id,nombre',
            'barrio:id,nombre',
            'usuario:id,name',
            'notificaciones.grupoInteresado:id,nombre',
            'erratas.usuario:id,name',
            'ampliaciones.usuario:id,name',
        ]);
    }

    /**
     * CU04: novedades registradas, de la más reciente a la más antigua.
     * `hasta` incluye el día completo.
     *
     * US-008: todos los filtros se combinan (AND).
     *
     * @param  array<string, mixed>  $filtros
     * @return LengthAwarePaginator<int, Novedad>
     */
    public function buscar(array $filtros, User $consultante, int $porPagina = 20): LengthAwarePaginator
    {
        return $this->consulta($filtros, $consultante)
            ->select('novedades.*')
            ->withCount('erratas')
            ->with([
                'notificaciones:id,novedad_id,grupo_interesado_id,estado,intentos,error',
                'notificaciones.grupoInteresado:id,nombre',
            ])
            ->paginate($porPagina)
            ->withQueryString();
    }

    /**
     * US-013: todas las novedades que coinciden con los filtros, sin límite ni
     * paginación, en el mismo orden que la consulta.
     *
     * @param  array<string, mixed>  $filtros
     * @return Collection<int, Novedad>
     */
    public function paraExportar(array $filtros, User $consultante): Collection
    {
        return $this->consulta($filtros, $consultante)->get();
    }

    /**
     * Consulta filtrada y ordenada, respetando el alcance del usuario.
     *
     * @param  array<string, mixed>  $filtros
     * @return Builder<Novedad>
     */
    private function consulta(array $filtros, User $consultante): Builder
    {
        return $this->visiblesPara($consultante)
            ->with([
                'tipoNovedad:id,nombre,grupo_novedad_id,es_cuantificable',
                'tipoNovedad.grupoNovedad:id,codigo,nombre',
                'puntoMonitoreo:id,codigo,nombre,tipo_punto_monitoreo_id,barrio_id',
                'puntoMonitoreo.tipoPuntoMonitoreo:id,codigo,nombre',
                'puntoMonitoreo.barrio:id,nombre',
                'barrio:id,nombre',
                'usuario:id,name',
            ])
            ->when($filtros['tipo_novedad_id'] ?? null, fn (Builder $q, $id) => $q->where('tipo_novedad_id', (int) $id))
            ->when($filtros['categorias'] ?? null, fn (Builder $q, array $categorias) => $q
                ->whereHas('tipoNovedad.grupoNovedad', fn (Builder $g) => $g->whereIn('codigo', $categorias)))
            ->when($filtros['punto_monitoreo_id'] ?? null, fn (Builder $q, $id) => $q->where('punto_monitoreo_id', (int) $id))
            ->when($filtros['tipo_punto'] ?? null, fn (Builder $q, $tipo) => $q
                ->whereHas('puntoMonitoreo.tipoPuntoMonitoreo', fn (Builder $t) => $t->where('codigo', $tipo)))
            // Barrio del PM o, sin PM, el cargado a mano.
            ->when($filtros['barrio_id'] ?? null, fn (Builder $q, $id) => $q->where(fn (Builder $b) => $b
                ->whereHas('puntoMonitoreo', fn (Builder $p) => $p->where('barrio_id', $id))
                ->orWhere('novedades.barrio_id', (int) $id)))
            ->when($filtros['cuadrante_id'] ?? null, fn (Builder $q, $id) => $q
                ->whereHas('puntoMonitoreo', fn (Builder $p) => $p->where('cuadrante_id', $id)))
            ->when($filtros['desde'] ?? null, fn (Builder $q, $desde) => $q
                ->where('fecha_hora', '>=', Carbon::parse($desde)->startOfDay()))
            ->when($filtros['hasta'] ?? null, fn (Builder $q, $hasta) => $q
                ->where('fecha_hora', '<', Carbon::parse($hasta)->addDay()->startOfDay()))
            ->tap(fn (Builder $q) => $this->filtrarFranjaHoraria($q, $filtros['hora_desde'] ?? null, $filtros['hora_hasta'] ?? null))
            ->tap(fn (Builder $q) => $this->filtrarAlcance($q, $filtros['alcance'] ?? null))
            // Sin distinguir mayúsculas; % y _ del usuario se buscan literal.
            ->when($filtros['texto'] ?? null, fn (Builder $q, $texto) => $q
                ->whereRaw("lower(descripcion) like ? escape '\\'", [
                    '%'.addcslashes(mb_strtolower($texto), '%_\\').'%',
                ]))
            ->tap(fn (Builder $q) => $this->ordenar($q, $filtros['orden'] ?? 'fecha_hora', $filtros['direccion'] ?? 'desc'));
    }

    /**
     * US-008: franja horaria del hecho, independiente del día. Si `desde` es
     * mayor que `hasta` la franja cruza la medianoche (p. ej. 22:00 a 06:00).
     */
    private function filtrarFranjaHoraria(Builder $query, ?string $desde, ?string $hasta): void
    {
        // HH:MM -> se incluye el minuto completo de `hasta`.
        $desde = $desde ? substr($desde, 0, 5).':00' : null;
        $hasta = $hasta ? substr($hasta, 0, 5).':59' : null;

        if ($desde && $hasta && $desde > $hasta) {
            $query->where(fn (Builder $q) => $q
                ->whereTime('fecha_hora', '>=', $desde)
                ->orWhereTime('fecha_hora', '<=', $hasta));

            return;
        }

        $query
            ->when($desde, fn (Builder $q) => $q->whereTime('fecha_hora', '>=', $desde))
            ->when($hasta, fn (Builder $q) => $q->whereTime('fecha_hora', '<=', $hasta));
    }

    /**
     * US-011: novedades informativas (tipo no cuantificable) y sin ubicación,
     * por separado o excluidos.
     */
    private function filtrarAlcance(Builder $query, ?string $alcance): void
    {
        $informativo = fn (Builder $t) => $t->where('es_cuantificable', false);

        match ($alcance) {
            'con_ubicacion' => $query->whereNotNull('punto_monitoreo_id'),
            'sin_ubicacion' => $query->whereNull('punto_monitoreo_id'),
            'informativos' => $query->whereHas('tipoNovedad', $informativo),
            'sin_informativos' => $query->whereDoesntHave('tipoNovedad', $informativo),
            default => null,
        };
    }

    /**
     * US-009: orden por columna. Las columnas de relaciones se ordenan con una
     * subconsulta para no duplicar filas con joins.
     */
    private function ordenar(Builder $query, string $orden, string $direccion): void
    {
        $direccion = $direccion === 'asc' ? 'asc' : 'desc';

        match ($orden) {
            'id' => $query->orderBy('id', $direccion),
            'tipo' => $query->orderBy(
                TipoNovedad::select('nombre')->whereColumn('tipos_novedad.id', 'novedades.tipo_novedad_id'),
                $direccion,
            ),
            'punto' => $query->orderBy(
                PuntoMonitoreo::select('codigo')->whereColumn('puntos_monitoreo.id', 'novedades.punto_monitoreo_id'),
                $direccion,
            ),
            'autor' => $query->orderBy(
                User::select('name')->whereColumn('users.id', 'novedades.usuario_id'),
                $direccion,
            ),
            default => $query->orderBy('fecha_hora', $direccion),
        };

        // Desempate estable para la paginación.
        $query->orderBy('id', $direccion);
    }

    /**
     * Alcance de la consulta: todos los roles con `novedades.consultar` ven el
     * libro completo (decisión 2026-10-23: sin turnos, el Supervisor ya no se
     * limita a su turno). Lista, filtra y exporta los valores vigentes (con fe
     * de errata).
     *
     * @return Builder<Novedad>
     */
    public function visiblesPara(User $consultante): Builder
    {
        return Novedad::vigentes();
    }

    public function puedeVer(User $consultante, Novedad $novedad): bool
    {
        return $this->visiblesPara($consultante)->whereKey($novedad->id)->exists();
    }

    /**
     * Fe de errata (decisión del equipo 2026-10-15): el Supervisor corrige
     * cualquier novedad, incluso de otros supervisores (auditado).
     */
    public function puedeCorregir(User $usuario): bool
    {
        return $usuario->can('erratas.crear');
    }

    /**
     * Ampliación: como la fe de errata, el Supervisor amplía cualquier
     * novedad, incluso de otros supervisores (auditado).
     */
    public function puedeAmpliar(User $usuario): bool
    {
        return $usuario->can('ampliaciones.crear');
    }

    /**
     * Props de los formularios que se cargan SOBRE una novedad (fe de errata,
     * ampliación): sus valores vigentes, bloqueados, y lo necesario para
     * mostrarlos (tipos, grupos, PMs y mapa).
     *
     * @return array<string, mixed>
     */
    public function formularioSobre(Novedad $novedad): array
    {
        $vigentes = $novedad->load('erratas')->valoresVigentes();
        $fechaHora = Carbon::parse($vigentes['fecha_hora']);

        return [
            'novedad' => [
                'id' => $novedad->id,
                'tipo_novedad_id' => (int) $vigentes['tipo_novedad_id'],
                'fecha' => $fechaHora->format('Y-m-d'),
                'hora' => $fechaHora->format('H:i:s'),
                'punto_monitoreo_id' => $vigentes['punto_monitoreo_id'] ? (int) $vigentes['punto_monitoreo_id'] : null,
                'descripcion' => $vigentes['descripcion'],
                // Sin PM: dirección y barrio cargados a mano.
                'ubicacion' => $novedad->load('barrio:id,nombre')->ubicacion(),
            ],
            // Todos los tipos: solo se usan para mostrar el de la novedad, que
            // puede ser una constancia (errata sobre una errata).
            'tipos' => $this->tiposNovedad(),
            'categorias' => GrupoNovedad::opciones(),
            'puntos' => $this->puntosMonitoreo(),
            'tiposPunto' => TipoPuntoMonitoreo::opciones(),
        ];
    }

    /**
     * Detalle de una novedad: lo que puede consultar o, si no, lo que puede
     * corregir (para ver qué está corrigiendo y su historial).
     */
    public function puedeVerDetalle(User $usuario, Novedad $novedad): bool
    {
        return $this->puedeCorregir($usuario) || $this->puedeAmpliar($usuario) || $this->puedeVer($usuario, $novedad);
    }
}
