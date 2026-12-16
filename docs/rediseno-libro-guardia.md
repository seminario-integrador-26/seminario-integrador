# Rediseño: Libro de guardia, novedades internas y fin de los turnos

> Nota 2026-12-15: la API pública `/api/v1` se quitó; lo que este documento
> dice de ella queda como registro histórico.

> Estado: **implementado** (2026-10-23), pasos 1 a 6, sin puntos abiertos.
> Pedido del Centro de Monitoreo: las novedades internas (apertura y cierre de
> turno, notas, erratas, otros) se registran en el libro y **se notifican por
> Telegram** como cualquier otra novedad.

## Decisiones tomadas

1. **Grupos de novedad:** Policía, **Guardia Local** e **Internos** (solo esos tres).
   - `seguridad_ciudadana` → se renombra a **Guardia Local**.
   - `oficios_recepcionados` → sus tipos pasan a **Internos**.
   - Internos suma: **Apertura de turno, Cierre de turno, Nota, Errata, Otros**.
2. **La tabla `turnos` desaparece**, igual que la sección "Turnos" del menú y
   la tarjeta (`AbrirTurnoModal`) que se abre sola al Supervisor sin turno abierto.
   Abrir y cerrar el turno pasa a ser **registrar una novedad** de tipo Apertura
   de turno o Cierre de turno.
3. **No hay novedades sin turno** (cambio del 2026-10-26; antes se podía
   registrar sin una apertura vigente): sin Apertura vigente solo se registra
   la Apertura de turno, con una abierta no se abre otra, el hecho no puede
   ser anterior a la Apertura y la fe de errata también pide turno abierto
   (su constancia cae en el libro).
4. **PDF del Libro de guardia (US-012):** se elige una Apertura de turno y el
   PDF incluye todo lo registrado hasta el Cierre de turno siguiente.
5. **Datos de producción:** los turnos cargados se **descartan**. Las novedades
   existentes se conservan; solo pierden `turno_id`.
6. Ya hecho: el panel del Panel se llama "+ Libro de guardia" (en vez de
   "+ Feed de novedades registradas").

## Diseño propuesto

- **Errata:** la corrección **sigue en la tabla `erratas`**, porque de ahí sale la
  vista `novedades_vigentes` (estadísticas, mapa, Excel, API: regla 1). Además, al
  cargarla se crea una novedad interna "Errata" con un resumen para que figure
  en el libro y se notifique. Desde la 4ª tanda la errata registra solo el
  motivo: la constancia queda "Errata sobre AT-2026-0012: <motivo>".
- **Notificación:** sin código nuevo. Todo novedad dispara `NovedadRegistrada` →
  `NotificarInteresadosListener` → Telegram, según los tipos asociados a cada
  grupo en Administración → Notificaciones.
- **Tipos internos:** `es_cuantificable=false` (fuera de estadísticas) y
  `requiere_ubicacion=false`.
- **Apertura de turno:** el personal presente (hoy `turnos.personal_presente`)
  va en la descripción de la novedad. **Cierre de turno:** las novedades
  pendientes (hoy `turnos.novedades_pendientes`) también.
- **Guardia vigente** (Panel, encabezado "TURNO #…"): se deriva de la última
  Apertura de turno sin un Cierre posterior.
- **Constancias automáticas:** las novedades "Errata" y "Ampliación" los crea
  el sistema y no se cargan a mano ni se amplían. Sí se les hace fe de
  errata (2026-11-11): una errata con el motivo mal escrito se corrige con
  otra errata sobre su constancia.
- **Ampliación (2026-11-11):** información posterior a una novedad (tabla
  `ampliaciones`, `AmpliacionService::ampliar`). Mismo circuito que la errata:
  pide turno abierto, deja la constancia "Ampliación sobre AT-2026-0012:
  <detalle>" y se notifica según la matriz.

## Decidido el 2026-10-23 (2ª tanda)

1. **Alcance del Supervisor en Novedades:** ve **todos** las novedades (como el
   Administrativo); desaparece el filtro por turno de `NovedadService::visiblesPara`.
2. **Errata se notifica** como cualquier tipo: según la matriz de
   Administración → Notificaciones.
3. **API pública:** **no** expone el grupo Internos.
4. **Apertura y Cierre se cargan desde "Registrar novedad"** como un tipo más;
   personal presente y novedades van en la descripción. Sin botón propio.
5. Regla 5 de `CLAUDE.md` ("Novedad ↔ turno activo") deja de existir: actualizar
   `CLAUDE.md`, `docs/modelo-dominio.md` y US-012 / US-025 en `docs/backlog.md`
   (paso 6).

## Decidido el 2026-10-23 (3ª tanda)

1. **Los tipos de Oficios (ahora en Internos) siguen contando en
   estadísticas** (`es_cuantificable=true`); solo los 5 internos nuevos no.
2. **La API de estadísticas (`/api/v1/estadisticas/*`) conserva la clave
   `internos`:** da los mismos números que la pantalla (agregados, en la práctica
   solo oficios). "La API no expone Internos" aplica al listado de novedades
   (`/api/v1/novedades`), no a los totales.

## Decidido el 2026-10-23 (4ª tanda)

1. **La fe de errata registra solo el motivo.** El formulario muestra los datos
   de la novedad bloqueados; no se cambia ningún valor (`campo_corregido` en null,
   migración `2026_10_23_000003`). Las erratas anteriores con campo y valores
   se conservan y siguen aplicando en `novedades_vigentes`.
2. **Apertura y Cierre de turno no tienen cámara:** el formulario no muestra
   punto de monitoreo ni timestamp del video, y el backend los descarta si
   llegan (`TipoNovedad::SIN_CAMARA`). Nota y Otros siguen con PM opcional.
3. **Sin PM, barrio y dirección:** al registrar una novedad sin punto de
   monitoreo se cargan barrio y dirección (`novedades.barrio_id`,
   `novedades.direccion`, migración `2026_10_23_000004`). Si el tipo exige
   ubicación, alcanza con PM **o** barrio + dirección (los dos obligatorios);
   si no, son opcionales. Se ven en el detalle, el listado, el Panel, el PDF,
   el Excel (columna Dirección; Barrio = el del PM o el cargado) y el aviso de
   Telegram; el filtro por barrio los incluye. Mapa, heatmap, estadísticas y
   ranking siguen basados en el PM (no hay coordenadas).

## Impacto relevado (≈50 archivos)

- **Backend:** `Turno`, `TurnoService`, `TurnoController`, `AbrirTurnoRequest`,
  `CerrarTurnoRequest`, `SinTurnoActivoException`, `TurnoYaAbiertoException`,
  `NovedadService` (registrar, visiblesPara, detalle), `NovedadController`,
  `ErrataController`/`ErrataService`, `DashboardService`/`DashboardController`,
  `ReporteService`/`ReporteController` + `resources/views/reportes/turno.blade.php`,
  `HandleInertiaRequests` (`turnoSupervisor`), `User::turnos()`,
  `UsuarioController` (no borrar usuario con turnos), `AuditoriaAcceso`
  (turno_abierto / turno_cerrado), `routes/web.php` (`turnos.*`,
  `reportes.turno.pdf`), `GrupoNovedad` (comentario).
- **Base:** migración nueva que saca `novedades.turno_id`, recrea la vista
  `novedades_vigentes` (hoy incluye `e.turno_id`), dropea `turnos`, renombra el
  grupo y mueve los tipos de Oficios Recepcionados a Internos.
  `TipoNovedadSeeder` con el catálogo nuevo. `PermissionSeeder`
  (`turnos.gestionar`), `RoleSeeder`, `NovedadDemoSeeder`, factories
  `TurnoFactory` y `NovedadFactory`.
- **Frontend:** `AbrirTurnoModal`, `AuthenticatedLayout` (menú Turnos y badge
  de turno), `Dashboard`, `Novedades/Create`, `Novedades/Index`, `Novedades/Show`,
  `Reportes/Index`, `Turnos/Index` (se borra), `Usuarios/Auditoria`,
  `TacticalMap`, `Welcome`, `types/index.d.ts`.
- **Tests:** Turnos, Registro/Consulta/Detalle de novedades, Errata, Reportes,
  Dashboard, Notificaciones, Estadísticas, Bitácora, NovedadDemoSeeder.

## Orden sugerido (un commit por paso)

1. ✅ Grupos y catálogo: migración `2026_10_23_000001` renombra las filas
   (`seguridad_ciudadana` → `guardia_local`, `oficios_recepcionados` →
   `internos`); `TipoNovedadSeeder` suma Apertura de turno, Cierre de turno,
   Nota, Errata y Otros (no cuantificables). Front y tests con los códigos nuevos.
2–4. ✅ (un solo commit: estaban acoplados) Apertura y Cierre como novedades
   (`LibroGuardiaService`: turno vigente = última Apertura sin Cierre posterior;
   un Cierre registrado después de otra Apertura no cierra la anterior); sin
   tarjeta automática ni menú Turnos; migración `2026_10_23_000002` borra
   `turnos` y `novedades.turno_id` y recrea `novedades_vigentes`; el Supervisor ve
   todo el libro; permisos `novedades.consultar_historico` y `turnos.gestionar`
   eliminados; PDF (`reportes.guardia.pdf`) de una Apertura al Cierre
   siguiente, con valores vigentes; sin Cierre, no se genera.
5. ✅ Novedad interna "Errata" automático al cargar una fe de errata
   (`ErrataService::corregir`, misma transacción, se notifica según la matriz).
   El tipo Errata no se ofrece ni se acepta en el registro manual ni como
   corrección, y a una constancia no se le hace errata. La API de novedades
   (`/api/v1/novedades`) no publica el grupo Internos.
6. ✅ Docs (`CLAUDE.md`, modelo de dominio, backlog, casos de uso,
   requerimientos, deploy). **Al desplegar:** la migración borra los turnos de
   producción (`deploy.sh` hace backup antes de migrar) y `deploy.sh` corre
   `TipoNovedadSeeder` (tipos internos) y `PermissionSeeder` (borra los permisos
   obsoletos). Revisar en Administración → Notificaciones a qué grupos se
   avisan los tipos internos.
