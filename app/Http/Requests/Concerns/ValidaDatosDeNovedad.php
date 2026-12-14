<?php

namespace App\Http\Requests\Concerns;

use App\Models\Novedad;
use App\Models\TipoNovedad;
use App\Models\TipoPuntoMonitoreo;
use App\Services\LibroGuardiaService;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Reglas de los datos de una novedad (US-003 / US-005) para el registro
 * (StoreNovedadRequest). La fe de errata ya no cambia datos: solo pide el motivo.
 */
trait ValidaDatosDeNovedad
{
    /**
     * <input type="time"> omite los segundos cuando son :00 -> se normaliza a hh:mm:ss.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'hora' => $this->conSegundos($this->input('hora')),
            'direccion' => is_string($d = $this->input('direccion')) ? trim($d) : $d,
        ]);

        // Apertura, Cierre de turno y Nota no tienen cámara ni ubicación.
        if ($this->tipoNovedad()?->sinCamara()) {
            $this->merge(['punto_monitoreo_id' => null, 'barrio_id' => null, 'direccion' => null]);
        }

        // Franja y grupo de guardia solo los lleva la Apertura de turno.
        if (! $this->esApertura()) {
            $this->merge(['franja' => null, 'grupo_guardia' => null]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function reglasDeNovedad(): array
    {
        return [
            'tipo_novedad_id' => [
                'required',
                'integer',
                'exists:tipos_novedad,id',
                // Las constancias Errata y Ampliación las crea el sistema.
                Rule::notIn(TipoNovedad::constanciaIds()),
            ],
            'fecha' => ['required', 'date_format:Y-m-d'],
            'hora' => ['required', 'date_format:H:i:s'],
            // Solo PMs de un tipo activo (las alarmas comunitarias están ocultas).
            'punto_monitoreo_id' => [
                'nullable',
                'integer',
                Rule::exists('puntos_monitoreo', 'id')
                    ->where(fn ($q) => $q->whereIn('tipo_punto_monitoreo_id', TipoPuntoMonitoreo::idsActivos())),
            ],
            // Regla de negocio 3: si el tipo exige ubicación, va un PM o, sin
            // PM, barrio y dirección. Con PM el barrio sale del PM y la
            // dirección es opcional (la novedad suele no estar justo en la cámara).
            'barrio_id' => [
                Rule::excludeIf(fn () => filled($this->input('punto_monitoreo_id'))),
                'nullable',
                Rule::requiredIf(fn () => (bool) $this->tipoNovedad()?->requiere_ubicacion),
                'integer',
                'exists:barrios,id',
            ],
            'direccion' => [
                'nullable',
                Rule::requiredIf(fn () => blank($this->input('punto_monitoreo_id'))
                    && (bool) $this->tipoNovedad()?->requiere_ubicacion),
                'string',
                'max:255',
            ],
            'franja' => [Rule::requiredIf(fn () => $this->esApertura()), 'nullable', Rule::in(array_keys(Novedad::FRANJAS))],
            'grupo_guardia' => [Rule::requiredIf(fn () => $this->esApertura()), 'nullable', 'integer', Rule::in(Novedad::GRUPOS_GUARDIA)],
            // US-005: la descripción no puede estar vacía.
            'descripcion' => ['required', 'string', 'max:5000'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->hasAny(['fecha', 'hora'])) {
                    return;
                }

                $fechaHora = Carbon::createFromFormat('Y-m-d H:i:s', "{$this->input('fecha')} {$this->input('hora')}");

                // US-005: el hecho no puede ser posterior al momento de la carga.
                if ($fechaHora->isFuture()) {
                    $validator->errors()->add('fecha', 'La fecha y hora de la novedad no pueden ser posteriores al momento actual.');
                }
            },
            // Todo novedad pertenece a un turno: sin Apertura vigente solo se
            // puede abrir el turno, y con una abierta no se abre otra.
            function (Validator $validator) {
                if ($validator->errors()->has('tipo_novedad_id')) {
                    return;
                }

                $apertura = app(LibroGuardiaService::class)->aperturaVigente();
                $esApertura = $this->esApertura();

                if (! $apertura && ! $esApertura) {
                    $validator->errors()->add('tipo_novedad_id', 'No hay un turno abierto: registrá primero la Apertura de turno.');
                } elseif ($apertura && $esApertura) {
                    $validator->errors()->add('tipo_novedad_id', "Ya hay un turno abierto (Apertura #{$apertura->id}): registrá el Cierre de turno antes de abrir otro.");
                } elseif ($apertura && ! $validator->errors()->hasAny(['fecha', 'hora'])
                    && "{$this->input('fecha')} {$this->input('hora')}" < $apertura->fecha_hora->format('Y-m-d H:i:s')) {
                    $validator->errors()->add('fecha', 'La novedad no puede ser anterior a la apertura del turno ('.$apertura->fecha_hora->format('d/m/Y H:i:s').').');
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'tipo_novedad_id.not_in' => 'Las constancias de errata y de ampliación las registra el sistema.',
            'punto_monitoreo_id.exists' => 'El punto de monitoreo seleccionado no existe.',
            'barrio_id.required' => 'Sin punto de monitoreo, indicá el barrio.',
            'barrio_id.exists' => 'El barrio seleccionado no existe.',
            'direccion.required' => 'Sin punto de monitoreo, indicá la dirección.',
            'descripcion.required' => 'La descripción no puede estar vacía.',
            'franja.required' => 'Indicá el turno: mañana, tarde o noche.',
            'franja.in' => 'El turno debe ser mañana, tarde o noche.',
            'grupo_guardia.required' => 'Indicá tu grupo de guardia.',
            'grupo_guardia.in' => 'El grupo debe ser del 1 al 4.',
        ];
    }

    private function tipoNovedad(): ?TipoNovedad
    {
        $id = $this->input('tipo_novedad_id');

        return is_numeric($id) ? TipoNovedad::find($id) : null;
    }

    private function esApertura(): bool
    {
        $tipo = $this->tipoNovedad();

        return $tipo !== null && $tipo->id === TipoNovedad::interno(TipoNovedad::APERTURA_TURNO);
    }

    private function conSegundos(mixed $hora): mixed
    {
        return is_string($hora) && preg_match('/^\d{2}:\d{2}$/', $hora) ? "{$hora}:00" : $hora;
    }
}
