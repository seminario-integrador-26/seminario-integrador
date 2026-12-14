<?php

namespace App\Http\Requests;

use App\Services\NovedadService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * CU04 / US-008 / US-009: filtros y orden de la consulta de novedades. Todos
 * opcionales. La autorización la resuelve el middleware `permission:novedades.consultar`.
 */
class BuscarNovedadesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'tipo_novedad_id' => ['nullable', 'integer', 'exists:tipos_novedad,id'],
            // categorias = códigos de GrupoNovedad (selección múltiple).
            'categorias' => ['nullable', 'array'],
            'categorias.*' => ['string', 'exists:grupos_novedad,codigo'],
            'punto_monitoreo_id' => ['nullable', 'integer', 'exists:puntos_monitoreo,id'],
            // tipo_punto = código de TipoPuntoMonitoreo (municipal | provincial | alarma).
            'tipo_punto' => ['nullable', 'string', 'exists:tipos_punto_monitoreo,codigo'],
            'barrio_id' => ['nullable', 'integer', 'exists:barrios,id'],
            'cuadrante_id' => ['nullable', 'integer', 'exists:cuadrantes,id'],
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:desde'],
            // Franja horaria: si hora_desde > hora_hasta, cruza la medianoche.
            'hora_desde' => ['nullable', 'date_format:H:i'],
            'hora_hasta' => ['nullable', 'date_format:H:i'],
            'texto' => ['nullable', 'string', 'max:100'],
            // US-011: con/sin ubicación, solo informativos o sin informativos.
            'alcance' => ['nullable', Rule::in(NovedadService::ALCANCES)],
            'orden' => ['nullable', Rule::in(NovedadService::ORDENES)],
            'direccion' => ['nullable', Rule::in(['asc', 'desc'])],
        ];
    }

    public function attributes(): array
    {
        return [
            'hora_desde' => 'hora desde',
            'hora_hasta' => 'hora hasta',
            'texto' => 'texto',
        ];
    }
}
