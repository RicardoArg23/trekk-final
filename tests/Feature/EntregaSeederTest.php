<?php

namespace Tests\Feature;

use App\Models\CertificadoMedico;
use App\Models\Cliente;
use App\Models\Conformidad;
use App\Models\Excursion;
use App\Models\Paquete;
use App\Models\Participante;
use App\Models\Reserva;
use App\Models\SalidaProgramada;
use App\Models\User;
use App\Notifications\CertificadoAVerificarEnSalida;
use App\Notifications\CertificadoInvalido;
use App\Notifications\ReservaCancelada;
use App\Notifications\ReservaReubicada;
use App\Notifications\ReubicacionPendiente;
use Database\Seeders\EntregaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Los escenarios del guion de demo (CLAUDE.md), tal como los deja el EntregaSeeder: cada uno se
 * recorre con los mismos pedidos que hace el navegador.
 * Correr con: php artisan test --filter=EntregaSeederTest
 */
class EntregaSeederTest extends TestCase
{
    use RefreshDatabase;

    private function cargar(string $momento = '2026-12-15 17:20:00'): void
    {
        $this->withoutVite();
        $this->travelTo($momento);
        Notification::fake();
        Storage::fake();
        config(['mail.demo_base' => 'demo']);
        $this->seed(EntregaSeeder::class);
    }

    private function usuario(string $usuario): User
    {
        return User::where('usuario', $usuario)->firstOrFail();
    }

    private function reservaDe(string $usuario, string $paquete): Reserva
    {
        return Reserva::whereHas('paquete', fn ($consulta) => $consulta->where('nombre', $paquete))
            ->where('cliente_id', Cliente::where('user_id', $this->usuario($usuario)->id)->value('id'))
            ->sole();
    }

    private function cancelarSalida(string $paquete): void
    {
        $salida = Paquete::where('nombre', $paquete)->sole()->salidaProgramada;
        $this->actingAs($this->usuario('admin'))
            ->post("/salidas/{$salida->id}/cancelar", ['motivo' => 'Alerta meteorológica'])
            ->assertSessionHasNoErrors();
    }

    private function reubicar(string $usuario, Reserva $reserva, string $paquete): void
    {
        $this->actingAs($this->usuario($usuario))
            ->postJson("/reservas/{$reserva->id}/reubicar", ['paquete_id' => Paquete::where('nombre', $paquete)->sole()->id])
            ->assertSuccessful();
    }

    public static function momentosDeCarga(): array
    {
        return [
            'a la mañana' => ['2026-12-15 08:07:00'],
            'la salida cae a medianoche' => ['2026-12-15 14:00:00'],
            'a la noche' => ['2026-12-15 23:50:00'],
        ];
    }

    #[DataProvider('momentosDeCarga')]
    public function test_al_limite_se_avisa_al_que_cargo_el_certificado_y_se_cancela_al_que_no(string $momento): void
    {
        $this->cargar($momento);
        $conCertificado = $this->reservaDe('ana', 'Lanín inmediato');
        $sinCertificado = $this->reservaDe('diego', 'Lanín inmediato');
        $otras = Reserva::whereKeyNot($sinCertificado->id)->orderBy('id')->pluck('estado', 'id')->all();

        $this->artisan('reservas:cancelar-vencidas')->assertSuccessful();
        $this->artisan('reservas:cancelar-reubicaciones-vencidas')->assertSuccessful();

        $this->assertSame(Reserva::ESTADO_CANCELADA, $sinCertificado->fresh()->estado);
        $this->assertSame(Reserva::MOTIVO_REQUISITO_MEDICO_PENDIENTE, $sinCertificado->fresh()->motivo_cancelacion);
        Notification::assertSentTo($this->usuario('diego'), ReservaCancelada::class);

        $this->assertTrue($conCertificado->fresh()->verificaCertificadosEnLaSalida());
        Notification::assertSentTo($this->usuario('ana'), CertificadoAVerificarEnSalida::class);

        // El scheduler no toca ningún otro escenario, ni manda otros mails
        $this->assertSame($otras, Reserva::whereKeyNot($sinCertificado->id)->orderBy('id')->pluck('estado', 'id')->all());
        Notification::assertCount(2);
    }

    public function test_reubicacion_con_certificado_que_cubre_y_que_no_cubre_la_alternativa(): void
    {
        $this->cargar();
        $cubre = $this->reservaDe('camila', 'Tronador anticipado');
        $noCubre = $this->reservaDe('sofia', 'Tronador anticipado');

        $this->cancelarSalida('Tronador anticipado');

        foreach (['camila' => $cubre, 'sofia' => $noCubre] as $usuario => $reserva) {
            $this->assertSame(Reserva::ESTADO_PENDIENTE_REUBICACION, $reserva->fresh()->estado);
            Notification::assertSentTo($this->usuario($usuario), ReubicacionPendiente::class);

            // Las dos alternativas, con lugar y a más de 20 días
            $alternativas = $reserva->fresh()->alternativasDeReubicacion();
            $this->assertSame(['Tronador clásico', 'Tronador con refugio'], $alternativas->pluck('nombre')->all());
            $this->assertTrue($alternativas->every(fn (Paquete $paquete) => $paquete->salidaProgramada->fecha_inicio->gt(now()->addDays(20))));

            $this->reubicar($usuario, $reserva, 'Tronador clásico');
        }

        $this->assertSame(Reserva::ESTADO_CONFIRMADA, $cubre->fresh()->estado);

        $noCubre->refresh();
        $this->assertSame(Reserva::ESTADO_PENDIENTE, $noCubre->estado);
        $this->assertSame(Reserva::PAGO_COMPLETO, $noCubre->situacion_de_pago);
        $this->assertSame(CertificadoMedico::ESTADO_INVALIDO, $noCubre->participantes->first()->certificadoMedico->estado);
        Notification::assertSentTo($this->usuario('sofia'), ReservaReubicada::class, fn ($aviso) => str_contains(
            implode(' ', $aviso->toMail($this->usuario('sofia'))->introLines), 'no cubre las nuevas fechas: cargá uno nuevo'));
    }

    public function test_reubicaciones_sin_certificado_la_de_esmeralda_y_la_que_ya_esta_pendiente(): void
    {
        $this->cargar();

        $lucas = $this->reservaDe('lucas', 'Tres de la semana');
        $this->assertTrue($lucas->admiteReubicacion());
        $this->assertSame(['Tres esencial', 'Tres con traslado'], $lucas->alternativasDeReubicacion()->pluck('nombre')->all());
        $this->reubicar('lucas', $lucas, 'Tres esencial');
        $this->assertSame(Reserva::ESTADO_CONFIRMADA, $lucas->fresh()->estado);

        $this->cancelarSalida('Esmeralda clásico');
        $juan = $this->reservaDe('juan', 'Esmeralda clásico');
        $this->assertSame(Reserva::ESTADO_PENDIENTE_REUBICACION, $juan->estado);
        $this->reubicar('juan', $juan, 'Esmeralda con traslado');
        $this->assertSame(Reserva::PAGO_PENDIENTE_DE_PAGO_TOTAL, $juan->fresh()->situacion_de_pago);
        $this->assertEquals(10, $juan->fresh()->calcularImportePendiente());
        $valentina = $this->reservaDe('valentina', 'Esmeralda clásico');
        $this->reubicar('valentina', $valentina, 'Esmeralda esencial');
        $this->assertSame(Reserva::ESTADO_CONFIRMADA, $valentina->fresh()->estado);

        // Sin otra salida con lugar: se cancela directamente
        $this->cancelarSalida('Señoritas con almuerzo');
        $this->assertSame(Reserva::ESTADO_CANCELADA, $this->reservaDe('martin', 'Señoritas con almuerzo')->estado);
    }

    public function test_un_certificado_con_emision_vieja_queda_invalido_por_vigencia(): void
    {
        $this->cargar();
        $reserva = $this->reservaDe('martin', 'Tronador clásico');
        $participante = $reserva->participantes->first();

        $this->actingAs($this->usuario('admin'))
            ->postJson(route('reservas.certificado.fecha-emision', [$reserva, $participante->dni]), ['fecha_emision' => '2026-11-25'])
            ->assertSuccessful();

        $certificado = $participante->certificadoMedico->fresh();
        $this->assertSame(CertificadoMedico::ESTADO_INVALIDO, $certificado->estado);
        $this->assertSame('El certificado no cubre el período de la salida programada.', $certificado->motivo_de_invalidez);
        Notification::assertSentTo($this->usuario('martin'), CertificadoInvalido::class);
    }

    public function test_el_resto_del_guion(): void
    {
        $this->cargar();
        $verificar = function (Reserva $reserva, string $dni, string $emision) {
            $this->actingAs($this->usuario('admin'))
                ->postJson(route('reservas.certificado.fecha-emision', [$reserva, $dni]), ['fecha_emision' => $emision])
                ->assertSuccessful();
        };

        // 1: verificar en la salida, con la fecha del PDF
        $ana = $this->reservaDe('ana', 'Lanín inmediato');
        $verificar($ana, $ana->participantes->first()->dni, '2026-12-08');
        $this->assertSame(Reserva::ESTADO_CONFIRMADA, $ana->fresh()->estado);

        // 10: juan carga el suyo y se verifican los dos
        $lanin = $this->reservaDe('juan', 'Lanín cumbre');
        $this->actingAs($this->usuario('juan'))
            ->post("/reservas/{$lanin->id}/participantes/11223344/certificado", ['archivo' => UploadedFile::fake()->create('apto.pdf', 50)])
            ->assertSessionHasNoErrors();
        $verificar($lanin, '41000111', '2026-12-12');
        $verificar($lanin, '11223344', '2026-12-15');
        $this->assertSame(Reserva::ESTADO_CONFIRMADA, $lanin->fresh()->estado);

        // 11: saldo de la seña
        $frey = $this->reservaDe('juan', 'Frey con refugio');
        $this->assertEquals($frey->importe_total / 2, $frey->calcularImportePendiente());
        $this->actingAs($this->usuario('juan'))
            ->postJson(route('reservas.pago.confirmar', $frey), ['medio_pago' => 'Mercado Pago', 'moneda' => 'USD'])
            ->assertSuccessful();
        $this->assertSame(Reserva::ESTADO_CONFIRMADA, $frey->fresh()->estado);

        // 14: cupo completo
        $this->actingAs($this->usuario('sofia'))
            ->postJson(route('reservas.registrar.cantidad', Paquete::where('nombre', 'Señoritas con almuerzo')->sole()), ['cantidad' => 1])
            ->assertJsonValidationErrors('cantidad');

        // 7: con el paquete más caro, queda la diferencia a pagar
        $lucas = $this->reservaDe('lucas', 'Tres de la semana');
        $this->reubicar('lucas', $lucas, 'Tres con traslado');
        $this->assertEquals(25, $lucas->fresh()->calcularImportePendiente());
    }

    public function test_los_reportes_y_el_detalle_tienen_datos_variados(): void
    {
        $this->cargar();
        $finalizadas = SalidaProgramada::where('estado', SalidaProgramada::ESTADO_FINALIZADA)->get();

        $this->assertCount(9, $finalizadas);
        $this->assertCount(4, $finalizadas->pluck('excursion_id')->unique());
        $this->assertCount(4, $finalizadas->map(fn (SalidaProgramada $salida) => $salida->getDatos()['guia'])->unique());
        foreach (['valoracion_salida', 'valoracion_paquete'] as $valoracion) {
            $this->assertSame([1, 2, 3, 4, 5], Conformidad::pluck($valoracion)->unique()->sort()->values()->all());
        }
        $this->assertSame(0, Conformidad::where('created_at', '>', now())->count());

        // Corrección 3: "Realizada" con un certificado que nunca se verificó
        $reserva = $this->reservaDe('lucas', 'Lanín norte');
        $this->assertSame(Reserva::ESTADO_REALIZADA, $reserva->estado);
        $participante = $reserva->participantes->first();
        $this->assertSame(Participante::REQUISITO_PENDIENTE, $participante->estado_requisito_medico);
        $this->assertTrue($participante->certificadoMedico->estaPendienteDeVerificacion());
        $this->actingAs($this->usuario('admin'))
            ->get("/salidas/{$reserva->paquete->salida_programada_id}/detalle")
            ->assertOk();
    }

    public function test_los_datos_son_coherentes(): void
    {
        $this->cargar();

        // Los clientes usan los alias de DEMO_MAIL_BASE
        User::where('rol', Cliente::ROL_CLIENTE)->get()
            ->each(fn (User $user) => $this->assertSame("demo+{$user->usuario}@gmail.com", $user->email));

        // Las dos excursiones con foto propia la muestran
        $conImagen = Excursion::whereNotNull('imagen')->orderBy('nombre')->get();
        $this->assertSame(['Laguna Esmeralda', 'Quebrada de las Señoritas'], $conImagen->pluck('nombre')->all());
        $conImagen->each(fn (Excursion $excursion) => $this->actingAs($this->usuario('juan'))
            ->get(route('excursiones.imagen', $excursion))->assertOk());

        foreach (SalidaProgramada::with('empleados')->get() as $salida) {
            // El cupo disponible coincide con los participantes que ocupan lugar
            $ocupados = Participante::whereHas('reserva', fn ($reserva) => $reserva
                ->whereIn('estado', [Reserva::ESTADO_PENDIENTE, Reserva::ESTADO_CONFIRMADA, Reserva::ESTADO_REALIZADA])
                ->whereHas('paquete', fn ($paquete) => $paquete->where('salida_programada_id', $salida->id)))->count();
            $this->assertSame($salida->cupo_maximo - $ocupados, $salida->cupo_disponible, "Cupo de la salida {$salida->id}");
            $this->assertGreaterThanOrEqual(0, $salida->cupo_disponible);

            // Ningún empleado está en dos salidas programadas superpuestas
            if ($salida->estaProgramada()) {
                [$inicio, $fin] = $salida->getFechas();
                $enOtras = SalidaProgramada::superpuestasCon($inicio, $fin, $salida->id)->with('empleados')->get()
                    ->flatMap(fn (SalidaProgramada $otra) => $otra->empleados->pluck('id'));
                $this->assertEmpty($salida->empleados->pluck('id')->intersect($enOtras), "Empleados de la salida {$salida->id}");
            }
        }
    }
}
