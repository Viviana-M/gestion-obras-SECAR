<?php

namespace Tests\Feature;

use App\Http\Controllers\Operativo\DistribucionCostosController;
use App\Models\AplicacionCosto;
use App\Models\Distribucion;
use App\Models\ProyectoCerrado;
use App\Models\RegistroFinanciero;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Pedido del cliente: un proyecto CERRADO que vuelve a FACTURAR se reabre y se muestra como PARCIAL en la
 * distribución de costos, con una alerta. No se reabre un cierre hecho este mismo mes (se respeta).
 */
class ReabrirCerradaConFacturacionTest extends TestCase
{
    use RefreshDatabase;

    private function operador(): User
    {
        return User::factory()->create([
            'rol' => 'aux_costos', 'activo' => true, 'permisos_modulos' => ['operacion' => 'editar'],
        ]);
    }

    private function cerrar(string $cod, string $fecha): void
    {
        ProyectoCerrado::create(['codigo_proyecto' => $cod, 'nombre_proyecto' => 'Obra '.$cod,
            'fecha_cierre' => $fecha, 'user_id' => $this->operador()->id]);
    }

    private function ingreso(string $cod, int $mes, float $monto): void
    {
        RegistroFinanciero::create(['codigo_proyecto' => $cod, 'nombre_proyecto' => 'Obra '.$cod,
            'cuenta_contable' => '41350100', 'cuenta_mayor' => 'Ingreso', 'estado_er' => $monto,
            'valor_debito' => 0, 'valor_credito' => 0, 'mes' => $mes, 'anio' => 2026]);
    }

    private function obras(): array
    {
        return $this->actingAs($this->operador())
            ->get('/operativo/distribucion?mes=11&anio=2026&departamento=mantenimiento')
            ->assertOk()->viewData('obras');
    }

    #[Test]
    public function una_cerrada_de_mes_anterior_que_factura_se_reabre_como_parcial(): void
    {
        // Cerrada contablemente en OCTUBRE, vuelve a facturar en NOVIEMBRE.
        $this->cerrar('C-9001', '2026-10-31');
        $this->ingreso('C-9001', 11, 1_000_000);

        $obras = $this->obras();
        $this->assertArrayHasKey('C-9001', $obras, 'La cerrada que factura debe aparecer en la distribución.');
        $this->assertSame('parcial', $obras['C-9001']['estado']);
        $this->assertTrue($obras['C-9001']['reabierta'] ?? false);

        // Aparece en el aviso superior y la tarjeta muestra la alerta.
        $resp = $this->actingAs($this->operador())
            ->get('/operativo/distribucion?mes=11&anio=2026&departamento=mantenimiento')->assertOk();
        $this->assertContains('C-9001', array_column($resp->viewData('reabiertas'), 'codigo'));
        $resp->assertSee('Reabierta (estaba cerrada)', false);
    }

    #[Test]
    public function una_cerrada_este_mismo_mes_no_se_reabre(): void
    {
        // Cerrada en NOVIEMBRE (este mes) y factura en noviembre: se respeta el cierre reciente.
        $this->cerrar('C-9002', '2026-11-30');
        $this->ingreso('C-9002', 11, 1_000_000);

        $obras = $this->obras();
        $this->assertSame('cerrada', $obras['C-9002']['estado']);
        $this->assertFalse($obras['C-9002']['reabierta'] ?? false);
    }

    #[Test]
    public function una_cerrada_sin_facturacion_sigue_cerrada_y_no_aparece(): void
    {
        // Cerrada en octubre, SIN facturación en noviembre: no se reabre (y no se lista).
        $this->cerrar('C-9003', '2026-10-31');
        $this->ingreso('C-9003', 10, 1_000_000); // facturó en octubre, no en noviembre

        $resp = $this->actingAs($this->operador())
            ->get('/operativo/distribucion?mes=11&anio=2026&departamento=mantenimiento')->assertOk();
        $this->assertNotContains('C-9003', array_column($resp->viewData('reabiertas'), 'codigo'));
    }

    #[Test]
    public function el_informe_por_obra_tambien_la_muestra_parcial(): void
    {
        $this->cerrar('C-9001', '2026-10-31');
        $this->ingreso('C-9001', 11, 1_000_000);

        // Distribución con una línea aplicada a C-9001 (para que entre al informe por obra).
        $d = Distribucion::create(['mes' => 11, 'anio' => 2026, 'departamento' => 'mantenimiento',
            'tipo' => 'obras', 'version' => 1, 'estado' => 'borrador', 'reemplazada' => false]);
        AplicacionCosto::create(['distribucion_id' => $d->id, 'mes' => 11, 'anio' => 2026,
            'codigo_proyecto' => 'C-9001', 'cuenta_14' => '14200105', 'cuenta_61' => '61',
            'monto_aplicar' => 200_000, 'es_provision' => false, 'estado' => 'borrador']);

        $m = new ReflectionMethod(DistribucionCostosController::class, 'detalleObrasDistribucion');
        $m->setAccessible(true);
        $det = $m->invoke(app(DistribucionCostosController::class), $d);

        $fila = collect($det['obras'])->firstWhere('codigo', 'C-9001');
        $this->assertNotNull($fila, 'La obra reabierta debe aparecer en el informe por obra.');
        $this->assertSame('parcial', $fila['estado']);
        $this->assertTrue($fila['reabierta']);
    }
}
