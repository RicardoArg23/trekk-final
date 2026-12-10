import { useState } from 'react';

// Alterna entre el modo oscuro (por defecto) y el claro.
// El tema es la clase "dark" en <html>: el script de app.blade.php la aplica antes de que cargue
// React, y acá se cambia y se guarda la elección en localStorage para las próximas visitas.
const CLAVE = 'trekk-tema';
const DURACION_MS = 350; // igual a la de app.css

const esOscuro = () => document.documentElement.classList.contains('dark');

export default function BotonTema({ className = '' }) {
    const [oscuro, setOscuro] = useState(esOscuro);

    const alternar = () => {
        const nuevo = !esOscuro();
        const aplicar = () => {
            document.documentElement.classList.toggle('dark', nuevo);
            setOscuro(nuevo);
        };

        try {
            localStorage.setItem(CLAVE, nuevo ? 'oscuro' : 'claro');
        } catch {
            // Sin localStorage (navegación privada): el cambio vale hasta recargar
        }

        // Transición suave entre temas (salvo que el usuario pida reducir el movimiento)
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            aplicar();
        } else if (document.startViewTransition) {
            // Fundido de toda la pantalla (Chrome, Edge, Safari 18+); duración en app.css
            document.startViewTransition(aplicar);
        } else {
            // Otros navegadores: los colores se interpolan mientras dura la clase (ver app.css)
            const raiz = document.documentElement;
            raiz.classList.add('cambiando-tema');
            aplicar();
            window.setTimeout(() => raiz.classList.remove('cambiando-tema'), DURACION_MS);
        }
    };

    const etiqueta = oscuro ? 'Cambiar a modo claro' : 'Cambiar a modo oscuro';

    return (
        <button
            type="button"
            onClick={alternar}
            aria-label={etiqueta}
            title={etiqueta}
            className={
                'inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg border border-trekk-borde bg-trekk-tarjeta text-trekk-texto transition hover:bg-trekk-suave ' +
                className
            }
        >
            {oscuro ? <IconoSol /> : <IconoLuna />}
        </button>
    );
}

const trazo = {
    viewBox: '0 0 24 24',
    fill: 'none',
    stroke: 'currentColor',
    strokeWidth: 2,
    strokeLinecap: 'round',
    strokeLinejoin: 'round',
    'aria-hidden': true,
    className: 'h-4 w-4',
};

function IconoSol() {
    return (
        <svg {...trazo}>
            <circle cx="12" cy="12" r="4" />
            <path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41" />
        </svg>
    );
}

function IconoLuna() {
    return (
        <svg {...trazo}>
            <path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z" />
        </svg>
    );
}
