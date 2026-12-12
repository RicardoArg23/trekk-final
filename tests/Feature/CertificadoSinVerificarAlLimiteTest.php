<?php

namespace Tests\Feature;

use App\Models\CertificadoMedico;
use App\Models\Cliente;
use App\Models\Excursion;
use App\Models\Paquete;
use App\Models\Participante;
use App\Models\Reserva;
use App\Models\SalidaProgramada;
use App\Models\User;
use App\Notifications\CertificadoAVerificarEnSalida;
use App\Notifications\CertificadoInvalido;
use App\Notifications\ReservaCancelada;
use App\Notifications\ReservaConfirmada;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Corrección 3: el cliente cargó el certificado a tiempo pero el Administrativo no llegó a
 * verificarlo antes del límite (12 horas antes de la salida). El cliente no se perjudica: la
 * reserva no se cancela, se le avisa una vez, el certificado se verifica en el punto de encuentro
 * hasta la fecha de fin y la reserva va en la nómina.
 * Correr con: php artisan test --filter=CertificadoSinVerificarAlLimiteTest
 */
class CertificadoSinVerificarAlLimiteTest extends TestCase
{
    use RefreshDatabase;

    private User $administrativo;
    private Cliente $cliente;
    private SalidaProgramada $salida;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite(); // las pruebas no necesitan el frontend compilado
        $this->travelTo('2026-12-10 10:00:00');
        Notification::fake();
        Storage::fake();

        $this->administrativo = User::factory()->create(['rol' => 'admin']);
        $this->cliente = Cliente::factory()->create(['nombre' => 'Juan']);
        // Sale en 10 horas (ya pasó el límite de verificación) y termina mañana
        $this->salida = SalidaProgramada::factory()->create([
            'excursion_id' => Excursion::factory()->create([
                'nombre' => 'Cerro Tronador',
                'requiere_certificado_medico' => true,
                'punto_de_encuentro' => 'Centro Cívico de Bariloche',
            ])->id,
            'fecha_inicio' => '2026-12-10',
            'hora_de_salida' => '20:00',
            'fecha_fin' => '2026-12-11',
            'cupo_maximo' => 10,
            'cupo_disponible' => 4,
            'estado' => SalidaProgramada::ESTADO_PROGRAMADA,
        ]);
    }

    /** La salida empieza dentro de esa cantidad de horas. */
    private function salidaDentroDe(int $horas): void
    {
        $inicio = now()->addHours($horas);
        $this->salida->update([
            'fecha_inicio' => $inicio->toDateString(),
            'hora_de_salida' => $inicio->format('H:i'),
            'fecha_fin' => $inicio->copy()->addDay()->toDateString(),
        ]);
    }

    /**
     * Reserva "Pendiente" con un participante por cada certificado indicado:
     * un estado de CertificadoMedico, 'SIN_CARGAR' o 'CUMPLIDO' (requisito ya cumplido).
     */
    private function reserva(array $certificados, string $pago = Reserva::PAGO_COMPLETO): Reserva
    {
        $reserva = Reserva::factory()->create([
            'cliente_id' => $this->cliente->id,
            'paquete_id' => Paquete::factory()->create(['salida_programada_id' => $this->salida->id])->id,
            'cantidad_participantes' => count($certificados),
            'estado' => Reserva::ESTADO_PENDIENTE,
            'situacion_de_pago' => $pago,
            'fecha_hora_vencimiento' => null,
            'motivo_cancelacion' => null,
        ]);

        foreach (array_values($certificados) as $i => $certificado) {
            $participante = $reserva->participantes()->create([
                'dni' => '3000000'.$i,
                'nombre' => ['Laura', 'Diego', 'Ana'][$i],
                'apellido' => 'Pérez',
                'fecha_nacimiento' => '1990-01-01',
                'estado_requisito_medico' => $certificado === 'CUMPLIDO'
                    ? Participante::REQUISITO_CUMPLIDO
                    : Participante::REQUISITO_PENDIENTE,
            ]);

            if (! in_array($certificado, ['SIN_CARGAR', 'CUMPLIDO'], true)) {
                Storage::put("certificados/{$participante->dni}.pdf", 'contenido');
                $participante->certificadoMedico()->create([
                    'archivo' => "certificados/{$participante->dni}.pdf",
                    'fecha_de_carga' => now()->subDays(3),
                    'estado' => $certificado,
                    'motivo_de_invalidez' => $certificado === CertificadoMedico::ESTADO_INVALIDO ? 'Ilegible' : null,
                ]);
            }
        }

        return $reserva;
    }

    private function correrRf17(): void
    {
        $this->artisan('reservas:cancelar-vencidas')->assertSuccessful();
    }

    private const POR_VERIFICAR = CertificadoMedico::ESTADO_PENDIENTE_DE_VERIFICACION;

    // ---------- RF-17: cancelación automática ----------

    public function test_rf17_no_cancela_si_el_unico_faltante_es_un_certificado_por_verificar(): void
    {
        $reserva = $this->reserva([self::POR_VERIFICAR, 'CUMPLIDO']);

        $this->correrRf17();

        $this->assertSame(Reserva::ESTADO_PENDIENTE, $reserva->fresh()->estado);
        $this->assertSame(4, $this->salida->fresh()->cupo_disponible);
        Notification::assertNotSentTo($this->cliente->user, ReservaCancelada::class);
    }

    public function test_rf17_cancela_si_a_algun_participante_le_falta_el_certificado(): void
    {
        // Uno por verificar, pero el otro nunca lo cargó
        $reserva = $this->reserva([self::POR_VERIFICAR, 'SIN_CARGAR']);

        $this->correrRf17();

        $reserva->refresh();
        $this->assertSame(Reserva::ESTADO_CANCELADA, $reserva->estado);
        $this->assertSame(Reserva::MOTIVO_REQUISITO_MEDICO_PENDIENTE, $reserva->motivo_cancelacion);
        $this->assertSame(6, $this->salida->fresh()->cupo_disponible);
        Notification::assertSentTo($this->cliente->user, ReservaCancelada::class);
        Notification::assertNotSentTo($this->cliente->user, CertificadoAVerificarEnSalida::class);
    }

    public function test_rf17_cancela_si_el_certificado_quedo_invalido_y_no_volvio_a_cargarlo(): void
    {
        $reserva = $this->reserva([CertificadoMedico::ESTADO_INVALIDO]);

        $this->correrRf17();

        $this->assertSame(Reserva::ESTADO_CANCELADA, $reserva->fresh()->estado);
    }

    // ---------- Aviso al cliente ----------

    public function test_al_llegar_el_limite_se_avisa_al_cliente_una_sola_vez(): void
    {
        $reserva = $this->reserva([self::POR_VERIFICAR]);

        $this->correrRf17();
        $this->correrRf17(); // el proceso corre cada minuto

        Notification::assertSentToTimes($this->cliente->user, CertificadoAVerificarEnSalida::class, 1);
        $this->assertNotNull($reserva->fresh()->fecha_hora_aviso_verificacion_en_salida);

        Notification::assertSentTo($this->cliente->user, CertificadoAVerificarEnSalida::class,
            function (CertificadoAVerificarEnSalida $aviso) use ($reserva) {
                $lineas = implode(' ', $aviso->toMail($this->cliente->user)->introLines);

                return $aviso->reserva->is($reserva)
                    && str_contains($lineas, 'No llegamos a verificar el certificado de Laura Pérez. Tu lugar está asegurado: '
                        .'llevá el certificado original al punto de encuentro, que lo verificamos ahí.')
                    && str_contains($lineas, 'Centro Cívico de Bariloche');
            });
    }

    public function test_con_varios_certificados_sin_verificar_es_un_solo_mail_con_todos(): void
    {
        $this->reserva([self::POR_VERIFICAR, self::POR_VERIFICAR]);

        $this->correrRf17();

        Notification::assertSentToTimes($this->cliente->user, CertificadoAVerificarEnSalida::class, 1);
        Notification::assertSentTo($this->cliente->user, CertificadoAVerificarEnSalida::class,
            fn (CertificadoAVerificarEnSalida $aviso) => str_contains(
                implode(' ', $aviso->toMail($this->cliente->user)->introLines),
                'No llegamos a verificar los certificados de Laura Pérez y Diego Pérez.'));
    }

    public function test_antes_del_limite_no_se_avisa(): void
    {
        $this->salidaDentroDe(20);
        $reserva = $this->reserva([self::POR_VERIFICAR]);

        $this->correrRf17();

        Notification::assertNothingSent();
        $this->assertNull($reserva->fresh()->fecha_hora_aviso_verificacion_en_salida);
    }

    public function test_con_el_saldo_sin_pagar_no_se_avisa_y_se_cancela_por_el_saldo(): void
    {
        $reserva = $this->reserva([self::POR_VERIFICAR], Reserva::PAGO_PENDIENTE_DE_PAGO_TOTAL);
        $reserva->update(['fecha_hora_vencimiento' => now()->subMinute()]);

        $this->correrRf17();

        $this->assertSame(Reserva::MOTIVO_SALDO_NO_ABONADO, $reserva->fresh()->motivo_cancelacion);
        Notification::assertNotSentTo($this->cliente->user, CertificadoAVerificarEnSalida::class);
    }

    // ---------- Verificación en el punto de encuentro ----------

    public function test_valido_despues_del_limite_con_pago_completo_confirma_la_reserva(): void
    {
        $reserva = $this->reserva([self::POR_VERIFICAR, 'CUMPLIDO']);

        $this->actingAs($this->administrativo)
            ->postJson(route('reservas.certificado.fecha-emision', [$reserva, '30000000']), ['fecha_emision' => '2026-12-05'])
            ->assertOk()
            ->assertJsonPath('estado', CertificadoMedico::ESTADO_VALIDO);

        $this->assertSame(Reserva::ESTADO_CONFIRMADA, $reserva->fresh()->estado);
        Notification::assertSentTo($this->cliente->user, ReservaConfirmada::class);
    }

    public function test_invalido_despues_del_limite_cancela_la_reserva_con_mail_y_motivo(): void
    {
        $reserva = $this->reserva([self::POR_VERIFICAR, 'CUMPLIDO']);

        $this->actingAs($this->administrativo)
            ->postJson(route('reservas.certificado.invalidez', [$reserva, '30000000']), ['motivo' => 'Firma ilegible'])
            ->assertOk()
            ->assertJsonPath('estado', CertificadoMedico::ESTADO_INVALIDO)
            ->assertJsonPath('mensaje', 'El certificado quedó inválido. Como ya pasó el límite de verificación, '
                .'el participante no es apto: la reserva quedó cancelada y se le avisó al cliente.');

        $reserva->refresh();
        $this->assertSame(Reserva::ESTADO_CANCELADA, $reserva->estado);
        $this->assertSame('El certificado médico de Laura Pérez se verificó después de la fecha límite y resultó '
            .'inválido (Firma ilegible): el participante no es apto para la salida.', $reserva->motivo_cancelacion);
        $this->assertSame(6, $this->salida->fresh()->cupo_disponible);
        Notification::assertSentTo($this->cliente->user, ReservaCancelada::class,
            fn (ReservaCancelada $aviso) => $aviso->reserva->is($reserva) && $aviso->origen === ReservaCancelada::ORIGEN_RESERVA);
        // El motivo de invalidez ya va en el aviso de cancelación: no se manda otro mail
        Notification::assertNotSentTo($this->cliente->user, CertificadoInvalido::class);
    }

    public function test_si_la_vigencia_no_cubre_la_salida_despues_del_limite_tambien_se_cancela(): void
    {
        $reserva = $this->reserva([self::POR_VERIFICAR]);

        // Emitido hace 40 días: vence antes del fin de la salida (7.1)
        $this->actingAs($this->administrativo)
            ->postJson(route('reservas.certificado.fecha-emision', [$reserva, '30000000']), ['fecha_emision' => '2026-10-31'])
            ->assertOk()
            ->assertJsonPath('estado', CertificadoMedico::ESTADO_INVALIDO);

        $this->assertSame(Reserva::ESTADO_CANCELADA, $reserva->fresh()->estado);
        Notification::assertSentTo($this->cliente->user, ReservaCancelada::class);
    }

    public function test_antes_del_limite_un_certificado_invalido_no_cancela(): void
    {
        $this->salidaDentroDe(20);
        $reserva = $this->reserva([self::POR_VERIFICAR]);

        $this->actingAs($this->administrativo)
            ->postJson(route('reservas.certificado.invalidez', [$reserva, '30000000']), ['motivo' => 'Firma ilegible'])
            ->assertOk();

        $this->assertSame(Reserva::ESTADO_PENDIENTE, $reserva->fresh()->estado);
        Notification::assertSentTo($this->cliente->user, CertificadoInvalido::class);
    }

    // ---------- Nómina y PDF de asistencia ----------

    public function test_la_nomina_incluye_la_reserva_y_marca_a_sus_participantes(): void
    {
        $this->reserva([self::POR_VERIFICAR, 'CUMPLIDO']);

        $this->actingAs($this->administrativo)
            ->getJson(route('salidas.participantes', $this->salida))
            ->assertOk()
            ->assertJsonCount(2, 'participantes')
            ->assertJsonPath('participantes.0.nombre', 'Diego')
            ->assertJsonPath('participantes.0.verificar_en_punto_de_encuentro', false)
            ->assertJsonPath('participantes.1.nombre', 'Laura')
            ->assertJsonPath('participantes.1.verificar_en_punto_de_encuentro', true)
            ->assertJsonPath('descripcion', 'Participantes de las reservas Confirmadas y de las Pendientes cuyo '
                .'certificado médico se verifica en el punto de encuentro.');
    }

    public function test_antes_del_limite_la_reserva_pendiente_no_va_en_la_nomina(): void
    {
        $this->salidaDentroDe(20);
        $this->reserva([self::POR_VERIFICAR]);

        $this->actingAs($this->administrativo)
            ->getJson(route('salidas.participantes', $this->salida))
            ->assertJsonCount(0, 'participantes')
            ->assertJsonPath('descripcion', 'Participantes de las reservas Confirmadas.');
    }

    public function test_el_pdf_de_asistencia_marca_el_certificado_a_verificar(): void
    {
        $this->reserva([self::POR_VERIFICAR]);

        $this->view('pdf.lista-asistencia', [
            'salida' => $this->salida->load('excursion'),
            'participantes' => Participante::listarDeSalida($this->salida),
        ])
            ->assertSee('Laura')
            ->assertSee('Certificado a verificar en el punto de encuentro')
            ->assertSee('cuyo certificado médico se verifica en el punto de encuentro');

        $this->actingAs($this->administrativo)
            ->get(route('salidas.participantes.pdf', $this->salida))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }

    // ---------- Lista de certificados pendientes ----------

    public function test_aparece_primero_en_los_pendientes_con_la_etiqueta(): void
    {
        $this->reserva([self::POR_VERIFICAR]);

        $this->actingAs($this->administrativo)
            ->get(route('certificados.pendientes'))
            ->assertOk()
            ->assertInertia(fn ($pagina) => $pagina
                ->where('certificados.0.participante.nombre', 'Laura')
                ->where('certificados.0.verificar_en_salida', true));
    }

    // ---------- Finalizar salida ----------

    public function test_al_finalizar_la_reserva_con_certificado_sin_verificar_pasa_a_realizada(): void
    {
        $sinVerificar = $this->reserva([self::POR_VERIFICAR, 'CUMPLIDO']);
        $this->travelTo('2026-12-12 00:05:00');

        $this->salida->finalizar();

        $this->assertSame(Reserva::ESTADO_REALIZADA, $sinVerificar->fresh()->estado);
    }

    public function test_al_finalizar_no_pasa_a_realizada_si_falta_un_certificado_o_el_pago(): void
    {
        $faltaCertificado = $this->reserva(['SIN_CARGAR']);
        $faltaPago = $this->reserva([self::POR_VERIFICAR], Reserva::PAGO_PENDIENTE_DE_PAGO_TOTAL);
        $this->travelTo('2026-12-12 00:05:00');

        $this->salida->finalizar();

        $this->assertSame(Reserva::ESTADO_PENDIENTE, $faltaCertificado->fresh()->estado);
        $this->assertSame(Reserva::ESTADO_PENDIENTE, $faltaPago->fresh()->estado);
    }

    // ---------- Límites ----------

    public function test_terminada_la_salida_ya_no_se_puede_verificar(): void
    {
        $reserva = $this->reserva([self::POR_VERIFICAR]);
        $this->travelTo('2026-12-12 08:00:00'); // terminó ayer (todavía sin finalizar)

        $this->actingAs($this->administrativo)
            ->postJson(route('reservas.certificado.fecha-emision', [$reserva, '30000000']), ['fecha_emision' => '2026-12-05'])
            ->assertForbidden();
    }

    public function test_el_limite_de_24_horas_para_cargar_el_certificado_no_cambia(): void
    {
        $this->salidaDentroDe(23);
        $reserva = $this->reserva(['SIN_CARGAR']);

        $this->assertFalse($reserva->participantes()->first()->admiteCargaDeCertificado());

        $this->salidaDentroDe(25);
        $this->assertTrue($reserva->participantes()->first()->fresh()->admiteCargaDeCertificado());
    }
}
