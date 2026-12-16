<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Bitácora de auditoría del sistema (trazabilidad).
 * Nació para los accesos (US-001) y hoy registra también las acciones de
 * dominio. Registro INMUTABLE (sin updated_at): una fila por acción, nunca se
 * modifica ni se borra.
 */
#[Fillable(['user_id', 'email', 'rol', 'accion', 'descripcion', 'ip_address', 'user_agent'])]
class AuditoriaAcceso extends Model
{
    // Accesos (US-001).
    public const ACCION_LOGIN = 'login';

    public const ACCION_LOGIN_FALLIDO = 'login_fallido';

    public const ACCION_LOGOUT = 'logout';

    public const ACCION_BLOQUEO = 'bloqueo';

    // Acciones de dominio.
    public const ACCION_REGISTRO_NOVEDAD = 'novedad_registrada';

    public const ACCION_ALTA_USUARIO = 'usuario_creado';

    public const ACCION_MOD_USUARIO = 'usuario_actualizado';

    public const ACCION_BAJA_USUARIO = 'usuario_eliminado';

    public const ACCION_ALTA_PERMISO = 'permiso_creado';

    public const ACCION_MOD_PERMISOS = 'permisos_actualizados';

    public const ACCION_TURNO_APERTURA = 'turno_abierto';

    public const ACCION_TURNO_CIERRE = 'turno_cerrado';

    // Notificaciones (US-007).
    public const ACCION_NOTIF_FALLIDA = 'notificacion_fallida';

    public const ACCION_NOTIF_REENVIO = 'notificacion_reenviada';

    // Reportes y exportaciones (US-012, US-013).
    public const ACCION_REPORTE_PDF = 'reporte_pdf';

    public const ACCION_EXPORTACION = 'exportacion_datos';

    // Fe de errata (regla de negocio 1).
    public const ACCION_ERRATA = 'errata_registrada';

    // Ampliación de una novedad.
    public const ACCION_AMPLIACION = 'ampliacion_registrada';

    // Puntos de monitoreo (US-024).
    public const ACCION_PM_ALTA = 'punto_creado';

    public const ACCION_PM_MOD = 'punto_actualizado';

    public const ACCION_PM_BAJA = 'punto_eliminado';

    public const ACCION_PM_IMPORT = 'puntos_importados';

    // Grupos de notificación y correspondencias (US-028).
    public const ACCION_GRUPO_ALTA = 'grupo_creado';

    public const ACCION_GRUPO_MOD = 'grupo_actualizado';

    public const ACCION_GRUPO_BAJA = 'grupo_eliminado';

    public const ACCION_CORRESPONDENCIAS = 'correspondencias_actualizadas';

    // Parámetros del sistema (US-029).
    public const ACCION_PARAMETROS = 'parametros_actualizados';

    // Consulta del propio log (US-027).
    public const ACCION_AUDITORIA_CONSULTA = 'auditoria_consultada';

    // Tokens de la API pública (quitada el 2026-12-15): solo para leer los
    // registros viejos del log; ya no se generan.
    public const ACCION_TOKEN_ALTA = 'token_api_emitido';

    public const ACCION_TOKEN_BAJA = 'token_api_revocado';

    /**
     * Etiquetas legibles para la UI.
     *
     * @var array<string, string>
     */
    public const ACCIONES = [
        self::ACCION_LOGIN => 'Inicio de sesión',
        self::ACCION_LOGIN_FALLIDO => 'Intento fallido',
        self::ACCION_LOGOUT => 'Cierre de sesión',
        self::ACCION_BLOQUEO => 'Cuenta bloqueada',
        self::ACCION_REGISTRO_NOVEDAD => 'Novedad registrada',
        self::ACCION_ALTA_USUARIO => 'Usuario creado',
        self::ACCION_MOD_USUARIO => 'Usuario actualizado',
        self::ACCION_BAJA_USUARIO => 'Usuario eliminado',
        self::ACCION_ALTA_PERMISO => 'Permiso creado',
        self::ACCION_MOD_PERMISOS => 'Permisos de rol actualizados',
        self::ACCION_TURNO_APERTURA => 'Turno abierto',
        self::ACCION_TURNO_CIERRE => 'Turno cerrado',
        self::ACCION_NOTIF_FALLIDA => 'Notificación fallida',
        self::ACCION_NOTIF_REENVIO => 'Notificación reenviada',
        self::ACCION_REPORTE_PDF => 'Reporte PDF generado',
        self::ACCION_EXPORTACION => 'Exportación de datos',
        self::ACCION_ERRATA => 'Fe de errata',
        self::ACCION_AMPLIACION => 'Ampliación',
        self::ACCION_PM_ALTA => 'PM creado',
        self::ACCION_PM_MOD => 'PM actualizado',
        self::ACCION_PM_BAJA => 'PM eliminado',
        self::ACCION_PM_IMPORT => 'PMs importados',
        self::ACCION_GRUPO_ALTA => 'Grupo creado',
        self::ACCION_GRUPO_MOD => 'Grupo actualizado',
        self::ACCION_GRUPO_BAJA => 'Grupo eliminado',
        self::ACCION_CORRESPONDENCIAS => 'Correspondencias actualizadas',
        self::ACCION_PARAMETROS => 'Parámetros actualizados',
        self::ACCION_AUDITORIA_CONSULTA => 'Consulta del log',
        self::ACCION_TOKEN_ALTA => 'Token de API emitido',
        self::ACCION_TOKEN_BAJA => 'Token de API revocado',
    ];

    protected $table = 'auditoria_accesos';

    public const UPDATED_AT = null;

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
