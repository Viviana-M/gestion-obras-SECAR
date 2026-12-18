<?php

namespace Tests\Feature;

use App\Models\AplicacionCosto;
use App\Models\Distribucion;
use App\Models\RegistroFinanciero;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Consulta "Obras por corte": lista todas las obras del departamento a un corte con sus valores reales
 * distribuidos, pendiente, estado y margen del mes. Respeta la visibilidad por departamento.
 */
class ConsultaCorteTest extends TestCase
{
    use RefreshDatabase;

    private function operador(): User
    {
        return User::factory()->create([
            'rol' => 'aux_costos', 'activo' => true, 'permisos_modulos' => ['operacion' => 'editar'],
        ]);
    }

    private function seedObra(): Distribucion
    {
        RegistroFinanciero::create(['codigo_proyecto' => 'C-5001', 'nombre_proyecto' => 'OBRA CINCO MIL UNO',
            'cuenta_contable' => '41350100', 'cuenta_mayor' => 'Ingreso', 'estado_er' => 1_000_000,
            'valor_debito' => 0, 'valor_credito' => 0, 'mes' => 11, 'anio' => 2026]);
        RegistroFinanciero::create(['codigo_proyecto' => 'C-5001', 'nombre_proyecto' => 'OBRA CINCO MIL UNO',
            'cuenta_contable' => '14200105', 'cuenta_mayor' => 'Costos por aplicar', 'estado_er' => -300_000,
            'valor_debito' => 0, 'valor_credito' => 0, 'mes' => 11, 'anio' => 2026]);

        $d = Distribucion::create(['mes' => 11, 'anio' => 2026, 'departamento' => 'mantenimiento',
            'tipo' => 'obras', 'version' => 1, 'estado' => 'borrador', 'reemplazada' => false]);
        AplicacionCosto::create(['distribucion_id' => $d->id, 'mes' => 11, 'anio' => 2026,
            'codigo_proyecto' => 'C-5001', 'cuenta_14' => '14200105', 'cuenta_61' => '61',
            'monto_aplicar' => 200_000, 'es_provision' => false, 'estado' => 'borrador']);

        return $d;
    }

    #[Test]
    public function lista_la_obra_con_sus_valores_reales_del_corte(): void
    {
        $this->seedObra();

        $filas = $this->actingAs($this->operador())
            ->get('/operativo/consulta-corte?mes=11&anio=2026&departamento=mantenimiento')
            ->assertOk()->viewData('filas');

        $f = collect($filas)->firstWhere('codigo', 'C-5001');
        $this->assertNotNull($f);
        $this->assertEqualsWithDelta(200_000, $f['distribuido'], 1); // valor distribuido real (no la precarga)
        $this->assertEqualsWithDelta(200_000, $f['total'], 1);
        $this->assertEqualsWithDelta(100_000, $f['pendiente'], 1);   // 300k pendiente − 200k distribuido
        $this->assertSame('parcial', $f['estado']);                  // facturó este mes
        $this->assertEqualsWithDelta(800_000, $f['margen_pesos'], 1); // 1.000.000 − 200.000
        $this->assertEqualsWithDelta(80.0, $f['margen_pct'], 0.1);
        $this->assertSame('verde', $f['nivel']);                     // 80% ≥ umbral mantenimiento
    }

    #[Test]
    public function acumula_los_valores_de_meses_anteriores_hasta_el_corte(): void
    {
        // Octubre: distribución enviada con 100k propio + ingreso 400k.
        $dOct = Distribucion::create(['mes' => 10, 'anio' => 2026, 'departamento' => 'mantenimiento',
            'tipo' => 'obras', 'version' => 1, 'estado' => 'enviado', 'reemplazada' => false]);
        AplicacionCosto::create(['distribucion_id' => $dOct->id, 'mes' => 10, 'anio' => 2026,
            'codigo_proyecto' => 'C-ACUM', 'cuenta_14' => '14200105', 'cuenta_61' => '61',
            'monto_aplicar' => 100_000, 'es_provision' => false, 'estado' => 'enviado']);
        RegistroFinanciero::create(['codigo_proyecto' => 'C-ACUM', 'nombre_proyecto' => 'Acum',
            'cuenta_contable' => '41350100', 'cuenta_mayor' => 'Ingreso', 'estado_er' => 400_000,
            'valor_debito' => 0, 'valor_credito' => 0, 'mes' => 10, 'anio' => 2026]);

        // Noviembre: distribución (borrador) con 200k propio + ingreso 600k.
        $dNov = Distribucion::create(['mes' => 11, 'anio' => 2026, 'departamento' => 'mantenimiento',
            'tipo' => 'obras', 'version' => 1, 'estado' => 'borrador', 'reemplazada' => false]);
        AplicacionCosto::create(['distribucion_id' => $dNov->id, 'mes' => 11, 'anio' => 2026,
            'codigo_proyecto' => 'C-ACUM', 'cuenta_14' => '14200105', 'cuenta_61' => '61',
            'monto_aplicar' => 200_000, 'es_provision' => false, 'estado' => 'borrador']);
        RegistroFinanciero::create(['codigo_proyecto' => 'C-ACUM', 'nombre_proyecto' => 'Acum',
            'cuenta_contable' => '41350100', 'cuenta_mayor' => 'Ingreso', 'estado_er' => 600_000,
            'valor_debito' => 0, 'valor_credito' => 0, 'mes' => 11, 'anio' => 2026]);

        // Corte NOVIEMBRE: acumula octubre + noviembre.
        $filas = $this->actingAs($this->operador())
            ->get('/operativo/consulta-corte?mes=11&anio=2026&departamento=mantenimiento')
            ->assertOk()->viewData('filas');

        $f = collect($filas)->firstWhere('codigo', 'C-ACUM');
        $this->assertEqualsWithDelta(300_000, $f['distribuido'], 1); // 100k (oct) + 200k (nov)
        $this->assertEqualsWithDelta(300_000, $f['total'], 1);
        $this->assertEqualsWithDelta(1_000_000, $f['margen_pesos'] + $f['total'], 1); // ingreso acum = 400k+600k = 1.000.000
        $this->assertEqualsWithDelta(700_000, $f['margen_pesos'], 1); // 1.000.000 − 300.000

        // Corte OCTUBRE: solo octubre (100k), no noviembre.
        $filasOct = $this->actingAs($this->operador())
            ->get('/operativo/consulta-corte?mes=10&anio=2026&departamento=mantenimiento')
            ->assertOk()->viewData('filas');
        $this->assertEqualsWithDelta(100_000, collect($filasOct)->firstWhere('codigo', 'C-ACUM')['distribuido'], 1);
    }

    #[Test]
    public function el_excel_se_descarga(): void
    {
        $this->seedObra();

        $this->actingAs($this->operador())
            ->get('/operativo/consulta-corte/excel?mes=11&anio=2026&departamento=mantenimiento')
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }

    #[Test]
    public function un_usuario_de_instalaciones_solo_consulta_su_departamento(): void
    {
        // Obra de mantenimiento; un usuario de instalaciones no debe verla (se fuerza su departamento).
        $this->seedObra();
        $dirInst = User::factory()->create([
            'rol' => 'aux_costos', 'activo' => true,
            'permisos_modulos' => ['operacion' => 'editar', 'dep_instalaciones' => 'ver'],
        ]);

        $resp = $this->actingAs($dirInst)
            ->get('/operativo/consulta-corte?mes=11&anio=2026&departamento=mantenimiento')
            ->assertOk();

        // Aunque pida mantenimiento en la URL, la consulta se fuerza a instalaciones (su departamento).
        $this->assertSame('instalaciones', $resp->viewData('departamento'));
        $this->assertNull(collect($resp->viewData('filas'))->firstWhere('codigo', 'C-5001'));
    }
}
