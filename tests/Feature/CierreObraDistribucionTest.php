<?php

namespace Tests\Feature;

use App\Models\ObraEstado;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AbrePeriodoCierre;
use Tests\TestCase;

/**
 * Al CERRAR una obra desde la distribución se registra la fecha de cierre (por defecto el último día
 * del mes que se distribuye), y esa obra queda visible en la distribución de ESE mes.
 */
class CierreObraDistribucionTest extends TestCase
{
    use RefreshDatabase;
    use AbrePeriodoCierre; // abre el cierre 7/2026

    private function operador(): User
    {
        return User::factory()->create([
            'rol' => 'aux_costos', 'activo' => true, 'permisos_modulos' => ['operacion' => 'editar'],
        ]);
    }

    #[Test]
    public function cerrar_una_obra_en_la_distribucion_fija_la_fecha_al_ultimo_dia_del_mes(): void
    {
        $op = $this->operador();

        // Se cierra C-500 en la distribución de julio (sin saldo 1420 → no se degrada a parcial).
        $this->actingAs($op)->post(route('operativo.distribucion.guardar'), [
            'accion' => 'guardar', 'mes' => 7, 'anio' => 2026, 'departamento' => 'mantenimiento',
            'estado_obra' => ['C-500' => 'cerrada'],
        ])->assertRedirect();

        $oe = ObraEstado::where('codigo_proyecto', 'C-500')->first();
        $this->assertNotNull($oe);
        $this->assertSame('cerrada', $oe->estado);
        $this->assertSame('2026-07-31', $oe->fecha_cierre?->toDateString(), 'La fecha de cierre por defecto = último día del mes.');

        // Y queda visible en la distribución de julio (cerrada ESTE mes).
        $jul = $this->actingAs($op)
            ->get('/operativo/distribucion?mes=7&anio=2026&departamento=mantenimiento')
            ->assertOk()->getContent();
        $this->assertStringContainsString('id="card-C-500"', $jul);
    }

    #[Test]
    public function reabrir_una_obra_limpia_su_fecha_de_cierre(): void
    {
        $op = $this->operador();
        ObraEstado::create(['codigo_proyecto' => 'C-501', 'estado' => 'cerrada', 'fecha_cierre' => '2026-07-31']);

        $this->actingAs($op)->post(route('operativo.distribucion.guardar'), [
            'accion' => 'guardar', 'mes' => 7, 'anio' => 2026, 'departamento' => 'mantenimiento',
            'estado_obra' => ['C-501' => 'abierta'],
        ])->assertRedirect();

        $oe = ObraEstado::where('codigo_proyecto', 'C-501')->first();
        $this->assertSame('abierta', $oe->estado);
        $this->assertNull($oe->fecha_cierre, 'Al reabrir se limpia la fecha de cierre.');
    }
}
