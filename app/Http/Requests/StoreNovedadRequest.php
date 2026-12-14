<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidaDatosDeNovedad;
use Illuminate\Foundation\Http\FormRequest;

/**
 * US-003 / US-005: validación del registro de una novedad.
 * El autor (usuario_id) y el turno NO vienen del request: los fija NovedadService.
 */
class StoreNovedadRequest extends FormRequest
{
    use ValidaDatosDeNovedad;

    public function authorize(): bool
    {
        // La ruta ya está gateada por middleware role:Supervisor.
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->reglasDeNovedad();
    }
}
