import Alert from '@/Components/Alert';
import FechaInput from '@/Components/FechaInput';
import FlashMessages from '@/Components/FlashMessages';
import HoraInput from '@/Components/HoraInput';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import MapaPuntosMonitoreo, { EncabezadoMapaPuntos } from '@/Components/MapaPuntosMonitoreo';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import type { Opciones, PuntoMapa, TipoNovedadOpcion } from '@/types';
import { Head, Link, useForm } from '@inertiajs/react';
import type { FormEvent, ReactNode } from 'react';

/** Valores vigentes de la novedad (NovedadService::formularioSobre). */
export interface NovedadVigente {
    id: number;
    tipo_novedad_id: number;
    /** aaaa-mm-dd */
    fecha: string;
    /** hh:mm:ss */
    hora: string;
    punto_monitoreo_id: number | null;
    descripcion: string | null;
    /** Dirección y barrio cuando no hay PM (Novedad::ubicacion). */
    ubicacion: string | null;
}

/** Props que arma NovedadService::formularioSobre. */
export interface PropsSobreNovedad {
    novedad: NovedadVigente;
    tipos: TipoNovedadOpcion[];
    categorias: Opciones;
    puntos: PuntoMapa[];
    tiposPunto: Opciones;
}

interface Props extends PropsSobreNovedad {
    /** "Fe de errata", "Ampliación". */
    titulo: string;
    aviso: ReactNode;
    /** Campo de texto que se registra (motivo, detalle). */
    campo: string;
    etiqueta: string;
    placeholder: string;
    boton: string;
    /** Ruta del POST (erratas.store, ampliaciones.store). */
    ruta: string;
}

const campoClass =
    'mt-1 block w-full rounded-none border-atalaya-border bg-atalaya-canvas font-mono text-xs ' +
    'text-white focus:border-atalaya-cyan focus:ring-1 focus:ring-atalaya-cyan';

const bloqueadoClass = 'disabled:cursor-not-allowed disabled:text-atalaya-text-muted';

/**
 * Formulario que se carga SOBRE una novedad ya registrada (fe de errata,
 * ampliación): sus datos se muestran bloqueados (regla de negocio 1) y solo
 * se registra un texto, con el autor.
 */
export default function FormularioSobreNovedad({
    novedad,
    tipos,
    categorias,
    puntos,
    tiposPunto,
    titulo,
    aviso,
    campo,
    etiqueta,
    placeholder,
    boton,
    ruta,
}: Props) {
    const { data, setData, post, processing, errors } = useForm<Record<string, string>>({ [campo]: '' });

    const tipo = tipos.find((t) => t.id === novedad.tipo_novedad_id);
    const punto = puntos.find((p) => p.id === novedad.punto_monitoreo_id);
    const texto = data[campo] ?? '';

    const submit = (e: FormEvent) => {
        e.preventDefault();
        post(route(ruta, novedad.id), {
            // Con errores se queda donde está; al registrar va al detalle de
            // la novedad desde arriba, donde aparece la confirmación.
            preserveScroll: (page) => Object.keys(page.props.errors).length > 0,
        });
    };

    return (
        <AuthenticatedLayout
            header={
                <div className="flex items-center justify-between gap-4">
                    <h2 className="font-mono text-sm font-bold uppercase tracking-widest text-white">
                        {titulo} · Novedad #{novedad.id}
                    </h2>
                    <Link
                        href={route('novedades.show', novedad.id)}
                        className="font-mono text-xs font-bold uppercase text-atalaya-cyan hover:underline"
                    >
                        ← Volver a la novedad
                    </Link>
                </div>
            }
        >
            <Head title={`${titulo} · Novedad #${novedad.id}`} />

            <div className="py-12">
                <div className="mx-auto max-w-7xl space-y-4 px-4 sm:px-6 lg:px-8">
                    <FlashMessages />

                    <Alert variant="info">{aviso}</Alert>

                    <form
                        onSubmit={submit}
                        className="grid gap-6 border border-atalaya-border bg-atalaya-surface p-6 lg:grid-cols-5"
                    >
                        <div className="space-y-6 lg:col-span-2">
                            <fieldset disabled className="space-y-6">
                                <div>
                                    <InputLabel htmlFor="tipo_novedad_id" value="Tipo de novedad" />
                                    <TextInput
                                        id="tipo_novedad_id"
                                        className={'mt-1 block w-full ' + bloqueadoClass}
                                        value={tipo ? `${tipo.nombre} · ${categorias[tipo.categoria] ?? ''}` : ''}
                                        readOnly
                                    />
                                </div>

                                <div className="grid gap-6 sm:grid-cols-2">
                                    <div>
                                        <InputLabel htmlFor="fecha" value="Fecha de la novedad" />
                                        <FechaInput
                                            id="fecha"
                                            className={'mt-1 block w-full ' + bloqueadoClass}
                                            value={novedad.fecha}
                                            readOnly
                                        />
                                    </div>
                                    <div>
                                        <InputLabel htmlFor="hora" value="Horario de la novedad" />
                                        <HoraInput
                                            id="hora"
                                            segundos
                                            className={'mt-1 block w-full ' + bloqueadoClass}
                                            value={novedad.hora}
                                            readOnly
                                        />
                                    </div>
                                </div>

                                <div>
                                    <InputLabel htmlFor="punto_monitoreo_id" value="Ubicación" />
                                    <TextInput
                                        id="punto_monitoreo_id"
                                        className={'mt-1 block w-full ' + bloqueadoClass}
                                        value={
                                            punto
                                                ? `${punto.codigo} — ${punto.nombre} · ${tiposPunto[punto.tipo] ?? ''}`
                                                : (novedad.ubicacion ?? 'Sin ubicación')
                                        }
                                        readOnly
                                    />
                                </div>

                                <div>
                                    <InputLabel htmlFor="descripcion" value="Descripción" />
                                    <textarea
                                        id="descripcion"
                                        rows={4}
                                        className={campoClass + ' ' + bloqueadoClass}
                                        value={novedad.descripcion ?? ''}
                                        readOnly
                                    />
                                </div>
                            </fieldset>

                            <div className="border-t border-atalaya-border pt-6">
                                <InputLabel htmlFor={campo}>
                                    {etiqueta}
                                    <span className="text-atalaya-crimson"> *</span>
                                </InputLabel>
                                <textarea
                                    id={campo}
                                    rows={4}
                                    maxLength={1000}
                                    autoFocus
                                    placeholder={placeholder}
                                    className={campoClass}
                                    value={texto}
                                    onChange={(e) => setData(campo, e.target.value)}
                                />
                                <InputError className="mt-2" message={errors[campo]} />
                            </div>
                        </div>

                        <div className="flex flex-col lg:col-span-3">
                            <EncabezadoMapaPuntos />
                            <MapaPuntosMonitoreo
                                puntos={puntos}
                                seleccionadoId={novedad.punto_monitoreo_id}
                                className="h-[420px] w-full border border-atalaya-border lg:h-auto lg:min-h-[560px] lg:flex-1"
                            />
                        </div>

                        <div className="flex items-center justify-end gap-4 border-t border-atalaya-border pt-4 lg:col-span-5">
                            <PrimaryButton disabled={processing || texto.trim().length < 5}>
                                {boton}
                            </PrimaryButton>
                        </div>
                    </form>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
