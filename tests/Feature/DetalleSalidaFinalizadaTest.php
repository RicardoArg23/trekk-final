<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Empleado;
use App\Models\Excursion;
use App\Models\Paquete;
use App\Models\Participante;
use App\Models\Reserva;
use App\Models\SalidaProgramada;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Pagina;
use Tests\TestCase;

/**
 * Pruebas del detalle de una salida finalizada (Administrativo).
 * Correr con: php artisan test --filter=DetalleSalidaFinalizadaTest
 */
class DetalleSalidaFinalizadaTest extends TestCase
{
    use RefreshDatabase;

    private SalidaProgramada $salida;
    private Paquete $clasico;
    private Paquete $conRefugio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite(); // las pruebas no necesitan el frontend compilado

        $this->salida = SalidaProgramada::factory()->create([
            'excursion_id' => Excursion::factory()->create(['nombre' => 'Laguna de los Tres'])->id,
            'fecha_inicio' => now()->subDays(40)->toDateString(),
            'fecha_fin' => now()->subDays(39)->toDateString(),
            'hora_de_salida' => '07:30:00',
            'cupo_maximo' => 12,
            'estado' => SalidaProgramada::ESTADO_FINALIZADA,
        ]);
        $this->salida->empleados()->attach(Empleado::factory()->create(['nombre' => 'Martina', 'apellido' => 'Guía'])->id, ['rol' => 'GUIA']);
        $this->salida->empleados()->attach(Empleado::factory()->create(['nombre' => 'Pablo', 'apellido' => 'Asistente'])->id, ['rol' => 'ASISTENTE']);

        $this->clasico = Paquete::factory()->create(['salida_programada_id' => $this->salida->id, 'nombre' => 'Clásico']);
        $this->conRefugio = Paquete::factory()->create(['salida_programada_id' => $this->salida->id, 'nombre' => 'Con refugio']);
    }

    private function administrativo(): User
    {
        return User::factory()->create(['rol' => 'admin']);
    }

    /**
     * Reserva con sus participantes y, opcionalmente, la conformidad del cliente:
     * [valoración de la salida, valoración del paquete, comentario de la salida, comentario del paquete].
     */
    private function reserva(Paquete $paquete, string $estado, array $dnis, ?array $conformidad = null, string $cliente = 'Ana'): Reserva
    {
        $reserva = Reserva::factory()->create([
            'cliente_id' => Cliente::factory()->create(['nombre' => $cliente, 'apellido' => 'Pérez', 'dni' => '2'.$dnis[0]])->id,
            'paquete_id' => $paquete->id,
            'estado' => $estado,
            'cantidad_participantes' => count($dnis),
        ]);
        foreach ($dnis as $dni) {
            $reserva->participantes()->create([
                'dni' => $dni,
                'nombre' => 'Nombre '.$dni,
                'apellido' => 'Apellido '.$dni,
                'fecha_nacimiento' => '1990-01-01',
                'estado_requisito_medico' => Participante::REQUISITO_NO_REQUERIDO,
            ]);
        }
        if ($conformidad) {
            $reserva->conformidad()->create([
                'valoracion_salida' => $conformidad[0],
                'valoracion_paquete' => $conformidad[1],
                'comentario_salida' => $conformidad[2] ?? null,
                'comentario_paquete' => $conformidad[3] ?? null,
            ]);
        }

        return $reserva;
    }

    private function verDetalle(?User $usuario = null)
    {
        return $this->actingAs($usuario ?? $this->administrativo())->get(route('salidas.detalle', $this->salida));
    }

    public function test_muestra_los_datos_de_la_salida_y_el_cupo_usado(): void
    {
        $this->reserva($this->clasico, Reserva::ESTADO_REALIZADA, ['3001', '3002', '3003']);
        $this->reserva($this->conRefugio, Reserva::ESTADO_REALIZADA, ['3004']);
        $this->reserva($this->clasico, Reserva::ESTADO_CANCELADA, ['3005', '3006']); // no cuenta

        $this->verDetalle()
            ->assertOk()
            ->assertInertia(fn (Pagina $pagina) => $pagina
                ->component('Salidas/Detalle')
                ->where('salida.id', $this->salida->id)
                ->where('salida.excursion', 'Laguna de los Tres')
                ->where('salida.fecha_inicio', $this->salida->fecha_inicio->toDateString())
                ->where('salida.hora_de_salida', '07:30')
                ->where('salida.guia', 'Martina Guía')
                ->where('salida.asistentes', ['Pablo Asistente'])
                ->where('salida.cupo_maximo', 12)
                ->where('salida.cupo_usado', 4));
    }

    public function test_lista_solo_las_reservas_realizadas_con_cliente_paquete_y_participantes(): void
    {
        $ana = $this->reserva($this->clasico, Reserva::ESTADO_REALIZADA, ['3001', '3002'], cliente: 'Ana');
        $luis = $this->reserva($this->conRefugio, Reserva::ESTADO_REALIZADA, ['3003'], cliente: 'Luis');
        $this->reserva($this->clasico, Reserva::ESTADO_CANCELADA, ['3004']);

        $this->verDetalle()
            ->assertInertia(fn (Pagina $pagina) => $pagina
                ->has('reservas', 2)
                ->where('reservas.0.id', $ana->id)
                ->where('reservas.0.cliente.nombre', 'Ana Pérez')
                ->where('reservas.0.paquete', 'Clásico')
                ->where('reservas.0.cantidad_participantes', 2)
                ->has('reservas.0.participantes', 2)
                ->where('reservas.0.participantes.0.dni', '3001')
                ->where('reservas.0.participantes.1.dni', '3002')
                ->where('reservas.1.id', $luis->id)
                ->where('reservas.1.cliente.nombre', 'Luis Pérez')
                ->where('reservas.1.paquete', 'Con refugio')
                ->where('reservas.1.cantidad_participantes', 1)
                ->where('reservas.1.participantes.0.dni', '3003'));
    }

    public function test_cada_reserva_muestra_su_calificacion_o_queda_sin_calificar(): void
    {
        $this->reserva($this->clasico, Reserva::ESTADO_REALIZADA, ['3001'], [5, 3, 'Excelente guía', 'El almuerzo, frío']);
        $this->reserva($this->clasico, Reserva::ESTADO_REALIZADA, ['3002'], [4, 5]);
        $this->reserva($this->clasico, Reserva::ESTADO_REALIZADA, ['3003']);

        // CU 20: salida y paquete por separado
        $this->verDetalle()
            ->assertInertia(fn (Pagina $pagina) => $pagina
                ->where('reservas.0.conformidad', [
                    'valoracion_salida' => 5, 'comentario_salida' => 'Excelente guía',
                    'valoracion_paquete' => 3, 'comentario_paquete' => 'El almuerzo, frío',
                ])
                ->where('reservas.1.conformidad', [
                    'valoracion_salida' => 4, 'comentario_salida' => null,
                    'valoracion_paquete' => 5, 'comentario_paquete' => null,
                ])
                ->where('reservas.2.conformidad', null));
    }

    public function test_el_resumen_tiene_el_promedio_y_cuantas_reservas_calificaron(): void
    {
        $this->reserva($this->clasico, Reserva::ESTADO_REALIZADA, ['3001'], [5, 2]);
        $this->reserva($this->clasico, Reserva::ESTADO_REALIZADA, ['3002'], [4, 3]);
        $this->reserva($this->clasico, Reserva::ESTADO_REALIZADA, ['3003'], [4, 3]);
        $this->reserva($this->clasico, Reserva::ESTADO_REALIZADA, ['3004']); // sin calificar

        $this->verDetalle()
            ->assertInertia(fn (Pagina $pagina) => $pagina
                ->where('resumen.promedio_salida', 4.3)  // (5 + 4 + 4) / 3
                ->where('resumen.promedio_paquete', 2.7) // (2 + 3 + 3) / 3
                ->where('resumen.calificadas', 3)
                ->where('resumen.realizadas', 4));
    }

    public function test_sin_calificaciones_el_promedio_queda_vacio(): void
    {
        $this->reserva($this->clasico, Reserva::ESTADO_REALIZADA, ['3001']);

        $this->verDetalle()
            ->assertInertia(fn (Pagina $pagina) => $pagina
                ->where('resumen.promedio_salida', null)
                ->where('resumen.promedio_paquete', null)
                ->where('resumen.calificadas', 0)
                ->where('resumen.realizadas', 1));
    }

    public function test_una_salida_finalizada_sin_reservas_realizadas(): void
    {
        $this->verDetalle()
            ->assertOk()
            ->assertInertia(fn (Pagina $pagina) => $pagina
                ->has('reservas', 0)
                ->where('salida.cupo_usado', 0)
                ->where('resumen.realizadas', 0));
    }

    public function test_solo_esta_disponible_para_salidas_finalizadas(): void
    {
        foreach ([SalidaProgramada::ESTADO_PROGRAMADA, 'CANCELADA'] as $estado) {
            $this->salida->update(['estado' => $estado]);

            $this->verDetalle()
                ->assertRedirect(route('salidas.listar'))
                ->assertSessionHas('error', 'El detalle solo está disponible para salidas finalizadas.');
        }
    }

    public function test_el_cliente_no_puede_ver_el_detalle(): void
    {
        $this->verDetalle(Cliente::factory()->create()->user)->assertForbidden();
    }
}
