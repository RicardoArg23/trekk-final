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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Pagina;
use Tests\TestCase;

/**
 * Pruebas del CU 18 - Listar certificados pendientes (filtros y orden).
 * Correr con: php artisan test --filter=ListarCertificadosPendientesTest
 */
class ListarCertificadosPendientesTest extends TestCase
{
    use RefreshDatabase;

    private User $administrativo;
    private Excursion $lanin;
    private Excursion $tronador;
    private SalidaProgramada $laninManana;
    private SalidaProgramada $tronadorEn5Dias;
    private SalidaProgramada $laninEn16Dias;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite(); // las pruebas no necesitan el frontend compilado
        $this->travelTo('2026-12-09 10:00:00');
        $this->administrativo = User::factory()->create(['rol' => 'admin']);

        $this->lanin = Excursion::factory()->create(['nombre' => 'Volcán Lanín']);
        $this->tronador = Excursion::factory()->create(['nombre' => 'Cerro Tronador']);

        // Se crean desordenadas, para probar el orden del listado
        $this->laninEn16Dias = $this->salida($this->lanin, '2026-12-25');
        $this->tronadorEn5Dias = $this->salida($this->tronador, '2026-12-14');
        $this->laninManana = $this->salida($this->lanin, '2026-12-10', '08:00');

        $this->certificadoPendiente($this->laninEn16Dias, '30000003');
        $this->certificadoPendiente($this->tronadorEn5Dias, '30000002');
        $this->certificadoPendiente($this->laninManana, '30000001');
    }

    private function salida(Excursion $excursion, string $inicio, string $hora = '09:00'): SalidaProgramada
    {
        return SalidaProgramada::factory()->create([
            'excursion_id' => $excursion->id,
            'fecha_inicio' => $inicio,
            'fecha_fin' => $inicio,
            'hora_de_salida' => $hora,
            'estado' => SalidaProgramada::ESTADO_PROGRAMADA,
        ]);
    }

    private function certificadoPendiente(SalidaProgramada $salida, string $dni,
        string $estadoReserva = Reserva::ESTADO_PENDIENTE,
        string $estadoCertificado = CertificadoMedico::ESTADO_PENDIENTE_DE_VERIFICACION): void
    {
        $reserva = Reserva::factory()->create([
            'cliente_id' => Cliente::factory()->create()->id,
            'paquete_id' => Paquete::factory()->create(['salida_programada_id' => $salida->id])->id,
            'estado' => $estadoReserva,
        ]);
        $participante = $reserva->participantes()->create([
            'dni' => $dni,
            'nombre' => 'Nombre '.$dni,
            'apellido' => 'Apellido '.$dni,
            'fecha_nacimiento' => '1990-01-01',
            'estado_requisito_medico' => Participante::REQUISITO_PENDIENTE,
        ]);
        $participante->certificadoMedico()->create([
            'archivo' => "certificados/{$dni}.pdf",
            'fecha_de_carga' => now()->subDay(),
            'estado' => $estadoCertificado,
        ]);
    }

    private function listar(array $filtros = [])
    {
        return $this->actingAs($this->administrativo)->get(route('certificados.pendientes', $filtros));
    }

    /** DNIs del listado, en el orden en que se muestran. */
    private function dnis(array $filtros = []): array
    {
        $dnis = [];
        $this->listar($filtros)->assertOk()->assertInertia(function (Pagina $pagina) use (&$dnis) {
            $dnis = array_column(array_column($pagina->toArray()['props']['certificados'], 'participante'), 'dni');
        });

        return $dnis;
    }

    // ---------- Orden y datos de cada fila ----------

    public function test_ordena_por_fecha_de_inicio_de_la_salida_y_la_muestra(): void
    {
        $this->listar()
            ->assertOk()
            ->assertInertia(fn (Pagina $pagina) => $pagina
                ->component('Certificados/Listar')
                ->has('certificados', 3)
                ->where('certificados.0.salida.fecha_inicio', '2026-12-10')
                ->where('certificados.0.salida.hora_de_salida', '08:00')
                ->where('certificados.0.salida.excursion', 'Volcán Lanín')
                ->where('certificados.1.salida.fecha_inicio', '2026-12-14')
                ->where('certificados.2.salida.fecha_inicio', '2026-12-25')
                ->where('hoy', '2026-12-09'));
    }

    public function test_el_mismo_dia_ordena_por_hora_de_salida(): void
    {
        $temprano = $this->salida($this->tronador, '2026-12-14', '06:00');
        $this->certificadoPendiente($temprano, '30000009');

        $this->assertSame(['30000001', '30000009', '30000002', '30000003'], $this->dnis());
    }

    public function test_regla_de_cuales_certificados_aparecen(): void
    {
        // No aparecen: ya verificado, de una reserva confirmada, y de una salida que ya terminó
        $this->certificadoPendiente($this->tronadorEn5Dias, '40000001', estadoCertificado: CertificadoMedico::ESTADO_VALIDO);
        $this->certificadoPendiente($this->tronadorEn5Dias, '40000002', estadoReserva: Reserva::ESTADO_CONFIRMADA);
        $this->certificadoPendiente($this->salida($this->tronador, '2026-12-08', '08:00'), '40000004');
        // Sí aparece, y primero: salida a menos de 12 horas, se verifica en el punto de encuentro (corrección 3)
        $this->certificadoPendiente($this->salida($this->tronador, '2026-12-09', '20:00'), '40000003');

        $this->assertSame(['40000003', '30000001', '30000002', '30000003'], $this->dnis());
    }

    public function test_los_que_pasaron_el_limite_van_primero_con_la_etiqueta_verificar_en_salida(): void
    {
        // Sale en 10 horas y otra que empezó hoy temprano y termina mañana: las dos pasaron el límite
        $this->certificadoPendiente($this->salida($this->tronador, '2026-12-09', '20:00'), '40000003');
        $enCurso = SalidaProgramada::factory()->create([
            'excursion_id' => $this->lanin->id,
            'fecha_inicio' => '2026-12-09',
            'fecha_fin' => '2026-12-10',
            'hora_de_salida' => '07:00',
            'estado' => SalidaProgramada::ESTADO_PROGRAMADA,
        ]);
        $this->certificadoPendiente($enCurso, '40000005');

        $this->listar()
            ->assertInertia(fn (Pagina $pagina) => $pagina
                ->where('certificados.0.participante.dni', '40000005')
                ->where('certificados.0.verificar_en_salida', true)
                ->where('certificados.1.participante.dni', '40000003')
                ->where('certificados.1.verificar_en_salida', true)
                ->where('certificados.2.participante.dni', '30000001')
                ->where('certificados.2.verificar_en_salida', false));

        // Los filtros de la corrección 2 siguen andando con ellos
        $this->assertSame(['40000003', '30000002'], $this->dnis(['excursion' => $this->tronador->id]));
    }

    // ---------- Filtros ----------

    public function test_filtra_por_excursion(): void
    {
        $this->assertSame(['30000001', '30000003'], $this->dnis(['excursion' => $this->lanin->id]));
        $this->assertSame(['30000002'], $this->dnis(['excursion' => $this->tronador->id]));
    }

    public function test_filtra_por_salida(): void
    {
        $this->assertSame(['30000002'], $this->dnis(['salida' => $this->tronadorEn5Dias->id]));
    }

    public function test_filtra_por_rango_de_fechas_de_inicio_inclusive(): void
    {
        $this->assertSame(['30000002', '30000003'], $this->dnis(['desde' => '2026-12-14']));
        $this->assertSame(['30000001', '30000002'], $this->dnis(['hasta' => '2026-12-14']));
        $this->assertSame(['30000002'], $this->dnis(['desde' => '2026-12-11', 'hasta' => '2026-12-24']));
    }

    public function test_accesos_rapidos_salen_manana_y_proximos_7_dias(): void
    {
        // "Salen mañana": desde = hasta = mañana
        $this->assertSame(['30000001'], $this->dnis(['desde' => '2026-12-10', 'hasta' => '2026-12-10']));
        // "Próximos 7 días": desde hoy hasta hoy + 7
        $this->assertSame(['30000001', '30000002'], $this->dnis(['desde' => '2026-12-09', 'hasta' => '2026-12-16']));
    }

    public function test_los_filtros_se_combinan(): void
    {
        $this->assertSame(['30000003'], $this->dnis(['excursion' => $this->lanin->id, 'desde' => '2026-12-11']));
        $this->assertSame([], $this->dnis(['excursion' => $this->tronador->id, 'salida' => $this->laninManana->id]));
    }

    public function test_devuelve_los_filtros_aplicados_para_conservarlos(): void
    {
        $this->listar(['excursion' => $this->lanin->id, 'desde' => '2026-12-11'])
            ->assertInertia(fn (Pagina $pagina) => $pagina
                ->where('filtros.excursion', (string) $this->lanin->id)
                ->where('filtros.desde', '2026-12-11')
                ->missing('filtros.hasta'));
    }

    public function test_hasta_no_puede_ser_anterior_a_desde(): void
    {
        $this->actingAs($this->administrativo)
            ->from(route('certificados.pendientes'))
            ->get(route('certificados.pendientes', ['desde' => '2026-12-20', 'hasta' => '2026-12-10']))
            ->assertSessionHasErrors(['hasta' => 'La fecha "hasta" no puede ser anterior a la fecha "desde".']);
    }

    // ---------- Opciones de los desplegables ----------

    public function test_los_desplegables_ofrecen_solo_lo_que_tiene_certificados_pendientes(): void
    {
        Excursion::factory()->create(['nombre' => 'Sin pendientes']);
        $this->salida($this->tronador, '2026-12-30'); // salida sin certificados

        $this->listar(['excursion' => $this->tronador->id]) // los filtros no achican las opciones
            ->assertInertia(fn (Pagina $pagina) => $pagina
                ->has('excursiones', 2)
                ->where('excursiones.0.nombre', 'Cerro Tronador')
                ->where('excursiones.1.nombre', 'Volcán Lanín')
                ->has('salidas', 3)
                ->where('salidas.0.id', $this->laninManana->id)
                ->where('salidas.0.excursion', 'Volcán Lanín')
                ->where('salidas.0.fecha_inicio', '2026-12-10')
                ->where('salidas.1.id', $this->tronadorEn5Dias->id)
                ->where('salidas.2.id', $this->laninEn16Dias->id));
    }

    public function test_el_cliente_no_puede_ver_el_listado(): void
    {
        $this->actingAs(User::factory()->create(['rol' => 'cliente']))
            ->get(route('certificados.pendientes'))
            ->assertForbidden();
    }
}
