<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Excursion;
use App\Models\Paquete;
use App\Models\Reserva;
use App\Models\SalidaProgramada;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Pagina;
use Tests\TestCase;

/**
 * Pruebas del CU 27 - Generar reporte periódico.
 * Correr con: php artisan test --filter=GenerarReportePeriodicoTest
 */
class GenerarReportePeriodicoTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite(); // las pruebas no necesitan el frontend compilado

        $this->admin = User::factory()->create(['rol' => 'admin']);
    }

    /** Reserva de una salida que termina en $fin, con sus participantes y, si se indica, su conformidad. */
    private function reserva(
        Cliente $cliente,
        Excursion $excursion,
        string $fin,
        int $participantes = 1,
        ?int $valoracion = null,
        ?string $comentario = null,
        string $estado = Reserva::ESTADO_REALIZADA,
    ): Reserva {
        $salida = SalidaProgramada::factory()->create([
            'excursion_id' => $excursion->id,
            'fecha_inicio' => date('Y-m-d', strtotime($fin.' -2 days')),
            'fecha_fin' => $fin,
            'estado' => 'FINALIZADA',
        ]);
        $reserva = Reserva::factory()->create([
            'cliente_id' => $cliente->id,
            'paquete_id' => Paquete::factory()->create(['salida_programada_id' => $salida->id])->id,
            'estado' => $estado,
        ]);

        foreach (range(1, $participantes) as $i) {
            $reserva->participantes()->create([
                'dni' => '3000000'.$i,
                'nombre' => 'Nombre',
                'apellido' => 'Apellido',
                'fecha_nacimiento' => '1990-01-01',
                'estado_requisito_medico' => 'NO_REQUERIDO',
            ]);
        }

        if ($valoracion) {
            // CU 20: el paquete se califica aparte, con otro valor; el reporte usa la valoración de la salida
            $reserva->conformidad()->create([
                'valoracion_salida' => $valoracion,
                'comentario_salida' => $comentario,
                'valoracion_paquete' => 1,
                'comentario_paquete' => 'Comentario sobre el paquete',
            ]);
        }

        return $reserva;
    }

    private function generar(string $desde, string $hasta)
    {
        return $this->actingAs($this->admin)
            ->get(route('admin.reportes.generar', ['fecha_inicio' => $desde, 'fecha_fin' => $hasta]));
    }

    // ---------- Flujo normal ----------

    public function test_1_2_el_sistema_muestra_la_pantalla_que_solicita_el_periodo(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.reportes.index'))
            ->assertOk()
            ->assertInertia(fn (Pagina $pagina) => $pagina
                ->component('Admin/Reportes/Periodico')
                ->where('reporte', null));
    }

    public function test_5_a_9_genera_los_tres_reportes_ordenados(): void
    {
        $ana = Cliente::factory()->create(['nombre' => 'Ana', 'apellido' => 'Paz', 'dni' => '30111222']);
        $beto = Cliente::factory()->create(['nombre' => 'Beto']);
        $lago = Excursion::factory()->create(['nombre' => 'Laguna Esmeralda']);
        $cerro = Excursion::factory()->create(['nombre' => 'Cerro Tronador']);

        $this->reserva($ana, $lago, '2026-03-10', participantes: 2, valoracion: 4, comentario: 'Muy lindo');
        $this->reserva($ana, $cerro, '2026-03-20', participantes: 1, valoracion: 5);
        $this->reserva($beto, $lago, '2026-03-15', participantes: 3, valoracion: 2, comentario: 'Hizo frío');

        $this->generar('2026-03-01', '2026-03-31')
            ->assertOk()
            ->assertInertia(fn (Pagina $pagina) => $pagina
                ->component('Admin/Reportes/Periodico')
                ->where('reporte.total_reservas', 3)
                // RN-02: Ana tiene 2 reservas realizadas, Beto 1
                ->where('reporte.clientes_frecuentes.0', [
                    'nombre' => 'Ana', 'apellido' => 'Paz', 'dni' => '30111222', 'reservas' => 2,
                ])
                ->where('reporte.clientes_frecuentes.1.nombre', 'Beto')
                // RN-03: Laguna 2 + 3 = 5 participantes, Cerro 1
                ->where('reporte.actividades_frecuentes', [
                    ['excursion' => 'Laguna Esmeralda', 'participantes' => 5],
                    ['excursion' => 'Cerro Tronador', 'participantes' => 1],
                ])
                // RN-04: Cerro 5, Laguna (4 + 2) / 2 = 3, con los comentarios.
                // Usa la valoración y el comentario de la salida, no los del paquete (CU 20)
                ->where('reporte.conformidad.0.excursion', 'Cerro Tronador')
                ->where('reporte.conformidad.0.valoracion_promedio', 5)
                ->has('reporte.conformidad.0.comentarios', 0)
                ->where('reporte.conformidad.1.valoracion_promedio', 3)
                ->where('reporte.conformidad.1.valoraciones', 2)
                ->has('reporte.conformidad.1.comentarios', 2)
                ->where('reporte.conformidad.1.comentarios', fn ($comentarios) => collect($comentarios)
                    ->pluck('comentario')->sort()->values()->all() === ['Hizo frío', 'Muy lindo']));
    }

    public function test_rn_01_solo_cuentan_las_realizadas_con_fecha_de_fin_dentro_del_periodo(): void
    {
        $cliente = Cliente::factory()->create();
        $excursion = Excursion::factory()->create();

        $this->reserva($cliente, $excursion, '2026-03-01');  // fin justo en el inicio del período: entra
        $this->reserva($cliente, $excursion, '2026-03-31');  // fin justo en el fin del período: entra
        $this->reserva($cliente, $excursion, '2026-04-01');  // termina después: no entra
        $this->reserva($cliente, $excursion, '2026-02-28');  // termina antes: no entra
        $this->reserva($cliente, $excursion, '2026-03-15', estado: Reserva::ESTADO_CONFIRMADA);
        $this->reserva($cliente, $excursion, '2026-03-15', estado: Reserva::ESTADO_CANCELADA);

        $this->generar('2026-03-01', '2026-03-31')
            ->assertInertia(fn (Pagina $pagina) => $pagina
                ->where('reporte.total_reservas', 2)
                ->where('reporte.clientes_frecuentes.0.reservas', 2));
    }

    public function test_rn_04_las_reservas_sin_conformidad_no_cuentan_en_el_promedio(): void
    {
        $cliente = Cliente::factory()->create();
        $excursion = Excursion::factory()->create();
        $this->reserva($cliente, $excursion, '2026-03-10', valoracion: 4);
        $this->reserva($cliente, $excursion, '2026-03-12');

        $this->generar('2026-03-01', '2026-03-31')
            ->assertInertia(fn (Pagina $pagina) => $pagina
                ->where('reporte.conformidad.0.valoracion_promedio', 4)
                ->where('reporte.conformidad.0.valoraciones', 1));
    }

    public function test_rn_04_los_comentarios_van_del_mas_reciente_al_mas_antiguo(): void
    {
        $excursion = Excursion::factory()->create(['nombre' => 'Laguna Esmeralda']);
        foreach (['Primero', 'Segundo', 'Tercero', 'Cuarto'] as $i => $comentario) {
            $this->travelTo("2026-04-0".($i + 1).' 10:00:00'); // se registran en días distintos
            $this->reserva(Cliente::factory()->create(), $excursion, '2026-03-10', valoracion: 4, comentario: $comentario);
        }
        $this->travelBack();

        // La pantalla muestra los 3 primeros de la lista (los últimos registrados); vienen todos
        $this->generar('2026-03-01', '2026-03-31')
            ->assertInertia(fn (Pagina $pagina) => $pagina
                ->has('reporte.conformidad.0.comentarios', 4)
                ->where('reporte.conformidad.0.comentarios.0.comentario', 'Cuarto')
                ->where('reporte.conformidad.0.comentarios.1.comentario', 'Tercero')
                ->where('reporte.conformidad.0.comentarios.2.comentario', 'Segundo')
                ->where('reporte.conformidad.0.comentarios.3.comentario', 'Primero'));

        // El CSV trae todos los comentarios
        $csv = $this->actingAs($this->admin)
            ->get(route('admin.reportes.exportar', ['fecha_inicio' => '2026-03-01', 'fecha_fin' => '2026-03-31']))
            ->streamedContent();
        $this->assertStringContainsString('Cuarto | Tercero | Segundo | Primero', $csv);
    }

    public function test_10_exporta_el_reporte_en_csv(): void
    {
        $this->reserva(Cliente::factory()->create(['nombre' => 'Ana']), Excursion::factory()->create(['nombre' => 'Laguna Esmeralda']), '2026-03-10', valoracion: 4);

        $respuesta = $this->actingAs($this->admin)
            ->get(route('admin.reportes.exportar', ['fecha_inicio' => '2026-03-01', 'fecha_fin' => '2026-03-31']))
            ->assertOk()
            ->assertDownload('reporte-periodico-2026-03-01-al-2026-03-31.csv');

        $csv = $respuesta->streamedContent();
        $this->assertStringContainsString('Reporte de clientes frecuentes', $csv);
        $this->assertStringContainsString('Reservas realizadas', $csv);
        $this->assertStringContainsString('Ana', $csv);
        $this->assertStringContainsString('Laguna Esmeralda', $csv);
    }

    // ---------- Alternativos ----------

    public function test_3_1_falta_alguna_de_las_fechas(): void
    {
        $this->generar('', '2026-03-31')
            ->assertSessionHasErrors(['fecha_inicio' => 'Debe ingresar ambas fechas del período a consultar.']);

        $this->generar('2026-03-01', '')
            ->assertSessionHasErrors(['fecha_fin' => 'Debe ingresar ambas fechas del período a consultar.']);
    }

    public function test_3_2_la_fecha_de_inicio_es_posterior_a_la_de_fin(): void
    {
        $this->generar('2026-04-01', '2026-03-01')
            ->assertSessionHasErrors(['fecha_fin' => 'La fecha de inicio debe ser anterior o igual a la fecha de fin.']);
    }

    public function test_no_se_pueden_elegir_fechas_futuras(): void
    {
        $this->travelTo('2026-06-15 10:00:00');

        // Solo la de fin es futura
        $this->generar('2026-06-01', '2026-06-16')
            ->assertSessionHasErrors(['fecha_fin' => 'La fecha de fin no puede ser futura: el reporte solo incluye salidas que ya terminaron.'])
            ->assertSessionDoesntHaveErrors('fecha_inicio');

        // Las dos son futuras
        $this->generar('2026-06-20', '2026-06-30')
            ->assertSessionHasErrors([
                'fecha_inicio' => 'La fecha de inicio no puede ser futura: el reporte solo incluye salidas que ya terminaron.',
                'fecha_fin' => 'La fecha de fin no puede ser futura: el reporte solo incluye salidas que ya terminaron.',
            ]);

        // La exportación valida lo mismo
        $this->actingAs($this->admin)
            ->get(route('admin.reportes.exportar', ['fecha_inicio' => '2026-06-01', 'fecha_fin' => '2026-07-01']))
            ->assertSessionHasErrors('fecha_fin');
    }

    public function test_un_periodo_invalido_no_redirige_al_mismo_reporte(): void
    {
        // Si la página anterior es el mismo reporte inválido (por ejemplo, al recargarlo),
        // volver "atrás" lo redirigiría a sí mismo sin fin: vuelve a la pantalla del período.
        $this->travelTo('2026-06-15 10:00:00');
        $url = route('admin.reportes.generar', ['fecha_inicio' => '2026-06-01', 'fecha_fin' => '2026-06-20']);

        $this->actingAs($this->admin)
            ->from($url)
            ->get($url)
            ->assertRedirect(route('admin.reportes.index', ['fecha_inicio' => '2026-06-01', 'fecha_fin' => '2026-06-20']))
            ->assertSessionHasErrors('fecha_fin');

        // La pantalla del período no valida, así que no hay bucle, y conserva las fechas ingresadas
        $this->actingAs($this->admin)
            ->get(route('admin.reportes.index', ['fecha_inicio' => '2026-06-01', 'fecha_fin' => '2026-06-20']))
            ->assertOk()
            ->assertInertia(fn (Pagina $pagina) => $pagina
                ->where('reporte', null)
                ->where('periodo', ['desde' => '2026-06-01', 'hasta' => '2026-06-20']));
    }

    public function test_el_periodo_puede_terminar_hoy(): void
    {
        $this->travelTo('2026-06-15 10:00:00');
        $this->reserva(Cliente::factory()->create(), Excursion::factory()->create(), '2026-06-15');

        $this->generar('2026-06-01', '2026-06-15')
            ->assertSessionHasNoErrors()
            ->assertInertia(fn (Pagina $pagina) => $pagina->where('reporte.total_reservas', 1));

        $this->generar('2026-06-15', '2026-06-15')->assertSessionHasNoErrors();
    }

    public function test_3_3_no_hay_reservas_realizadas_en_el_periodo(): void
    {
        $this->generar('2026-03-01', '2026-03-31')
            ->assertOk()
            ->assertInertia(fn (Pagina $pagina) => $pagina
                ->where('reporte', null)
                ->where('error', 'No se encontraron datos para el período seleccionado.'));
    }

    // ---------- Precondición ----------

    public function test_el_cliente_no_puede_generar_reportes(): void
    {
        $cliente = Cliente::factory()->create();

        $this->actingAs($cliente->user)->get(route('admin.reportes.index'))->assertForbidden();
        $this->actingAs($cliente->user)
            ->get(route('admin.reportes.generar', ['fecha_inicio' => '2026-03-01', 'fecha_fin' => '2026-03-31']))
            ->assertForbidden();
    }
}
