# CLAUDE.md — Contexto permanente del proyecto

Referencia viva para Claude Code y para el equipo. Es la **fuente de verdad de
arquitectura**. Si algo cambia por requerimientos, actualizar este archivo.

## Dominio

Plataforma web para la gestión de novedades detectadas por el Sistema de
Videovigilancia del Centro de Monitoreo de la Municipalidad de Villa María
(UTN FRVM — Seminario Integrador): registro, clasificación, localización,
notificación y consulta. Reemplaza el triple registro actual (libro de guardia
a mano, sistema de conteo, WhatsApp) por un único registro centralizado.

**Vocabulario: Novedad en todo (decisiones 2026-10-28 y 2026-12-13).** Se dice
**Novedad**, nunca "evento" ni "hecho": en el texto visible (UI, PDF,
exportaciones, notificaciones, validaciones) y también en el código y la base
(modelo `Novedad`, tablas `novedades` / `tipos_novedad` /
`grupos_novedad`, rutas `novedades.*`). Queda por compatibilidad: `/eventos`
redirige a `/novedades`. En `auditoria_accesos` la acción
auditada es la columna `accion` (constantes `AuditoriaAcceso::ACCION_*`).

**Alarmas comunitarias fuera de alcance (decisión 2026-12-09).** Su tipo de PM
queda inactivo (`tipos_punto_monitoreo.activo`) y sus PMs no se ven en ningún
lado (global scope `tipo_activo` en `PuntoMonitoreo`; los joins directos
filtran por `activo`). Los datos se conservan.

**Sin API pública (decisión 2026-12-15).** No se usa: se quitaron `/api/v1`,
Sanctum, la pantalla y el comando de tokens, y la tabla `personal_access_tokens`
(migración `2026_12_15_000001`). Los Datos Abiertos se cubren con el `.xlsx`.
Las acciones `token_api_*` de `AuditoriaAcceso` quedan solo para leer el log viejo.

**Panel (decisión 2026-12-09).** Muestra las novedades de los últimos N días
(parámetro `panel_dias`, 14 por defecto), no solo las del turno vigente.

## Usuarios (tres roles)

Roles vía `spatie/laravel-permission` — **solo estos tres**:

- **Supervisor** — registra novedades (tipo, fecha, horario, ubicación si
  corresponde; novedad **inmutable**); genera la **fe de errata**; abre y cierra
  el **turno de guardia** registrando las novedades internas Apertura de turno /
  Cierre de turno. Al registrar una novedad se dispara la notificación
  automática (Telegram o WhatsApp) según la matriz de Notificaciones.
- **Administrativo** — **solo visualización**: consulta registros,
  búsquedas/filtros, estadísticas y dashboards, y exporta a `.xlsx` y PDF.
  **No** administra usuarios ni tipos de novedad.
- **Administrador de sistema** — todo lo del Administrativo **más** la gestión: administra
  usuarios/roles y tipos de novedad. Hereda lo que el dominio original llamaba
  "Administrador".

**Autenticación (US-001).** El login es por **nombre de usuario** (`username`) y
contraseña; el email es solo el canal de recuperación. Reset de contraseña:
el Administrador de sistema **blanquea** la clave de los demás roles; **entre
Administradores de sistema no** pueden blanquearse (si la pierden, la recuperan
por email vía el flujo estándar de reseteo).

## Reglas de negocio (no negociables)

1. **Novedades inmutables.** No se editan ni se eliminan; se corrigen con **fe de
   errata**, que guarda **solo el motivo** y el autor; los datos de la novedad
   quedan bloqueados (decisión 2026-10-23). La información posterior (qué pasó
   después) se suma con una **ampliación** (decisión 2026-11-11): mismo
   circuito, pero no corrige nada. **La errata y la ampliación son novedades,
   no entidades aparte** (decisión 2026-12-13): novedades de tipo interno Errata
   / Ampliación con `novedad_referida_id` → la novedad que corrigen o amplían
   (`Novedad::erratas()`, `ampliaciones()`, `referido()`); no hay tablas
   `erratas` ni `ampliaciones`. Las erratas anteriores a 2026-10-23 guardan
   además `campo_corregido`, `valor_anterior` y `valor_nuevo` y siguen
   aplicando: para leer estadísticas, mapa, exportaciones y API usar
   `Novedad::vigentes()` (vista `novedades_vigentes`), no `Novedad::query()`.
2. **Clasificación obligatoria.** Todo novedad se clasifica al registrarse por su
   TipoNovedad, que pertenece a un **GrupoNovedad**: Policía, Guardia Local
   o Internos (catálogo real del "Registro de Intervenciones" más las novedades
   internos del libro de guardia, `TipoNovedadSeeder`).
3. **Ubicación condicional.** La ubicación (PuntoMonitoreo) es opcional y
   depende del tipo (`TipoNovedad.requiere_ubicacion`). Sin PM se cargan
   **barrio y dirección** (obligatorios si el tipo exige ubicación, opcionales
   si no). Con PM el barrio sale del PM y la dirección es opcional (dónde fue
   exactamente; decisión 2026-10-28). Apertura, Cierre de turno y Nota no llevan
   ubicación (`TipoNovedad::SIN_CAMARA`).
4. Hay tipos **no cuantificables** que no entran en estadísticas
   (`TipoNovedad.es_cuantificable`). Independiente del punto 3.
   // TODO: confirmar con el equipo cuáles; hoy la planilla real los cuenta a todos.
5. **Libro de guardia sin turnos.** No hay tabla de turnos: el turno se abre y
   se cierra registrando una novedad interna (Apertura de turno / Cierre de
   turno, grupo Internos). **No hay novedades sin turno** (decisión 2026-10-26):
   sin una Apertura vigente solo se puede registrar la Apertura (ni novedades
   ni fe de errata), con una abierta no se abre otra, y el hecho no puede ser
   anterior a la Apertura. Al abrir, el Supervisor indica franja (mañana
   6–14, tarde 14–22, noche 22–6; se preselecciona por la hora) y grupo de guardia (1 a 4): `novedades.franja` /
   `novedades.grupo_guardia`, solo en la Apertura. El turno vigente es la última Apertura sin Cierre
   posterior (`LibroGuardiaService`); `NovedadService` lo vuelve a chequear con
   lock para dos Aperturas simultáneas. Apertura, Cierre y Nota se notifican
   (Telegram/WhatsApp) a todos los grupos por defecto (decisión 2026-10-28). Cada fe de errata y cada ampliación es
   en sí una novedad del libro (novedad interna Errata / Ampliación). Ver `docs/rediseno-libro-guardia.md`.
6. **Sin derivación ni seguimiento.** El sistema registra, clasifica, localiza,
   notifica y consulta; **no** deriva al área ni hace seguimiento posterior del
   novedad (eso queda fuera de alcance por decisión del dominio final).
7. Estadísticas mensuales y anuales por tipo y por ubicación en un período.
8. **Sin API pública** (decisión 2026-12-15): los Datos Abiertos se publican
   con la exportación `.xlsx` UTF-8. No hay `routes/api.php` ni Sanctum.
9. Ubicaciones con **OpenStreetMap vía Leaflet** (no Google Maps).

## Arquitectura

Monolito **Laravel + Inertia.js + React** (frontend interno) + **Blade puro
solo para PDF**.

**No crear:** API (ni para el frontend interno, que lo resuelve Inertia, ni
pública), microservicios, ni edición directa de novedades.

```
Request → Route → Controller (fino) → Service (negocio) → Model/Eloquent → PostgreSQL
                                         ↓ Events/Listeners → Jobs (cola)
```

Detalle completo de carpetas y comunicación: **`docs/arquitectura.md`**.

## SOLID (aplicado)

- **SRP** — Controllers finos; un Service por responsabilidad.
- **OCP** — Exportadores y Notificadores como estrategias detrás de interfaz;
  agregar formato/canal = clase nueva, sin tocar lo existente.
- **LSP** — cualquier `NotificadorInterface` reemplaza a otra sin romper.
- **ISP** — interfaces chicas (`notificar()`, `exportar()`).
- **DIP** — Services dependen de interfaces; binding en ServiceProvider/Factory.

## Patrones

- **Strategy** — `ExportadorInterface` (Xlsx/Pdf), `EstadisticaCalculadorInterface`.
- **Observer** — Laravel Events/Listeners: `NovedadRegistrada` →
  `NotificarInteresadosListener` (en cola) → notificación.
- **Factory** — `ExportadorFactory` / `NotificadorFactory`.
- **Sin Repository Pattern** sobre Eloquent (sobre-ingeniería), salvo consigna
  académica → consultar al equipo antes.

## Stack

Laravel (estable) · PHP 8.5 (≥ 8.5.12) · React + Inertia (Breeze; frontend en **TypeScript**
estricto, solo `.ts`/`.tsx`, ver `docs/migracion-typescript.md`) · Leaflet + OpenStreetMap (react-leaflet) · **PostgreSQL** ·
Laravel Queues (driver database) + Supervisor · notificaciones por **Telegram Bot
API** (gratuita; canal por defecto en producción) o WhatsApp Cloud API de Meta
(no Twilio), elegible con `NOTIFICADOR_CANAL` · maatwebsite/laravel-excel (export `.xlsx` UTF-8) ·
barryvdh/laravel-dompdf (Libro de guardia) · Recharts ·
spatie/laravel-permission (roles **Supervisor, Administrativo, Administrador de sistema** —
solo esos).

## Requerimientos no funcionales (clave)

- **Alta disponibilidad / Zero Downtime** — el centro de monitoreo no frena.
  Migraciones y mantenimientos sin baja de servicio, o protocolo de contingencia.
- **PDF/A** — el Libro de guardia digital (de una Apertura al Cierre de turno) se exporta bajo el
  estándar PDF/A (ISO de archivado a largo plazo): dompdf genera el PDF y
  **Ghostscript** lo convierte a PDF/A-2b (`ConversorPdfAInterface`,
  `config/reportes.php`). // TODO: validar una muestra real con veraPDF.
- **UTF-8** — los `.xlsx` de Datos Abiertos se generan en UTF-8 (tildes, "ñ").

## Modelo de dominio

Ver `docs/modelo-dominio.md`. Entidades: Novedad (incluye fe de errata y ampliación), TipoNovedad,
PuntoMonitoreo, GrupoNovedad, GrupoInteresado, Contacto, Usuario (rol Supervisor,
Administrativo o Administrador de sistema).

## Estado actual del repo

Sobre **PostgreSQL** (ver `docs/levantar-proyecto.md`), con el dominio
implementado (migraciones, modelos, services, tests PHPUnit) y el frontend
en TypeScript. Avance por historia de usuario, decisiones del equipo y
próximos pasos: **`docs/backlog.md`**. Ante ambigüedad: no inventar, dejar
`// TODO: confirmar con el equipo`.
