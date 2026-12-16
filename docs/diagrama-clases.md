# Diagrama de clases del dominio

Generado desde los modelos de `app/Models` (al 2026-12-15, con la migración
`2026_12_15_000001_drop_personal_access_tokens_table`). Complementa al DER
(`docs/der.md`): acá se ven las clases, sus operaciones principales y las
reglas de negocio; allá, las tablas.

![Diagrama de clases](diagrama-clases.png)

Imagen generada desde el bloque de abajo (copiado a `clases.mmd`) con
`npx @mermaid-js/mermaid-cli -i clases.mmd -o docs/diagrama-clases.svg` y
`... -o docs/diagrama-clases.png -s 2 -b white` (en Ubuntu reciente, con
`-p` y un config de puppeteer `{"args":["--no-sandbox"]}`). Fuente editable:

```mermaid
classDiagram
    direction TB

    class Usuario {
        <<User · Eloquent>>
        +string name
        +string username «único»
        +string email «único»
        +string password
        +int intentos_fallidos
        +datetime? bloqueado_hasta
        +novedades() HasMany
        +hasRole(rol) bool
    }

    class Rol {
        <<spatie>>
        +string name
        Supervisor
        Administrativo
        Administrador de sistema
    }

    class Novedad {
        <<inmutable>>
        +int tipo_novedad_id
        +int? punto_monitoreo_id
        +int? barrio_id
        +string? direccion
        +string? franja
        +int? grupo_guardia
        +int usuario_id
        +int? novedad_referida_id
        +datetime fecha_hora
        +string descripcion
        +string? campo_corregido
        +string? valor_anterior
        +string? valor_nuevo
        +datetime created_at
        +vigentes()$ Builder
        +codigo() string
        +ubicacion() string
        +guardia() string
        +referido() BelongsTo
        +erratas() HasMany
        +ampliaciones() HasMany
        +textoSinReferencia() string
        +valoresVigentes() array
    }

    class TipoNovedad {
        +string nombre
        +string? descripcion
        +bool requiere_ubicacion
        +bool es_cuantificable
        +bool notifica
        +APERTURA_TURNO$
        +CIERRE_TURNO$
        +NOTA$
        +ERRATA$
        +AMPLIACION$
        +interno(nombre)$ int
        +sinCamara() bool
        +esDeTurno() bool
    }

    class GrupoNovedad {
        +string codigo «único»
        +string nombre
        +string? descripcion
        +opciones()$ array
    }

    class PuntoMonitoreo {
        <<scope tipo_activo>>
        +string codigo «único»
        +string nombre
        +string? descripcion
        +decimal? latitud
        +decimal? longitud
        +paraMapa()$ Collection
    }

    class TipoPuntoMonitoreo {
        +string codigo «único»
        +string nombre
        +bool activo
        +idsActivos()$ Builder
    }

    class Barrio {
        +string nombre «único»
    }

    class Cuadrante {
        +string nombre «único»
    }

    class GrupoInteresado {
        +string nombre «único»
        +string? identificador_whatsapp
        +string? telegram_chat_id
        +destinatarios(canal) array
    }

    class Contacto {
        +string nombre
        +string numero_whatsapp
    }

    class Notificacion {
        +string canal
        +string mensaje
        +string estado
        +int intentos
        +string? error
        +datetime? enviada_at
    }

    class AuditoriaAcceso {
        <<inmutable>>
        +string email
        +string? rol
        +string accion
        +string? descripcion
        +string? ip_address
        +datetime created_at
    }

    class Parametro {
        +string clave
        +int valor
        +valor(clave)$ int
        +vigentes()$ array
    }

    Usuario "0..*" -- "1..*" Rol : tiene
    Usuario "1" --> "0..*" Novedad : registra
    Usuario "0..1" --> "0..*" AuditoriaAcceso : genera

    GrupoNovedad "1" *-- "0..*" TipoNovedad : agrupa
    TipoNovedad "1" --> "0..*" Novedad : clasifica
    TipoNovedad "0..*" -- "0..*" GrupoInteresado : notifica a

    TipoPuntoMonitoreo "1" --> "0..*" PuntoMonitoreo : tipifica
    Barrio "0..1" --> "0..*" PuntoMonitoreo : ubica
    Cuadrante "0..1" --> "0..*" PuntoMonitoreo : ubica
    PuntoMonitoreo "0..1" --> "0..*" Novedad : localiza
    Barrio "0..1" --> "0..*" Novedad : localiza sin PM

    Novedad "0..1" <-- "0..*" Novedad : errata / ampliación de
    Novedad "1" --> "0..*" Notificacion : dispara
    GrupoInteresado "1" --> "0..*" Notificacion : recibe
    GrupoInteresado "1" *-- "0..*" Contacto : contiene

    note for Novedad "RN-01: inmutable (update y delete lanzan LogicException).<br>Fe de errata y ampliación NO son clases: son Novedades<br>de tipo Errata / Ampliación; novedad_referida_id apunta<br>a la novedad que corrigen o amplían.<br>campo_corregido y valores: solo erratas legadas.<br>Sin clase Turno: Apertura → Cierre son Novedades internas."
    note for TipoNovedad "RN-03: requiere_ubicacion = false → ubicación opcional.<br>RN-04: es_cuantificable = false → fuera de estadísticas."
```

## Notas

- **Sin clases Errata, Ampliacion ni Turno.** La fe de errata y la ampliación
  son novedades (decisión 2026-12-13) y el turno se abre y cierra con
  novedades internas (rediseño 2026-10-23).
- `Novedad::vigentes()` lee la vista `novedades_vigentes` (valores con las
  erratas legadas aplicadas): la usan estadísticas, mapa y exportaciones.
- `PuntoMonitoreo` tiene un global scope `tipo_activo`: los PMs de tipos
  inactivos (alarmas comunitarias, fuera de alcance) no se ven en la app.
- `Parametro` es configuración clave/valor (sesión, login, bloqueo,
  `panel_dias`, reintentos de notificación), sin relaciones.
- `Usuario` ya no usa `HasApiTokens` (Sanctum): la API pública se quitó
  (decisión 2026-12-15).
- Se omiten los services, controllers y estrategias (notificadores,
  exportadores): ver `diagrams/servicios-patrones.puml` y `docs/arquitectura.md`.
