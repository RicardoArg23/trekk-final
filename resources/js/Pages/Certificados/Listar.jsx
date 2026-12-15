import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
// CU 19 - Verificar certificado médico
import VerificarCertificadoModal from '@/Components/VerificarCertificadoModal';
import BarraListado, { useBusquedaYOrden } from '@/Components/Trekk/BarraListado';
import CampoFecha from '@/Components/Trekk/CampoFecha';
import InputError from '@/Components/InputError';
import { formatearFecha } from '@/Components/Trekk/fechas';

const codigo = (id) => `R-${String(id).padStart(4, '0')}`;

// 'Y-m-d' + n días, sin depender de la zona horaria del navegador
const sumarDias = (iso, dias) => {
    const [anio, mes, dia] = iso.split('-').map(Number);
    return new Date(Date.UTC(anio, mes - 1, dia + dias)).toISOString().slice(0, 10);
};

// Búsqueda y orden del listado (por defecto, primero los "Verificar en salida" y después la salida más próxima)
const buscarEn = (c) => [
    c.participante.nombre,
    c.participante.apellido,
    c.participante.dni,
    codigo(c.participante.reserva_id),
    c.salida.excursion,
];
const columnas = {
    salida: {
        etiqueta: 'Fecha de la salida',
        valor: (c) => `${c.verificar_en_salida ? 0 : 1} ${c.salida.fecha_inicio} ${c.salida.hora_de_salida}`,
    },
    participante: { etiqueta: 'Participante', valor: (c) => `${c.participante.apellido} ${c.participante.nombre}` },
    dni: { etiqueta: 'DNI', valor: (c) => c.participante.dni },
    reserva: { etiqueta: 'Reserva', valor: (c) => c.participante.reserva_id },
};

export default function ListarPendientes({ auth, certificados, filtros, excursiones, salidas, hoy }) {
    const [seleccionado, setSeleccionado] = useState(null);
    const [mensajeExito, setMensajeExito] = useState('');
    const listado = useBusquedaYOrden(certificados, { buscarEn, columnas, inicial: 'salida' });
    const hayFiltros = Object.values(filtros).some((valor) => valor !== null && valor !== '');
    const hayPendientes = excursiones.length > 0;

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Certificados Pendientes" />

            <main className="mx-auto max-w-5xl px-4 py-12">
                <div className="flex flex-col gap-2 pb-6">
                    <p className="text-xs font-semibold uppercase tracking-widest text-trekk-acento">Administración</p>
                    <h1 className="font-display text-3xl font-semibold text-trekk-texto md:text-4xl">Certificados Médicos</h1>
                    <p className="max-w-2xl text-gray-500">Verificá los certificados médicos de las reservas pendientes.</p>
                </div>

                {/* Aviso de éxito tras verificar */}
                {mensajeExito && (
                    <div className="mb-4 flex items-start gap-2 rounded-xl border border-trekk-primario/20 bg-trekk-secundario/60 px-4 py-3 text-sm text-trekk-primario-hover">
                        <span className="flex-1">{mensajeExito}</span>
                        <button onClick={() => setMensajeExito('')} className="text-trekk-primario/70 hover:text-trekk-primario-hover">✕</button>
                    </div>
                )}

                {!hayPendientes && !hayFiltros ? (
                    <div className="rounded-2xl border border-dashed border-gray-300 p-10 text-center">
                        <p className="text-gray-500">No hay certificados pendientes de verificación.</p>
                    </div>
                ) : (
                    <div className="space-y-4">
                        <Filtros filtros={filtros} excursiones={excursiones} salidas={salidas} hoy={hoy} />
                        <BarraListado
                            listado={listado}
                            placeholder="Buscar por participante, DNI, reserva o excursión"
                            anchoBusqueda="sm:w-96"
                        />
                        {listado.resultado.length === 0 ? (
                            <p className="rounded-2xl border border-dashed border-gray-300 p-6 text-center text-gray-500">
                                {hayFiltros
                                    ? 'No hay certificados pendientes con esos filtros.'
                                    : 'No se encontraron certificados.'}
                            </p>
                        ) : (
                            <div className="overflow-x-auto rounded-2xl border border-gray-200 bg-trekk-tarjeta">
                                <table className="w-full text-sm">
                                    <thead className="border-b border-gray-200 text-left text-gray-500">
                                        <tr>
                                            <th className="px-4 py-3 font-medium">Salida</th>
                                            <th className="px-4 py-3 font-medium">Participante</th>
                                            <th className="px-4 py-3 font-medium">DNI</th>
                                            <th className="px-4 py-3 font-medium">Reserva</th>
                                            <th className="px-4 py-3 font-medium">Acción</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-gray-200 [&_td]:px-4 [&_td]:py-3">
                                        {listado.resultado.map((cert) => (
                                            <tr key={cert.id}>
                                                <td>
                                                    <p className="whitespace-nowrap font-medium tabular-nums text-gray-900">
                                                        {formatearFecha(cert.salida.fecha_inicio)} · {cert.salida.hora_de_salida} h
                                                    </p>
                                                    <p className="text-xs text-gray-500">{cert.salida.excursion}</p>
                                                    {/* Corrección 3: pasó el límite de 12 h, se verifica en el punto de encuentro */}
                                                    {cert.verificar_en_salida && (
                                                        <span
                                                            title="No se llegó a verificar antes del límite: se verifica en el punto de encuentro, hasta el fin de la salida."
                                                            className="mt-1 inline-block whitespace-nowrap rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-800"
                                                        >
                                                            Verificar en salida
                                                        </span>
                                                    )}
                                                </td>
                                                <td className="font-medium text-gray-900">
                                                    {cert.participante.nombre} {cert.participante.apellido}
                                                </td>
                                                <td>{cert.participante.dni}</td>
                                                <td className="font-mono text-xs">{codigo(cert.participante.reserva_id)}</td>
                                                <td>
                                                    {/* Botón que abre el modal */}
                                                    <button
                                                        onClick={() =>
                                                            setSeleccionado({
                                                                reserva_id: cert.participante.reserva_id,
                                                                dni: cert.participante.dni,
                                                            })
                                                        }
                                                        className="rounded-lg bg-trekk-primario px-3 py-1.5 text-sm font-medium text-trekk-primario-texto hover:bg-trekk-primario-hover"
                                                    >
                                                        Verificar
                                                    </button>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </div>
                )}
            </main>

            {/* CU 19 - Verificar certificado médico del participante seleccionado */}
            {seleccionado && (
                <VerificarCertificadoModal
                    certificado={{
                        reserva_id: seleccionado.reserva_id,
                        dni: seleccionado.dni,
                    }}
                    onCerrar={() => setSeleccionado(null)}
                    onVerificado={(mensaje) => {
                        setSeleccionado(null);
                        setMensajeExito(mensaje);
                        // Recarga con la misma URL: los filtros se conservan
                        router.reload({ only: ['certificados', 'excursiones', 'salidas'] });
                    }}
                />
            )}
        </AuthenticatedLayout>
    );
}

// Filtros combinables: excursión, salida y fecha de inicio de la salida (viajan en la URL)
function Filtros({ filtros, excursiones, salidas, hoy }) {
    const vacios = { excursion: '', salida: '', desde: '', hasta: '' };
    const [valores, setValores] = useState({
        excursion: filtros.excursion ?? '',
        salida: filtros.salida ?? '',
        desde: filtros.desde ?? '',
        hasta: filtros.hasta ?? '',
    });
    const [errores, setErrores] = useState({});

    const aplicar = (nuevos) => {
        setValores(nuevos);
        setErrores({});
        // Solo viajan los filtros completos
        const completos = Object.fromEntries(Object.entries(nuevos).filter(([, valor]) => valor !== ''));
        router.get(route('certificados.pendientes'), completos, {
            preserveState: true,
            preserveScroll: true,
            onError: setErrores,
        });
    };

    const cambiar = (e) => {
        const nuevos = { ...valores, [e.target.name]: e.target.value };
        // Si la salida elegida no es de la excursión elegida, se descarta
        if (e.target.name === 'excursion' && nuevos.salida) {
            const salida = salidas.find((s) => String(s.id) === String(nuevos.salida));
            if (nuevos.excursion && String(salida?.excursion_id) !== String(nuevos.excursion)) nuevos.salida = '';
        }
        setValores(nuevos);
    };

    const filtrar = (e) => {
        e.preventDefault();
        // El calendario no deja elegir fechas pasadas, pero también se pueden escribir a mano
        const pasadas = ['desde', 'hasta'].filter((nombre) => valores[nombre] && valores[nombre] < hoy);
        if (pasadas.length > 0) {
            setErrores(Object.fromEntries(pasadas.map((nombre) => [nombre, 'La fecha no puede ser anterior a hoy.'])));
            return;
        }
        aplicar(valores);
    };

    // Accesos rápidos por fecha de inicio (se combinan con la excursión y la salida elegidas)
    const manana = sumarDias(hoy, 1);
    const rapidos = [
        { etiqueta: 'Salen mañana', desde: manana, hasta: manana },
        { etiqueta: 'Próximos 7 días', desde: hoy, hasta: sumarDias(hoy, 7) },
    ];

    const salidasVisibles = valores.excursion
        ? salidas.filter((s) => String(s.excursion_id) === String(valores.excursion))
        : salidas;

    const campo =
        'mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500';
    const boton =
        'rounded-lg border border-trekk-borde bg-trekk-tarjeta px-3 py-1.5 text-sm font-medium text-trekk-texto hover:bg-trekk-suave';
    const botonActivo =
        'rounded-lg border border-trekk-primario bg-trekk-primario px-3 py-1.5 text-sm font-medium text-trekk-primario-texto';

    return (
        <form onSubmit={filtrar} className="flex flex-col gap-4 bg-trekk-tarjeta p-4 shadow-sm sm:rounded-lg">
            <div className="grid gap-4 sm:grid-cols-4">
                <label className="text-sm text-gray-700">
                    Excursión
                    <select name="excursion" value={valores.excursion} onChange={cambiar} className={campo}>
                        <option value="">Todas</option>
                        {excursiones.map((e) => (
                            <option key={e.id} value={e.id}>
                                {e.nombre}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="text-sm text-gray-700">
                    Salida
                    <select name="salida" value={valores.salida} onChange={cambiar} className={campo}>
                        <option value="">Todas</option>
                        {salidasVisibles.map((s) => (
                            <option key={s.id} value={s.id}>
                                {s.excursion} · {formatearFecha(s.fecha_inicio)}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="text-sm text-gray-700">
                    Salen desde
                    <CampoFecha name="desde" min={hoy} value={valores.desde} onChange={cambiar} className={campo} />
                    <InputError message={errores.desde} className="mt-1" />
                </label>
                <label className="text-sm text-gray-700">
                    Salen hasta
                    <CampoFecha
                        name="hasta"
                        min={valores.desde > hoy ? valores.desde : hoy}
                        value={valores.hasta}
                        onChange={cambiar}
                        className={campo}
                    />
                    <InputError message={errores.hasta} className="mt-1" />
                </label>
            </div>
            <div className="flex flex-wrap items-center gap-2">
                {rapidos.map((r) => {
                    const activo = filtros.desde === r.desde && filtros.hasta === r.hasta;
                    return (
                        <button
                            key={r.etiqueta}
                            type="button"
                            aria-pressed={activo}
                            onClick={() => aplicar({ ...valores, desde: r.desde, hasta: r.hasta })}
                            className={activo ? botonActivo : boton}
                        >
                            {r.etiqueta}
                        </button>
                    );
                })}
                <div className="flex gap-2 sm:ms-auto">
                    <button
                        type="submit"
                        className="rounded-lg bg-trekk-primario px-4 py-2 text-sm font-medium text-trekk-primario-texto hover:bg-trekk-primario-hover"
                    >
                        Filtrar
                    </button>
                    <button
                        type="button"
                        onClick={() => aplicar(vacios)}
                        className="rounded-lg border border-trekk-borde bg-trekk-tarjeta px-4 py-2 text-sm font-medium text-trekk-texto hover:bg-trekk-suave"
                    >
                        Limpiar filtros
                    </button>
                </div>
            </div>
        </form>
    );
}
