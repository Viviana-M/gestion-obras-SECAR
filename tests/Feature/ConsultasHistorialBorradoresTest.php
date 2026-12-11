<?php

namespace Tests\Feature;

use App\Models\AplicacionCosto;
use App\Models\Distribucion;
use App\Models\DistribucionVersion;
use App\Models\ObraEstado;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * "Mis distribuciones" muestra, por (mes, departamento), el historial de GUARDADOS de obras: cada
 * guardado/envío quedó como una versión con la foto de sus números (quién, cuándo, total, MC%). Así un
 * borrador guardado varias veces por distintas personas muestra cada guardado, y avisa si el vigente
 * luce incompleto frente a un guardado anterior más grande.
 */
class ConsultasHistorialBorradoresTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $nombre): User
    {
        return User::factory()->create(['name' => $nombre, 'rol' => 'aux_costos', 'activo' => true,
            'permisos_modulos' => ['operacion' => 'editar']]);
    }

    private function snap(float $distribuido, ?float $mcPct, int $obras): array
    {
        return [
            'mes' => 10, 'anio' => 2026, 'departamento' => 'mantenimiento',
            'todo' => ['ingreso' => 0, 'cat' => ['Distribuido por operaciones' => $distribuido], 'mc_pct' => $mcPct],
            'obras_count' => $obras,
        ];
    }

    #[Test]
    public function muestra_el_historial_de_guardados_y_avisa_si_el_vigente_luce_incompleto(): void
    {
        $nubia   = $this->user('Nubia');
        $brandon = $this->user('Brandon');

        // Un borrador de obras del período, guardado dos veces por distintas personas.
        $d = Distribucion::create([
            'mes' => 10, 'anio' => 2026, 'departamento' => 'mantenimiento', 'tipo' => 'obras',
            'version' => 1, 'estado' => 'borrador', 'edicion_habilitada' => false,
            'reemplazada' => false, 'guardado_por' => $brandon->id,
        ]);
        // Vigente: 1 obra distribuida (parcial, para que cuente).
        ObraEstado::updateOrCreate(['codigo_proyecto' => 'C-1'], ['estado' => 'parcial']);
        AplicacionCosto::create(['distribucion_id' => $d->id, 'mes' => 10, 'anio' => 2026,
            'codigo_proyecto' => 'C-1', 'cuenta_14' => '14200105', 'cuenta_61' => '61300105',
            'categoria' => 'MAT', 'nombre' => 'c', 'monto_aplicar' => 500, 'es_provision' => false, 'estado' => 'ok']);

        // Guardado 1 (anterior): Nubia, 6 obras / 6000. Guardado 2 (último): Brandon, 1 obra / 500.
        DistribucionVersion::create(['distribucion_id' => $d->id, 'evento' => 'guardado',
            'user_nombre' => 'Nubia', 'snapshot' => $this->snap(6000, 55.0, 6)]);
        DistribucionVersion::create(['distribucion_id' => $d->id, 'evento' => 'guardado',
            'user_nombre' => 'Brandon', 'snapshot' => $this->snap(500, 40.0, 1)]);

        $fila = collect($this->actingAs($brandon)->get(route('operativo.distribucion.consultas'))->viewData('filas'))
            ->firstWhere('departamento', 'mantenimiento');

        $this->assertNotNull($fila);
        $this->assertCount(2, $fila['historial']);               // dos guardados
        $this->assertSame(6, $fila['max_obras_historial']);      // el anterior tuvo 6
        $this->assertTrue($fila['incompleto']);                  // salta la alerta ámbar (vigente 1 << 6)

        // Último primero (orden por id desc): Brandon.
        $this->assertSame('Brandon', $fila['historial'][0]['usuario']);
        $this->assertSame('guardado', $fila['historial'][0]['evento']);
        $this->assertEqualsWithDelta(500, $fila['historial'][0]['total'], 1);
        $this->assertSame(1, $fila['historial'][0]['obras']);
        // El anterior: Nubia, 6 obras / 6000.
        $this->assertSame('Nubia', $fila['historial'][1]['usuario']);
        $this->assertSame(6, $fila['historial'][1]['obras']);
        $this->assertEqualsWithDelta(6000, $fila['historial'][1]['total'], 1);

        // En pantalla aparece el desplegable del historial de guardados y el aviso de incompleto.
        $html = $this->actingAs($brandon)->get(route('operativo.distribucion.consultas'))->getContent();
        $this->assertStringContainsString('Ver historial de guardados', $html);
        $this->assertStringContainsString('Revisá el historial por si quedó incompleto', $html);
    }
}
