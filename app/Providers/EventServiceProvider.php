<?php

namespace App\Providers;

use App\Events\NovedadRegistrada;
use App\Listeners\AuditarAccesosListener;
use App\Listeners\NotificarInteresadosListener;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;

/**
 * OBSERVER: mapea novedades de dominio -> listeners.
 * NovedadRegistrada dispara NotificarInteresadosListener (en cola).
 * Las novedades de autenticación (Login/Failed/Logout/Lockout) los toma
 * AuditarAccesosListener como subscriber (US-001, log de auditoría).
 */
class EventServiceProvider extends ServiceProvider
{
    protected $listen = [
        NovedadRegistrada::class => [
            NotificarInteresadosListener::class,
        ],
    ];

    protected $subscribe = [
        AuditarAccesosListener::class,
    ];
}
