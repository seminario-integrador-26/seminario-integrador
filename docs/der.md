# DER — Diagrama Entidad-Relación

Esquema PostgreSQL actual (migraciones hasta
`2026_12_13_000002_renombrar_evento_a_novedad`). Se omiten las tablas
de infraestructura de Laravel (`cache`, `jobs`, `sessions`,
`password_reset_tokens`, `failed_jobs`) y las de permisos finos de spatie
(`permissions`, `role_has_permissions`, `model_has_permissions`).

![DER](der.png)

Imagen generada desde el bloque de abajo (copiado a `der.mmd`) con
`npx @mermaid-js/mermaid-cli -i der.mmd -o docs/der.svg` y
`... -o docs/der.png -s 2 -b white` (en Ubuntu reciente hace falta
`-p` con un config de puppeteer `{"args":["--no-sandbox"]}`). Fuente editable:

```mermaid
erDiagram
    users ||--o{ novedades : "registra"
    users |o--o{ auditoria_accesos : "genera"
    users ||--o{ model_has_roles : "tiene"
    roles ||--o{ model_has_roles : "asignado en"
    users ||--o{ personal_access_tokens : "posee (API)"

    grupos_novedad ||--o{ tipos_novedad : "agrupa"
    tipos_novedad ||--o{ novedades : "clasifica"
    tipos_novedad ||--o{ grupo_interesado_tipo_novedad : "notifica a"
    grupos_interesados ||--o{ grupo_interesado_tipo_novedad : "se suscribe"
    grupos_interesados ||--o{ contactos : "contiene"
    grupos_interesados ||--o{ notificaciones : "recibe"

    tipos_punto_monitoreo ||--o{ puntos_monitoreo : "tipifica"
    barrios |o--o{ puntos_monitoreo : "ubica"
    cuadrantes |o--o{ puntos_monitoreo : "ubica"
    puntos_monitoreo |o--o{ novedades : "localiza"
    barrios |o--o{ novedades : "localiza (sin PM)"

    novedades |o--o{ novedades : "errata / ampliación de"
    novedades ||--o{ notificaciones : "dispara"

    users {
        bigint id PK
        string name
        string username UK
        string email UK
        timestamp email_verified_at "nullable"
        string password
        string remember_token "nullable"
        smallint intentos_fallidos "default 0"
        timestamp bloqueado_hasta "nullable"
        timestamp created_at
        timestamp updated_at
    }
    roles {
        bigint id PK
        string name "Supervisor | Administrativo | Administrador de sistema"
        string guard_name
    }
    model_has_roles {
        bigint role_id PK,FK
        string model_type PK
        bigint model_id PK,FK
    }
    personal_access_tokens {
        bigint id PK
        string tokenable_type
        bigint tokenable_id FK
        text name
        string token UK
        text abilities "nullable"
        timestamp last_used_at "nullable"
        timestamp expires_at "nullable"
    }
    auditoria_accesos {
        bigint id PK
        bigint user_id FK "nullable"
        string email
        string rol "nullable"
        string accion
        string descripcion "nullable"
        string ip_address "nullable"
        text user_agent "nullable"
        timestamp created_at "inmutable"
    }
    grupos_novedad {
        bigint id PK
        string codigo UK
        string nombre UK "Policía | Guardia Local | Internos"
        text descripcion "nullable"
    }
    tipos_novedad {
        bigint id PK
        bigint grupo_novedad_id FK "UK(grupo_novedad_id, nombre)"
        string nombre
        text descripcion "nullable"
        boolean requiere_ubicacion
        boolean es_cuantificable
        boolean notifica
    }
    tipos_punto_monitoreo {
        bigint id PK
        string codigo UK
        string nombre UK
        text descripcion "nullable"
        boolean activo "false = fuera de alcance"
    }
    barrios {
        bigint id PK
        string nombre UK
    }
    cuadrantes {
        bigint id PK
        string nombre UK
    }
    puntos_monitoreo {
        bigint id PK
        string codigo UK
        string nombre
        bigint tipo_punto_monitoreo_id FK
        bigint barrio_id FK "nullable"
        bigint cuadrante_id FK "nullable"
        string descripcion "nullable"
        decimal latitud "nullable"
        decimal longitud "nullable"
    }
    novedades {
        bigint id PK
        bigint tipo_novedad_id FK
        bigint punto_monitoreo_id FK "nullable"
        bigint barrio_id FK "nullable (sin PM)"
        string direccion "nullable"
        string franja "solo Apertura"
        smallint grupo_guardia "solo Apertura (1-4)"
        bigint usuario_id FK
        bigint novedad_referida_id FK "solo Errata / Ampliación"
        timestamp fecha_hora
        time timestamp_video "legado, ya no se carga"
        text descripcion "Errata: motivo · Ampliación: detalle"
        string campo_corregido "solo erratas legadas"
        text valor_anterior "solo erratas legadas"
        text valor_nuevo "solo erratas legadas"
        timestamp created_at "inmutable"
    }
    grupos_interesados {
        bigint id PK
        string nombre UK
        string identificador_whatsapp "nullable"
        string telegram_chat_id "nullable"
    }
    contactos {
        bigint id PK
        bigint grupo_interesado_id FK
        string nombre
        string numero_whatsapp
    }
    grupo_interesado_tipo_novedad {
        bigint grupo_interesado_id PK,FK
        bigint tipo_novedad_id PK,FK
    }
    notificaciones {
        bigint id PK
        bigint novedad_id FK
        bigint grupo_interesado_id FK
        string canal "telegram | whatsapp"
        text mensaje
        string estado "pendiente | enviada | fallida"
        smallint intentos
        text error "nullable"
        timestamp enviada_at "nullable"
    }
    parametros {
        string clave PK
        integer valor
    }
```

Salvo `novedades` y `auditoria_accesos` (solo `created_at`) y las tablas de spatie y la pivote, todas las tablas tienen
`created_at` / `updated_at`; se omiten en el diagrama para que se lea mejor.

## Notas

- **Sin tabla de turnos.** El turno es un par de novedades internas (Apertura /
  Cierre de turno, grupo Internos); `franja` y `grupo_guardia` solo se cargan en
  la Apertura.
- **Fe de errata y ampliación = novedades (2026-12-13).** No tienen tabla
  propia: son filas de `novedades` de tipo interno Errata / Ampliación cuyo
  `novedad_referida_id` apunta a la novedad que corrigen o amplían (relación
  recursiva). El motivo o el detalle van en `descripcion` ("Errata sobre
  AT-2026-0012: …"). Una errata también puede referir a otra errata o a una
  ampliación.
- **Erratas legadas.** Las anteriores a 2026-10-23 corregían un campo:
  `campo_corregido`, `valor_anterior` y `valor_nuevo` (vacíos en el resto).
- **Inmutabilidad.** `novedades` solo tiene `created_at`; el modelo bloquea
  update y delete.
- **Vista `novedades_vigentes`.** Misma forma que `novedades` con las correcciones de
  las erratas legadas (campo/valor, la última de cada campo) aplicadas; la
  leen estadísticas, mapa, exportaciones y API.
- **Ubicación.** Con PM el barrio sale de `puntos_monitoreo.barrio_id`; sin PM
  se usan `novedades.barrio_id` + `direccion`.
- **Alarmas comunitarias (2026-12-09).** Su tipo de PM tiene `activo = false`:
  sus PMs se ocultan en toda la app (global scope `tipo_activo` en
  `PuntoMonitoreo`), pero los datos se conservan.
- `parametros` es una tabla clave/valor de configuración, sin relaciones
  (expiración de sesión, intentos de login, bloqueo, `panel_dias`, etc.).
