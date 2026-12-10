<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * CU 27 - Generar reporte periódico.
 *
 * El período es obligatorio y la fecha de inicio debe ser anterior o igual a
 * la fecha de fin (flujos alternativos 3.1 y 3.2).
 * Ninguna de las dos puede ser futura: el reporte se arma con reservas "Realizada",
 * es decir, de salidas que ya terminaron.
 */
class GenerarReportePeriodicoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'fecha_inicio' => ['required', 'date', 'before_or_equal:today'],
            'fecha_fin' => ['required', 'date', 'after_or_equal:fecha_inicio', 'before_or_equal:today'],
        ];
    }

    /**
     * Si el período no es válido, vuelve a la pantalla que lo solicita (pasos 1 y 2) con las
     * fechas ingresadas, y no a la página anterior: si la anterior era este mismo reporte
     * (por ejemplo, al recargarlo), se redirigiría a sí mismo sin fin.
     */
    protected function getRedirectUrl(): string
    {
        return route('admin.reportes.index', array_filter($this->only(['fecha_inicio', 'fecha_fin'])));
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'fecha_inicio' => 'fecha de inicio',
            'fecha_fin' => 'fecha de fin',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'fecha_inicio.required' => 'Debe ingresar ambas fechas del período a consultar.',
            'fecha_fin.required' => 'Debe ingresar ambas fechas del período a consultar.',
            'fecha_fin.after_or_equal' => 'La fecha de inicio debe ser anterior o igual a la fecha de fin.',
            'fecha_inicio.before_or_equal' => 'La fecha de inicio no puede ser futura: el reporte solo incluye salidas que ya terminaron.',
            'fecha_fin.before_or_equal' => 'La fecha de fin no puede ser futura: el reporte solo incluye salidas que ya terminaron.',
        ];
    }
}
