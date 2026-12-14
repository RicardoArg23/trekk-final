<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Carbon;

class Reserva extends Model
{
    use HasFactory;
    protected $table = 'reservas';

    protected $fillable = [
        'cliente_id',
        'paquete_id',
        'cantidad_participantes',
        'fecha_hora_registro',
        'fecha_hora_vencimiento',
        'estado',
        'situacion_de_pago',
        'importe_total',
        'motivo_cancelacion',
        'fecha_hora_aviso_verificacion_en_salida',
    ];

    protected $casts = [
        'fecha_hora_registro' => 'datetime',
        'fecha_hora_vencimiento' => 'datetime',
        'fecha_hora_aviso_verificacion_en_salida' => 'datetime',
        'importe_total' => 'decimal:2',
        'cantidad_participantes' => 'integer',
        'estado' => 'string',
        'situacion_de_pago' => 'string',
    ];

    // =========== RELACIONES ==========

    public function cliente():BelongsTo{
        return $this->belongsTo(Cliente::class);
    }
    
    public function paquete():BelongsTo{
        return $this->belongsTo(Paquete::class);
    }

    public function participantes():HasMany{
        return $this->hasMany(Participante::class);
    }

    public function pagos():HasMany{
        return $this->hasMany(Pago::class);
    }

    public function equipos_alquilados():BelongsToMany{
        return $this->belongsToMany(Equipamiento::class,'equipos_alquilados')->withPivot('cantidad');
    }

    public function conformidad():HasOne{
        return $this->hasOne(Conformidad::class);
    }

    // Estados y situaciones de pago según el diagrama de clases
    public const ESTADO_EN_CURSO = 'EN_CURSO';
    public const ESTADO_PENDIENTE = 'PENDIENTE';
    public const ESTADO_CONFIRMADA = 'CONFIRMADA';
    public const ESTADO_REALIZADA = 'REALIZADA';
    public const ESTADO_CANCELADA = 'CANCELADA';
    // Corrección 9: su salida se canceló y el cliente tiene un plazo para elegir otra o el reembolso
    public const ESTADO_PENDIENTE_REUBICACION = 'PENDIENTE_REUBICACION';

    public const PAGO_PENDIENTE_DE_PAGO_TOTAL = 'PENDIENTE_DE_PAGO_TOTAL';
    public const PAGO_COMPLETO = 'PAGO_COMPLETO';

    /**
     * CU 15 - paso 3. Consulta las reservas según el perfil del usuario,
     * exceptuando las que están "En curso" (todavía no fueron registradas).
     *  3.1: el Cliente solo ve las reservas a su nombre.
     *  3.2: el Administrativo ve todas, sin importar el cliente responsable.
     */
    public static function listarSegunPerfil(User $usuario): Collection
    {
        $consulta = self::query()
            ->where('estado', '!=', self::ESTADO_EN_CURSO)
            ->with(['paquete.salidaProgramada.excursion', 'cliente', 'conformidad'])
            ->withCount('participantes')
            ->latest('fecha_hora_registro');

        if (! $usuario->esAdministrativo()) {
            $cliente = Cliente::where('user_id', $usuario->id)->first();
            $consulta->where('cliente_id', $cliente?->id);
        }

        return $consulta->get();
    }

    /**
     * CU 15 - paso 4. Datos que se muestran de cada reserva en el listado.
     */
    public function datosParaListado(): array
    {
        $salida = $this->paquete->salidaProgramada;

        return [
            'id' => $this->id,
            'estado' => $this->estado,
            'situacion_de_pago' => $this->situacion_de_pago,
            'importe_total' => (float) $this->importe_total,
            'motivo_cancelacion' => $this->motivo_cancelacion,
            'cantidad_participantes' => $this->participantes_count,
            'paquete' => $this->paquete->nombre,
            'excursion' => $salida->excursion->nombre,
            'fecha_inicio' => $salida->fecha_inicio->toDateString(),
            'fecha_fin' => $salida->fecha_fin->toDateString(),
            'cliente' => [
                'dni' => $this->cliente->dni,
                'nombre' => $this->cliente->nombre,
                'apellido' => $this->cliente->apellido,
            ],
            'tiene_conformidad' => $this->conformidad !== null,
            // CU 20: la calificación registrada (salida y paquete), para mostrarla en el listado
            'conformidad' => $this->conformidad?->datos(),
            'se_puede_cancelar' => $this->sePuedeCancelar(),
            'se_puede_pagar' => $this->admitePago(),
            // Corrección 9: elegir otra salida o el reembolso, hasta el vencimiento del plazo
            'se_puede_reubicar' => $this->admiteReubicacion(),
            'vencimiento_reubicacion' => $this->estaPendienteDeReubicacion()
                ? $this->fecha_hora_vencimiento?->format('Y-m-d H:i')
                : null,
        ];
    }

    /**
     * CU 16 - Precondición y RN-01 del CU 15: solo se cancelan reservas
     * en estado "Pendiente" o "Confirmada".
     */
    public function sePuedeCancelar(): bool
    {
        return in_array($this->estado, [self::ESTADO_PENDIENTE, self::ESTADO_CONFIRMADA]);
    }

    /**
     * CU 16 - paso 4. Valida el motivo ingresado y lo devuelve.
     *  4.1: el motivo de la cancelación es obligatorio.
     */
    public static function validarMotivoCancelacion(array $datos): array
    {
        return Validator::make($datos, [
            'motivo' => ['required', 'string'],
        ], [
            'motivo.required' => 'El motivo de la cancelación es obligatorio.',
        ])->validate();
    }

    /**
     * CU 16 - DS pasos 5 y 6. Registra el motivo y pasa la reserva a "Cancelada".
     */
    public function cancelar(string $motivo): void
    {
        $this->update([
            'estado' => self::ESTADO_CANCELADA,
            'motivo_cancelacion' => trim($motivo),
        ]);
    }

    /**
     * Indica si la reserva está a nombre del cliente del usuario autenticado.
     */
    public function perteneceA(User $usuario): bool
    {
        return $this->cliente->user_id === $usuario->id;
    }

    /**
     * CU 17 - DS paso 3. Participante de la reserva con ese DNI.
     * Si no pertenece a la reserva, responde 404.
     */
    public function getParticipante(string $dniParticipante): Participante
    {
        return $this->participantes()->where('dni', $dniParticipante)->firstOrFail();
    }

    /**
     * CU 17 - Precondición. Solo se cargan certificados en reservas "Pendiente"
     * y si faltan más de 24 horas para la salida (RN-03).
     * Una reserva "Confirmada" ya tiene todos los requisitos médicos cumplidos
     * (o no requeridos) y el pago completo, así que no le falta ningún certificado.
     */
    public function admiteCargaDeCertificados(): bool
    {
        return $this->estado === self::ESTADO_PENDIENTE
            && $this->faltanMasDe24HorasParaLaSalida();
    }

    /**
     * CU 21 - RN-01. Solo se puede cargar un certificado médico si faltan
     * más de 24 horas para el inicio de la Salida Programada.
     */
    public function faltanMasDe24HorasParaLaSalida(): bool
    {
        return $this->faltanMasDeHorasParaLaSalida(24);
    }

    /**
     * ¿Faltan más de esas horas para el inicio (fecha + hora) de la Salida Programada?
     */
    public function faltanMasDeHorasParaLaSalida(int $horas): bool
    {
        $salida = $this->getSalidaProgramada();
        $inicio = $salida->fecha_inicio->copy()->setTimeFrom($salida->hora_de_salida);

        return now()->addHours($horas)->lt($inicio);
    }

    /**
     * CU 19 - DS paso 12. Salida Programada de la reserva (Reserva -> Paquete -> SalidaProgramada).
     */
    public function getSalidaProgramada(): SalidaProgramada
    {
        return $this->paquete->salidaProgramada;
    }

    // CU 19 - RN-02: límite para verificar los certificados, en horas antes de la salida
    public const HORAS_LIMITE_VERIFICACION = 12;

    /**
     * CU 19 - Precondición. Solo se verifican certificados de reservas "Pendiente": hasta
     * 12 horas antes de la salida (RN-02) o, si el certificado se cargó a tiempo pero no se
     * llegó a verificar, hasta la fecha de fin de la salida (se verifica en el punto de encuentro).
     */
    public function admiteVerificacionDeCertificados(): bool
    {
        if ($this->estado !== self::ESTADO_PENDIENTE) {
            return false;
        }

        if (! $this->pasoElLimiteDeVerificacion()) {
            return true;
        }

        $salida = $this->getSalidaProgramada();

        return $salida->estado === SalidaProgramada::ESTADO_PROGRAMADA
            && now()->lte($salida->fecha_fin->copy()->endOfDay());
    }

    /** CU 19 - RN-02: ya faltan 12 horas o menos para la salida. */
    public function pasoElLimiteDeVerificacion(): bool
    {
        return ! $this->faltanMasDeHorasParaLaSalida(self::HORAS_LIMITE_VERIFICACION);
    }

    /** Participantes con el requisito médico "Pendiente", con su certificado. */
    public function participantesConRequisitoPendiente(): Collection
    {
        return $this->participantes()
            ->where('estado_requisito_medico', Participante::REQUISITO_PENDIENTE)
            ->with('certificadoMedico')
            ->get();
    }

    /**
     * El cliente cargó a tiempo los certificados pero el Administrativo no llegó a verificarlos
     * antes del límite: la reserva "Pendiente", con el pago completo y pasado el límite, tiene
     * como único faltante certificados "Pendiente de verificación". No se cancela (RF-17): el
     * certificado se verifica en el punto de encuentro y la reserva va en la nómina.
     */
    public function verificaCertificadosEnLaSalida(): bool
    {
        if ($this->estado !== self::ESTADO_PENDIENTE
            || $this->situacion_de_pago !== self::PAGO_COMPLETO
            || ! $this->pasoElLimiteDeVerificacion()) {
            return false;
        }

        $pendientes = $this->participantesConRequisitoPendiente();

        return $pendientes->isNotEmpty()
            && $pendientes->every(fn (Participante $participante) => $participante->tieneCertificadoPorVerificar());
    }

    /**
     * CU 19 - Confirma la reserva si ya tiene el pago completo y ningún participante
     * con el requisito médico "Pendiente" (todos "Cumplido" o "No requerido").
     * Devuelve true si la reserva quedó "Confirmada".
     */
    public function confirmarSiCorresponde(): bool
    {
        $requisitosCumplidos = ! $this->participantes()
            ->where('estado_requisito_medico', Participante::REQUISITO_PENDIENTE)
            ->exists();

        if ($this->estado !== self::ESTADO_PENDIENTE
            || $this->situacion_de_pago !== self::PAGO_COMPLETO
            || ! $requisitosCumplidos) {
            return false;
        }

        $this->update(['estado' => self::ESTADO_CONFIRMADA]);

        return true;
    }

    /**
     * CU 10 - Reprogramación: si un certificado deja de cubrir el nuevo período, la reserva
     * confirmada vuelve a "Pendiente" hasta que se verifique un certificado nuevo (CU 17 y CU 19).
     */
    public function volverAPendiente(): void
    {
        if ($this->estado === self::ESTADO_CONFIRMADA) {
            $this->update(['estado' => self::ESTADO_PENDIENTE]);
        }
    }

    /** RF Finalizar Salida Programada: la reserva confirmada de una salida finalizada queda "Realizada". */
    public function marcarRealizada(): void
    {
        $this->update(['estado' => self::ESTADO_REALIZADA]);
    }

    // ========== CU 22 - REGISTRAR PAGO DE RESERVA ==========

    public const PORCENTAJE_SENA = 0.5;

    /**
     * CU 22 - Precondición. Se paga una reserva "En curso" (desde el CU 14)
     * o una "Pendiente" a la que todavía le falta pagar (desde el CU 15).
     */
    public function admitePago(): bool
    {
        return in_array($this->estado, [self::ESTADO_EN_CURSO, self::ESTADO_PENDIENTE])
            && $this->calcularImportePendiente() > 0;
    }

    /**
     * CU 22 - alternativo 1.1. Solo se puede abonar la seña al registrar
     * la reserva (CU 14), antes de cualquier otro pago.
     */
    public function admitePagoDeSena(): bool
    {
        return $this->estado === self::ESTADO_EN_CURSO && ! $this->pagos()->exists();
    }

    /**
     * DS CU 22: calcularImportePendiente(). En USD.
     * El importe total menos lo ya abonado: el total si no pagó nada, el saldo restante si pagó
     * la seña (alternativo 1.2) o la diferencia si se reubicó en un paquete más caro (corrección 9).
     */
    public function calcularImportePendiente(): float
    {
        if ($this->situacion_de_pago === self::PAGO_COMPLETO) {
            return 0;
        }

        return max(0, round((float) $this->importe_total - $this->totalAbonado(), 2));
    }

    /** Suma de los pagos registrados, en USD. */
    public function totalAbonado(): float
    {
        return round($this->pagos()->get()->sum(fn (Pago $pago) => $pago->montoEnUsd()), 2);
    }

    /** DS CU 22: calcularSeña(). La seña es el 50% del importe total (alternativo 1.1). */
    public function calcularSena(): float
    {
        return round((float) $this->importe_total * self::PORCENTAJE_SENA, 2);
    }

    /**
     * Tipo del próximo pago: Seña si el cliente la eligió; Saldo restante si ya había pagado algo
     * (la seña, o el total antes de reubicarse en un paquete más caro); si no, Total.
     */
    public function tipoDePago(bool $eligioSena): string
    {
        if ($eligioSena) {
            return Pago::TIPO_SENA;
        }

        return $this->pagos()->exists() ? Pago::TIPO_SALDO_RESTANTE : Pago::TIPO_TOTAL;
    }

    /**
     * DS CU 22: agregarPago(monto, moneda, medioPago, tipoPago).
     * Paso 6: registra el pago con fecha y hora. Paso 7: actualiza la situación de pago.
     */
    public function agregarPago(float $monto, string $moneda, string $medioPago, string $tipoPago): Pago
    {
        $pago = $this->pagos()->create([
            'monto' => $monto,
            'moneda' => $moneda,
            'medio_pago' => $medioPago,
            'tipo_pago' => $tipoPago,
            'fecha_hora_pago' => now(),
            'resultado_transaccion' => Pago::RESULTADO_APROBADA,
        ]);

        $this->actualizarSituacionPago();

        return $pago;
    }

    /**
     * DS CU 22: actualizarSituacionPago().
     * Si lo abonado cubre el importe total (pago Total, o seña + Saldo restante) queda "Pago completo";
     * solo con la seña, "Pendiente de pago total".
     */
    private function actualizarSituacionPago(): void
    {
        $this->update([
            'situacion_de_pago' => $this->abonadoCubreElImporte() ? self::PAGO_COMPLETO : self::PAGO_PENDIENTE_DE_PAGO_TOTAL,
        ]);
    }

    private function abonadoCubreElImporte(): bool
    {
        return round((float) $this->importe_total - $this->totalAbonado(), 2) <= 0;
    }

    // ========== CU 14 - REGISTRAR RESERVA ==========

    // RN-03: los cupos se retienen 20 minutos mientras la reserva está "En curso"
    public const MINUTOS_RETENCION = 20;
    // 19.1: con la seña, el saldo se abona dentro de las 24 horas
    public const MINUTOS_PAGO_TOTAL = 24 * 60;

    /**
     * CU 14 - paso 4. Valida la cantidad de participantes y la devuelve.
     *  4.1: tiene que ser un número entero mayor o igual a 1.
     */
    public static function validarCantidadParticipantes(array $datos): array
    {
        $cantidadInvalida = 'Ingresá una cantidad válida de participantes (al menos 1).';

        return Validator::make($datos, [
            'cantidad' => ['required', 'integer', 'min:1', 'max:1000'],
        ], [
            'cantidad.required' => $cantidadInvalida,
            'cantidad.integer' => $cantidadInvalida,
            'cantidad.min' => $cantidadInvalida,
            'cantidad.max' => 'La cantidad ingresada supera el cupo de cualquier salida.',
        ])->validate();
    }

    /**
     * CU 14 - 12.1, paso 2. Valida los elementos y cantidades elegidos del catálogo.
     * Una selección vacía equivale a continuar sin equipamiento.
     * De cada equipo se alquila como máximo uno por participante (corrección de la cátedra);
     * el stock se verifica después, en agregarEquipamiento del controlador (12.1.1).
     */
    public function validarSeleccionEquipamiento(array $datos): array
    {
        $seleccion = Validator::make($datos, [
            'equipamientos' => ['present', 'array'],
            'equipamientos.*.id' => ['required', 'integer', 'distinct', 'exists:equipamientos,id'],
            'equipamientos.*.cantidad' => ['required', 'integer', 'min:1'],
        ], [
            'required' => 'Este campo es obligatorio.',
            'equipamientos.*.id.exists' => 'El elemento seleccionado no existe.',
            'equipamientos.*.id.distinct' => 'Hay elementos repetidos en la selección.',
            'equipamientos.*.cantidad.integer' => 'La cantidad tiene que ser un número entero.',
            'equipamientos.*.cantidad.min' => 'La cantidad tiene que ser al menos 1.',
        ])->validate()['equipamientos'];

        $excedidos = [];
        foreach ($seleccion as $i => $elemento) {
            if ($elemento['cantidad'] > $this->cantidad_participantes) {
                $nombre = Equipamiento::whereKey($elemento['id'])->value('nombre');
                $excedidos["equipamientos.{$i}.cantidad"] = "Podés alquilar como máximo {$this->cantidad_participantes} "
                    . "de {$nombre}: uno por participante de la reserva.";
            }
        }
        if ($excedidos) {
            throw ValidationException::withMessages($excedidos);
        }

        return $seleccion;
    }

    /** Máximo de cada equipo que se puede alquilar: uno por participante, sin superar el stock disponible. */
    public function maximoAlquilable(int $stockDisponible): int
    {
        return min($this->cantidad_participantes, $stockDisponible);
    }

    /**
     * DS CU 14 paso 6: crearReserva(unCliente, unPaquete).
     * Paso 5: la reserva arranca "En curso", con la cantidad de cupos retenidos y sin pagos.
     * El importe se vuelve a calcular en el paso 13, con el equipamiento elegido.
     */
    public static function crearReserva(Cliente $cliente, Paquete $paquete, int $cantidadParticipantes): self
    {
        $reserva = new self([
            'cliente_id' => $cliente->id,
            'paquete_id' => $paquete->id,
            'cantidad_participantes' => $cantidadParticipantes,
            'fecha_hora_registro' => now(),
            'estado' => self::ESTADO_EN_CURSO,
            'situacion_de_pago' => self::PAGO_PENDIENTE_DE_PAGO_TOTAL,
        ]);
        $reserva->setRelation('paquete', $paquete);
        $reserva->importe_total = $reserva->calcularImporteTotal();
        $reserva->save();

        return $reserva;
    }

    /** DS CU 14 paso 12: setFechaHoraVencimiento(minutos), a partir del momento actual. */
    public function setFechaHoraVencimiento(int $minutos): void
    {
        $this->update(['fecha_hora_vencimiento' => now()->addMinutes($minutos)]);
    }

    /** DS CU 14 paso 30: temporizadorVigente(). Sin vencimiento, siempre está vigente. */
    public function temporizadorVigente(): bool
    {
        return $this->fecha_hora_vencimiento === null || now()->lt($this->fecha_hora_vencimiento);
    }

    public function estaEnCurso(): bool
    {
        return $this->estado === self::ESTADO_EN_CURSO;
    }

    /** RN-01: un participante cargado por cada cupo retenido (paso 7). */
    public function tieneParticipantesCargados(): bool
    {
        return $this->participantes()->count() === $this->cantidad_participantes;
    }

    /**
     * CU 14 - paso 8. Valida el formulario de participantes y devuelve los datos limpios.
     *  8.1: todos los datos son obligatorios.
     *  Uno por cada cupo retenido en el paso 5 y sin DNI repetidos.
     */
    public function validarDatosParticipantes(array $datos): array
    {
        $participantes = is_array($datos['participantes'] ?? null) ? $datos['participantes'] : [];

        // El DNI se guarda solo con números, igual que el del cliente (CU 12)
        foreach ($participantes as $i => $participante) {
            if (is_array($participante) && isset($participante['dni'])) {
                $participantes[$i]['dni'] = preg_replace('/\D/', '', (string) $participante['dni']);
            }
        }

        return Validator::make(['participantes' => $participantes], [
            'participantes' => ['required', 'array', 'size:'.$this->cantidad_participantes],
            'participantes.*.dni' => ['required', 'digits_between:7,8', 'distinct'],
            'participantes.*.nombre' => ['required', 'string', 'max:80'],
            'participantes.*.apellido' => ['required', 'string', 'max:80'],
            'participantes.*.fecha_nacimiento' => ['required', 'date_format:Y-m-d', 'before:today'],
        ], [
            'required' => 'Este campo es obligatorio.',
            'participantes.required' => 'Cargá los datos de los participantes.',
            'participantes.size' => 'Cargá los datos de los :size participantes.',
            'participantes.*.dni.digits_between' => 'El DNI debe tener 7 u 8 números.',
            'participantes.*.dni.distinct' => 'Hay participantes con el mismo DNI.',
            'participantes.*.fecha_nacimiento.date_format' => 'La fecha ingresada no es válida.',
            'participantes.*.fecha_nacimiento.before' => 'La fecha de nacimiento debe ser anterior a hoy.',
            'max' => 'No puede superar los :max caracteres.',
        ])->validate()['participantes'];
    }

    /**
     * DS CU 14 pasos 15 y 16: agregarParticipante(dni, nombre, apellido, fechaNacimiento)
     *     -> «create» crearParticipante(...). La Reserva crea a sus participantes.
     * Paso 10: si la excursión requiere certificado médico, el requisito arranca "Pendiente"
     * (se cumple con los CU 17 y 19); si no, queda "No requerido".
     */
    public function agregarParticipante(string $dni, string $nombre, string $apellido, string $fechaNacimiento): Participante
    {
        return $this->participantes()->create([
            'dni' => $dni,
            'nombre' => trim($nombre),
            'apellido' => trim($apellido),
            'fecha_nacimiento' => $fechaNacimiento,
            'estado_requisito_medico' => $this->getSalidaProgramada()->getExcursion()->requiere_certificado_medico
                ? Participante::REQUISITO_PENDIENTE
                : Participante::REQUISITO_NO_REQUERIDO,
        ]);
    }

    /**
     * Si el cliente vuelve al formulario y lo confirma otra vez, la nueva carga
     * reemplaza a la anterior.
     */
    public function quitarParticipantes(): void
    {
        $this->participantes()->delete();
    }

    /**
     * DS CU 14 paso 18: participantesValidos(). Paso 9.
     *  9.1: si la excursión no acepta menores, todos tienen que ser mayores de edad.
     *  9.2 (RN-02): al menos un participante mayor de 18 años.
     * La edad se toma a la fecha de inicio de la salida.
     * Si algo falla, lanza una ValidationException que señala a los participantes.
     */
    public function participantesValidos(): bool
    {
        $salida = $this->getSalidaProgramada();
        $participantes = $this->participantes()->orderBy('id')->get();
        $menores = $participantes->reject(
            fn (Participante $participante) => $participante->esMayorDeEdadAl($salida->fecha_inicio));

        if (! $salida->getExcursion()->acepta_menores && $menores->isNotEmpty()) {
            throw ValidationException::withMessages([
                'participantes' => 'La excursión no acepta menores de edad. Corregí los participantes señalados.',
                ...$menores->mapWithKeys(fn (Participante $participante, int $i) => [
                    "participantes.{$i}.fecha_nacimiento" => 'No cumple la edad mínima de la excursión ('
                        .Participante::EDAD_ADULTO.' años).',
                ])->all(),
            ]);
        }

        if ($menores->count() === $participantes->count()) {
            throw ValidationException::withMessages([
                'participantes' => 'La reserva debe incluir al menos un participante mayor de edad (+'
                    .Participante::EDAD_ADULTO.' años).',
            ]);
        }

        return true;
    }

    /**
     * DS CU 14 (12.1) pasos 5 y 6: agregarEquipamiento(unEquipamiento, cantidad)
     *     -> «create» crear(reserva, unEquipamiento, cantidad) (EquipamientoAlquilado).
     * La cantidad queda retenida para el período de la salida: stockDisponible() la descuenta
     * mientras la reserva no se cancele, y se libera si vence (RN-04).
     */
    public function agregarEquipamiento(Equipamiento $equipamiento, int $cantidad): void
    {
        $this->equipos_alquilados()->attach($equipamiento->id, ['cantidad' => $cantidad]);
    }

    /**
     * Si el cliente modifica la selección de equipamiento, la nueva reemplaza a la anterior
     * (y libera lo que había retenido antes de verificar el stock de nuevo).
     */
    public function quitarEquipamientos(): void
    {
        $this->equipos_alquilados()->detach();
    }

    /**
     * DS CU 14 paso 26: calcularImporteTotal(). RN-05:
     *  (precio del paquete x cantidad de participantes) + Σ costos del equipamiento alquilado.
     */
    public function calcularImporteTotal(): float
    {
        return round(
            (float) $this->paquete->precio_calculado * $this->cantidad_participantes
                + $this->equipos_alquilados()->get()->sum(
                    fn (Equipamiento $equipamiento) => (float) $equipamiento->precio_alquiler * $equipamiento->pivot->cantidad),
            2,
        );
    }

    /** CU 14 - paso 14. Detalle del importe total que se le muestra al cliente. */
    public function detalleImporte(): array
    {
        return [
            'precio_paquete' => (float) $this->paquete->precio_calculado,
            'cantidad_participantes' => $this->cantidad_participantes,
            'equipamiento' => $this->equipos_alquilados()->orderBy('nombre')->get()
                ->map(fn (Equipamiento $equipamiento) => [
                    'id' => $equipamiento->id,
                    'nombre' => $equipamiento->nombre,
                    'cantidad' => $equipamiento->pivot->cantidad,
                    'subtotal' => round((float) $equipamiento->precio_alquiler * $equipamiento->pivot->cantidad, 2),
                ])->values(),
            'importe_total' => (float) $this->importe_total,
        ];
    }

    /**
     * DS CU 14 paso 32: confirmarRegistroReserva(). Se llama después del pago (CU 22),
     * que ya actualizó la situación de pago (paso 18).
     *  19.1: solo la seña -> la reserva vence a las 24 horas (el saldo lo controla el RF-17).
     *  19.2: pago completo -> sin vencimiento.
     *  20.1: queda "Pendiente". La 20.2 la resuelve confirmarSiCorresponde(), que el CU 22
     *        llama a continuación: con el pago completo y ningún requisito médico pendiente,
     *        la reserva queda "Confirmada".
     * Paso 21: los cupos, camas y equipamiento retenidos quedan consolidados con la reserva.
     */
    public function confirmarRegistroReserva(): void
    {
        $this->update([
            'estado' => self::ESTADO_PENDIENTE,
            'fecha_hora_registro' => now(),
            'fecha_hora_vencimiento' => null,
        ]);

        if ($this->situacion_de_pago === self::PAGO_PENDIENTE_DE_PAGO_TOTAL) {
            $this->setFechaHoraVencimiento(self::MINUTOS_PAGO_TOTAL);
        }
    }

    /**
     * CU 14 - 17.1 / *a (RN-04): la reserva en curso vence o el cliente cancela antes de pagar.
     * Libera los cupos retenidos de la salida y las camas del convenio (si el paquete tiene
     * alojamiento), y descarta la reserva con sus participantes y el equipamiento retenido
     * (rollback): nunca llegó a registrarse.
     */
    public function anularRegistro(): void
    {
        $this->liberarCuposYCamas($this->cantidad_participantes);

        $this->delete();
    }

    /**
     * Devuelve el cupo a la salida y, si el paquete tiene alojamiento, las camas al convenio
     * que cubre el período. El equipamiento alquilado no se toca: stockDisponible() deja de
     * contarlo cuando la reserva se cancela o se descarta.
     */
    public function liberarCuposYCamas(int $cantidad): void
    {
        $salida = $this->getSalidaProgramada();

        $salida->liberarCupo($cantidad);
        $this->paquete->refugio?->liberarCamas($salida->fecha_inicio, $salida->fecha_fin, $cantidad);
    }

    // ========== RF-17 - CANCELAR RESERVA AUTOMÁTICAMENTE ==========

    public const MOTIVO_SALDO_NO_ABONADO =
        'Cancelación automática: no se abonó el importe total dentro de las 24 horas posteriores al pago de la seña.';
    public const MOTIVO_REQUISITO_MEDICO_PENDIENTE =
        'Cancelación automática: al llegar la fecha límite de verificación de los certificados médicos, a algún participante le faltaba el certificado médico (sin cargar o inválido).';

    /** RF-17 (CU 14, RN-04): reservas "En curso" que superaron su fecha y hora de vencimiento. */
    public static function enCursoVencidas(): Collection
    {
        return self::query()
            ->where('estado', self::ESTADO_EN_CURSO)
            ->where('fecha_hora_vencimiento', '<=', now())
            ->get();
    }

    /**
     * RF-17: reservas "Pendiente" que pueden tener que cancelarse. Es un primer filtro;
     * cada una se confirma con motivoCancelacionAutomatica().
     *  - "Pendiente de pago total" con el vencimiento de la seña cumplido (CU 14, 19.1).
     *  - Con algún requisito médico "Pendiente" y la salida a un día o menos.
     */
    public static function candidatasACancelacionAutomatica(): Collection
    {
        return self::query()
            ->where('estado', self::ESTADO_PENDIENTE)
            ->where(fn ($consulta) => $consulta
                ->where(fn ($consulta) => $consulta
                    ->where('situacion_de_pago', self::PAGO_PENDIENTE_DE_PAGO_TOTAL)
                    ->where('fecha_hora_vencimiento', '<=', now()))
                ->orWhere(fn ($consulta) => $consulta
                    ->whereHas('participantes', fn ($consulta) => $consulta
                        ->where('estado_requisito_medico', Participante::REQUISITO_PENDIENTE))
                    ->whereHas('paquete.salidaProgramada', fn ($consulta) => $consulta
                        ->whereDate('fecha_inicio', '<=', now()->addDay()->toDateString()))))
            ->get();
    }

    /**
     * RF-17: motivo por el que corresponde cancelar la reserva automáticamente, o null si no corresponde.
     *  - No se abonó el importe total pasadas las 24 horas de la seña (vencimiento del CU 14, 19.1).
     *  - Llegó la fecha límite de verificación del certificado médico (12 horas antes de la salida,
     *    RN-02 del CU 19) y a algún participante con el requisito médico "Pendiente" le falta el
     *    certificado: nunca lo cargó, o quedó inválido y no volvió a cargarlo. Si el único faltante
     *    es un certificado "Pendiente de verificación", no se cancela: el cliente no se perjudica
     *    porque no se llegó a verificar (se verifica en el punto de encuentro).
     */
    public function motivoCancelacionAutomatica(): ?string
    {
        if ($this->estado !== self::ESTADO_PENDIENTE) {
            return null;
        }

        if ($this->situacion_de_pago === self::PAGO_PENDIENTE_DE_PAGO_TOTAL && ! $this->temporizadorVigente()) {
            return self::MOTIVO_SALDO_NO_ABONADO;
        }

        $faltaAlgunCertificado = $this->participantesConRequisitoPendiente()
            ->contains(fn (Participante $participante) => $participante->leFaltaCertificado());

        if ($faltaAlgunCertificado && $this->pasoElLimiteDeVerificacion()) {
            return self::MOTIVO_REQUISITO_MEDICO_PENDIENTE;
        }

        return null;
    }

    /**
     * Reservas a las que puede corresponder el aviso de que el certificado se verifica en el
     * punto de encuentro: "Pendiente", con el pago completo, sin el aviso enviado, con algún
     * requisito médico pendiente y la salida a un día o menos. Es un primer filtro; cada una
     * se confirma con verificaCertificadosEnLaSalida().
     */
    public static function candidatasAAvisoDeVerificacionEnSalida(): Collection
    {
        return self::query()
            ->where('estado', self::ESTADO_PENDIENTE)
            ->where('situacion_de_pago', self::PAGO_COMPLETO)
            ->whereNull('fecha_hora_aviso_verificacion_en_salida')
            ->whereHas('participantes', fn ($consulta) => $consulta
                ->where('estado_requisito_medico', Participante::REQUISITO_PENDIENTE))
            ->whereHas('paquete.salidaProgramada', fn ($consulta) => $consulta
                ->where('estado', SalidaProgramada::ESTADO_PROGRAMADA)
                ->whereDate('fecha_inicio', '<=', now()->addDay()->toDateString()))
            ->get();
    }

    /** Registra que se envió el aviso de verificación en el punto de encuentro (uno solo por reserva). */
    public function registrarAvisoDeVerificacionEnSalida(): void
    {
        $this->update(['fecha_hora_aviso_verificacion_en_salida' => now()]);
    }

    /**
     * Un certificado verificado como inválido después del límite (en el punto de encuentro):
     * el participante no es apto, así que la reserva se cancela con el motivo, sin reintegro,
     * y se liberan el cupo, las camas y el equipamiento (como en el RF-17).
     */
    public function cancelarPorCertificadoInvalidoEnSalida(CertificadoMedico $certificado): void
    {
        $participante = $certificado->participante;

        $this->cancelarAutomaticamente(
            'El certificado médico de '.$participante->nombre.' '.$participante->apellido
            .' se verificó después de la fecha límite y resultó inválido ('.$certificado->motivo_de_invalidez
            .'): el participante no es apto para la salida.'
        );
    }

    /**
     * RF-17. La reserva pasa a "Cancelada" con el motivo, y se liberan el cupo de la salida y las
     * camas del refugio (el equipamiento alquilado queda libre al cancelarse). No hay reembolso:
     * los pagos quedan registrados.
     */
    public function cancelarAutomaticamente(string $motivo): void
    {
        $cantidadParticipantes = $this->participantes()->count();

        $this->cancelar($motivo);
        $this->liberarCuposYCamas($cantidadParticipantes);
    }

    // ========== CORRECCIÓN 9 - REUBICAR AL CLIENTE AL CANCELAR LA SALIDA (CU 11) ==========

    // Plazo que tiene el cliente para elegir otra salida o el reembolso
    public const DIAS_PLAZO_REUBICACION = 3;

    public const MOTIVO_CERTIFICADO_NO_CUBRE_REUBICACION =
        'Cambiaste de salida y la vigencia del certificado no cubre las nuevas fechas. Cargá un certificado nuevo.';

    public function estaPendienteDeReubicacion(): bool
    {
        return $this->estado === self::ESTADO_PENDIENTE_REUBICACION;
    }

    /** El cliente todavía puede elegir otra salida o el reembolso: está pendiente y no venció el plazo. */
    public function admiteReubicacion(): bool
    {
        return $this->estaPendienteDeReubicacion() && $this->temporizadorVigente();
    }

    /**
     * CU 11 (corrección 9): la salida se canceló pero hay alternativa. La reserva no se cancela:
     * queda "Pendiente de reubicación" con el motivo de la cancelación de la salida y un plazo de
     * DIAS_PLAZO_REUBICACION días. El cupo y las camas ya se liberaron (no ocupa lugar en ninguna salida).
     */
    public function marcarPendienteDeReubicacion(string $motivo): void
    {
        $this->update([
            'estado' => self::ESTADO_PENDIENTE_REUBICACION,
            'motivo_cancelacion' => trim($motivo),
            'fecha_hora_vencimiento' => now()->addDays(self::DIAS_PLAZO_REUBICACION),
        ]);
    }

    /**
     * Paquetes a los que se puede pasar la reserva: "Disponible", de otra salida "Programada" de la
     * misma excursión que sea reservable (a más de 48 hs, RN-01 del CU 9), con lugares (cupo y camas)
     * para todos sus participantes y en la que los participantes cumplen la edad (RN-02 del CU 14).
     * Ordenados por fecha de la salida y precio del paquete.
     */
    public function alternativasDeReubicacion(): Collection
    {
        $salidaActual = $this->getSalidaProgramada();
        $cantidad = $this->participantes()->count();

        return Paquete::where('estado', Paquete::ESTADO_DISPONIBLE)
            ->whereHas('salidaProgramada', fn ($consulta) => $consulta
                ->where('excursion_id', $salidaActual->excursion_id)
                ->where('estado', SalidaProgramada::ESTADO_PROGRAMADA)
                ->whereKeyNot($salidaActual->id))
            ->with(['salidaProgramada.excursion', 'refugio.convenios', 'servicios'])
            ->get()
            ->filter(fn (Paquete $paquete) => $paquete->salidaProgramada->esReservable()
                && $paquete->getDisponibilidad()['lugares_disponibles'] >= $cantidad
                && $this->participantesAptosPara($paquete->salidaProgramada))
            ->sortBy([
                fn (Paquete $a, Paquete $b) => $a->salidaProgramada->fecha_inicio->format('Y-m-d').$a->salidaProgramada->hora_de_salida->format('H:i')
                    <=> $b->salidaProgramada->fecha_inicio->format('Y-m-d').$b->salidaProgramada->hora_de_salida->format('H:i'),
                fn (Paquete $a, Paquete $b) => (float) $a->precio_calculado <=> (float) $b->precio_calculado,
            ])
            ->values();
    }

    public function tieneAlternativasDeReubicacion(): bool
    {
        return $this->alternativasDeReubicacion()->isNotEmpty();
    }

    /**
     * RN-02 del CU 14 para otra salida (sin lanzar excepciones): al menos un participante mayor de
     * edad y, si la excursión no acepta menores, todos. La edad se toma a la fecha de inicio.
     */
    private function participantesAptosPara(SalidaProgramada $salida): bool
    {
        $participantes = $this->participantes;
        $menores = $participantes->reject(
            fn (Participante $participante) => $participante->esMayorDeEdadAl($salida->fecha_inicio));

        if (! $salida->getExcursion()->acepta_menores && $menores->isNotEmpty()) {
            return false;
        }

        return $menores->count() < $participantes->count();
    }

    /**
     * El cliente elige un paquete de otra salida. La reserva pasa al paquete nuevo con los mismos
     * participantes y vuelve a "Pendiente" (o "Confirmada" si cumple todo):
     *  - Retiene el cupo y las camas en la nueva salida (en la cancelada ya se liberaron).
     *  - El equipamiento alquilado se vuelve a reservar si hay stock en las nuevas fechas; lo que no
     *    alcanza se quita y su importe se descuenta.
     *  - Los certificados "Válido" que no cubren las nuevas fechas quedan inválidos (RN-01 del CU 19)
     *    y el requisito médico vuelve a "Pendiente".
     *  - Importe nuevo menos lo abonado: si falta, queda "Pendiente de pago total" con 24 horas para
     *    pagar la diferencia (CU 22 y RF-17); si sobra, se informa el reintegro (no se procesa).
     * Se llama dentro de una transacción, con la salida y los convenios del refugio bloqueados.
     */
    public function reubicarEn(Paquete $paquete): array
    {
        $salida = $paquete->salidaProgramada;
        $cantidad = $this->participantes()->count();
        $precioAnterior = (float) $this->paquete->precio_calculado;
        $importeAnterior = (float) $this->importe_total;
        $abonado = $this->totalAbonado();

        // Equipamiento: se libera lo alquilado y se vuelve a reservar para el nuevo período
        $alquilados = $this->equipos_alquilados()->get();
        $this->quitarEquipamientos();
        [$fechaInicio, $fechaFin] = $salida->getFechas();
        $equiposQuitados = [];

        foreach ($alquilados as $alquilado) {
            $equipamiento = Equipamiento::lockForUpdate()->findOrFail($alquilado->id);
            $pedido = (int) $alquilado->pivot->cantidad;
            $reservado = min($pedido, $equipamiento->stockDisponible($fechaInicio, $fechaFin));

            if ($reservado > 0) {
                $this->agregarEquipamiento($equipamiento, $reservado);
            }
            if ($reservado < $pedido) {
                $equiposQuitados[] = [
                    'nombre' => $equipamiento->nombre,
                    'cantidad' => $pedido - $reservado,
                    'importe' => round((float) $equipamiento->precio_alquiler * ($pedido - $reservado), 2),
                ];
            }
        }

        // Cupo y camas en la nueva salida
        $salida->retenerCupo($cantidad);
        $paquete->refugio?->retenerCamas($salida->fecha_inicio, $salida->fecha_fin, $cantidad);

        $this->paquete_id = $paquete->id;
        $this->setRelation('paquete', $paquete);

        $certificadosInvalidados = $this->invalidarCertificadosQueNoCubren($salida);

        $importeNuevo = $this->calcularImporteTotal();
        $saldo = round($importeNuevo - $abonado, 2);

        $this->update([
            'paquete_id' => $paquete->id,
            'importe_total' => $importeNuevo,
            'estado' => self::ESTADO_PENDIENTE,
            'situacion_de_pago' => $saldo > 0 ? self::PAGO_PENDIENTE_DE_PAGO_TOTAL : self::PAGO_COMPLETO,
            // Con diferencia a pagar, 24 horas como el saldo de la seña (CU 14, 19.1)
            'fecha_hora_vencimiento' => $saldo > 0 ? now()->addMinutes(self::MINUTOS_PAGO_TOTAL) : null,
            'motivo_cancelacion' => null,
            'fecha_hora_aviso_verificacion_en_salida' => null,
        ]);

        $confirmada = $this->confirmarSiCorresponde();

        return [
            'salida' => $salida,
            'paquete' => $paquete,
            'diferencia_por_participante' => round((float) $paquete->precio_calculado - $precioAnterior, 2),
            'importe_anterior' => $importeAnterior,
            'importe_nuevo' => $importeNuevo,
            'saldo' => max(0, $saldo),
            'reintegro' => max(0, -$saldo),
            'equipos_quitados' => $equiposQuitados,
            'certificados_invalidados' => $certificadosInvalidados,
            'confirmada' => $confirmada,
            'estado' => $this->estado,
        ];
    }

    /**
     * Certificados "Válido" de los participantes que no cubren la nueva salida (RN-01 del CU 19):
     * pasan a "Inválido" y el requisito médico vuelve a "Pendiente" (como en la reprogramación del CU 10).
     */
    private function invalidarCertificadosQueNoCubren(SalidaProgramada $salida): Collection
    {
        $certificados = CertificadoMedico::where('estado', CertificadoMedico::ESTADO_VALIDO)
            ->whereHas('participante', fn ($consulta) => $consulta->where('reserva_id', $this->id))
            ->with('participante')
            ->get()
            ->reject(fn (CertificadoMedico $certificado) => $certificado->fecha_de_vencimiento
                && $certificado->cubrePeriodo($salida));

        $certificados->each(function (CertificadoMedico $certificado) {
            $certificado->setEstado(CertificadoMedico::ESTADO_INVALIDO, self::MOTIVO_CERTIFICADO_NO_CUBRE_REUBICACION);
            $certificado->participante->setRequisitoMedico(Participante::REQUISITO_PENDIENTE);
        });

        return $certificados->values();
    }

    /**
     * Texto que se le informa al cliente al reubicarse (en pantalla y por correo): la nueva salida,
     * la diferencia de precio, el equipamiento quitado, los certificados a recargar y qué le queda por hacer.
     */
    public static function detalleDeReubicacion(array $resultado): array
    {
        $usd = fn (float $monto) => 'USD '.number_format($monto, 2, ',', '.');
        $salida = $resultado['salida'];

        $lineas = ['Tu reserva pasó a la salida del '.$salida->fecha_inicio->format('d/m/Y')
            .($salida->fecha_fin->ne($salida->fecha_inicio) ? ' al '.$salida->fecha_fin->format('d/m/Y') : '')
            .', con salida a las '.$salida->hora_de_salida->format('H:i').' hs, paquete “'.$resultado['paquete']->nombre.'”.'];

        $diferencia = $resultado['diferencia_por_participante'];
        if ($diferencia > 0) {
            $lineas[] = "El paquete nuevo cuesta {$usd($diferencia)} más por participante.";
        } elseif ($diferencia < 0) {
            $lineas[] = "El paquete nuevo cuesta {$usd(-$diferencia)} menos por participante.";
        }

        foreach ($resultado['equipos_quitados'] as $equipo) {
            $lineas[] = "No hay stock de {$equipo['nombre']} (x{$equipo['cantidad']}) para las nuevas fechas: "
                ."se quitó de la reserva y su importe ({$usd($equipo['importe'])}) se descuenta del total.";
        }

        foreach ($resultado['certificados_invalidados'] as $certificado) {
            $participante = $certificado->participante;
            $lineas[] = "El certificado médico de {$participante->nombre} {$participante->apellido} no cubre las nuevas fechas: "
                .'cargá uno nuevo desde Mis reservas.';
        }

        if ($resultado['saldo'] > 0) {
            $lineas[] = "Tenés que abonar {$usd($resultado['saldo'])} dentro de las 24 horas desde Mis reservas; "
                .'si no, la reserva se cancela.';
        } elseif ($resultado['reintegro'] > 0) {
            $lineas[] = "Te corresponde el reintegro de {$usd($resultado['reintegro'])}: gestionalo directamente ante la empresa.";
        } else {
            $lineas[] = 'No hay diferencia de importe a pagar ni a reintegrar.';
        }

        $lineas[] = $resultado['confirmada'] || $resultado['estado'] === self::ESTADO_CONFIRMADA
            ? 'La reserva quedó confirmada.'
            : 'La reserva quedó pendiente hasta completar el pago y los requisitos médicos.';

        return $lineas;
    }

    /**
     * El cliente prefiere el reembolso: la reserva pasa a "Cancelada" y conserva el motivo de la
     * cancelación de la salida. Corresponde el reembolso del 100% (RN-04 del CU 11), que no se procesa.
     * El cupo y las camas ya se habían liberado al cancelarse la salida.
     */
    public function elegirReembolso(): void
    {
        $this->cancelar(rtrim((string) $this->motivo_cancelacion, '. ').'. Elegiste el reembolso en lugar de cambiar de salida.');
    }

    /** Reservas "Pendiente de reubicación" cuyo plazo para elegir ya venció. */
    public static function reubicacionesVencidas(): Collection
    {
        return self::query()
            ->where('estado', self::ESTADO_PENDIENTE_REUBICACION)
            ->where('fecha_hora_vencimiento', '<=', now())
            ->get();
    }

    /** Pasó el plazo sin que el cliente eligiera: se cancela con reembolso del 100% (no se procesa). */
    public function cancelarPorReubicacionVencida(): void
    {
        $this->cancelar('Cancelación automática: no elegiste otra salida dentro de los '.self::DIAS_PLAZO_REUBICACION
            .' días posteriores a la cancelación de la salida. Motivo de la cancelación de la salida: '.$this->motivo_cancelacion);
    }

    // ========== CU 27 - GENERAR REPORTE PERIÓDICO ==========

    /** Reservas realizadas (CU 27, RN-01). */
    public function scopeRealizadas(Builder $query): Builder
    {
        return $query->where('estado', self::ESTADO_REALIZADA);
    }

    /**
     * DS CU 27 paso 2: listarRealizadas(fechaInicio, fechaFin).
     * RN-01: reservas "Realizada" cuya Salida Programada tiene fecha de fin dentro del período.
     */
    public static function listarRealizadas(Carbon|string $fechaInicio, Carbon|string $fechaFin): Collection
    {
        $inicio = Carbon::parse($fechaInicio)->toDateString();
        $fin = Carbon::parse($fechaFin)->toDateString();

        return self::query()
            ->realizadas()
            ->whereHas('paquete.salidaProgramada', fn (Builder $consulta) => $consulta
                ->whereDate('fecha_fin', '>=', $inicio)
                ->whereDate('fecha_fin', '<=', $fin))
            ->with(['cliente', 'paquete.salidaProgramada.excursion', 'participantes', 'conformidad'])
            ->get();
    }

    /** DS CU 27 paso 5: getCliente(). */
    public function getCliente(): Cliente
    {
        return $this->cliente;
    }

    /** DS CU 27 pasos 8 y 13: getExcursion() (Reserva -> Paquete -> SalidaProgramada -> Excursion). */
    public function getExcursion(): Excursion
    {
        return $this->getSalidaProgramada()->getExcursion();
    }

    /** DS CU 27 paso 10: getCantidadParticipantes(). */
    public function getCantidadParticipantes(): int
    {
        return $this->participantes->count();
    }

    /** DS CU 27 paso 15: getConformidad(). Null si el cliente no registró su conformidad (CU 20). */
    public function getConformidad(): ?Conformidad
    {
        return $this->conformidad;
    }
}
