<?php

namespace Tests\Feature;

use App\Models\BolsaMonto;
use App\Models\Homologacion;
use App\Models\RegistroFinanciero;
use App\Models\UnBolsa;
use App\Models\User;
use App\Services\DistribucionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AbrePeriodoCierre;
use Tests\TestCase;

/**
 * Bug reportado: al editar el "A distribuir" de Otros costos y guardar, el cambio no quedaba (ni en el
 * Excel de detalle). Causa: el formulario de esos montos había quedado SIN botón (el guardado global no
 * incluye esos inputs). Este test cubre el camino real: POST a guardarBolsaMontos → persiste en
 * BolsaMonto → el detalle (pantalla y Excel) vuelve a leer el valor guardado.
 */
class GuardarBolsaMontosPersisteTest extends TestCase
{
    use RefreshDatabase;
    use AbrePeriodoCierre; // abre el cierre 7/2026

    private int $mes = 7;
    private int $anio = 2026;

    private function operador(): User
    {
        return User::factory()->create([
            'rol'              => 'aux_costos',
            'permisos_modulos' => ['operacion' => 'editar'],
        ]);
    }

    private function sembrarBolsa(): void
    {
        UnBolsa::updateOrCreate(['codigo' => 'MTO00099'],
            ['nombre' => 'Mantenimiento administración', 'departamento' => 'mantenimiento', 'activo' => true]);
        RegistroFinanciero::create([
            'codigo_proyecto' => 'MTO00099', 'nombre_proyecto' => 'Mantenimiento administración',
            'cuenta_contable' => '14209501', 'cuenta_mayor' => 'Costos por aplicar',
            'tercero_dcto' => '900111', 'razon_social' => 'PROVEEDOR X',
            'tipo_documento' => 'CCC', 'documento' => '2462', 'fecha_docto' => '2026-07-15',
            'estado_er' => -1_000_000, 'valor_debito' => 1_000_000, 'valor_credito' => 0,
            'mes' => $this->mes, 'anio' => $this->anio,
        ]);
    }

    #[Test]
    public function guardar_el_a_distribuir_persiste_y_se_relee_en_el_detalle(): void
    {
        $this->sembrarBolsa();

        $resp = $this->actingAs($this->operador())->postJson(route('operativo.distribucion.bolsa-montos'), [
            'mes' => $this->mes, 'anio' => $this->anio, 'departamento' => 'mantenimiento',
            'monto' => ['MTO00099|14209501|900111|CCC-00002462' => '600.000'],
            'obs'   => ['MTO00099|14209501|900111|CCC-00002462' => 'parcial'],
        ]);

        $resp->assertOk()->assertJson(['ok' => true]);

        // Persistió en BolsaMonto con el valor y la observación.
        $this->assertDatabaseHas('bolsa_montos', [
            'mes' => $this->mes, 'anio' => $this->anio, 'un_codigo' => 'MTO00099',
            'cuenta_14' => '14209501', 'tercero' => '900111', 'documento' => 'CCC-00002462',
            'monto_distribuir' => 600000, 'observaciones' => 'parcial',
        ]);

        // El detalle (lo que arma el Excel) relee los $600.000 guardados, no el saldo completo.
        $periodo = Homologacion::periodo($this->anio, $this->mes);
        $det = (new DistribucionService())->detalleBolsaTerceros(['MTO00099'], $periodo, $this->anio, $this->mes, 'todo');
        $this->assertEqualsWithDelta(600_000, $det['MTO00099'][0]['monto_distribuir'], 1);
        $this->assertSame('parcial', $det['MTO00099'][0]['observaciones']);
    }

    #[Test]
    public function guardar_cero_en_a_distribuir_persiste_como_cero(): void
    {
        // Caso de Viviana: poner "A distribuir" = 0 (no distribuir nada este mes) debe quedar en 0,
        // no volver al saldo por defecto. El input llega en blanco (="") o "0"; ambos valen 0.
        $this->sembrarBolsa();

        $this->actingAs($this->operador())->postJson(route('operativo.distribucion.bolsa-montos'), [
            'mes' => $this->mes, 'anio' => $this->anio, 'departamento' => 'mantenimiento',
            'monto' => ['MTO00099|14209501|900111|CCC-00002462' => ''], // en blanco = 0
        ])->assertOk()->assertJson(['ok' => true]);

        $this->assertDatabaseHas('bolsa_montos', [
            'un_codigo' => 'MTO00099', 'cuenta_14' => '14209501', 'tercero' => '900111',
            'documento' => 'CCC-00002462', 'monto_distribuir' => 0,
        ]);

        // Al releer, el detalle debe mostrar 0 (no el saldo de 1.000.000).
        $periodo = Homologacion::periodo($this->anio, $this->mes);
        $det = (new DistribucionService())->detalleBolsaTerceros(['MTO00099'], $periodo, $this->anio, $this->mes, 'todo');
        $this->assertEqualsWithDelta(0, $det['MTO00099'][0]['monto_distribuir'], 1,
            'Un "A distribuir" guardado en 0 debe releerse como 0, no volver al saldo.');
    }

    #[Test]
    public function con_el_cierre_cerrado_no_guarda_y_responde_422(): void
    {
        $this->sembrarBolsa();
        \App\Models\CierrePeriodo::updateOrCreate(['mes' => $this->mes, 'anio' => $this->anio], ['abierto' => false]);

        $this->actingAs($this->operador())->postJson(route('operativo.distribucion.bolsa-montos'), [
            'mes' => $this->mes, 'anio' => $this->anio, 'departamento' => 'mantenimiento',
            'monto' => ['MTO00099|14209501|900111|CCC-00002462' => '600.000'],
        ])->assertStatus(422)->assertJson(['ok' => false]);

        $this->assertDatabaseMissing('bolsa_montos', ['un_codigo' => 'MTO00099']);
    }
}
