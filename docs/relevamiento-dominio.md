# Relevamiento del dominio

> Contexto de negocio. Completar con lo relevado en la Municipalidad.

## Situación actual (problema)

El misma novedad se registra **3 veces** y sin generar reportes útiles:

1. Libro de guardia, a mano.
2. Sistema de conteo estadístico.
3. WhatsApp.

No hay un registro único ni información para tomar decisiones.

## Objetivo del sistema

Centralizar en **un único registro**: registro, clasificación, localización,
notificación y consulta de novedades detectadas por el Centro de Monitoreo
(Sistema de Videovigilancia, Municipalidad de Villa María).

## Actores

- **Supervisor** — registra novedades, genera fe de errata y gestiona los turnos
  de guardia (abre/cierra).
- **Administrativo** — **solo visualización**: consulta, ve estadísticas y
  dashboards, y exporta. No administra usuarios ni tipos de novedad.
- **Administrador de sistema** — todo lo del Administrativo más la gestión de usuarios/roles
  y tipos de novedad.
- ~~**Sistemas externos** (Gobierno Abierto) — consumen la API pública.~~
  Sin API desde 2026-12-15: reciben el `.xlsx` de Datos Abiertos.

## Clasificación de novedades

Las novedades se relacionan con **prevención**, **convivencia urbana** o
**seguridad pública**; además existen novedades **informativos** (no
cuantificables). El sistema **no** deriva ni hace seguimiento posterior del
novedad (fuera de alcance).

<!-- TODO: detalles del proceso actual, áreas destino, grupos de WhatsApp reales -->
