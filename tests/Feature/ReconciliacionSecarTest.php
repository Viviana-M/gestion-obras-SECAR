<?php

namespace Tests\Feature;

use App\Models\RegistroFinanciero;
use App\Services\ReconciliacionSecarService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReconciliacionSecarTest extends TestCase
{
    use RefreshDatabase;

    private function mo(string $un, string $cuenta, string $nit, string $razon, float $er, int $mes, string $fecha): void
    {
        RegistroFinanciero::create([
            'codigo_proyecto' => $un, 'cuenta_contable' => $cuenta, 'cuenta_mayor' => 'Costos por aplicar',
            'tercero_dcto' => $nit, 'razon_social' => $razon, 'fecha_docto' => $fecha,
            'estado_er' => $er, 'valor_debito' => 0, 'valor_credito' => 0,
            'mes' => $mes, 'anio' => 2026, 'origen' => 'biable',
        ]);
    }

    private function sembrarEscenario(): void
    {
        // Todo en MTO00099 / 14200506.
        $this->mo('MTO00099', '14200506', '111', 'PERSONA A', -100, 1, '20260115'); // cargo enero
        $this->mo('MTO00099', '14200506', '222', 'PERSONA B', -200, 2, '20260215'); // cargo febrero
        $this->mo('MTO00099', '14200506', ReconciliacionSecarService::SECAR_NIT, 'SECAR', 250, 3, '20260331'); // reverso bajo SECAR (flota)
        // Persona C: cargo con su propio reverso (neto 0) -> ya cruzado, se respeta
        $this->mo('MTO00099', '14200506', '333', 'PERSONA C', -50, 3, '20260310');
        $this->mo('MTO00099', '14200506', '333', 'PERSONA C', 50, 3, '20260311');
        // Persona D: cargo del mes en curso (octubre) -> queda pendiente
        $this->mo('MTO00099', '14200506', '444', 'PERSONA D', -80, 10, '20261015');
    }

    private function sum(string $nit): float
    {
        return (float) RegistroFinanciero::where('codigo_proyecto', 'MTO00099')
            ->where('cuenta_contable', '14200506')->where('tercero_dcto', $nit)->sum('estado_er');
    }

    private function netoCuenta(): float
    {
        return (float) RegistroFinanciero::where('codigo_proyecto', 'MTO00099')
            ->where('cuenta_contable', '14200506')->sum('estado_er');
    }

    public function test_plan_cruza_fifo_deja_curso_y_respeta_ya_cruzados(): void
    {
        $this->sembrarEscenario();
        $svc = new ReconciliacionSecarService();
        $plan = $svc->planificar(2026, 10, ['MTO00099'], ['14200506']);
        $r = $plan['resumen'];

        $this->assertEquals(250, $r['secar_credito']);
        $this->assertEquals(250, $r['cruza']);                 // SECAR se consume entero
        $this->assertEquals(0, $r['secar_sobra']);
        $this->assertEquals(50, $r['backlog_pre_queda']);      // B quedó -50 sin cubrir (300 - 250)
        $this->assertEquals(80, $r['mes_curso_pend']);         // D (octubre) queda pendiente
        $this->assertEquals(1, $r['ya_cruzados']);             // C respetado
        $this->assertEquals(2, $r['n_ajustes']);               // A y B

        // FIFO: A (enero) primero y completo (100); B (febrero) parcial (150).
        $aj = collect($plan['ajustes'])->keyBy('tercero');
        $this->assertEquals(100, $aj['111']['monto']);
        $this->assertEquals(150, $aj['222']['monto']);
    }

    public function test_aplicar_conserva_neto_y_cruza_terceros(): void
    {
        $this->sembrarEscenario();
        $svc = new ReconciliacionSecarService();
        $netoAntes = $this->netoCuenta();
        $this->assertEquals(-130, $netoAntes); // -100-200+250-50+50-80

        $plan = $svc->planificar(2026, 10, ['MTO00099'], ['14200506']);
        $filas = $svc->aplicar($plan['ajustes'], 2026, 10);
        $this->assertEquals(4, $filas); // 2 ajustes x 2 patas

        // Conservación: el neto de la (UN, cuenta) NO cambia.
        $this->assertEqualsWithDelta($netoAntes, $this->netoCuenta(), 0.01);

        // Atribución por tercero tras el cruce:
        $this->assertEqualsWithDelta(0,   $this->sum('111'), 0.01); // A cruzado
        $this->assertEqualsWithDelta(-50, $this->sum('222'), 0.01); // B queda -50
        $this->assertEqualsWithDelta(0,   $this->sum(ReconciliacionSecarService::SECAR_NIT), 0.01); // SECAR en 0
        $this->assertEqualsWithDelta(-80, $this->sum('444'), 0.01); // D (octubre) intacto pendiente
    }

    public function test_aplicar_es_idempotente(): void
    {
        $this->sembrarEscenario();
        $svc = new ReconciliacionSecarService();
        $plan = $svc->planificar(2026, 10, ['MTO00099'], ['14200506']);

        $svc->aplicar($plan['ajustes'], 2026, 10);
        $netoTrasUna = $this->netoCuenta();
        // Re-aplicar no debe duplicar: borra la corrida previa y vuelve a insertar.
        $svc->aplicar($plan['ajustes'], 2026, 10);
        $this->assertEqualsWithDelta($netoTrasUna, $this->netoCuenta(), 0.01);
        $this->assertEquals(4, RegistroFinanciero::where('descripcion', 'like', ReconciliacionSecarService::MARCA.'%')->count());
    }
}
