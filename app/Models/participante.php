<?php

namespace App\Models;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class Participante extends Model
{
    protected $table = 'participantes';

    protected $fillable = [
        'reserva_id',
        'dni',
        'nombre',
        'apellido',
        'fecha_nacimiento',
        'estado_requisito_medico',
    ];

    protected $casts = [
        'fecha_nacimiento' => 'date',
        'estado_requisito_medico' => 'string',
    ];

    // =========== RELACIONES ==========

    public function reserva():BelongsTo{
        return $this->belongsTo(Reserva::class);
    }

    public function certificadoMedico():HasOne{
        return $this->hasOne(CertificadoMedico::class,'participante_id');
    }

    // Situaciones del requisito médico según el diagrama de clases
    public const REQUISITO_NO_REQUERIDO = 'NO_REQUERIDO';
    public const REQUISITO_PENDIENTE = 'PENDIENTE';
    public const REQUISITO_CUMPLIDO = 'CUMPLIDO';

    // CU 14 - RN-02: mayor de edad
    public const EDAD_ADULTO = 18;

    /** CU 14 - paso 9. Edad que tiene (o tendrá) el participante en esa fecha. */
    public function edadAl(DateTimeInterface $fecha): int
    {
        return (int) floor($this->fecha_nacimiento->diffInYears($fecha));
    }

    public function esMayorDeEdadAl(DateTimeInterface $fecha): bool
    {
        return $this->edadAl($fecha) >= self::EDAD_ADULTO;
    }

    /** CU 14 - paso 10. Datos del participante cargado, con su situación de requisito médico. */
    public function datosParaRegistro(DateTimeInterface $fechaSalida): array
    {
        return [
            'dni' => $this->dni,
            'nombre' => $this->nombre,
            'apellido' => $this->apellido,
            'edad' => $this->edadAl($fechaSalida),
            'estado_requisito_medico' => $this->estado_requisito_medico,
        ];
    }

    /**
     * CU 21 - flujo alternativo 3.2. Nómina de participantes de una Salida Programada
     * (vista del Administrativo): de las reservas "Confirmada" (y las "Pendiente" que verifican
     * el certificado en el punto de encuentro), o de las "Realizada" si la salida ya finalizó
     * (SalidaProgramada::reservasDeLaNomina()).
     */
    public static function listarDeSalida(SalidaProgramada $salida): Collection
    {
        return self::query()
            ->whereIn('reserva_id', $salida->reservasDeLaNomina()->pluck('id'))
            ->with(['certificadoMedico', 'reserva'])
            ->orderBy('apellido')
            ->orderBy('nombre')
            ->get();
    }

    /**
     * CU 21 - paso 4. Datos que se muestran de cada participante.
     * Incluye el estado del certificado cargado (CU 17), si lo hay.
     */
    public function datosParaListado(): array
    {
        return [
            'reserva_id' => $this->reserva_id,
            'dni' => $this->dni,
            'nombre' => $this->nombre,
            'apellido' => $this->apellido,
            'estado_requisito_medico' => $this->estado_requisito_medico,
            'estado_certificado' => $this->certificadoMedico?->estado,
            'verificar_en_punto_de_encuentro' => $this->verificaCertificadoEnElPuntoDeEncuentro(),
        ];
    }

    /** Requisito médico "Pendiente" con un certificado cargado que todavía espera la verificación. */
    public function tieneCertificadoPorVerificar(): bool
    {
        return $this->estado_requisito_medico === self::REQUISITO_PENDIENTE
            && $this->certificadoMedico?->estaPendienteDeVerificacion();
    }

    /** RF-17: requisito médico "Pendiente" sin certificado por verificar (nunca lo cargó, o quedó inválido). */
    public function leFaltaCertificado(): bool
    {
        return $this->estado_requisito_medico === self::REQUISITO_PENDIENTE
            && ! $this->tieneCertificadoPorVerificar();
    }

    /** El certificado no se llegó a verificar antes del límite: se verifica en el punto de encuentro. */
    public function verificaCertificadoEnElPuntoDeEncuentro(): bool
    {
        return $this->tieneCertificadoPorVerificar() && $this->reserva->verificaCertificadosEnLaSalida();
    }

    public const ETIQUETA_VERIFICAR_EN_PUNTO_DE_ENCUENTRO = 'Certificado a verificar en el punto de encuentro';

    /** CU 21 - Situación del requisito médico en la lista de asistencia en PDF. */
    public function etiquetaRequisitoMedico(): string
    {
        if ($this->verificaCertificadoEnElPuntoDeEncuentro()) {
            return self::ETIQUETA_VERIFICAR_EN_PUNTO_DE_ENCUENTRO;
        }

        return match ($this->estado_requisito_medico) {
            self::REQUISITO_PENDIENTE => 'Pendiente',
            self::REQUISITO_CUMPLIDO => 'Cumplido',
            default => 'No requerido',
        };
    }

    /**
     * CU 19 - DS paso 16: setRequisitoMedico(CUMPLIDO).
     */
    public function setRequisitoMedico(string $estado): void
    {
        $this->update(['estado_requisito_medico' => $estado]);
    }

    /**
     * CU 17 - Precondición. Se puede cargar el certificado si el requisito médico
     * está "Pendiente" y la reserva admite la carga ("Pendiente" y a más de 24 hs de la salida).
     */
    public function admiteCargaDeCertificado(): bool
    {
        return $this->estado_requisito_medico === self::REQUISITO_PENDIENTE
            && $this->reserva->admiteCargaDeCertificados();
    }

    /**
     * CU 17 - DS pasos 7 y 8. Registra el certificado en estado "Pendiente de verificación".
     * El requisito médico del participante sigue "Pendiente" hasta el CU 19.
     *  RN-04: si ya tenía un certificado cargado, el nuevo lo reemplaza sin conservar el anterior.
     */
    public function registrarCertificado(UploadedFile $archivo): CertificadoMedico
    {
        $rutaArchivo = $archivo->store('certificados');

        if ($anterior = $this->certificadoMedico) {
            Storage::delete($anterior->archivo);
            $anterior->delete();
        }

        return $this->certificadoMedico()->create([
            'archivo' => $rutaArchivo,
            'fecha_de_carga' => now(),
            'estado' => CertificadoMedico::ESTADO_PENDIENTE_DE_VERIFICACION,
        ]);
    }
}
