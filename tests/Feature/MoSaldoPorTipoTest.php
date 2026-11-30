<?php

namespace Tests\Feature;

use App\Models\Homologacion;
use App\Models\ManoObraAsignacion;
use App\Models\RegistroFinanciero;
use App\Models\TerceroManoObra;
use App\Models\UnBolsa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AbrePeriodoCierre;
use Tests\TestCase;

/**
 * El "queda" por tercero de mano de obra debe reflejar TODAS las asignaciones guardadas del
 * mes/departamento, sin importar el filtro de tipo en pantalla. Al cambiar de tipo (contratos ↔
 * reparaciones) el saldo no debe reiniciarse al total.
 */
class MoSaldoPorTipoTest extends TestCase
{
    use RefreshDatabase;
    use AbrePeriodoCierre;

    private function operador(): User
    {
        return User::factory()->create([
            'rol' => 'aux_costos', 'activo' => true, 'permisos_modulos' => ['operacion' => 'editar'],
        ]);
    }

    private function obra(string $cod): void
    {
        RegistroFinanciero::create(['codigo_proyecto' => $cod, 'nombre_proyecto' => 'Obra '.$cod, 'cuenta_contable' => '41350100',
            'cuenta_mayor' => 'Ingreso', 'estado_er' => 5_000_000, 'valor_debito' => 0, 'valor_credito' => 0, 'mes' => 7, 'anio' => 2026]);
        RegistroFinanciero::create(['codigo_proyecto' => $cod, 'nombre_proyecto' => 'Obra '.$cod, 'cuenta_contable' => '14200105',
            'cuenta_mayor' => 'Costos por aplicar', 'estado_er' => -1_000_000, 'valor_debito' => 0, 'valor_credito' => 0, 'mes' => 7, 'anio' => 2026]);
    }

    private function escenario(): void
    {
        // Juan (personal de MO de mantenimiento) con 500k de MO en la bolsa MTOBOLSA.
        Homologacion::create(['cuenta_14' => '14200530', 'cuenta_61' => '73950505', 'nombre' => 'MO',
            'estructura' => 'MOI', 'vigente_desde' => 202001, 'version' => 1]);
        TerceroManoObra::create(['cedula' => '111', 'nombre' => 'Juan Perez', 'departamento' => 'mantenimiento', 'activo' => true]);
        UnBolsa::create(['codigo' => 'MTOBOLSA', 'departamento' => 'mantenimiento', 'nombre' => 'Bolsa MTO', 'activo' => true]);
        RegistroFinanciero::create(['codigo_proyecto' => 'MTOBOLSA', 'nombre_proyecto' => 'Bolsa', 'cuenta_contable' => '14200530',
            'cuenta_mayor' => 'Costos por aplicar', 'tercero_dcto' => '111', 'razon_social' => 'Juan Perez',
            'estado_er' => -500_000, 'valor_debito' => 0, 'valor_credito' => 0, 'mes' => 7, 'anio' => 2026, 'origen' => 'biable']);

        // Dos obras: C-1 (contrato) y R-1 (reparación).
        $this->obra('C-1');
        $this->obra('R-1');

        // Juan ya tiene 200k asignados (guardados) en C-1 (contrato).
        ManoObraAsignacion::create(['bolsa_un' => 'MTOBOLSA', 'cuenta_14' => '14200530', 'obra_destino' => 'C-1',
            'monto' => 200_000, 'mes' => 7, 'anio' => 2026, 'persona' => '111', 'tercero' => '111', 'tercero_nombre' => 'Juan Perez', 'origen' => 'manual']);
    }

    private function totalDe($resp, string $ced = '111'): float
    {
        $dep = $resp->viewData('moPersonasDep')['mantenimiento'] ?? [];
        return (float) ($dep[$ced]['total'] ?? -1);
    }

    #[Test]
    public function sin_filtro_el_total_es_el_completo_el_descuento_lo_hace_el_front(): void
    {
        $this->escenario();
        // Con tipo=todos, C-1 está en pantalla: su asignación está en el DOM y la descuenta el JS;
        // el total del servidor queda completo (500k).
        $resp = $this->actingAs($this->operador())->get('/operativo/distribucion?mes=7&anio=2026&departamento=mantenimiento&tipo=todos');
        $resp->assertOk();
        $this->assertEqualsWithDelta(500_000, $this->totalDe($resp), 1);
    }

    #[Test]
    public function al_filtrar_a_otro_tipo_el_total_ya_viene_neto_de_lo_asignado_fuera_de_pantalla(): void
    {
        $this->escenario();
        // Con tipo=reparacion, C-1 (contrato) NO está en pantalla: su MO asignada (200k) ya no está en
        // el DOM, así que el total del servidor viene neto (500k − 200k = 300k). El "queda" no se reinicia.
        $resp = $this->actingAs($this->operador())->get('/operativo/distribucion?mes=7&anio=2026&departamento=mantenimiento&tipo=reparacion');
        $resp->assertOk();
        $this->assertEqualsWithDelta(300_000, $this->totalDe($resp), 1);
    }

    #[Test]
    public function otros_costos_fija_el_inicial_desde_el_servidor_no_del_dom(): void
    {
        $this->escenario();
        $html = $this->actingAs($this->operador())
            ->get('/operativo/distribucion?mes=7&anio=2026&departamento=mantenimiento')
            ->assertOk()->getContent();

        // "Iniciaste con" de Otros costos se fija desde a_distribuir del servidor (no se recalcula del DOM).
        $this->assertStringContainsString('BOLSAS[c].a_distribuir', $html);
        $this->assertStringNotContainsString('yaDistribuidoBolsa', $html);
    }
}
