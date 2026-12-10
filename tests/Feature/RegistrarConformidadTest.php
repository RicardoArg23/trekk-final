<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Conformidad;
use App\Models\Excursion;
use App\Models\Paquete;
use App\Models\Reserva;
use App\Models\SalidaProgramada;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Pagina;
use Tests\TestCase;

/**
 * Pruebas del CU 20 - Registrar conformidad: la salida y el paquete se califican por separado.
 * Correr con: php artisan test --filter=RegistrarConformidadTest
 */
class RegistrarConformidadTest extends TestCase
{
    use RefreshDatabase;

    private Cliente $cliente;
    private Reserva $reserva;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite(); // las pruebas no necesitan el frontend compilado

        $this->cliente = Cliente::factory()->create();
        $this->reserva = $this->reserva(Reserva::ESTADO_REALIZADA);
    }

    private function reserva(string $estado, ?Cliente $cliente = null): Reserva
    {
        $salida = SalidaProgramada::factory()->create([
            'excursion_id' => Excursion::factory()->create()->id,
            'fecha_inicio' => now()->subDays(10)->toDateString(),
            'fecha_fin' => now()->subDays(9)->toDateString(),
            'estado' => SalidaProgramada::ESTADO_FINALIZADA,
        ]);

        return Reserva::factory()->create([
            'cliente_id' => ($cliente ?? $this->cliente)->id,
            'paquete_id' => Paquete::factory()->create(['salida_programada_id' => $salida->id])->id,
            'estado' => $estado,
        ]);
    }

    private function datos(array $cambios = []): array
    {
        return [
            'valoracion_salida' => 5,
            'comentario_salida' => 'El guía, excelente.',
            'valoracion_paquete' => 3,
            'comentario_paquete' => 'El refugio estaba lleno.',
            ...$cambios,
        ];
    }

    private function calificar(array $datos, ?Reserva $reserva = null)
    {
        return $this->actingAs($this->cliente->user)
            ->from(route('reservas.listar'))
            ->post(route('reservas.conformidad.guardar', $reserva ?? $this->reserva), $datos);
    }

    // ---------- Flujo normal ----------

    public function test_registra_por_separado_la_salida_y_el_paquete(): void
    {
        $this->calificar($this->datos())
            ->assertRedirect(route('reservas.listar'))
            ->assertSessionHas('exito')
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('conformidades', [
            'reserva_id' => $this->reserva->id,
            'valoracion_salida' => 5,
            'comentario_salida' => 'El guía, excelente.',
            'valoracion_paquete' => 3,
            'comentario_paquete' => 'El refugio estaba lleno.',
        ]);
    }

    public function test_los_comentarios_son_opcionales(): void
    {
        $this->calificar($this->datos(['comentario_salida' => '', 'comentario_paquete' => null]))
            ->assertSessionHasNoErrors();

        $conformidad = $this->reserva->conformidad()->sole();
        $this->assertNull($conformidad->comentario_salida);
        $this->assertNull($conformidad->comentario_paquete);
        $this->assertSame(5, $conformidad->valoracion_salida);
        $this->assertSame(3, $conformidad->valoracion_paquete);
    }

    // ---------- Validaciones ----------

    public function test_las_dos_valoraciones_son_obligatorias(): void
    {
        $this->calificar($this->datos(['valoracion_salida' => null, 'valoracion_paquete' => null]))
            ->assertSessionHasErrors([
                'valoracion_salida' => 'Calificá la salida con una a cinco estrellas.',
                'valoracion_paquete' => 'Calificá el paquete con una a cinco estrellas.',
            ]);

        $this->calificar($this->datos(['valoracion_paquete' => null]))
            ->assertSessionHasErrors('valoracion_paquete')
            ->assertSessionDoesntHaveErrors('valoracion_salida');

        $this->assertDatabaseCount('conformidades', 0);
    }

    public function test_las_valoraciones_van_de_1_a_5(): void
    {
        $this->calificar($this->datos(['valoracion_salida' => 0, 'valoracion_paquete' => 6]))
            ->assertSessionHasErrors([
                'valoracion_salida' => 'La puntuación mínima es 1.',
                'valoracion_paquete' => 'La puntuación máxima es 5.',
            ]);

        $this->assertDatabaseCount('conformidades', 0);
    }

    public function test_cada_comentario_admite_hasta_1000_caracteres(): void
    {
        $this->calificar($this->datos(['comentario_salida' => str_repeat('a', 1001), 'comentario_paquete' => str_repeat('b', 1000)]))
            ->assertSessionHasErrors(['comentario_salida' => 'El comentario no puede superar los 1000 caracteres.'])
            ->assertSessionDoesntHaveErrors('comentario_paquete');

        $this->assertDatabaseCount('conformidades', 0);

        $this->calificar($this->datos(['comentario_salida' => str_repeat('a', 1000)]))->assertSessionHasNoErrors();
    }

    // ---------- Reglas de la conformidad ----------

    public function test_es_una_sola_por_reserva_y_no_se_puede_editar(): void
    {
        $this->calificar($this->datos())->assertSessionHasNoErrors();

        $this->calificar($this->datos(['valoracion_salida' => 1, 'valoracion_paquete' => 1]))
            ->assertSessionHas('error', 'No se puede registrar la conformidad en este momento.');

        $conformidad = $this->reserva->conformidad()->sole();
        $this->assertSame(5, $conformidad->valoracion_salida);
        $this->assertSame(3, $conformidad->valoracion_paquete);
    }

    public function test_solo_se_califican_reservas_realizadas(): void
    {
        foreach ([Reserva::ESTADO_PENDIENTE, Reserva::ESTADO_CONFIRMADA, Reserva::ESTADO_CANCELADA] as $estado) {
            $this->calificar($this->datos(), $this->reserva($estado))
                ->assertSessionHas('error', 'No se puede registrar la conformidad en este momento.');
        }

        $this->assertDatabaseCount('conformidades', 0);
    }

    public function test_no_se_califica_una_reserva_ajena(): void
    {
        $ajena = $this->reserva(Reserva::ESTADO_REALIZADA, Cliente::factory()->create());

        $this->calificar($this->datos(), $ajena)
            ->assertSessionHas('error', 'No tenés permiso para calificar esta reserva.');

        $this->assertDatabaseCount('conformidades', 0);
    }

    // ---------- Mis reservas ----------

    public function test_mis_reservas_muestra_las_dos_valoraciones(): void
    {
        $this->calificar($this->datos(['comentario_paquete' => null]));

        $this->actingAs($this->cliente->user)
            ->get(route('reservas.listar'))
            ->assertInertia(fn (Pagina $pagina) => $pagina
                ->where('reservas.0.tiene_conformidad', true)
                ->where('reservas.0.conformidad', [
                    'valoracion_salida' => 5,
                    'comentario_salida' => 'El guía, excelente.',
                    'valoracion_paquete' => 3,
                    'comentario_paquete' => null,
                ]));
    }

    public function test_mis_reservas_sin_calificar_no_trae_conformidad(): void
    {
        $this->actingAs($this->cliente->user)
            ->get(route('reservas.listar'))
            ->assertInertia(fn (Pagina $pagina) => $pagina
                ->where('reservas.0.tiene_conformidad', false)
                ->where('reservas.0.conformidad', null));
    }

    // ---------- Migración ----------

    public function test_la_migracion_conserva_las_conformidades_existentes(): void
    {
        $migracion = require database_path('migrations/2026_12_10_120000_separar_valoraciones_de_conformidades.php');

        // Conformidad con el formato anterior (una sola valoración por reserva)
        $migracion->down();
        DB::table('conformidades')->insert([
            'reserva_id' => $this->reserva->id,
            'valoracion' => 4,
            'comentario' => 'Muy lindo todo.',
        ]);

        $migracion->up();

        $conformidad = Conformidad::sole();
        $this->assertSame(4, $conformidad->valoracion_salida);
        $this->assertSame('Muy lindo todo.', $conformidad->comentario_salida);
        $this->assertSame(4, $conformidad->valoracion_paquete);
        $this->assertNull($conformidad->comentario_paquete);
    }
}
