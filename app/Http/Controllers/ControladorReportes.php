<?php

namespace App\Http\Controllers;

use App\Http\Requests\GenerarReportePeriodicoRequest;
use App\Models\Excursion;
use App\Models\Reserva;
use App\Models\SalidaProgramada;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\Collection;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CU 27 - Generar reporte periódico (solo Administrativo), en dos pestañas:
 *  - "Por período": clientes frecuentes y actividades frecuentes (RN-01 a RN-03).
 *  - "Valoraciones": la conformidad (RN-04), sin período, por excursión o por salida,
 *    con la valoración de la salida y la del paquete (CU 20).
 */
class ControladorReportes extends Controller
{
    /**
     * CU 27 - pasos 1 y 2. Pantalla Generar reporte periódico, que solicita el período.
     * Si se vuelve a ella porque el período no era válido (3.1, 3.2), conserva las fechas ingresadas.
     */
    public function mostrarPantallaReporte(Request $request): InertiaResponse
    {
        return Inertia::render('Admin/Reportes/Periodico', [
            'reporte' => null,
            'periodo' => [
                'desde' => (string) $request->query('fecha_inicio', ''),
                'hasta' => (string) $request->query('fecha_fin', ''),
            ],
        ]);
    }

    /**
     * CU 27 - pasos 3 a 9. DS: generarReportePeriodico(fechaInicio, fechaFin)
     *     -> clientesFrecuentes, actividadesFrecuentes.
     * La conformidad se consulta en la pestaña Valoraciones (reporteDeValoraciones).
     * Las fechas ya llegan validadas (3.1 y 3.2, GenerarReportePeriodicoRequest).
     */
    public function generarReportePeriodico(GenerarReportePeriodicoRequest $request): InertiaResponse
    {
        $reporte = $this->calcularReporte($request->input('fecha_inicio'), $request->input('fecha_fin'));

        // 3.3: no hay reservas "Realizada" en el período
        if ($reporte['total_reservas'] === 0) {
            return Inertia::render('Admin/Reportes/Periodico', [
                'reporte' => null,
                'error' => 'No se encontraron datos para el período seleccionado.',
            ]);
        }

        return Inertia::render('Admin/Reportes/Periodico', [
            'reporte' => $reporte,
        ]);
    }

    /**
     * CU 27 - paso 10. Exporta el reporte generado en CSV.
     */
    public function exportarReporte(GenerarReportePeriodicoRequest $request): StreamedResponse
    {
        $reporte = $this->calcularReporte($request->input('fecha_inicio'), $request->input('fecha_fin'));
        $nombre = "reporte-periodico-{$reporte['periodo']['desde']}-al-{$reporte['periodo']['hasta']}.csv";

        return response()->streamDownload(function () use ($reporte): void {
            $archivo = fopen('php://output', 'w');
            // BOM: así Excel muestra bien los acentos
            fwrite($archivo, "\xEF\xBB\xBF");

            fputcsv($archivo, ['Reporte de clientes frecuentes']);
            fputcsv($archivo, ['Nombre', 'Apellido', 'DNI', 'Reservas realizadas']);
            foreach ($reporte['clientes_frecuentes'] as $cliente) {
                fputcsv($archivo, [$cliente['nombre'], $cliente['apellido'], $cliente['dni'], $cliente['reservas']]);
            }

            fputcsv($archivo, []);
            fputcsv($archivo, ['Reporte de actividades frecuentes']);
            fputcsv($archivo, ['Excursión', 'Participantes']);
            foreach ($reporte['actividades_frecuentes'] as $actividad) {
                fputcsv($archivo, [$actividad['excursion'], $actividad['participantes']]);
            }

            fclose($archivo);
        }, $nombre, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    // ========== PESTAÑA VALORACIONES (RN-04, CU 20) ==========

    /**
     * CU 27 - Valoraciones. Sin período: el Administrativo elige una excursión (promedios,
     * distribución y sus salidas finalizadas) o una salida finalizada (guía, asistentes,
     * promedios y todas las valoraciones con el cliente).
     */
    public function reporteDeValoraciones(Request $request): InertiaResponse
    {
        $seleccion = $this->seleccionDeValoraciones($request);

        return Inertia::render('Admin/Reportes/Valoraciones', [
            'vista' => $seleccion['vista'],
            'excursiones' => Excursion::listarConSalidasFinalizadas(),
            'salidas' => SalidaProgramada::listarFinalizadas(),
            'seleccion' => [
                'excursion' => $seleccion['excursion']?->id,
                'salida' => $seleccion['salida']?->id,
            ],
            'reporteExcursion' => $seleccion['excursion']?->reporteDeValoraciones(),
            'reporteSalida' => $seleccion['salida']?->reporteDeValoraciones(),
            'error' => $seleccion['error'],
        ]);
    }

    /** CU 27 - Valoraciones, paso 10: exporta en CSV el reporte de la excursión o de la salida elegida. */
    public function exportarValoraciones(Request $request): StreamedResponse|RedirectResponse
    {
        $seleccion = $this->seleccionDeValoraciones($request);

        if ($seleccion['excursion']) {
            $reporte = $seleccion['excursion']->reporteDeValoraciones();

            return $this->descargarCsv("valoraciones-excursion-{$reporte['excursion']['id']}.csv", [
                ['Valoraciones de la excursión', $reporte['excursion']['nombre']],
                ...$this->filasDeResumen($reporte['resumen']),
                [],
                ['Salidas finalizadas'],
                ['Fecha de inicio', 'Fecha de fin', 'Guía', 'Promedio de la salida', 'Promedio del paquete', 'Valoraciones', 'Reservas realizadas'],
                ...collect($reporte['salidas'])->map(fn (array $salida) => [
                    $salida['fecha_inicio'], $salida['fecha_fin'], $salida['guia'],
                    $salida['promedio_salida'], $salida['promedio_paquete'], $salida['valoraciones'], $salida['realizadas'],
                ]),
            ]);
        }

        if ($seleccion['salida']) {
            $reporte = $seleccion['salida']->reporteDeValoraciones();
            $salida = $reporte['salida'];

            return $this->descargarCsv("valoraciones-salida-{$salida['id']}.csv", [
                ['Valoraciones de la salida', $salida['excursion'], $salida['fecha_inicio'], $salida['fecha_fin']],
                ['Guía', $salida['guia']],
                ['Asistentes', collect($salida['asistentes'])->implode(', ')],
                ['Reservas realizadas', $reporte['resumen']['realizadas']],
                ...$this->filasDeResumen($reporte['resumen']),
                [],
                ['Valoraciones'],
                ['Fecha', 'Cliente', 'Paquete', 'Valoración de la salida', 'Comentario sobre la salida', 'Valoración del paquete', 'Comentario sobre el paquete'],
                ...collect($reporte['valoraciones'])->map(fn (array $valoracion) => [
                    $valoracion['fecha'], $valoracion['cliente'], $valoracion['paquete'],
                    $valoracion['valoracion_salida'], $valoracion['comentario_salida'],
                    $valoracion['valoracion_paquete'], $valoracion['comentario_paquete'],
                ]),
            ]);
        }

        return redirect()->route('admin.reportes.valoraciones', ['vista' => $seleccion['vista']])
            ->with('error', $seleccion['error'] ?? 'Elegí una excursión o una salida para exportar sus valoraciones.');
    }

    /**
     * Lee de la URL qué se consulta: vista "excursion" (por defecto) o "salida", y el id elegido.
     * Solo se aceptan excursiones con alguna salida finalizada y salidas finalizadas.
     *
     * @return array{vista: string, excursion: ?Excursion, salida: ?SalidaProgramada, error: ?string}
     */
    private function seleccionDeValoraciones(Request $request): array
    {
        $vista = $request->query('vista') === 'salida' ? 'salida' : 'excursion';
        $id = $request->query($vista);
        $seleccion = ['vista' => $vista, 'excursion' => null, 'salida' => null, 'error' => null];

        if (blank($id)) {
            return $seleccion;
        }

        if ($vista === 'excursion') {
            $seleccion['excursion'] = Excursion::whereKey($id)
                ->whereHas('salidasProgramadas', fn ($salida) => $salida->where('estado', SalidaProgramada::ESTADO_FINALIZADA))
                ->first();
            $seleccion['error'] = $seleccion['excursion'] ? null : 'La excursión elegida no tiene salidas finalizadas.';
        } else {
            $seleccion['salida'] = SalidaProgramada::whereKey($id)->where('estado', SalidaProgramada::ESTADO_FINALIZADA)->first();
            $seleccion['error'] = $seleccion['salida'] ? null : 'La salida elegida no existe o no está finalizada.';
        }

        return $seleccion;
    }

    /** Filas del CSV con los promedios y la distribución de 1 a 5 estrellas (salida y paquete). */
    private function filasDeResumen(array $resumen): array
    {
        return [
            ['Promedio de la salida', $resumen['promedio_salida']],
            ['Promedio del paquete', $resumen['promedio_paquete']],
            ['Cantidad de valoraciones', $resumen['valoraciones']],
            [],
            ['Estrellas', 'Salida', 'Paquete'],
            ...collect($resumen['distribucion_salida'])->keys()->sortDesc()->map(fn (int $estrellas) => [
                $estrellas, $resumen['distribucion_salida'][$estrellas], $resumen['distribucion_paquete'][$estrellas],
            ]),
        ];
    }

    /** Descarga un CSV con esas filas (con BOM, así Excel muestra bien los acentos). */
    private function descargarCsv(string $nombre, iterable $filas): StreamedResponse
    {
        return response()->streamDownload(function () use ($filas): void {
            $archivo = fopen('php://output', 'w');
            fwrite($archivo, "\xEF\xBB\xBF");
            foreach ($filas as $fila) {
                fputcsv($archivo, $fila);
            }
            fclose($archivo);
        }, $nombre, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * DS CU 27 pasos 2 a 11: listarRealizadas(fechaInicio, fechaFin), clientes y actividades frecuentes.
     */
    private function calcularReporte(string $fechaInicio, string $fechaFin): array
    {
        $reservas = Reserva::listarRealizadas($fechaInicio, $fechaFin);

        return [
            'periodo' => ['desde' => $fechaInicio, 'hasta' => $fechaFin],
            'clientes_frecuentes' => $this->calcularClientesFrecuentes($reservas),
            'actividades_frecuentes' => $this->calcularActividadesFrecuentes($reservas),
            'total_reservas' => $reservas->count(),
        ];
    }

    /**
     * DS CU 27 pasos 4 a 6: calcularClientesFrecuentes(reservas) -> loop getCliente().
     * RN-02: nombre, apellido, DNI y cantidad de reservas realizadas, de mayor a menor.
     */
    private function calcularClientesFrecuentes(Collection $reservas): array
    {
        return $reservas
            ->groupBy(fn (Reserva $reserva) => $reserva->getCliente()->dni)
            ->map(function (Collection $reservasDelCliente) {
                $cliente = $reservasDelCliente->first()->getCliente();

                return [
                    'nombre' => $cliente->nombre,
                    'apellido' => $cliente->apellido,
                    'dni' => $cliente->dni,
                    'reservas' => $reservasDelCliente->count(),
                ];
            })
            ->sortByDesc('reservas')
            ->values()
            ->all();
    }

    /**
     * DS CU 27 pasos 7 a 11: calcularActividadesFrecuentes(reservas)
     *     -> loop getExcursion() y getCantidadParticipantes().
     * RN-03: por excursión, la cantidad total de participantes, de mayor a menor.
     */
    private function calcularActividadesFrecuentes(Collection $reservas): array
    {
        return $reservas
            ->groupBy(fn (Reserva $reserva) => $reserva->getExcursion()->id)
            ->map(fn (Collection $reservasDeLaExcursion) => [
                'excursion' => $reservasDeLaExcursion->first()->getExcursion()->nombre,
                'participantes' => $reservasDeLaExcursion->sum(fn (Reserva $reserva) => $reserva->getCantidadParticipantes()),
            ])
            ->sortByDesc('participantes')
            ->values()
            ->all();
    }
}
