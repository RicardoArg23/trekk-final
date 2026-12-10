import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import EstadoBadge from '@/Components/EstadoBadge';
import { IconoEstrella, IconoVolver } from '@/Components/Trekk/Iconos';
import { formatearFecha } from '@/Components/Trekk/fechas';
import { Head, Link } from '@inertiajs/react';

const codigo = (id) => `R-${String(id).padStart(4, '0')}`;

// Detalle de una salida finalizada (Administrativo): datos, resumen de valoraciones,
// reservas realizadas con su conformidad (CU 20) y sus participantes (nómina del CU 21).
export default function Detalle({ salida, resumen, reservas }) {
    const periodo =
        salida.fecha_inicio === salida.fecha_fin
            ? formatearFecha(salida.fecha_inicio)
            : `${formatearFecha(salida.fecha_inicio)} al ${formatearFecha(salida.fecha_fin)}`;

    return (
        <AuthenticatedLayout>
            <Head title={`Detalle de salida · ${salida.excursion}`} />

            <main className="mx-auto flex max-w-5xl flex-col gap-6 px-4 py-10">
                <div className="flex flex-col gap-2">
                    <Link
                        href={route('salidas.listar', { estado: 'FINALIZADA' })}
                        className="inline-flex items-center gap-1 self-start text-sm text-trekk-texto-suave hover:text-trekk-texto"
                    >
                        <IconoVolver className="h-4 w-4" /> Volver a las salidas finalizadas
                    </Link>
                    <p className="text-xs font-semibold uppercase tracking-widest text-trekk-acento">Salida finalizada</p>
                    <h1 className="font-display text-3xl font-semibold text-trekk-texto md:text-4xl">{salida.excursion}</h1>
                    <p className="text-gray-500">
                        {periodo} · salida a las {salida.hora_de_salida} h
                    </p>
                </div>

                {/* Resumen de valoraciones */}
                <section aria-label="Resumen" className="grid gap-3 sm:grid-cols-3">
                    <Dato titulo="Valoración promedio">
                        {resumen.valoracion_promedio === null ? (
                            <span className="text-gray-500">Sin calificaciones</span>
                        ) : (
                            <span className="flex items-center gap-2">
                                <span className="tabular-nums">{resumen.valoracion_promedio.toFixed(1)} / 5</span>
                                <Estrellas valor={Math.round(resumen.valoracion_promedio)} />
                            </span>
                        )}
                    </Dato>
                    <Dato titulo="Reservas que la calificaron">
                        <span className="tabular-nums">
                            {resumen.calificadas} de {resumen.realizadas}
                        </span>
                    </Dato>
                    <Dato titulo="Cupo usado">
                        <span className="tabular-nums">
                            {salida.cupo_usado} de {salida.cupo_maximo} lugares
                        </span>
                    </Dato>
                </section>

                {/* Datos de la salida */}
                <section className="rounded-2xl border border-trekk-borde bg-trekk-tarjeta p-5">
                    <h2 className="pb-3 font-display text-xl font-semibold text-trekk-texto">Datos de la salida</h2>
                    <dl className="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                        <Fila etiqueta="Excursión">{salida.excursion}</Fila>
                        <Fila etiqueta="Fechas">{periodo}</Fila>
                        <Fila etiqueta="Hora de salida">{salida.hora_de_salida} h</Fila>
                        <Fila etiqueta="Guía">{salida.guia ?? '—'}</Fila>
                        <Fila etiqueta="Asistentes">{salida.asistentes.length ? salida.asistentes.join(', ') : 'Sin asistentes'}</Fila>
                        <Fila etiqueta="Equipamiento incluido">
                            {salida.equipamiento.length ? salida.equipamiento.join(', ') : 'Sin equipamiento'}
                        </Fila>
                        <Fila etiqueta="Cupo usado">
                            {salida.cupo_usado} de {salida.cupo_maximo} (participantes de las reservas realizadas)
                        </Fila>
                        <Fila etiqueta="Paquetes">{salida.cantidad_paquetes}</Fila>
                    </dl>
                </section>

                {/* Reservas realizadas */}
                <section className="flex flex-col gap-3">
                    <div className="flex flex-wrap items-center gap-2">
                        <h2 className="font-display text-xl font-semibold text-trekk-texto">Reservas</h2>
                        <EstadoBadge valor="REALIZADA" />
                    </div>

                    {reservas.length === 0 ? (
                        <p className="rounded-2xl border border-dashed border-gray-300 p-6 text-center text-gray-500">
                            La salida finalizó sin reservas realizadas.
                        </p>
                    ) : (
                        reservas.map((reserva) => <TarjetaReserva key={reserva.id} reserva={reserva} />)
                    )}
                </section>
            </main>
        </AuthenticatedLayout>
    );
}

function TarjetaReserva({ reserva }) {
    return (
        <article className="flex flex-col gap-4 rounded-2xl border border-trekk-borde bg-trekk-tarjeta p-5">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="flex flex-col gap-1">
                    <p className="font-mono text-xs text-gray-500">{codigo(reserva.id)}</p>
                    <h3 className="text-lg font-semibold text-trekk-texto">{reserva.cliente.nombre}</h3>
                    <p className="text-sm text-gray-500">
                        DNI {reserva.cliente.dni} · Paquete “{reserva.paquete}” · {reserva.cantidad_participantes}{' '}
                        {reserva.cantidad_participantes === 1 ? 'participante' : 'participantes'}
                    </p>
                </div>

                {/* Calificación del cliente (CU 20) */}
                <div className="flex max-w-sm flex-col items-start gap-1 sm:items-end">
                    {reserva.conformidad ? (
                        <>
                            <Estrellas valor={reserva.conformidad.valoracion} />
                            <p className="text-sm text-gray-700 sm:text-right">
                                {reserva.conformidad.comentario ? (
                                    <>“{reserva.conformidad.comentario}”</>
                                ) : (
                                    <span className="text-gray-500">Sin comentario</span>
                                )}
                            </p>
                        </>
                    ) : (
                        <span className="rounded-full border border-gray-200 bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-600">
                            Sin calificar
                        </span>
                    )}
                </div>
            </div>

            {/* Participantes de la reserva (nómina del CU 21) */}
            <div className="overflow-x-auto rounded-xl border border-gray-200">
                <table className="w-full text-sm">
                    <thead className="border-b border-gray-200 text-left text-gray-500">
                        <tr>
                            {['Apellido', 'Nombre', 'DNI', 'Requisito médico'].map((h) => (
                                <th key={h} scope="col" className="px-4 py-2 font-medium">
                                    {h}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-gray-200 [&_td]:px-4 [&_td]:py-2">
                        {reserva.participantes.map((p) => (
                            <tr key={p.dni}>
                                <td className="font-medium">{p.apellido}</td>
                                <td>{p.nombre}</td>
                                <td className="font-mono text-xs">{p.dni}</td>
                                <td>
                                    <EstadoBadge valor={p.estado_requisito_medico ?? 'NO_REQUERIDO'} />
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </article>
    );
}

// Valoración de 1 a 5 en estrellas
function Estrellas({ valor }) {
    return (
        <span className="flex items-center gap-0.5" role="img" aria-label={`${valor} de 5 estrellas`}>
            {[1, 2, 3, 4, 5].map((n) => (
                <IconoEstrella
                    key={n}
                    className={'h-4 w-4 ' + (n <= valor ? 'fill-current text-trekk-acento' : 'text-gray-400')}
                />
            ))}
        </span>
    );
}

function Dato({ titulo, children }) {
    return (
        <div className="flex flex-col gap-1 rounded-2xl border border-trekk-borde bg-trekk-tarjeta p-4">
            <p className="text-xs font-medium uppercase tracking-wide text-gray-500">{titulo}</p>
            <div className="text-lg font-semibold text-trekk-texto">{children}</div>
        </div>
    );
}

function Fila({ etiqueta, children }) {
    return (
        <div className="flex flex-col">
            <dt className="text-gray-500">{etiqueta}</dt>
            <dd className="text-trekk-texto">{children}</dd>
        </div>
    );
}
