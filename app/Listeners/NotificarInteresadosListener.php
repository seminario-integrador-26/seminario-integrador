<?php

namespace App\Listeners;

use App\Events\NovedadRegistrada;
use App\Services\NotificacionService;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Escucha NovedadRegistrada y despacha la notificación a los grupos interesados
 * (US-006). La lógica vive en NotificacionService.
 *
 * ShouldQueue: corre en cola -> el registro de la novedad responde rápido y no
 * se ve afectado si WhatsApp está lento o caído.
 * Registrado en EventServiceProvider (novedad -> listener).
 */
class NotificarInteresadosListener implements ShouldQueue
{
    public function __construct(private readonly NotificacionService $notificaciones) {}

    public function handle(NovedadRegistrada $event): void
    {
        $this->notificaciones->notificarNovedad($event->novedad);
    }
}
