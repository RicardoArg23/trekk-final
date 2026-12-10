<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Validator;

/**
 * CU 20 - Conformidad del cliente con una reserva realizada: una por reserva, no editable.
 * Califica por separado la salida (guía, organización y recorrido) y el paquete (servicios y
 * alojamiento), de 1 a 5, cada uno con un comentario opcional.
 */
class Conformidad extends Model
{
    protected $table = 'conformidades';

    protected $fillable = [
        'reserva_id',
        'valoracion_salida',
        'comentario_salida',
        'valoracion_paquete',
        'comentario_paquete',
    ];

    protected $casts = [
        'valoracion_salida' => 'integer',
        'comentario_salida' => 'string',
        'valoracion_paquete' => 'integer',
        'comentario_paquete' => 'string',
    ];

    public const VALORACION_MINIMA = 1;
    public const VALORACION_MAXIMA = 5;
    public const LARGO_MAXIMO_COMENTARIO = 1000;

    // =========== RELACIONES ==========

    public function reserva():BelongsTo{
        return $this->belongsTo(Reserva::class);
    }

    /**
     * CU 20: valida las dos valoraciones (obligatorias, de 1 a 5) y sus comentarios (opcionales).
     * Devuelve los datos válidos; si algo falla, lanza una ValidationException.
     */
    public static function validar(array $datos): array
    {
        $valoracion = ['required', 'integer', 'min:'.self::VALORACION_MINIMA, 'max:'.self::VALORACION_MAXIMA];
        $comentario = ['nullable', 'string', 'max:'.self::LARGO_MAXIMO_COMENTARIO];

        return Validator::make($datos, [
            'valoracion_salida' => $valoracion,
            'comentario_salida' => $comentario,
            'valoracion_paquete' => $valoracion,
            'comentario_paquete' => $comentario,
        ], [
            'valoracion_salida.required' => 'Calificá la salida con una a cinco estrellas.',
            'valoracion_paquete.required' => 'Calificá el paquete con una a cinco estrellas.',
            'integer' => 'La puntuación tiene que ser un número entero.',
            'min' => 'La puntuación mínima es 1.',
            'max' => 'La puntuación máxima es 5.',
            'comentario_salida.max' => 'El comentario no puede superar los 1000 caracteres.',
            'comentario_paquete.max' => 'El comentario no puede superar los 1000 caracteres.',
        ])->validate();
    }

    /** Las dos valoraciones y sus comentarios, para mostrarlos. */
    public function datos(): array
    {
        return $this->only(['valoracion_salida', 'comentario_salida', 'valoracion_paquete', 'comentario_paquete']);
    }
}
