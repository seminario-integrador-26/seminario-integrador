<?php

namespace App\Events;

use App\Models\Novedad;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Novedad de dominio: se dispara cuando NovedadService persiste un Novedad nueva.
 *
 * OBSERVER (via Laravel Events & Listeners): desacopla el registro de la novedad
 * de sus side-effects (notificación). El que dispara no sabe quién escucha.
 */
class NovedadRegistrada
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly Novedad $novedad,
    ) {}
}
