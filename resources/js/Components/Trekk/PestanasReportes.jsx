import { Link } from '@inertiajs/react';

// CU 27 - Generar reporte periódico: las dos pestañas de Reportes
const pestanas = [
    { nombre: 'Por período', ruta: 'admin.reportes.index', activa: ['admin.reportes.index', 'admin.reportes.generar'] },
    { nombre: 'Valoraciones', ruta: 'admin.reportes.valoraciones', activa: ['admin.reportes.valoraciones'] },
];

export default function PestanasReportes() {
    return (
        <nav aria-label="Reportes" className="mb-6 flex gap-1 border-b border-trekk-borde print:hidden">
            {pestanas.map((pestana) => {
                const activa = pestana.activa.some((nombre) => route().current(nombre));
                return (
                    <Link
                        key={pestana.ruta}
                        href={route(pestana.ruta)}
                        aria-current={activa ? 'page' : undefined}
                        className={
                            '-mb-px border-b-2 px-4 py-2 text-sm font-medium transition-colors ' +
                            (activa
                                ? 'border-trekk-primario text-trekk-texto'
                                : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-trekk-texto')
                        }
                    >
                        {pestana.nombre}
                    </Link>
                );
            })}
        </nav>
    );
}
