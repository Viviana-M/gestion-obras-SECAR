<?php

namespace Tests\Feature;

use App\Http\Controllers\Operativo\DistribucionCostosController;
use App\Models\CierrePeriodo;
use App\Models\Provision;
use App\Models\RegistroFinanciero;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Las provisiones solo cargan al plano y SUMAN al costo en el mes en que se registran. En meses
 * siguientes se arrastran como INFORMATIVAS (se ven para poder reversarlas) pero NO vuelven a sumar.
 * El reverso, cuando ocurre, resta en el mes del reverso (mismo criterio que el plano contable).
 */
class ProvisionArrastradaNoSumaTest extends TestCase
{
    use RefreshDatabase;

    private function operador(): User
    {
        return User::factory()->create([
            'rol' => 'aux_costos', 'activo' => true, 'permisos_modulos' => ['operacion' => 'editar'],
        ]);
    }

    /** Obra de instalaciones con ingreso y saldo en noviembre para que se liste y sea contabilizable. */
    private function seedObraNoviembre(string $cod): void
    {
        RegistroFinanciero::create(['codigo_proyecto' => $cod, 'nombre_proyecto' => 'Proy '.$cod,
            'cuenta_contable' => '41350100', 'cuenta_mayor' => 'Ingreso', 'estado_er' => 1_000_000,
            'valor_debito' => 0, 'valor_credito' => 0, 'mes' => 11, 'anio' => 2026]);
        RegistroFinanciero::create(['codigo_proyecto' => $cod, 'nombre_proyecto' => 'Proy '.$cod,
            'cuenta_contable' => '14200105', 'cuenta_mayor' => 'Costos por aplicar', 'estado_er' => -500_000,
            'valor_debito' => 0, 'valor_credito' => 0, 'mes' => 11, 'anio' => 2026]);
        CierrePeriodo::updateOrCreate(['mes' => 11, 'anio' => 2026], ['abierto' => true]);
    }

    private function provisionDetNoviembre(string $departamento): float
    {
        $resp = $this->actingAs($this->operador())
            ->get("/operativo/distribucion?mes=11&anio=2026&departamento={$departamento}")
            ->assertOk();
        return (float) ($resp->viewData('costoDetPorDepto')[$departamento]['provision'] ?? 0);
    }

    private function costoTotalResumenNoviembre(string $departamento): float
    {
        $m = new ReflectionMethod(DistribucionCostosController::class, 'construirResumen');
        $m->setAccessible(true);
        $datos = $m->invoke(app(DistribucionCostosController::class), 11, 2026, $departamento, [], []);
        return (float) $datos['todo']['costo_total'];
    }

    #[Test]
    public function una_provision_de_mes_anterior_no_vuelve_a_sumar_en_el_mes_actual(): void
    {
        $this->seedObraNoviembre('O-8001');
        // Provisión registrada en OCTUBRE (se arrastra activa a noviembre).
        Provision::create(['codigo_proyecto' => 'O-8001', 'departamento' => 'instalaciones',
            'cuenta_14' => '14200530', 'cuenta_26' => '26050604', 'monto' => 50_000,
            'descripcion' => 'Factura oct', 'mes' => 10, 'anio' => 2026, 'estado' => 'activa']);

        // En NOVIEMBRE no suma al costo (ya se cargó en octubre): el desglose de provisión es 0.
        $this->assertEqualsWithDelta(0, $this->provisionDetNoviembre('instalaciones'), 1);
        // Y el costo total del resumen de noviembre no incluye los 50k arrastrados.
        $this->assertEqualsWithDelta(0, $this->costoTotalResumenNoviembre('instalaciones'), 1);
    }

    #[Test]
    public function la_provision_arrastrada_sigue_visible_marcada_como_informativa(): void
    {
        $this->seedObraNoviembre('O-8001');
        Provision::create(['codigo_proyecto' => 'O-8001', 'departamento' => 'instalaciones',
            'cuenta_14' => '14200530', 'cuenta_26' => '26050604', 'monto' => 50_000,
            'mes' => 10, 'anio' => 2026, 'estado' => 'activa']);

        $html = $this->actingAs($this->operador())
            ->get('/operativo/distribucion?mes=11&anio=2026&departamento=instalaciones')
            ->assertOk()->getContent();

        $this->assertStringContainsString('activa desde 10/2026', $html);       // se sigue viendo
        $this->assertStringContainsString('informativa (no suma)', $html);      // marcada: no suma
    }

    #[Test]
    public function una_provision_registrada_este_mes_si_suma(): void
    {
        $this->seedObraNoviembre('O-8001');
        // Provisión NUEVA (registrada en noviembre) → sí suma al costo del mes.
        Provision::create(['codigo_proyecto' => 'O-8001', 'departamento' => 'instalaciones',
            'cuenta_14' => '14200530', 'cuenta_26' => '26050604', 'monto' => 50_000,
            'mes' => 11, 'anio' => 2026, 'estado' => 'activa']);

        $this->assertEqualsWithDelta(50_000, $this->provisionDetNoviembre('instalaciones'), 1);
        $this->assertEqualsWithDelta(50_000, $this->costoTotalResumenNoviembre('instalaciones'), 1);
    }

    #[Test]
    public function el_reverso_del_mes_resta_del_costo(): void
    {
        $this->seedObraNoviembre('O-8001');
        // Provisión de octubre, REVERSADA en noviembre: su reverso resta en noviembre.
        Provision::create(['codigo_proyecto' => 'O-8001', 'departamento' => 'instalaciones',
            'cuenta_14' => '14200530', 'cuenta_26' => '26050604', 'monto' => 50_000,
            'mes' => 10, 'anio' => 2026, 'estado' => 'reversada', 'reversada_mes' => 11, 'reversada_anio' => 2026]);

        $this->assertEqualsWithDelta(-50_000, $this->provisionDetNoviembre('instalaciones'), 1);
        $this->assertEqualsWithDelta(-50_000, $this->costoTotalResumenNoviembre('instalaciones'), 1);
    }
}
