import { estiloGrupo } from '@/catalogos';
import EstadoNotificaciones from '@/Components/EstadoNotificaciones';
import FlashMessages from '@/Components/FlashMessages';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import type { Notificacion, PageProps } from '@/types';
import { Head, Link, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';

/** Fe de errata ya legible (NovedadController::show). */
interface ErrataDetalle {
    id: number;
    /** Etiqueta del campo corregido (Errata::CAMPOS); null en las de solo motivo. */
    campo: string | null;
    anterior: string | null;
    nuevo: string | null;
    motivo: string;
    autor: string | null;
    /** dd/mm/aaaa hh:mm:ss */
    fecha: string | null;
}

/** Ampliación de la novedad (NovedadController::show). */
interface AmpliacionDetalle {
    id: number;
    detalle: string;
    autor: string | null;
    /** dd/mm/aaaa hh:mm:ss */
    fecha: string | null;
}

/** Detalle de la novedad con sus valores vigentes (NovedadController::show). */
interface NovedadDetalle {
    id: number;
    tipo: string;
    /** Nombre del GrupoNovedad. */
    categoria: string;
    informativo: boolean;
    cuantificable: boolean;
    /** dd/mm/aaaa */
    fecha: string;
    /** hh:mm:ss */
    hora: string;
    descripcion: string | null;
    punto: {
        codigo: string;
        nombre: string;
        tipo: string;
        barrio: string | null;
        cuadrante: string | null;
        latitud: number | null;
        longitud: number | null;
    } | null;
    /** Sin PM: barrio y dirección cargados a mano. */
    barrio: string | null;
    direccion: string | null;
    /** Apertura de turno: "Mañana · Grupo 2". */
    guardia: string | null;
    erratas: ErrataDetalle[];
    ampliaciones: AmpliacionDetalle[];
    autor: string | null;
    registrado: string | null;
    notificaciones: Notificacion[];
}

const badge =
    'inline-flex border px-2 py-0.5 font-mono text-[10px] font-bold uppercase leading-4';

function Dato({ etiqueta, children, className = '' }: { etiqueta: string; children?: ReactNode; className?: string }) {
    return (
        <div className={className}>
            <dt className="font-mono text-[10px] font-bold uppercase tracking-widest text-atalaya-text-dim">
                {etiqueta}
            </dt>
            <dd className="mt-1 text-sm text-white">{children ?? '—'}</dd>
        </div>
    );
}

/**
 * US-010: detalle completo de una novedad. Solo lectura: las novedades son
 * inmutables (las correcciones van por fe de errata y la información
 * posterior, por ampliación).
 */
export default function Show({
    novedad,
    puedeCorregir,
    puedeAmpliar,
}: {
    novedad: NovedadDetalle;
    puedeCorregir: boolean;
    puedeAmpliar: boolean;
}) {
    const { auth } = usePage<PageProps>().props;
    const puedeReenviar = auth.roles.includes('Supervisor');

    return (
        <AuthenticatedLayout
            header={
                <div className="flex items-center justify-between gap-4">
                    <h2 className="font-mono text-sm font-bold uppercase tracking-widest text-white">
                        Novedad #{novedad.id}
                    </h2>
                    <div className="flex items-center gap-4">
                        {puedeAmpliar && (
                            <Link
                                href={route('ampliaciones.create', novedad.id)}
                                className="border border-atalaya-cyan px-3 py-1 font-mono text-xs font-bold uppercase text-atalaya-cyan hover:bg-atalaya-cyan/10"
                            >
                                Ampliación
                            </Link>
                        )}
                        {puedeCorregir && (
                            <Link
                                href={route('erratas.create', novedad.id)}
                                className="border border-atalaya-amber px-3 py-1 font-mono text-xs font-bold uppercase text-atalaya-amber hover:bg-atalaya-amber/10"
                            >
                                Fe de errata
                            </Link>
                        )}
                        <Link
                            href={route('novedades.index')}
                            className="font-mono text-xs font-bold uppercase text-atalaya-cyan hover:underline"
                        >
                            ← Volver a novedades
                        </Link>
                    </div>
                </div>
            }
        >
            <Head title={`Novedad #${novedad.id}`} />

            <div className="py-12">
                <div className="mx-auto max-w-4xl space-y-4 px-4 sm:px-6 lg:px-8">
                    <FlashMessages />

                    {novedad.erratas.length > 0 && (
                        <p className="border border-atalaya-amber/50 bg-atalaya-amber/10 px-4 py-2 text-sm text-amber-100">
                            Esta novedad tiene {novedad.erratas.length} fe(s) de
                            errata; el detalle está al final.
                        </p>
                    )}

                    {novedad.ampliaciones.length > 0 && (
                        <p className="border border-atalaya-cyan/50 bg-atalaya-cyan/10 px-4 py-2 text-sm text-cyan-100">
                            Esta novedad tiene {novedad.ampliaciones.length}{' '}
                            ampliación(es); el detalle está al final.
                        </p>
                    )}

                    <section className="border border-atalaya-border bg-atalaya-surface p-6">
                        <div className="flex flex-wrap items-center gap-2">
                            <h3 className="mr-2 text-lg font-semibold text-white">
                                {novedad.tipo}
                            </h3>
                            <span className={badge} style={estiloGrupo(novedad.categoria)}>
                                {novedad.categoria}
                            </span>
                            {!novedad.punto && !novedad.direccion && !novedad.barrio && (
                                <span
                                    className={`${badge} border-atalaya-cyan/60 text-atalaya-cyan`}
                                >
                                    Sin ubicación
                                </span>
                            )}
                            {!novedad.cuantificable && (
                                <span
                                    className={`${badge} border-atalaya-border text-atalaya-text-muted`}
                                    title="No cuenta en las estadísticas"
                                >
                                    No cuantificable
                                </span>
                            )}
                        </div>

                        <dl className="mt-6 grid grid-cols-1 gap-6 sm:grid-cols-3">
                            <Dato etiqueta="Fecha de la novedad">{novedad.fecha}</Dato>
                            <Dato etiqueta="Horario de la novedad">
                                <span className="font-mono">{novedad.hora}</span>
                            </Dato>
                            {novedad.guardia && (
                                <Dato etiqueta="Turno y grupo">
                                    {novedad.guardia}
                                </Dato>
                            )}
                            <Dato
                                etiqueta="Descripción"
                                className="sm:col-span-3"
                            >
                                <p className="whitespace-pre-line text-atalaya-text-muted">
                                    {novedad.descripcion || '—'}
                                </p>
                            </Dato>
                        </dl>
                    </section>

                    <section className="border border-atalaya-border bg-atalaya-surface p-6">
                        <h3 className="font-mono text-xs font-bold uppercase tracking-widest text-atalaya-text-dim">
                            Ubicación
                        </h3>
                        {novedad.punto ? (
                            <dl className="mt-4 grid grid-cols-1 gap-6 sm:grid-cols-3">
                                <Dato etiqueta="Punto de monitoreo">
                                    {novedad.punto.codigo} — {novedad.punto.nombre}
                                </Dato>
                                <Dato etiqueta="Tipo de PM">
                                    {novedad.punto.tipo}
                                </Dato>
                                {novedad.direccion && (
                                    <Dato etiqueta="Dirección">
                                        {novedad.direccion}
                                    </Dato>
                                )}
                                <Dato etiqueta="Barrio / cuadrante">
                                    {[novedad.punto.barrio, novedad.punto.cuadrante].filter(Boolean).join(' · ') || '—'}
                                </Dato>
                                <Dato etiqueta="Coordenadas">
                                    <span className="font-mono text-xs">
                                        {novedad.punto.latitud},{' '}
                                        {novedad.punto.longitud}
                                    </span>
                                </Dato>
                            </dl>
                        ) : novedad.direccion || novedad.barrio ? (
                            <>
                                <dl className="mt-4 grid grid-cols-1 gap-6 sm:grid-cols-3">
                                    <Dato etiqueta="Dirección">
                                        {novedad.direccion || '—'}
                                    </Dato>
                                    <Dato etiqueta="Barrio">
                                        {novedad.barrio || '—'}
                                    </Dato>
                                </dl>
                                <p className="mt-4 text-xs text-atalaya-text-dim">
                                    Sin punto de monitoreo: no figura en el mapa
                                    ni en las estadísticas por PM.
                                </p>
                            </>
                        ) : (
                            <p className="mt-4 text-sm text-atalaya-text-muted">
                                Novedad sin ubicación: no se incluye en las
                                estadísticas por ubicación.
                            </p>
                        )}
                    </section>

                    <section className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div className="border border-atalaya-border bg-atalaya-surface p-6">
                            <h3 className="font-mono text-xs font-bold uppercase tracking-widest text-atalaya-text-dim">
                                Registro
                            </h3>
                            <dl className="mt-4 space-y-4">
                                <Dato etiqueta="Registró">{novedad.autor}</Dato>
                                <Dato etiqueta="Fecha de carga en el sistema">
                                    {novedad.registrado}
                                </Dato>
                            </dl>
                        </div>

                        <div className="border border-atalaya-border bg-atalaya-surface p-6">
                            <h3 className="font-mono text-xs font-bold uppercase tracking-widest text-atalaya-text-dim">
                                Notificaciones
                            </h3>
                            <div className="mt-4">
                                <EstadoNotificaciones
                                    notificaciones={novedad.notificaciones}
                                    puedeReenviar={puedeReenviar}
                                />
                            </div>
                        </div>
                    </section>

                    {novedad.ampliaciones.length > 0 && (
                        <section className="border border-atalaya-border bg-atalaya-surface p-6">
                            <h3 className="font-mono text-xs font-bold uppercase tracking-widest text-atalaya-text-dim">
                                Ampliaciones
                            </h3>
                            <ol className="mt-4 space-y-4">
                                {novedad.ampliaciones.map((a) => (
                                    <li
                                        key={a.id}
                                        className="border-l-2 border-atalaya-cyan pl-4 text-sm"
                                    >
                                        <p className="whitespace-pre-line text-white">
                                            {a.detalle}
                                        </p>
                                        <p className="text-xs text-atalaya-text-dim">
                                            {a.autor} · {a.fecha}
                                        </p>
                                    </li>
                                ))}
                            </ol>
                        </section>
                    )}

                    {novedad.erratas.length > 0 && (
                        <section className="border border-atalaya-border bg-atalaya-surface p-6">
                            <h3 className="font-mono text-xs font-bold uppercase tracking-widest text-atalaya-text-dim">
                                Fe de erratas
                            </h3>
                            <ol className="mt-4 space-y-4">
                                {novedad.erratas.map((e) => (
                                    <li
                                        key={e.id}
                                        className="border-l-2 border-atalaya-amber pl-4 text-sm"
                                    >
                                        {e.campo !== null ? (
                                            <>
                                                <p className="font-medium text-white">
                                                    {e.campo}
                                                </p>
                                                <p className="mt-1 text-atalaya-text-muted">
                                                    <span className="text-atalaya-text-dim line-through">
                                                        {e.anterior ?? '(vacío)'}
                                                    </span>{' '}
                                                    →{' '}
                                                    <span className="text-white">
                                                        {e.nuevo ?? '(vacío)'}
                                                    </span>
                                                </p>
                                                <p className="mt-1 text-xs text-atalaya-text-dim">
                                                    Motivo: {e.motivo}
                                                </p>
                                            </>
                                        ) : (
                                            <p className="whitespace-pre-line text-white">
                                                {e.motivo}
                                            </p>
                                        )}
                                        <p className="text-xs text-atalaya-text-dim">
                                            {e.autor} · {e.fecha}
                                        </p>
                                    </li>
                                ))}
                            </ol>
                        </section>
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
