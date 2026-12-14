import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { formatearFecha } from '@/Components/Trekk/fechas';

// Corrección 9 - Reubicar la reserva de una salida cancelada (CU 11).
// Se invoca desde el CU 15 ("Reubicar"): <PanelReubicarReserva> dentro de la tarjeta de la reserva.
// El cliente elige un paquete de otra salida de la misma excursión o prefiere el reembolso.

const usd = (monto) =>
    `USD ${Number(monto).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

// "2026-12-17 10:30" -> "17/12/2026 a las 10:30 hs"
const fechaHora = (valor) => `${formatearFecha(valor)} a las ${String(valor).slice(11, 16)} hs`;

const periodo = (salida) =>
    salida.fecha_inicio === salida.fecha_fin
        ? formatearFecha(salida.fecha_inicio)
        : `${formatearFecha(salida.fecha_inicio)} al ${formatearFecha(salida.fecha_fin)}`;

function Diferencia({ paquete }) {
    if (paquete.a_pagar > 0) {
        return <span className="text-amber-700">A pagar: {usd(paquete.a_pagar)}</span>;
    }
    if (paquete.a_reintegrar > 0) {
        return <span className="text-emerald-700">Reintegro: {usd(paquete.a_reintegrar)}</span>;
    }
    return <span className="text-trekk-texto-suave">Sin diferencia</span>;
}

export function PanelReubicarReserva({ reserva, onTerminado }) {
    const [datos, setDatos] = useState(null);
    const [elegido, setElegido] = useState(null);
    const [confirmandoReembolso, setConfirmandoReembolso] = useState(false);
    const [error, setError] = useState('');
    const [enviando, setEnviando] = useState(false);

    useEffect(() => {
        window.axios
            .get(route('reservas.reubicar', reserva.id))
            .then((respuesta) => setDatos(respuesta.data))
            .catch((e) => fallar(e, 'No se pudieron consultar las salidas alternativas.'));
    }, [reserva.id]);

    // 410: el plazo venció y la reserva se canceló; se vuelve a consultar el listado
    const fallar = (e, porDefecto) => {
        const mensaje = e.response?.data?.errors?.paquete_id?.[0] || e.response?.data?.message || porDefecto;
        if (e.response?.status === 410) {
            router.reload({ only: ['reservas'], onFinish: () => onTerminado(mensaje) });
            return;
        }
        setError(mensaje);
        setEnviando(false);
    };

    const enviar = (ruta, cuerpo, porDefecto) => {
        setError('');
        setEnviando(true);
        window.axios
            .post(ruta, cuerpo)
            .then((respuesta) =>
                router.reload({ only: ['reservas'], onFinish: () => onTerminado(respuesta.data.mensaje) }),
            )
            .catch((e) => fallar(e, porDefecto));
    };

    const reubicar = (e) => {
        e.preventDefault();
        enviar(route('reservas.reubicar.confirmar', reserva.id), { paquete_id: elegido }, 'No se pudo cambiar de salida.');
    };

    const pedirReembolso = () =>
        enviar(route('reservas.reembolso', reserva.id), {}, 'No se pudo registrar el pedido de reembolso.');

    if (!datos) {
        return (
            <div className="border-t border-trekk-borde bg-trekk-suave/40 p-5 text-sm">
                {error ? <AvisoError mensaje={error} /> : <p className="text-trekk-texto-suave">Cargando…</p>}
            </div>
        );
    }

    const r = datos.reserva;

    return (
        <form onSubmit={reubicar} noValidate className="flex flex-col gap-4 border-t border-trekk-borde bg-trekk-suave/40 p-5">
            <div className="flex flex-col gap-1 text-sm">
                <p className="text-trekk-texto">
                    La empresa canceló esta salida. Elegí otra salida de la misma excursión para tus{' '}
                    {r.cantidad_participantes} {r.cantidad_participantes === 1 ? 'participante' : 'participantes'} o
                    pedí el reembolso del 100% de lo abonado.
                </p>
                <p className="text-trekk-texto-suave">
                    Tenés tiempo hasta el <strong className="text-trekk-texto">{fechaHora(r.vencimiento)}</strong>. Si no
                    elegís, la reserva se cancela con reembolso. Abonaste {usd(r.abonado)}.
                </p>
            </div>

            {datos.alternativas.length === 0 ? (
                <p className="rounded-lg border border-dashed border-trekk-borde p-4 text-sm text-trekk-texto-suave">
                    Ya no quedan salidas con lugar para tu grupo. Podés pedir el reembolso.
                </p>
            ) : (
                <fieldset className="flex flex-col gap-3">
                    <legend className="mb-2 text-sm font-medium text-trekk-texto">Salidas alternativas</legend>
                    {datos.alternativas.map(({ salida, paquetes }) => (
                        <div key={salida.id} className="rounded-xl border border-trekk-borde bg-trekk-tarjeta">
                            <p className="border-b border-trekk-borde px-4 py-2 text-sm font-medium">
                                {periodo(salida)} · salida a las {salida.hora_de_salida} hs
                            </p>
                            <div className="divide-y divide-trekk-borde">
                                {paquetes.map((p) => (
                                    <label
                                        key={p.id}
                                        className={
                                            'flex cursor-pointer flex-col gap-2 px-4 py-3 text-sm sm:flex-row sm:items-center sm:justify-between ' +
                                            (elegido === p.id ? 'bg-trekk-secundario/60' : 'hover:bg-trekk-suave')
                                        }
                                    >
                                        <span className="flex items-start gap-3">
                                            <input
                                                type="radio"
                                                name={`paquete-${reserva.id}`}
                                                checked={elegido === p.id}
                                                onChange={() => {
                                                    setElegido(p.id);
                                                    setConfirmandoReembolso(false);
                                                    setError('');
                                                }}
                                                className="mt-0.5 text-trekk-primario focus:ring-trekk-primario"
                                            />
                                            <span className="flex flex-col">
                                                <span className="font-medium text-trekk-texto">{p.nombre}</span>
                                                <span className="text-xs text-trekk-texto-suave">
                                                    {[p.refugio && `Refugio ${p.refugio}`, ...p.servicios].filter(Boolean).join(' · ') ||
                                                        'Sin servicios adicionales'}
                                                    {' · '}
                                                    {p.lugares_disponibles} lugares
                                                </span>
                                            </span>
                                        </span>
                                        <span className="flex flex-col items-start pl-7 sm:items-end sm:pl-0">
                                            <span className="font-medium tabular-nums">{usd(p.precio)} por persona</span>
                                            <span className="text-xs tabular-nums">
                                                <Diferencia paquete={p} />
                                            </span>
                                        </span>
                                    </label>
                                ))}
                            </div>
                        </div>
                    ))}
                    <p className="text-xs text-trekk-texto-suave">
                        La diferencia es estimada: el equipamiento alquilado se vuelve a reservar si hay stock en las
                        nuevas fechas; si no, se quita y su importe se descuenta.
                    </p>
                </fieldset>
            )}

            <AvisoError mensaje={error} />

            {confirmandoReembolso ? (
                <div className="flex flex-col gap-3 rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-700 sm:flex-row sm:items-center sm:justify-between">
                    <span>La reserva se cancela y te corresponde el reembolso del 100% de lo abonado. ¿Confirmás?</span>
                    <span className="flex shrink-0 gap-2">
                        <button
                            type="button"
                            onClick={() => setConfirmandoReembolso(false)}
                            className="rounded-lg px-3 py-1.5 font-medium text-trekk-texto hover:bg-trekk-suave"
                        >
                            Volver
                        </button>
                        <button
                            type="button"
                            disabled={enviando}
                            onClick={pedirReembolso}
                            className="rounded-lg bg-red-600/10 px-3 py-1.5 font-medium text-red-600 hover:bg-red-600/20 disabled:opacity-50"
                        >
                            {enviando ? 'Procesando…' : 'Sí, prefiero el reembolso'}
                        </button>
                    </span>
                </div>
            ) : (
                <div className="flex flex-wrap justify-end gap-2">
                    <button
                        type="button"
                        onClick={() => {
                            setConfirmandoReembolso(true);
                            setError('');
                        }}
                        className="rounded-lg px-4 py-2 text-sm font-medium text-trekk-error hover:bg-trekk-error/5"
                    >
                        Prefiero el reembolso
                    </button>
                    {datos.alternativas.length > 0 && (
                        <button
                            type="submit"
                            disabled={!elegido || enviando}
                            className="rounded-lg bg-trekk-primario px-4 py-2 text-sm font-medium text-trekk-primario-texto hover:bg-trekk-primario-hover disabled:opacity-50"
                        >
                            {enviando ? 'Cambiando…' : 'Pasarme a este paquete'}
                        </button>
                    )}
                </div>
            )}
        </form>
    );
}

function AvisoError({ mensaje }) {
    if (!mensaje) return null;
    return (
        <p role="alert" className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">
            {mensaje}
        </p>
    );
}
