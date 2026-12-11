import { IconoEstrella } from './Iconos';

// CU 20: cómo se muestra una conformidad registrada (salida y paquete por separado).
// Lo usan Mis reservas y el detalle de la salida finalizada.

// Valoración de 1 a 5 en estrellas
export function Estrellas({ valor, className = 'h-4 w-4' }) {
    return (
        <span className="inline-flex items-center gap-0.5" role="img" aria-label={`${valor} de 5 estrellas`}>
            {[1, 2, 3, 4, 5].map((n) => (
                <IconoEstrella
                    key={n}
                    className={`${className} ${n <= valor ? 'fill-current text-trekk-acento' : 'text-gray-400'}`}
                />
            ))}
        </span>
    );
}

// Promedio de 1 a 5, con un decimal y en estrellas (null: todavía no hay valoraciones)
export function Promedio({ valor }) {
    if (valor === null || valor === undefined) return <span className="text-gray-500">Sin calificaciones</span>;

    return (
        <span className="flex flex-wrap items-center gap-2">
            <span className="tabular-nums">{Number(valor).toFixed(1)} / 5</span>
            <Estrellas valor={Math.round(valor)} />
        </span>
    );
}

const aspectos = [
    { clave: 'salida', titulo: 'Salida' },
    { clave: 'paquete', titulo: 'Paquete' },
];

/** conformidad: { valoracion_salida, comentario_salida, valoracion_paquete, comentario_paquete } */
export default function Calificacion({ conformidad, className = '' }) {
    return (
        <dl className={`flex flex-col gap-2 text-sm ${className}`}>
            {aspectos.map(({ clave, titulo }) => {
                const comentario = conformidad[`comentario_${clave}`];
                return (
                    <div key={clave} className="flex flex-col gap-0.5">
                        <dt className="flex flex-wrap items-center gap-2">
                            <span className="w-16 font-medium text-trekk-texto">{titulo}</span>
                            <Estrellas valor={conformidad[`valoracion_${clave}`]} />
                        </dt>
                        <dd className="text-gray-700">
                            {comentario ? `“${comentario}”` : <span className="text-gray-500">Sin comentario</span>}
                        </dd>
                    </div>
                );
            })}
        </dl>
    );
}
