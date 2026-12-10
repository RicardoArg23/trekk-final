<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Excursion;
use App\Models\Paquete;
use App\Models\Participante;
use App\Models\Refugio;
use App\Models\Reserva;
use App\Models\SalidaProgramada;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pruebas del CU 21 - Listar participantes.
 * Correr con: php artisan test --filter=ListarParticipantesTest
 */
class ListarParticipantesTest extends TestCase
{
    use RefreshDatabase;

    private SalidaProgramada $salida;
    private Paquete $paquete;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite(); // las pruebas no necesitan el frontend compilado

        $this->salida = SalidaProgramada::factory()->create([
            'excursion_id' => Excursion::factory()->create()->id,
            'fecha_inicio' => now()->addDays(10)->toDateString(),
            'fecha_fin' => now()->addDays(12)->toDateString(),
            'hora_de_salida' => '08:00:00',
        ]);
        $this->paquete = $this->paqueteDe($this->salida);
    }

    private function paqueteDe(SalidaProgramada $salida): Paquete
    {
        return Paquete::factory()->create([
            'salida_programada_id' => $salida->id,
            'refugio_id' => Refugio::factory()->create()->id,
        ]);
    }

    private function reserva(Cliente $cliente, string $estado, ?Paquete $paquete = null): Reserva
    {
        return Reserva::factory()->create([
            'cliente_id' => $cliente->id,
            'paquete_id' => ($paquete ?? $this->paquete)->id,
            'estado' => $estado,
        ]);
    }

    private function participante(Reserva $reserva, string $dni, string $requisito = Participante::REQUISITO_NO_REQUERIDO): Participante
    {
        return $reserva->participantes()->create([
            'dni' => $dni,
            'nombre' => 'Nombre '.$dni,
            'apellido' => 'Apellido '.$dni,
            'fecha_nacimiento' => '1990-01-01',
            'estado_requisito_medico' => $requisito,
        ]);
    }

    private function administrativo(): User
    {
        return User::factory()->create(['rol' => 'admin']);
    }

    // ---------- Cliente (3.1) ----------

    public function test_3_1_el_cliente_ve_los_participantes_de_su_reserva(): void
    {
        $cliente = Cliente::factory()->create();
        $reserva = $this->reserva($cliente, Reserva::ESTADO_PENDIENTE);
        $this->participante($reserva, '30111222', Participante::REQUISITO_PENDIENTE);
        $this->participante($reserva, '30111333', Participante::REQUISITO_CUMPLIDO);

        $this->actingAs($cliente->user)
            ->getJson(route('reservas.participantes', $reserva))
            ->assertOk()
            ->assertJsonCount(2, 'participantes')
            ->assertJsonPath('participantes.0.dni', '30111222')
            ->assertJsonPath('participantes.0.estado_requisito_medico', 'PENDIENTE')
            ->assertJsonStructure(['participantes' => [['dni', 'nombre', 'apellido', 'estado_requisito_medico']]]);
    }

    public function test_el_cliente_no_puede_ver_participantes_de_reservas_ajenas(): void
    {
        $reservaAjena = $this->reserva(Cliente::factory()->create(), Reserva::ESTADO_PENDIENTE);

        $this->actingAs(Cliente::factory()->create()->user)
            ->getJson(route('reservas.participantes', $reservaAjena))
            ->assertForbidden();
    }

    public function test_4_1_se_puede_cargar_certificado_si_faltan_mas_de_24_horas(): void
    {
        $cliente = Cliente::factory()->create();
        $reserva = $this->reserva($cliente, Reserva::ESTADO_PENDIENTE);

        $this->actingAs($cliente->user)
            ->getJson(route('reservas.participantes', $reserva))
            ->assertJsonPath('puedeCargarCertificado', true);
    }

    public function test_rn01_no_se_puede_cargar_certificado_si_faltan_24_horas_o_menos(): void
    {
        $salidaProxima = SalidaProgramada::factory()->create([
            'excursion_id' => Excursion::factory()->create()->id,
            'fecha_inicio' => now()->addHours(20)->toDateString(),
            'fecha_fin' => now()->addDays(3)->toDateString(),
            'hora_de_salida' => now()->addHours(20)->format('H:i:s'),
        ]);
        $cliente = Cliente::factory()->create();
        $reserva = $this->reserva($cliente, Reserva::ESTADO_PENDIENTE, $this->paqueteDe($salidaProxima));

        $this->actingAs($cliente->user)
            ->getJson(route('reservas.participantes', $reserva))
            ->assertJsonPath('puedeCargarCertificado', false);
    }

    public function test_solo_se_puede_cargar_certificado_en_reservas_pendientes(): void
    {
        $cliente = Cliente::factory()->create();

        foreach ([Reserva::ESTADO_CONFIRMADA, Reserva::ESTADO_CANCELADA, Reserva::ESTADO_REALIZADA] as $estado) {
            $this->actingAs($cliente->user)
                ->getJson(route('reservas.participantes', $this->reserva($cliente, $estado)))
                ->assertJsonPath('puedeCargarCertificado', false);
        }
    }

    // ---------- Administrativo (3.2) ----------

    public function test_3_2_el_administrativo_ve_solo_participantes_de_reservas_confirmadas_de_la_salida(): void
    {
        $confirmada = $this->reserva(Cliente::factory()->create(), Reserva::ESTADO_CONFIRMADA);
        $pendiente = $this->reserva(Cliente::factory()->create(), Reserva::ESTADO_PENDIENTE);
        $this->participante($confirmada, '30111222');
        $this->participante($confirmada, '30111333');
        $this->participante($pendiente, '30111444');

        // Reserva confirmada de otra salida: no debe aparecer
        $otraSalida = SalidaProgramada::factory()->create(['excursion_id' => Excursion::factory()->create()->id]);
        $otra = $this->reserva(Cliente::factory()->create(), Reserva::ESTADO_CONFIRMADA, $this->paqueteDe($otraSalida));
        $this->participante($otra, '30111555');

        $this->actingAs($this->administrativo())
            ->getJson(route('salidas.participantes', $this->salida))
            ->assertOk()
            ->assertJsonCount(2, 'participantes')
            ->assertJsonPath('participantes.0.reserva_id', $confirmada->id)
            ->assertJsonPath('estado_salida', SalidaProgramada::ESTADO_PROGRAMADA)
            ->assertJsonPath('estado_reservas', Reserva::ESTADO_CONFIRMADA)
            ->assertJsonPath('descripcion', 'Participantes de las reservas Confirmadas.');
    }

    // ---------- Salida finalizada: reservas Realizadas ----------

    /** Salida ya finalizada con una reserva realizada (2 participantes) y una cancelada. */
    private function salidaFinalizada(): array
    {
        $this->salida->update([
            'fecha_inicio' => now()->subDays(12)->toDateString(),
            'fecha_fin' => now()->subDays(10)->toDateString(),
            'estado' => SalidaProgramada::ESTADO_FINALIZADA,
        ]);
        $realizada = $this->reserva(Cliente::factory()->create(), Reserva::ESTADO_REALIZADA);
        $cancelada = $this->reserva(Cliente::factory()->create(), Reserva::ESTADO_CANCELADA);
        $this->participante($realizada, '30111222', Participante::REQUISITO_CUMPLIDO);
        $this->participante($realizada, '30111333');
        $this->participante($cancelada, '30111444');

        return [$realizada, $cancelada];
    }

    public function test_en_una_salida_finalizada_ve_los_participantes_de_las_reservas_realizadas(): void
    {
        [$realizada] = $this->salidaFinalizada();

        $this->actingAs($this->administrativo())
            ->getJson(route('salidas.participantes', $this->salida))
            ->assertOk()
            ->assertJsonCount(2, 'participantes')
            ->assertJsonPath('participantes.0.reserva_id', $realizada->id)
            ->assertJsonPath('participantes.0.dni', '30111222')
            ->assertJsonPath('participantes.1.dni', '30111333')
            ->assertJsonPath('estado_salida', SalidaProgramada::ESTADO_FINALIZADA)
            ->assertJsonPath('estado_reservas', Reserva::ESTADO_REALIZADA)
            ->assertJsonPath('descripcion', 'Salida finalizada: participantes de las reservas Realizadas.');
    }

    public function test_en_una_salida_programada_no_aparecen_las_reservas_realizadas(): void
    {
        // Una reserva "Realizada" en una salida que sigue programada no corresponde a la nómina actual
        $this->participante($this->reserva(Cliente::factory()->create(), Reserva::ESTADO_REALIZADA), '30111222');

        $this->actingAs($this->administrativo())
            ->getJson(route('salidas.participantes', $this->salida))
            ->assertJsonCount(0, 'participantes');
    }

    public function test_en_una_salida_finalizada_no_aparecen_las_reservas_confirmadas(): void
    {
        $this->salidaFinalizada();
        $this->participante($this->reserva(Cliente::factory()->create(), Reserva::ESTADO_CONFIRMADA), '30111555');

        $this->actingAs($this->administrativo())
            ->getJson(route('salidas.participantes', $this->salida))
            ->assertJsonCount(2, 'participantes')
            ->assertJsonMissingPath('participantes.2');
    }

    public function test_salida_finalizada_sin_reservas_realizadas_devuelve_el_listado_vacio(): void
    {
        $this->salida->update(['estado' => SalidaProgramada::ESTADO_FINALIZADA]);

        $this->actingAs($this->administrativo())
            ->getJson(route('salidas.participantes', $this->salida))
            ->assertOk()
            ->assertJsonCount(0, 'participantes')
            ->assertJsonPath('estado_reservas', Reserva::ESTADO_REALIZADA);
    }

    public function test_3_3_salida_sin_participantes_devuelve_el_listado_vacio(): void
    {
        $this->actingAs($this->administrativo())
            ->getJson(route('salidas.participantes', $this->salida))
            ->assertOk()
            ->assertJsonCount(0, 'participantes');
    }

    public function test_el_cliente_no_puede_ver_la_nomina_de_una_salida(): void
    {
        $this->actingAs(Cliente::factory()->create()->user)
            ->getJson(route('salidas.participantes', $this->salida))
            ->assertForbidden();
    }

    // ---------- Lista de asistencia en PDF ----------

    public function test_el_administrativo_descarga_la_lista_de_asistencia_en_pdf(): void
    {
        $this->participante($this->reserva(Cliente::factory()->create(), Reserva::ESTADO_CONFIRMADA), '30111222');

        $respuesta = $this->actingAs($this->administrativo())
            ->get(route('salidas.participantes.pdf', $this->salida))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertDownload("asistencia-salida-{$this->salida->id}-{$this->salida->fecha_inicio->format('Y-m-d')}.pdf");

        $this->assertStringStartsWith('%PDF', $respuesta->getContent());
    }

    public function test_la_lista_de_asistencia_muestra_los_datos_de_la_salida_y_los_participantes(): void
    {
        $confirmada = $this->reserva(Cliente::factory()->create(), Reserva::ESTADO_CONFIRMADA);
        $this->participante($confirmada, '30111222', Participante::REQUISITO_CUMPLIDO);

        $this->view('pdf.lista-asistencia', [
            'salida' => $this->salida->load('excursion'),
            'participantes' => Participante::listarDeSalida($this->salida),
        ])
            ->assertSee('Participantes de las reservas Confirmadas.')
            ->assertSee($this->salida->excursion->nombre)
            ->assertSee($this->salida->fecha_inicio->format('d/m/Y'))
            ->assertSee('Apellido 30111222')
            ->assertSee('Nombre 30111222')
            ->assertSee('R-'.str_pad($confirmada->id, 4, '0', STR_PAD_LEFT))
            ->assertSee('Cumplido')
            ->assertSee('Presente');
    }

    public function test_se_descarga_el_pdf_de_una_salida_finalizada(): void
    {
        $this->salidaFinalizada();

        $respuesta = $this->actingAs($this->administrativo())
            ->get(route('salidas.participantes.pdf', $this->salida))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->assertStringStartsWith('%PDF', $respuesta->getContent());
    }

    public function test_el_pdf_de_una_salida_finalizada_lista_las_reservas_realizadas_y_lo_aclara(): void
    {
        [$realizada, $cancelada] = $this->salidaFinalizada();

        $this->view('pdf.lista-asistencia', [
            'salida' => $this->salida->fresh()->load('excursion'),
            'participantes' => Participante::listarDeSalida($this->salida->fresh()),
        ])
            ->assertSee('Salida finalizada: participantes de las reservas Realizadas.')
            ->assertSee('Participantes: 2')
            ->assertSee('Apellido 30111222')
            ->assertSee('Apellido 30111333')
            ->assertDontSee('Apellido 30111444')
            ->assertSee('R-'.str_pad($realizada->id, 4, '0', STR_PAD_LEFT));
    }

    public function test_el_cliente_no_puede_descargar_la_lista_de_asistencia(): void
    {
        $this->actingAs(Cliente::factory()->create()->user)
            ->get(route('salidas.participantes.pdf', $this->salida))
            ->assertForbidden();
    }
}
