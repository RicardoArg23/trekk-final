<?php

namespace Tests\Feature;

use App\Models\CertificadoMedico;
use App\Models\Cliente;
use App\Models\Convenio;
use App\Models\Equipamiento;
use App\Models\Excursion;
use App\Models\Pago;
use App\Models\Paquete;
use App\Models\Participante;
use App\Models\Refugio;
use App\Models\Reserva;
use App\Models\SalidaProgramada;
use App\Models\User;
use App\Notifications\ReservaCancelada;
use App\Notifications\ReservaReubicada;
use App\Notifications\ReubicacionPendiente;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Pruebas de la corrección 9: al cancelar una salida (CU 11), ofrecer al cliente pasarse a otra
 * salida de la misma excursión ("Pendiente de reubicación") o el reembolso.
 * Correr con: php artisan test --filter=ReubicarReservaTest
 */
class ReubicarReservaTest extends TestCase
{
    use RefreshDatabase;

    private const MOTIVO = 'Crecida del río en el sendero';

    private User $administrativo;
    private Excursion $excursion;
    private SalidaProgramada $salida;       // la que se cancela: 10 y 11/11, paquete de USD 100
    private Paquete $paquete;
    private SalidaProgramada $alternativa;  // 20 y 21/11: paquetes de USD 130 y de USD 100
    private Paquete $masCaro;
    private Paquete $mismoPrecio;
    private SalidaProgramada $otraAlternativa; // 25 y 26/11: paquete con refugio de USD 80
    private Paquete $masBarato;
    private Convenio $convenio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo('2026-10-20 10:00:00');
        Notification::fake();
        $this->administrativo = User::factory()->create(['rol' => 'admin']);

        $this->excursion = Excursion::factory()->create([
            'estado' => 'ACTIVA', 'duracion' => 2, 'acepta_menores' => true, 'requiere_certificado_medico' => false,
        ]);

        $this->salida = $this->salida('2026-11-10');
        $this->paquete = $this->paquete($this->salida, 'Original', 100);

        $this->alternativa = $this->salida('2026-11-20');
        $this->masCaro = $this->paquete($this->alternativa, 'Más caro', 130);
        $this->mismoPrecio = $this->paquete($this->alternativa, 'Mismo precio', 100);

        $this->otraAlternativa = $this->salida('2026-11-25');
        $refugio = Refugio::factory()->create();
        $this->convenio = Convenio::create([
            'refugio_id' => $refugio->id,
            'nombre_convenio' => 'Temporada',
            'fecha_inicio' => '2026-11-01',
            'fecha_fin' => '2026-11-30',
            'camas_totales' => 10,
            'camas_disponibles' => 10,
            'precio_cama' => 10,
        ]);
        $this->masBarato = $this->paquete($this->otraAlternativa, 'Más barato', 80, $refugio);
    }

    // ---------- Ayudas ----------

    private function salida(string $inicio, int $cupo = 10, ?Excursion $excursion = null): SalidaProgramada
    {
        return SalidaProgramada::factory()->create([
            'excursion_id' => ($excursion ?? $this->excursion)->id,
            'fecha_inicio' => $inicio,
            'fecha_fin' => date('Y-m-d', strtotime($inicio . ' +1 day')),
            'hora_de_salida' => '08:00:00',
            'cupo_maximo' => $cupo,
            'cupo_disponible' => $cupo,
            'estado' => 'PROGRAMADA',
        ]);
    }

    private function paquete(SalidaProgramada $salida, string $nombre, float $precio, ?Refugio $refugio = null): Paquete
    {
        return Paquete::factory()->create([
            'salida_programada_id' => $salida->id,
            'refugio_id' => $refugio?->id,
            'nombre' => $nombre,
            'precio_calculado' => $precio,
            'estado' => 'DISPONIBLE',
        ]);
    }

    /** Reserva en la salida que se cancela, con sus participantes, el pago y el cupo retenido. */
    private function reserva(int $participantes = 2, string $estado = 'CONFIRMADA', bool $soloSena = false): Reserva
    {
        $importe = 100 * $participantes;
        $reserva = Reserva::factory()->create([
            'cliente_id' => Cliente::factory()->create()->id,
            'paquete_id' => $this->paquete->id,
            'estado' => $estado,
            'cantidad_participantes' => $participantes,
            'importe_total' => $importe,
            'situacion_de_pago' => $soloSena ? 'PENDIENTE_DE_PAGO_TOTAL' : 'PAGO_COMPLETO',
            'fecha_hora_vencimiento' => $soloSena ? now()->addDay() : null,
        ]);

        for ($i = 1; $i <= $participantes; $i++) {
            $reserva->participantes()->create([
                'dni' => $reserva->id . '00' . $i,
                'nombre' => 'Nombre ' . $i,
                'apellido' => 'Apellido ' . $i,
                'fecha_nacimiento' => '1990-01-01',
                'estado_requisito_medico' => 'NO_REQUERIDO',
            ]);
        }

        $reserva->pagos()->create([
            'monto' => $soloSena ? $importe / 2 : $importe,
            'moneda' => 'USD',
            'medio_pago' => 'Tarjeta de crédito',
            'tipo_pago' => $soloSena ? Pago::TIPO_SENA : Pago::TIPO_TOTAL,
            'fecha_hora_pago' => now(),
            'resultado_transaccion' => Pago::RESULTADO_APROBADA,
        ]);

        $this->salida->decrement('cupo_disponible', $participantes);

        return $reserva;
    }

    private function cancelarSalida()
    {
        return $this->actingAs($this->administrativo)
            ->post(route('salidas.cancelar', $this->salida), ['motivo' => self::MOTIVO]);
    }

    private function reubicar(Reserva $reserva, Paquete $paquete)
    {
        return $this->actingAs($reserva->cliente->user)
            ->postJson(route('reservas.reubicar.confirmar', $reserva), ['paquete_id' => $paquete->id]);
    }

    // ---------- Al cancelar la salida (CU 11) ----------

    public function test_con_alternativa_la_reserva_queda_pendiente_de_reubicacion(): void
    {
        $reserva = $this->reserva();

        $this->cancelarSalida()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('exito', 'La Salida Programada fue cancelada correctamente. Se notificó a 1 cliente: '
                . '1 reserva quedó pendiente de reubicación y 0 reservas se cancelaron.');

        $reserva->refresh();
        $this->assertSame(Reserva::ESTADO_PENDIENTE_REUBICACION, $reserva->estado);
        $this->assertSame(self::MOTIVO, $reserva->motivo_cancelacion);
        $this->assertEquals(now()->addDays(3), $reserva->fecha_hora_vencimiento);
        // Sigue con su paquete y su pago, sin cambios hasta que el cliente elija
        $this->assertSame($this->paquete->id, $reserva->paquete_id);
        $this->assertSame(Reserva::PAGO_COMPLETO, $reserva->situacion_de_pago);

        Notification::assertSentTo($reserva->cliente->user, ReubicacionPendiente::class,
            fn (ReubicacionPendiente $aviso) => $aviso->motivo === self::MOTIVO && $aviso->vencimiento === '23/10/2026 10:00');
        Notification::assertNotSentTo($reserva->cliente->user, ReservaCancelada::class);
    }

    public function test_el_mail_informa_el_motivo_y_el_plazo(): void
    {
        $reserva = $this->reserva();
        $this->cancelarSalida();

        Notification::assertSentTo($reserva->cliente->user, ReubicacionPendiente::class, function (ReubicacionPendiente $aviso) use ($reserva) {
            $texto = implode(' ', $aviso->toMail($reserva->cliente->user)->introLines);

            return str_contains($texto, 'Motivo: ' . self::MOTIVO)
                && str_contains($texto, 'Tenés 3 días, hasta el 23/10/2026 10:00 hs')
                && str_contains($texto, 'reembolso del 100%');
        });
    }

    public function test_sin_alternativa_se_cancela_con_reembolso_como_antes(): void
    {
        $this->alternativa->cancelar('Otra cancelación');
        $this->otraAlternativa->cancelar('Otra cancelación');
        $reserva = $this->reserva();

        $this->cancelarSalida()
            ->assertSessionHas('exito', 'La Salida Programada fue cancelada correctamente. Se notificó a 1 cliente: '
                . '0 reservas quedaron pendientes de reubicación y 1 reserva se canceló.');

        $this->assertSame(Reserva::ESTADO_CANCELADA, $reserva->fresh()->estado);
        Notification::assertSentTo($reserva->cliente->user, ReservaCancelada::class,
            fn (ReservaCancelada $aviso) => $aviso->origen === ReservaCancelada::ORIGEN_SALIDA);
        Notification::assertNotSentTo($reserva->cliente->user, ReubicacionPendiente::class);
    }

    public function test_no_cuentan_salidas_sin_lugar_para_todos_ni_a_menos_de_48_horas_ni_de_otra_excursion(): void
    {
        // Sin lugar para los 3 participantes
        $this->alternativa->update(['cupo_disponible' => 2]);
        // Con cupo pero sin camas en el refugio
        $this->convenio->update(['camas_disponibles' => 2]);
        // A menos de 48 horas
        $this->paquete($this->salida('2026-10-21'), 'Mañana', 100);
        // De otra excursión
        $otra = Excursion::factory()->create(['estado' => 'ACTIVA', 'duracion' => 2]);
        $this->paquete($this->salida('2026-11-15', 10, $otra), 'Otra excursión', 100);
        // Paquete cancelado
        $this->paquete($this->salida('2026-11-18'), 'Cancelado', 100)->update(['estado' => 'CANCELADO']);

        $reserva = $this->reserva(3);
        $this->cancelarSalida();

        $this->assertSame(Reserva::ESTADO_CANCELADA, $reserva->fresh()->estado);
    }

    public function test_el_mensaje_cuenta_las_reubicables_y_las_canceladas(): void
    {
        $this->alternativa->update(['cupo_disponible' => 2]);
        $this->convenio->update(['camas_disponibles' => 0]);
        $entra = $this->reserva(2);
        $noEntra = $this->reserva(3);
        $sinPagar = Reserva::factory()->create([
            'cliente_id' => Cliente::factory()->create()->id,
            'paquete_id' => $this->paquete->id,
            'estado' => 'EN_CURSO',
            'cantidad_participantes' => 1,
        ]);

        $this->cancelarSalida()
            ->assertSessionHas('exito', 'La Salida Programada fue cancelada correctamente. Se notificó a 3 clientes: '
                . '1 reserva quedó pendiente de reubicación y 2 reservas se cancelaron.');

        $this->assertSame(Reserva::ESTADO_PENDIENTE_REUBICACION, $entra->fresh()->estado);
        $this->assertSame(Reserva::ESTADO_CANCELADA, $noEntra->fresh()->estado);
        // Una reserva "En curso" todavía no se registró: se cancela aunque haya alternativa
        $this->assertSame(Reserva::ESTADO_CANCELADA, $sinPagar->fresh()->estado);
    }

    public function test_pendiente_de_reubicacion_no_ocupa_cupo_ni_cuenta_como_activa(): void
    {
        $reserva = $this->reserva(2);
        $this->cancelarSalida();

        // Liberó el cupo de la salida cancelada y no retiene nada en las alternativas
        $this->assertSame(10, $this->salida->fresh()->cupo_disponible);
        $this->assertSame(10, $this->alternativa->fresh()->cupo_disponible);
        $this->assertSame(0, $this->alternativa->fresh()->cantidadParticipantesActivos());
        $this->assertSame(0, $this->paquete->fresh()->cantidadReservasActivas());
        $this->assertTrue($this->salida->fresh()->reservasActivas()->isEmpty());
        // Ni en la nómina (CU 21)
        $this->assertTrue(Participante::listarDeSalida($this->salida->fresh())->isEmpty());

        // Aparece en el listado (CU 15) con su estado y el plazo
        $this->actingAs($this->administrativo)->get(route('reservas.listar'))
            ->assertInertia(fn ($pagina) => $pagina
                ->where('reservas.0.id', $reserva->id)
                ->where('reservas.0.estado', 'PENDIENTE_REUBICACION')
                ->where('reservas.0.se_puede_cancelar', false)
                ->where('reservas.0.se_puede_pagar', false));
        $this->actingAs($reserva->cliente->user)->get(route('reservas.listar'))
            ->assertInertia(fn ($pagina) => $pagina
                ->where('reservas.0.se_puede_reubicar', true)
                ->where('reservas.0.vencimiento_reubicacion', '2026-10-23 10:00'));
    }

    // ---------- Alternativas ----------

    public function test_muestra_las_salidas_alternativas_con_la_diferencia_estimada(): void
    {
        $reserva = $this->reserva(2);
        $this->cancelarSalida();

        $this->actingAs($reserva->cliente->user)
            ->getJson(route('reservas.reubicar', $reserva))
            ->assertOk()
            ->assertJsonPath('reserva.abonado', 200)
            ->assertJsonPath('reserva.motivo', self::MOTIVO)
            ->assertJsonPath('reserva.vencimiento', '2026-10-23 10:00')
            ->assertJsonCount(2, 'alternativas')
            ->assertJsonPath('alternativas.0.salida.fecha_inicio', '2026-11-20')
            ->assertJsonPath('alternativas.0.paquetes.0.nombre', 'Mismo precio')
            ->assertJsonPath('alternativas.0.paquetes.0.a_pagar', 0)
            ->assertJsonPath('alternativas.0.paquetes.0.a_reintegrar', 0)
            ->assertJsonPath('alternativas.0.paquetes.1.nombre', 'Más caro')
            ->assertJsonPath('alternativas.0.paquetes.1.a_pagar', 60)
            ->assertJsonPath('alternativas.0.paquetes.1.diferencia_por_participante', 30)
            ->assertJsonPath('alternativas.1.paquetes.0.nombre', 'Más barato')
            ->assertJsonPath('alternativas.1.paquetes.0.a_reintegrar', 40)
            ->assertJsonPath('alternativas.1.paquetes.0.lugares_disponibles', 10);
    }

    // ---------- Al reubicar ----------

    public function test_mismo_precio_queda_confirmada_en_la_nueva_salida(): void
    {
        $reserva = $this->reserva(2);
        $this->cancelarSalida();

        $this->reubicar($reserva, $this->mismoPrecio)
            ->assertOk()
            ->assertJsonPath('estado', 'CONFIRMADA')
            ->assertJsonFragment(['mensaje' => 'Tu reserva pasó a la salida del 20/11/2026 al 21/11/2026, con salida a las 08:00 hs, '
                . 'paquete “Mismo precio”. No hay diferencia de importe a pagar ni a reintegrar. La reserva quedó confirmada.']);

        $reserva->refresh();
        $this->assertSame($this->mismoPrecio->id, $reserva->paquete_id);
        $this->assertSame(Reserva::ESTADO_CONFIRMADA, $reserva->estado);
        $this->assertSame(Reserva::PAGO_COMPLETO, $reserva->situacion_de_pago);
        $this->assertNull($reserva->motivo_cancelacion);
        $this->assertNull($reserva->fecha_hora_vencimiento);
        $this->assertSame(2, $reserva->participantes()->count());
        // Retiene el cupo en la nueva salida y aparece en su nómina
        $this->assertSame(8, $this->alternativa->fresh()->cupo_disponible);
        $this->assertCount(2, Participante::listarDeSalida($this->alternativa->fresh()));

        Notification::assertSentTo($reserva->cliente->user, ReservaReubicada::class,
            fn (ReservaReubicada $aviso) => str_contains(implode(' ', $aviso->detalle), 'paquete “Mismo precio”'));
    }

    public function test_mas_caro_queda_pendiente_con_la_diferencia_a_pagar_en_24_horas(): void
    {
        $reserva = $this->reserva(2);
        $this->cancelarSalida();

        $this->reubicar($reserva, $this->masCaro)
            ->assertOk()
            ->assertJsonPath('estado', 'PENDIENTE')
            ->assertJsonPath('detalle.1', 'El paquete nuevo cuesta USD 30,00 más por participante.')
            ->assertJsonPath('detalle.2', 'Tenés que abonar USD 60,00 dentro de las 24 horas desde Mis reservas; si no, la reserva se cancela.');

        $reserva->refresh();
        $this->assertSame(Reserva::ESTADO_PENDIENTE, $reserva->estado);
        $this->assertSame(Reserva::PAGO_PENDIENTE_DE_PAGO_TOTAL, $reserva->situacion_de_pago);
        $this->assertEquals(260, $reserva->importe_total);
        $this->assertEquals(now()->addDay(), $reserva->fecha_hora_vencimiento);
        $this->assertTrue($reserva->admitePago());

        // Paga la diferencia con el CU 22: queda confirmada
        $this->actingAs($reserva->cliente->user)
            ->getJson(route('reservas.pago', $reserva))
            ->assertJsonPath('importe_pendiente', 60)
            ->assertJsonPath('importe_sena', null);
        $this->actingAs($reserva->cliente->user)
            ->postJson(route('reservas.pago.confirmar', $reserva), ['medio_pago' => 'Mercado Pago', 'moneda' => 'USD'])
            ->assertOk()
            ->assertJsonPath('situacion_de_pago', 'PAGO_COMPLETO')
            ->assertJsonPath('estado', 'CONFIRMADA');
        $this->assertDatabaseHas('pagos', ['reserva_id' => $reserva->id, 'monto' => 60, 'tipo_pago' => Pago::TIPO_SALDO_RESTANTE]);
    }

    public function test_si_no_paga_la_diferencia_en_24_horas_se_cancela_rf17(): void
    {
        $reserva = $this->reserva(2);
        $this->cancelarSalida();
        $this->reubicar($reserva, $this->masCaro)->assertOk();

        $this->travel(24)->hours();
        $this->travel(1)->minutes();
        $this->artisan('reservas:cancelar-vencidas')->assertSuccessful();

        $reserva->refresh();
        $this->assertSame(Reserva::ESTADO_CANCELADA, $reserva->estado);
        $this->assertSame(Reserva::MOTIVO_SALDO_NO_ABONADO, $reserva->motivo_cancelacion);
        // Liberó el cupo de la nueva salida
        $this->assertSame(10, $this->alternativa->fresh()->cupo_disponible);
    }

    public function test_mas_barato_informa_el_reintegro_y_retiene_las_camas(): void
    {
        $reserva = $this->reserva(2);
        $this->cancelarSalida();

        $this->reubicar($reserva, $this->masBarato)
            ->assertOk()
            ->assertJsonPath('estado', 'CONFIRMADA')
            ->assertJsonPath('detalle.1', 'El paquete nuevo cuesta USD 20,00 menos por participante.')
            ->assertJsonPath('detalle.2', 'Te corresponde el reintegro de USD 40,00: gestionalo directamente ante la empresa.');

        $reserva->refresh();
        $this->assertEquals(160, $reserva->importe_total);
        $this->assertSame(Reserva::PAGO_COMPLETO, $reserva->situacion_de_pago);
        $this->assertSame(8, $this->otraAlternativa->fresh()->cupo_disponible);
        $this->assertSame(8, $this->convenio->fresh()->camas_disponibles);

        Notification::assertSentTo($reserva->cliente->user, ReservaReubicada::class,
            fn (ReservaReubicada $aviso) => in_array('Te corresponde el reintegro de USD 40,00: gestionalo directamente ante la empresa.', $aviso->detalle));
    }

    public function test_con_solo_la_sena_pagada_el_saldo_se_recalcula_con_el_paquete_nuevo(): void
    {
        // Importe 200, seña 100 pagada
        $reserva = $this->reserva(2, 'PENDIENTE', soloSena: true);
        $this->cancelarSalida();

        // Paquete nuevo: 160. Falta pagar 60.
        $this->reubicar($reserva, $this->masBarato)->assertOk()->assertJsonPath('estado', 'PENDIENTE');

        $reserva->refresh();
        $this->assertSame(Reserva::PAGO_PENDIENTE_DE_PAGO_TOTAL, $reserva->situacion_de_pago);
        $this->assertEquals(60, $reserva->calcularImportePendiente());
        $this->assertEquals(now()->addDay(), $reserva->fecha_hora_vencimiento);
    }

    public function test_el_equipamiento_se_vuelve_a_reservar_y_lo_que_no_tiene_stock_se_quita(): void
    {
        $bastones = Equipamiento::factory()->create(['nombre' => 'Bastones', 'stock' => 5, 'precio_alquiler' => 10]);
        $linterna = Equipamiento::factory()->create(['nombre' => 'Linterna', 'stock' => 5, 'precio_alquiler' => 4]);
        // Otra salida superpuesta con la alternativa se lleva 4 bastones: queda 1 libre
        $this->salida('2026-11-21')->equipoPrestado()->attach($bastones->id, ['cantidad' => 4]);

        $reserva = $this->reserva(2);
        $reserva->equipos_alquilados()->attach([$bastones->id => ['cantidad' => 2], $linterna->id => ['cantidad' => 2]]);
        $reserva->update(['importe_total' => 228]); // 200 + 2 x 10 + 2 x 4
        $reserva->pagos()->update(['monto' => 228]);
        $this->cancelarSalida();

        $this->reubicar($reserva, $this->mismoPrecio)
            ->assertOk()
            ->assertJsonPath('detalle.1', 'No hay stock de Bastones (x1) para las nuevas fechas: se quitó de la reserva y su importe (USD 10,00) se descuenta del total.')
            ->assertJsonPath('detalle.2', 'Te corresponde el reintegro de USD 10,00: gestionalo directamente ante la empresa.');

        $alquilados = $reserva->fresh()->equipos_alquilados()->pluck('equipos_alquilados.cantidad', 'equipamientos.id');
        $this->assertEquals([$bastones->id => 1, $linterna->id => 2], $alquilados->all());
        $this->assertEquals(218, $reserva->fresh()->importe_total);
        // Lo reservado cuenta en el stock de la nueva salida
        $this->assertSame(0, $bastones->stockDisponible('2026-11-20', '2026-11-21'));
        $this->assertSame(3, $linterna->stockDisponible('2026-11-20', '2026-11-21'));
    }

    public function test_los_certificados_que_no_cubren_las_nuevas_fechas_quedan_invalidos(): void
    {
        $this->excursion->update(['requiere_certificado_medico' => true]);
        // Salida del 13 al 14/11
        $cercana = $this->paquete($this->salida('2026-11-13'), 'Cercana', 100);
        $reserva = $this->reserva(2);
        [$cubre, $noCubre] = $reserva->participantes()->orderBy('id')->get()->all();
        foreach ([[$cubre, '2026-10-19'], [$noCubre, '2026-10-12']] as [$participante, $emision]) {
            $participante->update(['estado_requisito_medico' => 'CUMPLIDO']);
            $participante->certificadoMedico()->create([
                'archivo' => 'certificados/x.pdf',
                'estado' => CertificadoMedico::ESTADO_VALIDO,
                'fecha_de_carga' => now(),
                'fecha_emision' => $emision,
                // Emitido el 12/10 vence el 11/11: cubre la salida original, no la del 13/11.
                // Emitido el 19/10 vence el 18/11: cubre las dos.
                'fecha_de_vencimiento' => date('Y-m-d', strtotime($emision . ' +30 days')),
            ]);
        }
        $this->cancelarSalida();

        $this->reubicar($reserva, $cercana)
            ->assertOk()
            ->assertJsonPath('estado', 'PENDIENTE')
            ->assertJsonPath('detalle.1', 'El certificado médico de Nombre 2 Apellido 2 no cubre las nuevas fechas: cargá uno nuevo desde Mis reservas.');

        $this->assertSame(CertificadoMedico::ESTADO_VALIDO, $cubre->certificadoMedico->fresh()->estado);
        $this->assertSame('CUMPLIDO', $cubre->fresh()->estado_requisito_medico);
        $certificado = $noCubre->certificadoMedico->fresh();
        $this->assertSame(CertificadoMedico::ESTADO_INVALIDO, $certificado->estado);
        $this->assertSame(Reserva::MOTIVO_CERTIFICADO_NO_CUBRE_REUBICACION, $certificado->motivo_de_invalidez);
        $this->assertSame('PENDIENTE', $noCubre->fresh()->estado_requisito_medico);
        // Puede cargar un certificado nuevo (CU 17)
        $this->assertTrue($reserva->fresh()->admiteCargaDeCertificados());
    }

    public function test_si_el_paquete_ya_no_tiene_lugar_no_se_reubica(): void
    {
        $reserva = $this->reserva(2);
        $this->cancelarSalida();
        $this->alternativa->update(['cupo_disponible' => 1]);

        $this->reubicar($reserva, $this->masCaro)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['paquete_id' => 'El paquete elegido ya no tiene lugar para tu grupo o dejó de estar disponible. Elegí otro.']);

        $this->assertSame(Reserva::ESTADO_PENDIENTE_REUBICACION, $reserva->fresh()->estado);
        $this->assertSame($this->paquete->id, $reserva->fresh()->paquete_id);
    }

    public function test_no_se_puede_elegir_un_paquete_de_otra_excursion_ni_de_la_salida_cancelada(): void
    {
        $reserva = $this->reserva(2);
        $this->cancelarSalida();
        $otra = Excursion::factory()->create(['estado' => 'ACTIVA', 'duracion' => 2]);
        $deOtraExcursion = $this->paquete($this->salida('2026-11-15', 10, $otra), 'Otra', 100);

        $this->reubicar($reserva, $deOtraExcursion)->assertJsonValidationErrors('paquete_id');
        $this->reubicar($reserva, $this->paquete)->assertJsonValidationErrors('paquete_id');

        $this->assertSame(Reserva::ESTADO_PENDIENTE_REUBICACION, $reserva->fresh()->estado);
    }

    // ---------- Prefiero el reembolso ----------

    public function test_prefiero_el_reembolso_cancela_la_reserva_con_reembolso_del_100(): void
    {
        $reserva = $this->reserva(2);
        $this->cancelarSalida();

        $this->actingAs($reserva->cliente->user)
            ->postJson(route('reservas.reembolso', $reserva))
            ->assertOk()
            ->assertJsonPath('mensaje', 'La reserva fue cancelada. Te corresponde el reembolso del 100% de lo abonado (USD 200,00): gestionalo directamente ante la empresa.');

        $reserva->refresh();
        $this->assertSame(Reserva::ESTADO_CANCELADA, $reserva->estado);
        $this->assertSame(self::MOTIVO . '. Elegiste el reembolso en lugar de cambiar de salida.', $reserva->motivo_cancelacion);
        $this->assertSame(10, $this->alternativa->fresh()->cupo_disponible);
        Notification::assertSentTo($reserva->cliente->user, ReservaCancelada::class,
            fn (ReservaCancelada $aviso) => $aviso->origen === ReservaCancelada::ORIGEN_SALIDA);
    }

    // ---------- Plazo de 3 días ----------

    public function test_vencido_el_plazo_el_scheduler_la_cancela_con_reembolso(): void
    {
        $reserva = $this->reserva(2);
        $this->cancelarSalida();

        // Antes del plazo no la toca
        $this->travel(3)->days();
        $this->travel(-1)->minutes();
        $this->artisan('reservas:cancelar-reubicaciones-vencidas')->assertSuccessful();
        $this->assertSame(Reserva::ESTADO_PENDIENTE_REUBICACION, $reserva->fresh()->estado);

        $this->travel(2)->minutes();
        $this->artisan('reservas:cancelar-reubicaciones-vencidas')
            ->expectsOutput('Reservas pendientes de reubicación canceladas: 1.')
            ->assertSuccessful();

        $reserva->refresh();
        $this->assertSame(Reserva::ESTADO_CANCELADA, $reserva->estado);
        $this->assertStringStartsWith('Cancelación automática: no elegiste otra salida dentro de los 3 días', $reserva->motivo_cancelacion);
        $this->assertStringEndsWith(self::MOTIVO, $reserva->motivo_cancelacion);
        Notification::assertSentTo($reserva->cliente->user, ReservaCancelada::class, function (ReservaCancelada $aviso) use ($reserva) {
            return $aviso->origen === ReservaCancelada::ORIGEN_SALIDA
                && in_array('Te corresponde el reembolso del 100% de lo abonado: gestionalo directamente ante la empresa.',
                    $aviso->toMail($reserva->cliente->user)->introLines);
        });
    }

    public function test_vencido_el_plazo_ya_no_se_puede_elegir(): void
    {
        $reserva = $this->reserva(2);
        $this->cancelarSalida();
        $this->travel(3)->days();
        $this->travel(1)->minutes();

        $this->reubicar($reserva, $this->masCaro)->assertStatus(410);

        $this->assertSame(Reserva::ESTADO_CANCELADA, $reserva->fresh()->estado);
        $this->assertSame(10, $this->alternativa->fresh()->cupo_disponible);
    }

    // ---------- Permisos y precondiciones ----------

    public function test_solo_el_cliente_de_la_reserva_puede_reubicarla(): void
    {
        $reserva = $this->reserva(2);
        $this->cancelarSalida();
        $otroCliente = Cliente::factory()->create();

        foreach ([$otroCliente->user, $this->administrativo] as $usuario) {
            $this->actingAs($usuario)->getJson(route('reservas.reubicar', $reserva))->assertForbidden();
            $this->actingAs($usuario)
                ->postJson(route('reservas.reubicar.confirmar', $reserva), ['paquete_id' => $this->masCaro->id])
                ->assertForbidden();
            $this->actingAs($usuario)->postJson(route('reservas.reembolso', $reserva))->assertForbidden();
        }

        $this->assertSame(Reserva::ESTADO_PENDIENTE_REUBICACION, $reserva->fresh()->estado);
    }

    public function test_una_reserva_que_no_esta_pendiente_de_reubicacion_no_se_reubica(): void
    {
        $reserva = $this->reserva(2);

        $this->reubicar($reserva, $this->masCaro)->assertForbidden();
        $this->actingAs($reserva->cliente->user)->postJson(route('reservas.reembolso', $reserva))->assertForbidden();

        $this->assertSame(Reserva::ESTADO_CONFIRMADA, $reserva->fresh()->estado);
    }

    public function test_no_se_reubica_dos_veces(): void
    {
        $reserva = $this->reserva(2);
        $this->cancelarSalida();
        $this->reubicar($reserva, $this->mismoPrecio)->assertOk();

        $this->reubicar($reserva, $this->masCaro)->assertForbidden();

        $this->assertSame(8, $this->alternativa->fresh()->cupo_disponible);
    }

    public function test_no_se_da_de_baja_la_excursion_con_reservas_pendientes_de_reubicacion(): void
    {
        $this->reserva(2);
        $this->cancelarSalida();

        $this->actingAs($this->administrativo)
            ->patch(route('excursiones.baja', $this->excursion))
            ->assertSessionHas('error');

        $this->assertSame('ACTIVA', $this->excursion->fresh()->estado);
        $this->assertSame('PROGRAMADA', $this->alternativa->fresh()->estado);
    }
}
