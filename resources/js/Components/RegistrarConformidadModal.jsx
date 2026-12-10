import { useState } from 'react';
import { router } from '@inertiajs/react';

const LARGO_MAXIMO = 1000;

// CU 20 - Registrar conformidad: el cliente califica por separado la salida y el paquete
// (de 1 a 5, obligatorias), cada uno con un comentario opcional.
const aspectos = [
    {
        clave: 'salida',
        titulo: 'La salida',
        detalle: 'Guía, organización y recorrido',
        placeholder: '¿Qué te pareció el guía, la organización y el recorrido?',
    },
    {
        clave: 'paquete',
        titulo: 'El paquete',
        detalle: 'Servicios y alojamiento',
        placeholder: '¿Qué te parecieron los servicios y el alojamiento?',
    },
];

export default function RegistrarConformidadModal({ reserva, onCerrar }) {
    const [datos, setDatos] = useState({
        valoracion_salida: 0,
        comentario_salida: '',
        valoracion_paquete: 0,
        comentario_paquete: '',
    });
    const [errores, setErrores] = useState({});
    const [procesando, setProcesando] = useState(false);

    const cambiar = (campo, valor) => {
        setDatos((prev) => ({ ...prev, [campo]: valor }));
        setErrores((prev) => ({ ...prev, [campo]: undefined }));
    };

    const handleSubmit = (e) => {
        e.preventDefault();

        // Las dos valoraciones son obligatorias (el servidor también lo valida)
        const faltan = {};
        if (!datos.valoracion_salida) faltan.valoracion_salida = 'Calificá la salida con una a cinco estrellas.';
        if (!datos.valoracion_paquete) faltan.valoracion_paquete = 'Calificá el paquete con una a cinco estrellas.';
        if (Object.keys(faltan).length) return setErrores(faltan);

        setProcesando(true);
        router.post(route('reservas.conformidad.guardar', reserva.id), datos, {
            preserveScroll: true,
            onSuccess: () => {
                setProcesando(false);
                onCerrar();
            },
            onError: (e) => {
                setErrores(e);
                setProcesando(false);
            },
        });
    };

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
            <div className="flex max-h-[90dvh] w-full max-w-lg flex-col rounded-2xl border border-trekk-borde bg-trekk-tarjeta shadow-xl">
                <div className="px-6 pt-6">
                    <h2 className="mb-1 font-display text-2xl font-semibold text-trekk-texto">Calificá tu experiencia</h2>
                    <p className="text-sm text-gray-500">
                        Contanos cómo te fue en: <strong>{reserva.excursion}</strong>
                    </p>
                </div>

                <form onSubmit={handleSubmit} className="flex min-h-0 flex-col">
                    <div className="flex min-h-0 flex-col gap-5 overflow-y-auto px-6 py-5">
                        {aspectos.map((aspecto) => (
                            <Aspecto
                                key={aspecto.clave}
                                aspecto={aspecto}
                                valoracion={datos[`valoracion_${aspecto.clave}`]}
                                comentario={datos[`comentario_${aspecto.clave}`]}
                                errorValoracion={errores[`valoracion_${aspecto.clave}`]}
                                errorComentario={errores[`comentario_${aspecto.clave}`]}
                                onValoracion={(valor) => cambiar(`valoracion_${aspecto.clave}`, valor)}
                                onComentario={(valor) => cambiar(`comentario_${aspecto.clave}`, valor)}
                            />
                        ))}
                    </div>

                    <div className="flex justify-end gap-3 border-t border-trekk-borde px-6 py-4">
                        <button type="button" onClick={onCerrar} className="rounded-lg px-4 py-2 text-sm text-gray-700 hover:bg-gray-100">
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            disabled={procesando}
                            className="rounded-lg bg-trekk-primario px-6 py-2 text-sm font-medium text-trekk-primario-texto hover:bg-trekk-primario-hover disabled:opacity-50"
                        >
                            {procesando ? 'Enviando...' : 'Enviar calificación'}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    );
}

// Una valoración (estrellas, obligatoria) con su comentario opcional
function Aspecto({ aspecto, valoracion, comentario, errorValoracion, errorComentario, onValoracion, onComentario }) {
    const [hover, setHover] = useState(0);
    const idComentario = `comentario-${aspecto.clave}`;

    return (
        <fieldset className="flex flex-col gap-3 rounded-xl border border-trekk-borde p-4">
            <legend className="px-1">
                <span className="font-display text-lg font-semibold text-trekk-texto">{aspecto.titulo}</span>{' '}
                <span className="text-sm text-gray-500">· {aspecto.detalle}</span>
            </legend>

            <div>
                <div className="flex gap-1" role="radiogroup" aria-label={`Calificación de ${aspecto.titulo.toLowerCase()}`}>
                    {[1, 2, 3, 4, 5].map((estrella) => (
                        <button
                            key={estrella}
                            type="button"
                            role="radio"
                            aria-checked={valoracion === estrella}
                            aria-label={`${estrella} ${estrella === 1 ? 'estrella' : 'estrellas'}`}
                            onClick={() => onValoracion(estrella)}
                            onMouseEnter={() => setHover(estrella)}
                            onMouseLeave={() => setHover(0)}
                            className="text-3xl leading-none transition-transform hover:scale-110 focus:outline-none"
                        >
                            <span className={estrella <= (hover || valoracion) ? 'text-trekk-acento' : 'text-gray-400'}>★</span>
                        </button>
                    ))}
                </div>
                {errorValoracion && <p className="mt-1 text-sm text-red-600">{errorValoracion}</p>}
            </div>

            <div>
                <label htmlFor={idComentario} className="mb-1 block text-sm font-medium text-gray-700">
                    Comentario (opcional)
                </label>
                <textarea
                    id={idComentario}
                    className="w-full rounded-lg border-gray-300 shadow-sm focus:border-trekk-primario focus:ring-trekk-primario"
                    rows="3"
                    maxLength={LARGO_MAXIMO}
                    placeholder={aspecto.placeholder}
                    value={comentario}
                    onChange={(e) => onComentario(e.target.value)}
                />
                <div className="flex justify-between gap-2 text-xs">
                    <span className="text-red-600">{errorComentario}</span>
                    <span className="tabular-nums text-gray-500">
                        {comentario.length}/{LARGO_MAXIMO}
                    </span>
                </div>
            </div>
        </fieldset>
    );
}
