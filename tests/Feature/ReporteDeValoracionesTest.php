<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Empleado;
use App\Models\Excursion;
use App\Models\Paquete;
use App\Models\Reserva;
use App\Models\SalidaProgramada;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Pagina;
use Tests\TestCase;

/**
 * Pruebas del CU 27 - Generar reporte periódico, pestaña "Valoraciones" (RN-04): por excursión
 * y por salida, sin período, con la valoración de la salida y la del paquete (CU 20).
 * Correr con: php artisan test --filter=ReporteDeValoracionesTest
 */
class ReporteDeValoracionesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Excursion $laguna;
    private SalidaProgramada $octubre;
    private SalidaProgramada $noviembre;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite(); // las pruebas no necesitan el frontend compilado
        $this->travelTo('2026-12-10 10:00:00');

        $this->admin = User::factory()->create(['rol' => 'admin']);
        $this->laguna = Excursion::factory()->create(['nombre' => 'Laguna de los Tres']);

        $this->octubre = $this->salida($this->laguna, '2026-10-20', 'Pedro Quiroga', ['Ana Sosa']);
        $this->noviembre = $this->salida($this->laguna, '2026-11-15', 'Lucía Vera');

        // Octubre: salida 5, 4 y 3 (promedio 4); paquete 2, 3 y 4 (promedio 3); una reserva sin calificar
        $this->reserva($this->octubre, 'Juan', [5, 2, 'Guía excelente', 'La vianda, escasa']);
        $this->reserva($this->octubre, 'Sofía', [4, 3]);
        $this->reserva($this->octubre, 'Martín', [3, 4, null, 'Buen refugio']);
        $this->reserva($this->octubre, 'Lucas');
        // Noviembre: salida 2, paquete 5
        $this->reserva($this->noviembre, 'Diego', [2, 5, 'Se perdió el rumbo']);
    }

    private function salida(Excursion $excursion, string $inicio, string $guia, array $asistentes = [], string $estado = SalidaProgramada::ESTADO_FINALIZADA): SalidaProgramada
    {
        $salida = SalidaProgramada::factory()->create([
            'excursion_id' => $excursion->id,
            'fecha_inicio' => $inicio,
            'fecha_fin' => date('Y-m-d', strtotime($inicio.' +1 day')),
            'estado' => $estado,
        ]);
        [$nombre, $apellido] = explode(' ', $guia);
        $salida->empleados()->attach(Empleado::factory()->create(compact('nombre', 'apellido'))->id, ['rol' => 'GUIA']);
        foreach ($asistentes as $asistente) {
            [$nombre, $apellido] = explode(' ', $asistente);
            $salida->empleados()->attach(Empleado::factory()->create(compact('nombre', 'apellido'))->id, ['rol' => 'ASISTENTE']);
        }

        return $salida;
    }

    /** Reserva de la salida y, si se indica, su conformidad: [salida, paquete, comentario salida, comentario paquete]. */
    private function reserva(SalidaProgramada $salida, string $cliente, ?array $conformidad = null, string $estado = Reserva::ESTADO_REALIZADA): Reserva
    {
        $reserva = Reserva::factory()->create([
            'cliente_id' => Cliente::factory()->create(['nombre' => $cliente, 'apellido' => 'Pérez'])->id,
            'paquete_id' => Paquete::factory()->create(['salida_programada_id' => $salida->id, 'nombre' => 'Clásico'])->id,
            'estado' => $estado,
        ]);
        if ($conformidad) {
            $reserva->conformidad()->create([
                'valoracion_salida' => $conformidad[0],
                'valoracion_paquete' => $conformidad[1],
                'comentario_salida' => $conformidad[2] ?? null,
                'comentario_paquete' => $conformidad[3] ?? null,
            ]);
            $this->travel(1)->minutes(); // cada valoración, un poco más reciente que la anterior
        }

        return $reserva;
    }

    private function ver(array $parametros = [])
    {
        return $this->actingAs($this->admin)->get(route('admin.reportes.valoraciones', $parametros));
    }

    private function exportar(array $parametros)
    {
        return $this->actingAs($this->admin)->get(route('admin.reportes.valoraciones.exportar', $parametros));
    }

    // ---------- Pantalla ----------

    public function test_sin_elegir_nada_muestra_las_opciones_por_excursion(): void
    {
        $cerro = Excursion::factory()->create(['nombre' => 'Cerro Catedral']);
        $this->salida($cerro, '2027-01-10', 'Ana Gómez', estado: SalidaProgramada::ESTADO_PROGRAMADA);
        $this->salida(Excursion::factory()->create(['nombre' => 'Volcán Lanín']), '2026-09-01', 'Rita Paz');

        $this->ver()
            ->assertOk()
            ->assertInertia(fn (Pagina $pagina) => $pagina
                ->component('Admin/Reportes/Valoraciones')
                ->where('vista', 'excursion')
                // Solo las excursiones con alguna salida finalizada, por nombre
                ->where('excursiones', [
                    ['id' => $this->laguna->id, 'nombre' => 'Laguna de los Tres'],
                    ['id' => Excursion::where('nombre', 'Volcán Lanín')->value('id'), 'nombre' => 'Volcán Lanín'],
                ])
                // Solo las salidas finalizadas, de la más reciente a la más antigua
                ->where('salidas.0.id', $this->noviembre->id)
                ->where('salidas.1.id', $this->octubre->id)
                ->has('salidas', 3)
                ->where('reporteExcursion', null)
                ->where('reporteSalida', null));
    }

    // ---------- Por excursión ----------

    public function test_por_excursion_promedios_cantidad_y_distribucion(): void
    {
        $this->ver(['vista' => 'excursion', 'excursion' => $this->laguna->id])
            ->assertInertia(fn (Pagina $pagina) => $pagina
                ->where('seleccion.excursion', $this->laguna->id)
                ->where('reporteExcursion.excursion.nombre', 'Laguna de los Tres')
                // Salida: (5 + 4 + 3 + 2) / 4 = 3,5; paquete: (2 + 3 + 4 + 5) / 4 = 3,5
                ->where('reporteExcursion.resumen.promedio_salida', 3.5)
                ->where('reporteExcursion.resumen.promedio_paquete', 3.5)
                ->where('reporteExcursion.resumen.valoraciones', 4)
                ->where('reporteExcursion.resumen.distribucion_salida', ['1' => 0, '2' => 1, '3' => 1, '4' => 1, '5' => 1])
                ->where('reporteExcursion.resumen.distribucion_paquete', ['1' => 0, '2' => 1, '3' => 1, '4' => 1, '5' => 1]));
    }

    public function test_por_excursion_lista_sus_salidas_finalizadas_con_guia_y_promedios(): void
    {
        // Una salida programada de la misma excursión no aparece
        $this->salida($this->laguna, '2027-02-01', 'Otro Guía', estado: SalidaProgramada::ESTADO_PROGRAMADA);

        $this->ver(['excursion' => $this->laguna->id])
            ->assertInertia(fn (Pagina $pagina) => $pagina
                ->has('reporteExcursion.salidas', 2)
                ->where('reporteExcursion.salidas.0', [
                    'id' => $this->noviembre->id,
                    'fecha_inicio' => '2026-11-15',
                    'fecha_fin' => '2026-11-16',
                    'guia' => 'Lucía Vera',
                    'promedio_salida' => 2,
                    'promedio_paquete' => 5,
                    'valoraciones' => 1,
                    'realizadas' => 1,
                ])
                ->where('reporteExcursion.salidas.1.guia', 'Pedro Quiroga')
                ->where('reporteExcursion.salidas.1.promedio_salida', 4)   // (5 + 4 + 3) / 3
                ->where('reporteExcursion.salidas.1.promedio_paquete', 3)  // (2 + 3 + 4) / 3
                ->where('reporteExcursion.salidas.1.valoraciones', 3)
                ->where('reporteExcursion.salidas.1.realizadas', 4));
    }

    public function test_solo_cuentan_las_reservas_realizadas_de_salidas_finalizadas(): void
    {
        // Una conformidad de una reserva cancelada no cuenta (no debería existir, pero no se suma)
        $this->reserva($this->octubre, 'Pablo', [1, 1], Reserva::ESTADO_CANCELADA);

        $this->ver(['excursion' => $this->laguna->id])
            ->assertInertia(fn (Pagina $pagina) => $pagina
                ->where('reporteExcursion.resumen.valoraciones', 4)
                ->where('reporteExcursion.resumen.distribucion_salida.1', 0));
    }

    public function test_una_excursion_sin_salidas_finalizadas_da_error(): void
    {
        $sinFinalizadas = Excursion::factory()->create();

        $this->ver(['excursion' => $sinFinalizadas->id])
            ->assertOk()
            ->assertInertia(fn (Pagina $pagina) => $pagina
                ->where('reporteExcursion', null)
                ->where('error', 'La excursión elegida no tiene salidas finalizadas.'));
    }

    // ---------- Por salida ----------

    public function test_por_salida_guia_asistentes_promedios_y_todas_las_valoraciones(): void
    {
        $this->ver(['vista' => 'salida', 'salida' => $this->octubre->id])
            ->assertOk()
            ->assertInertia(fn (Pagina $pagina) => $pagina
                ->where('vista', 'salida')
                ->where('seleccion.salida', $this->octubre->id)
                ->where('reporteSalida.salida.excursion', 'Laguna de los Tres')
                ->where('reporteSalida.salida.guia', 'Pedro Quiroga')
                ->where('reporteSalida.salida.asistentes', ['Ana Sosa'])
                ->where('reporteSalida.resumen.promedio_salida', 4)
                ->where('reporteSalida.resumen.promedio_paquete', 3)
                ->where('reporteSalida.resumen.valoraciones', 3)
                ->where('reporteSalida.resumen.realizadas', 4)
                // Todas las valoraciones, de la más reciente a la más antigua, con el cliente
                ->has('reporteSalida.valoraciones', 3)
                ->where('reporteSalida.valoraciones.0.cliente', 'Martín Pérez')
                ->where('reporteSalida.valoraciones.0.comentario_salida', null)
                ->where('reporteSalida.valoraciones.0.comentario_paquete', 'Buen refugio')
                ->where('reporteSalida.valoraciones.2.cliente', 'Juan Pérez')
                ->where('reporteSalida.valoraciones.2.valoracion_salida', 5)
                ->where('reporteSalida.valoraciones.2.comentario_salida', 'Guía excelente')
                ->where('reporteSalida.valoraciones.2.valoracion_paquete', 2)
                ->where('reporteSalida.valoraciones.2.comentario_paquete', 'La vianda, escasa')
                ->where('reporteSalida.valoraciones.2.paquete', 'Clásico'));
    }

    public function test_una_salida_no_finalizada_da_error(): void
    {
        $programada = $this->salida($this->laguna, '2027-01-10', 'Otro Guía', estado: SalidaProgramada::ESTADO_PROGRAMADA);

        $this->ver(['vista' => 'salida', 'salida' => $programada->id])
            ->assertOk()
            ->assertInertia(fn (Pagina $pagina) => $pagina
                ->where('reporteSalida', null)
                ->where('error', 'La salida elegida no existe o no está finalizada.'));
    }

    public function test_una_salida_finalizada_sin_valoraciones(): void
    {
        $sinCalificar = $this->salida($this->laguna, '2026-09-01', 'Rita Paz');
        $this->reserva($sinCalificar, 'Lucas');

        $this->ver(['vista' => 'salida', 'salida' => $sinCalificar->id])
            ->assertInertia(fn (Pagina $pagina) => $pagina
                ->where('reporteSalida.resumen.promedio_salida', null)
                ->where('reporteSalida.resumen.promedio_paquete', null)
                ->where('reporteSalida.resumen.valoraciones', 0)
                ->where('reporteSalida.resumen.realizadas', 1)
                ->has('reporteSalida.valoraciones', 0));
    }

    // ---------- Exportación ----------

    public function test_exporta_en_csv_el_reporte_por_excursion(): void
    {
        $respuesta = $this->exportar(['vista' => 'excursion', 'excursion' => $this->laguna->id])
            ->assertOk()
            ->assertDownload("valoraciones-excursion-{$this->laguna->id}.csv");

        $csv = $respuesta->streamedContent();
        $this->assertStringContainsString('"Valoraciones de la excursión","Laguna de los Tres"', $csv);
        $this->assertStringContainsString('"Promedio de la salida",3.5', $csv);
        $this->assertStringContainsString('Estrellas,Salida,Paquete', $csv);
        $this->assertStringContainsString('2026-11-15,2026-11-16,"Lucía Vera",2,5,1,1', $csv);
        $this->assertStringContainsString('2026-10-20,2026-10-21,"Pedro Quiroga",4,3,3,4', $csv);
    }

    public function test_exporta_en_csv_el_reporte_por_salida_con_todos_los_comentarios(): void
    {
        $respuesta = $this->exportar(['vista' => 'salida', 'salida' => $this->octubre->id])
            ->assertOk()
            ->assertDownload("valoraciones-salida-{$this->octubre->id}.csv");

        $csv = $respuesta->streamedContent();
        $this->assertStringContainsString('Guía,"Pedro Quiroga"', $csv);
        $this->assertStringContainsString('Asistentes,"Ana Sosa"', $csv);
        $this->assertStringContainsString('"Juan Pérez",Clásico,5,"Guía excelente",2,"La vianda, escasa"', $csv);
        $this->assertStringContainsString('"Sofía Pérez",Clásico,4,,3,', $csv);
        $this->assertStringContainsString('"Martín Pérez",Clásico,3,,4,"Buen refugio"', $csv);
    }

    public function test_exportar_sin_elegir_vuelve_a_la_pantalla_con_un_aviso(): void
    {
        $this->exportar(['vista' => 'salida'])
            ->assertRedirect(route('admin.reportes.valoraciones', ['vista' => 'salida']))
            ->assertSessionHas('error', 'Elegí una excursión o una salida para exportar sus valoraciones.');
    }

    // ---------- Acceso ----------

    public function test_el_cliente_no_puede_ver_las_valoraciones(): void
    {
        $cliente = Cliente::factory()->create();

        $this->actingAs($cliente->user)->get(route('admin.reportes.valoraciones'))->assertForbidden();
        $this->actingAs($cliente->user)
            ->get(route('admin.reportes.valoraciones.exportar', ['excursion' => $this->laguna->id]))
            ->assertForbidden();
    }
}
