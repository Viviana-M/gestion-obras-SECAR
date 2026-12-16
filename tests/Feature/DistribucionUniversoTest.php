<?php

namespace Tests\Feature;

use App\Models\AplicacionCosto;
use App\Models\Distribucion;
use App\Models\FichaProyecto;
use App\Models\ProyectoCerrado;
use App\Models\RegistroFinanciero;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AbrePeriodoCierre;
use Tests\TestCase;

/**
 * Universo de órdenes de la Distribución: traer TODAS las órdenes no cerradas con actividad (saldo
 * 1420, ingreso del mes o ficha activa), y EXCLUIR las bolsas de apoyo (ADM00099, …).
 */
class DistribucionUniversoTest extends TestCase
{
    use RefreshDatabase;
    use AbrePeriodoCierre;

    private function operador(): User
    {
        return User::factory()->create([
            'rol' => 'aux_costos', 'activo' => true, 'permisos_modulos' => ['operacion' => 'editar'],
        ]);
    }

    private function admin(): User
    {
        return User::factory()->create(['rol' => 'admin', 'activo' => true]);
    }

    private function rf(string $cod, string $cuentaMayor, float $er, string $cc, int $mes = 6, int $anio = 2026): void
    {
        RegistroFinanciero::create([
            'codigo_proyecto' => $cod, 'nombre_proyecto' => 'Obra '.$cod, 'cuenta_contable' => $cc,
            'cuenta_mayor' => $cuentaMayor, 'estado_er' => $er, 'valor_debito' => 0, 'valor_credito' => 0,
            'mes' => $mes, 'anio' => $anio,
        ]);
    }

    #[Test]
    public function adm00099_no_aparece_ni_en_la_vista_admin(): void
    {
        // ADM00099 con saldo real en 1420: NO filtra por prefijo en la vista admin, pero debe quedar
        // fuera por ser bolsa de apoyo.
        $this->rf('ADM00099', 'Costos por aplicar', -500000, '14200105');
        $this->rf('C0001', 'Costos por aplicar', -100, '14200105'); // obra normal, para que haya lista

        $html = $this->actingAs($this->admin())
            ->get('/operativo/distribucion?mes=7&anio=2026')
            ->assertOk()->getContent();

        $this->assertStringNotContainsString('id="card-ADM00099"', $html);
        $this->assertStringContainsString('id="card-C0001"', $html);
    }

    #[Test]
    public function una_orden_con_ficha_activa_sin_saldo_ni_ingreso_aparece_en_cero(): void
    {
        FichaProyecto::create(['codigo_proyecto' => 'C0050', 'nombre_obra' => 'Sin actividad', 'activa' => true]);
        $this->rf('C0001', 'Costos por aplicar', -100, '14200105'); // ancla para la lista

        $html = $this->actingAs($this->operador())
            ->get('/operativo/distribucion?mes=7&anio=2026&departamento=mantenimiento')
            ->assertOk()->getContent();

        $this->assertStringContainsString('id="card-C0050"', $html); // ficha activa → aparece (en 0)
    }

    #[Test]
    public function una_orden_con_ingreso_pero_sin_saldo_1420_aparece(): void
    {
        $this->rf('C0060', 'Ingreso', 900000, '41350100', 7, 2026); // ingreso del mes, sin 1420
        $this->rf('C0001', 'Costos por aplicar', -100, '14200105');

        $html = $this->actingAs($this->operador())
            ->get('/operativo/distribucion?mes=7&anio=2026&departamento=mantenimiento')
            ->assertOk()->getContent();

        $this->assertStringContainsString('id="card-C0060"', $html);
    }

    #[Test]
    public function una_ot_facturada_en_mes_anterior_sin_costo_sigue_visible(): void
    {
        // "OT facturada sin costo": facturó en un mes ANTERIOR (ingreso acumulado), este mes no tiene
        // saldo 1420 ni ingreso del mes ni ficha activa. Sigue ABIERTA/PARCIAL, así que DEBE verse.
        $this->rf('C0061', 'Ingreso', 1200000, '41350100', 5, 2026); // ingreso en MAYO (antes del corte)
        $this->rf('C0001', 'Costos por aplicar', -100, '14200105');   // ancla para la lista

        $html = $this->actingAs($this->operador())
            ->get('/operativo/distribucion?mes=7&anio=2026&departamento=mantenimiento')
            ->assertOk()->getContent();

        $this->assertStringContainsString('id="card-C0061"', $html);
    }

    #[Test]
    public function una_obra_marcada_abierta_a_mano_sin_actividad_aparece(): void
    {
        // Sin ingreso, sin costo, sin ficha: solo marcada ABIERTA en ObraEstado. Debe verse.
        \App\Models\ObraEstado::create(['codigo_proyecto' => 'C0062', 'estado' => 'abierta']);
        $this->rf('C0001', 'Costos por aplicar', -100, '14200105'); // ancla

        $html = $this->actingAs($this->operador())
            ->get('/operativo/distribucion?mes=7&anio=2026&departamento=mantenimiento')
            ->assertOk()->getContent();

        $this->assertStringContainsString('id="card-C0062"', $html);
    }

    #[Test]
    public function una_obra_cerrada_ya_trabajada_en_el_borrador_sigue_apareciendo(): void
    {
        $op = $this->operador();
        // C0080 cerrada, pero con una aplicación guardada DENTRO de un borrador.
        ProyectoCerrado::create(['codigo_proyecto' => 'C0080', 'tipo_cierre' => 'total', 'user_id' => $op->id]);
        $this->rf('C0001', 'Costos por aplicar', -100, '14200105'); // ancla para la lista

        $dist = Distribucion::create([
            'mes' => 7, 'anio' => 2026, 'departamento' => 'mantenimiento', 'tipo' => 'obras',
            'version' => 1, 'estado' => 'borrador', 'edicion_habilitada' => false,
        ]);
        AplicacionCosto::create([
            'distribucion_id' => $dist->id, 'mes' => 7, 'anio' => 2026, 'codigo_proyecto' => 'C0080',
            'cuenta_14' => '14200105', 'cuenta_61' => '61350105', 'categoria' => 'OTROS COSTO',
            'nombre' => 'Trabajo', 'monto_aplicar' => 5000, 'es_provision' => false,
        ]);

        // Base/nueva (sin retomar el borrador): al estar DISTRIBUIDA este mes (tiene AplicacionCosto del
        // mes), la cerrada igual aparece para poder totalizar.
        $base = $this->actingAs($op)
            ->get('/operativo/distribucion?mes=7&anio=2026&departamento=mantenimiento&nuevo=1')
            ->assertOk()->getContent();
        $this->assertStringContainsString('id="card-C0080"', $base);

        // Dentro de ESE borrador: la cerrada SÍ aparece (trazabilidad de lo distribuido).
        $enBorr = $this->actingAs($op)
            ->get('/operativo/distribucion?dist='.$dist->id)
            ->assertOk()->getContent();
        $this->assertStringContainsString('id="card-C0080"', $enBorr);
    }

    #[Test]
    public function una_cerrada_este_mes_aparece_para_totalizar(): void
    {
        // GM cerrada EN ESTE MES (fecha_cierre en julio): debe aparecer en la distribución del mes para
        // poder totalizar. (nuevo=1 = sin retomar borrador, así que aparece por la fecha de cierre.)
        $op = $this->operador();
        ProyectoCerrado::create([
            'codigo_proyecto' => 'GM000048', 'tipo_cierre' => 'total',
            'fecha_cierre' => '2026-07-31', 'user_id' => $op->id,
        ]);
        $this->rf('GM000048', 'Ingreso', 1_500_000, '41350100', 7, 2026);
        $this->rf('C0001', 'Costos por aplicar', -100, '14200105'); // ancla para la lista

        $html = $this->actingAs($this->admin())
            ->get('/operativo/distribucion?mes=7&anio=2026&nuevo=1')
            ->assertOk()->getContent();

        $this->assertStringContainsString('id="card-GM000048"', $html);
    }

    #[Test]
    public function una_cerrada_distribuida_este_mes_aparece_para_totalizar(): void
    {
        // Cerrada (sin fecha de cierre de este mes) pero DISTRIBUIDA este mes (tiene AplicacionCosto del
        // mes): su saldo de 1420 se repartió, así que debe verse para totalizar aunque su neto sea 0.
        $op = $this->operador();
        ProyectoCerrado::create(['codigo_proyecto' => 'GM000062', 'tipo_cierre' => 'total', 'user_id' => $op->id]);
        $this->rf('C0001', 'Costos por aplicar', -100, '14200105'); // ancla
        $dist = Distribucion::create([
            'mes' => 7, 'anio' => 2026, 'departamento' => 'mantenimiento', 'tipo' => 'obras',
            'version' => 1, 'estado' => 'borrador', 'edicion_habilitada' => false,
        ]);
        AplicacionCosto::create([
            'distribucion_id' => $dist->id, 'mes' => 7, 'anio' => 2026, 'codigo_proyecto' => 'GM000062',
            'cuenta_14' => '14200105', 'cuenta_61' => '61350105', 'categoria' => 'OTROS COSTO',
            'nombre' => 'Distribuido', 'monto_aplicar' => 300000, 'es_provision' => false,
        ]);

        // nuevo=1 = sin retomar ese borrador; igual aparece por estar DISTRIBUIDA este mes.
        $html = $this->actingAs($this->admin())
            ->get('/operativo/distribucion?mes=7&anio=2026&nuevo=1')
            ->assertOk()->getContent();

        $this->assertStringContainsString('id="card-GM000062"', $html);
    }

    #[Test]
    public function una_cerrada_en_mes_anterior_sin_facturacion_no_aparece(): void
    {
        // GM cerrada en un mes ANTERIOR (fecha_cierre en junio) y SIN facturación este mes: NO debe
        // aparecer. (Si volviera a facturar este mes, se reabriría como parcial — ver la prueba de
        // reapertura; aquí no factura, así que sigue cerrada y oculta.)
        $op = $this->operador();
        ProyectoCerrado::create([
            'codigo_proyecto' => 'GM000060', 'tipo_cierre' => 'total',
            'fecha_cierre' => '2026-06-30', 'user_id' => $op->id,
        ]);
        $this->rf('GM000060', 'Ingreso', 1_200_000, '41350100', 6, 2026); // facturó en JUNIO, no este mes
        $this->rf('C0001', 'Costos por aplicar', -100, '14200105');        // ancla para la lista

        $html = $this->actingAs($this->admin())
            ->get('/operativo/distribucion?mes=7&anio=2026&nuevo=1')
            ->assertOk()->getContent();

        $this->assertStringNotContainsString('id="card-GM000060"', $html);
    }

    #[Test]
    public function una_cerrada_en_mes_anterior_que_factura_este_mes_se_reabre_parcial(): void
    {
        // Pedido del cliente: una cerrada de un mes anterior que vuelve a facturar ESTE mes se reabre y
        // se muestra como parcial (con alerta).
        $op = $this->operador();
        ProyectoCerrado::create([
            'codigo_proyecto' => 'GM000060', 'tipo_cierre' => 'total',
            'fecha_cierre' => '2026-06-30', 'user_id' => $op->id,
        ]);
        $this->rf('GM000060', 'Ingreso', 1_200_000, '41350100', 7, 2026); // factura ESTE mes → se reabre
        $this->rf('C0001', 'Costos por aplicar', -100, '14200105');        // ancla para la lista

        $resp = $this->actingAs($this->admin())
            ->get('/operativo/distribucion?mes=7&anio=2026&nuevo=1')->assertOk();

        $obras = $resp->viewData('obras');
        $this->assertArrayHasKey('GM000060', $obras);
        $this->assertSame('parcial', $obras['GM000060']['estado']);
        $this->assertTrue($obras['GM000060']['reabierta'] ?? false);
    }

    #[Test]
    public function una_ficha_inactiva_sin_actividad_no_aparece(): void
    {
        FichaProyecto::create(['codigo_proyecto' => 'C0070', 'nombre_obra' => 'Inactiva', 'activa' => false]);
        $this->rf('C0001', 'Costos por aplicar', -100, '14200105');

        $html = $this->actingAs($this->operador())
            ->get('/operativo/distribucion?mes=7&anio=2026&departamento=mantenimiento')
            ->assertOk()->getContent();

        $this->assertStringNotContainsString('id="card-C0070"', $html);
    }
}
