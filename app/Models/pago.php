<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Pago extends Model
{
    protected $table = 'pagos';

    protected $fillable = [
        'reserva_id',
        'monto',
        'moneda',
        'medio_pago',
        'fecha_hora_pago',
        'tipo_pago',
        'resultado_transaccion',
    ];

    protected $casts = [
        'monto' => 'decimal:2',
        'moneda' => 'string',
        'fecha_hora_pago' => 'datetime',
        'tipo_pago' => 'string',
        'resultado_transaccion' => 'string',
    ];

    // =========== RELACIONES ==========

    public function reserva():BelongsTo{
        return $this->belongsTo(Reserva::class);
    }

     // ========== CU 22 - REGISTRAR PAGO DE RESERVA ==========

    public const TIPO_SENA = 'SEÑA';
    public const TIPO_TOTAL = 'TOTAL';
    public const TIPO_SALDO_RESTANTE = 'SALDO_RESTANTE';

    public const MONEDAS = ['USD', 'ARS'];
    public const MEDIOS_PAGO = ['Tarjeta de crédito', 'Tarjeta de débito', 'Mercado Pago'];

    public const RESULTADO_APROBADA = 'APROBADA';

    // CU 22 - alternativo 3.1: tasa de conversión fija
    public const TASA_USD_ARS = 1500;

    /** Monto del pago en USD (los pagos en pesos se guardan en ARS). */
    public function montoEnUsd(): float
    {
        return $this->moneda === 'ARS'
            ? round((float) $this->monto / self::TASA_USD_ARS, 2)
            : (float) $this->monto;
    }
}
