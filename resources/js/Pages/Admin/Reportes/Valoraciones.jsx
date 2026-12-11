import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import Calificacion, { Promedio } from '@/Components/Trekk/Calificacion';
import PestanasReportes from '@/Components/Trekk/PestanasReportes';
import { formatearFecha } from '@/Components/Trekk/fechas';
import { Head, Link, router, usePage } from '@inertiajs/react';

// CU 27 - Generar reporte periódico, pestaña "Valoraciones" (RN-04), sin período.
// Usa las dos valoraciones de la conformidad (CU 20): la de la salida y la del paquete.

const botonSecundario =
    'inline-flex items-center gap-1.5 rounded-lg border border-gray-200 bg-trekk-tarjeta px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-100';

const vistas = [
    { clave: 'excursion', nombre: 'Por excursión' },
    { clave: 'salida', nombre: 'Por salida' },
];

const periodo = (desde, hasta) =>
    desde === hasta ? formatearFecha(desde) : `${formatearFecha(desde)} al ${formatearFecha(hasta)}`;

export default function Valoraciones({ vista, excursiones, salidas, seleccion, reporteExcursion, reporteSalida, error }) {
    const { flash } = usePage().props;
    const mensajeError = error || flash?.error;
    const idElegido = seleccion[vista] ?? '';
    const hayReporte = vista === 'excursion' ? reporteExcursion : reporteSalida;

    // Al elegir una excursión o una salida se genera su reporte (la elección queda en la URL)
    const elegir = (id) =>
        router.get(route('admin.reportes.valoraciones'), id ? { vista, [vista]: id } : { vista }, { preserveScroll: true });

    return (
        <AuthenticatedLayout>
            <Head title="Reportes · Valoraciones" />

            <main className="mx-auto max-w-5xl px-4 py-12">
                <div className="flex flex-col gap-2 pb-6">
                    <p className="text-xs font-semibold uppercase tracking-widest text-trekk-acento">Administración</p>
                    <h1 className="font-display text-3xl font-semibold text-trekk-texto md:text-4xl">Reportes</h1>
                    <p className="max-w-2xl text-gray-500">
                        Valoraciones de los clientes sobre las salidas finalizadas: la de la salida (guía, organización y
                        recorrido) y la del paquete (servicios y alojamiento).
                    </p>
                </div>

                <PestanasReportes />

                <div className="flex flex-wrap items-end gap-3 rounded-2xl border border-gray-200 bg-trekk-tarjeta p-4 print:hidden">
                    {/* Por excursión / por salida */}
                    <div role="group" aria-label="Ver valoraciones" className="flex rounded-lg border border-gray-200 p-0.5">
                        {vistas.map((v) => (
                            <Link
                                key={v.clave}
                                href={route('admin.reportes.valoraciones', { vista: v.clave })}
                                preserveScroll
                                aria-pressed={vista === v.clave}
                                className={
                                    'rounded-md px-3 py-1.5 text-sm font-medium transition-colors ' +
                                    (vista === v.clave
                                        ? 'bg-trekk-primario text-trekk-primario-texto'
                                        : 'text-gray-700 hover:bg-gray-100')
                                }
                            >
                                {v.nombre}
                            </Link>
                        ))}
                    </div>

                    <label className="flex min-w-64 flex-1 flex-col gap-1.5 text-sm font-medium text-gray-900">
                        {vista === 'excursion' ? 'Excursión' : 'Salida finalizada'}
                        <select
                            value={idElegido}
                            onChange={(e) => elegir(e.target.value)}
                            className="w-full rounded-lg border-gray-200 text-sm font-normal focus:border-trekk-primario focus:ring-trekk-primario"
                        >
                            <option value="">
                                {vista === 'excursion' ? 'Elegí una excursión…' : 'Elegí una salida finalizada…'}
                            </option>
                            {vista === 'excursion'
                                ? excursiones.map((e) => (
                                      <option key={e.id} value={e.id}>
                                          {e.nombre}
                                      </option>
                                  ))
                                : salidas.map((s) => (
                                      <option key={s.id} value={s.id}>
                                          {s.excursion} · {formatearFecha(s.fecha_inicio)}
                                      </option>
                                  ))}
                        </select>
                    </label>

                    {hayReporte && (
                        <>
                            <button type="button" onClick={() => window.print()} className={botonSecundario}>
                                Imprimir
                            </button>
                            <a
                                href={route('admin.reportes.valoraciones.exportar', { vista, [vista]: idElegido })}
                                className={botonSecundario}
                            >
                                Exportar CSV
                            </a>
                        </>
                    )}
                </div>

                {mensajeError && (
                    <p
                        role="alert"
                        className="mt-3 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 print:hidden"
                    >
                        {mensajeError}
                    </p>
                )}

                {vista === 'excursion' && excursiones.length === 0 && (
                    <Vacio>Todavía no hay excursiones con salidas finalizadas.</Vacio>
                )}
                {vista === 'salida' && salidas.length === 0 && <Vacio>Todavía no hay salidas finalizadas.</Vacio>}

                {vista === 'excursion' && reporteExcursion && <ReporteExcursion reporte={reporteExcursion} />}
                {vista === 'salida' && reporteSalida && <ReporteSalida reporte={reporteSalida} />}
            </main>
        </AuthenticatedLayout>
    );
}

// ---------- Por excursión ----------

function ReporteExcursion({ reporte }) {
    const { resumen } = reporte;

    return (
        <div className="mt-6 flex flex-col gap-6">
            <h2 className="font-display text-2xl font-semibold text-trekk-texto">{reporte.excursion.nombre}</h2>

            <Resumen resumen={resumen}>
                <Dato titulo="Valoraciones">
                    <span className="tabular-nums">{resumen.valoraciones}</span>
                </Dato>
            </Resumen>

            <Distribucion resumen={resumen} />

            <section className="flex flex-col gap-3">
                <h3 className="font-display text-xl font-semibold text-trekk-texto">Salidas finalizadas</h3>
                <Tabla
                    encabezados={['Fecha', 'Guía', 'Promedio de la salida', 'Promedio del paquete', 'Valoraciones', '']}
                >
                    {reporte.salidas.map((s) => (
                        <tr key={s.id}>
                            <td className="whitespace-nowrap font-medium">{periodo(s.fecha_inicio, s.fecha_fin)}</td>
                            <td>{s.guia ?? '—'}</td>
                            <td className="whitespace-nowrap">
                                <Promedio valor={s.promedio_salida} />
                            </td>
                            <td className="whitespace-nowrap">
                                <Promedio valor={s.promedio_paquete} />
                            </td>
                            <td className="tabular-nums">
                                {s.valoraciones} de {s.realizadas}
                            </td>
                            <td className="whitespace-nowrap text-right print:hidden">
                                <div className="flex justify-end gap-3">
                                    <Link
                                        href={route('admin.reportes.valoraciones', { vista: 'salida', salida: s.id })}
                                        className="font-medium text-trekk-primario hover:underline"
                                    >
                                        Valoraciones
                                    </Link>
                                    <Link
                                        href={route('salidas.detalle', s.id)}
                                        className="font-medium text-trekk-primario hover:underline"
                                    >
                                        Ver detalle
                                    </Link>
                                </div>
                            </td>
                        </tr>
                    ))}
                </Tabla>
                <p className="text-xs text-gray-500">“Valoraciones”: reservas que calificaron sobre las reservas realizadas.</p>
            </section>
        </div>
    );
}

// ---------- Por salida ----------

function ReporteSalida({ reporte }) {
    const { salida, resumen, valoraciones } = reporte;

    return (
        <div className="mt-6 flex flex-col gap-6">
            <div className="flex flex-wrap items-end justify-between gap-3">
                <div className="flex flex-col gap-1">
                    <h2 className="font-display text-2xl font-semibold text-trekk-texto">{salida.excursion}</h2>
                    <p className="text-gray-500">{periodo(salida.fecha_inicio, salida.fecha_fin)}</p>
                </div>
                <Link
                    href={route('salidas.detalle', salida.id)}
                    className="text-sm font-medium text-trekk-primario hover:underline print:hidden"
                >
                    Ver detalle de la salida
                </Link>
            </div>

            {/* Para evaluar al guía */}
            <dl className="grid gap-3 rounded-2xl border border-trekk-borde bg-trekk-tarjeta p-4 text-sm sm:grid-cols-2">
                <div className="flex flex-col">
                    <dt className="text-gray-500">Guía</dt>
                    <dd className="font-semibold text-trekk-texto">{salida.guia ?? '—'}</dd>
                </div>
                <div className="flex flex-col">
                    <dt className="text-gray-500">Asistentes</dt>
                    <dd className="text-trekk-texto">
                        {salida.asistentes.length ? salida.asistentes.join(', ') : 'Sin asistentes'}
                    </dd>
                </div>
            </dl>

            <Resumen resumen={resumen}>
                <Dato titulo="Reservas que la calificaron">
                    <span className="tabular-nums">
                        {resumen.valoraciones} de {resumen.realizadas}
                    </span>
                </Dato>
            </Resumen>

            <Distribucion resumen={resumen} />

            <section className="flex flex-col gap-3">
                <h3 className="font-display text-xl font-semibold text-trekk-texto">Comentarios</h3>
                {valoraciones.length === 0 ? (
                    <Vacio>Ninguna reserva calificó esta salida.</Vacio>
                ) : (
                    <ul className="flex flex-col gap-3">
                        {valoraciones.map((v) => (
                            <li
                                key={v.id}
                                className="flex flex-col gap-3 rounded-2xl border border-trekk-borde bg-trekk-tarjeta p-4"
                            >
                                <div className="flex flex-wrap items-baseline justify-between gap-2">
                                    <p className="font-semibold text-trekk-texto">{v.cliente}</p>
                                    <p className="text-xs text-gray-500">
                                        Paquete “{v.paquete}”{v.fecha && <> · {formatearFecha(v.fecha)}</>}
                                    </p>
                                </div>
                                <Calificacion conformidad={v} />
                            </li>
                        ))}
                    </ul>
                )}
            </section>
        </div>
    );
}

// ---------- Compartidos ----------

function Resumen({ resumen, children }) {
    return (
        <section aria-label="Resumen" className="grid gap-3 sm:grid-cols-3">
            <Dato titulo="Promedio de la salida">
                <Promedio valor={resumen.promedio_salida} />
            </Dato>
            <Dato titulo="Promedio del paquete">
                <Promedio valor={resumen.promedio_paquete} />
            </Dato>
            {children}
        </section>
    );
}

// Cuántas valoraciones hay de cada puntaje, de 5 a 1 estrellas, para la salida y el paquete
function Distribucion({ resumen }) {
    if (!resumen.valoraciones) return null;

    return (
        <section className="flex flex-col gap-3">
            <h3 className="font-display text-xl font-semibold text-trekk-texto">Distribución de estrellas</h3>
            <div className="grid gap-3 sm:grid-cols-2">
                <Barras titulo="La salida" distribucion={resumen.distribucion_salida} total={resumen.valoraciones} />
                <Barras titulo="El paquete" distribucion={resumen.distribucion_paquete} total={resumen.valoraciones} />
            </div>
        </section>
    );
}

function Barras({ titulo, distribucion, total }) {
    return (
        <div className="flex flex-col gap-2 rounded-2xl border border-trekk-borde bg-trekk-tarjeta p-4">
            <p className="text-sm font-medium text-trekk-texto">{titulo}</p>
            <ul className="flex flex-col gap-1.5">
                {[5, 4, 3, 2, 1].map((estrellas) => {
                    const cantidad = distribucion[estrellas] ?? 0;
                    const porcentaje = Math.round((cantidad / total) * 100);
                    return (
                        <li key={estrellas} className="flex items-center gap-3 text-sm">
                            <span className="w-14 shrink-0 tabular-nums text-gray-700">
                                {estrellas} ★
                            </span>
                            <span
                                className="h-2.5 flex-1 overflow-hidden rounded-full bg-gray-100"
                                role="img"
                                aria-label={`${cantidad} de ${total} con ${estrellas} ${estrellas === 1 ? 'estrella' : 'estrellas'}`}
                            >
                                <span className="block h-full rounded-full bg-trekk-acento" style={{ width: `${porcentaje}%` }} />
                            </span>
                            <span className="w-16 shrink-0 text-right tabular-nums text-gray-500">
                                {cantidad} · {porcentaje}%
                            </span>
                        </li>
                    );
                })}
            </ul>
        </div>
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

function Vacio({ children }) {
    return (
        <p className="mt-6 rounded-xl border border-dashed border-gray-300 p-6 text-center text-gray-500">{children}</p>
    );
}

function Tabla({ encabezados, children }) {
    return (
        <div className="overflow-x-auto rounded-2xl border border-gray-200 bg-trekk-tarjeta">
            <table className="w-full text-sm">
                <thead className="border-b border-gray-200 text-left text-gray-500">
                    <tr>
                        {encabezados.map((h, i) => (
                            <th key={i} scope="col" className="px-4 py-3 font-medium">
                                {h}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody className="divide-y divide-gray-200 [&_td]:px-4 [&_td]:py-3">{children}</tbody>
            </table>
        </div>
    );
}
