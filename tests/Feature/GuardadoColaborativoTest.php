<?php

namespace Tests\Feature;

use App\Models\AplicacionCosto;
use App\Models\Distribucion;
use App\Models\RegistroFinanciero;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AbrePeriodoCierre;
use Tests\TestCase;

/**
 * Guardado colaborativo (merge por obra): dos personas en obras distintas suman al mismo borrador
 * sin pisarse; solo hay conflicto si DOS editan la MISMA obra.
 */
class GuardadoColaborativoTest extends TestCase
{
    use RefreshDatabase;
    use AbrePeriodoCierre;

    private function operador(): User
    {
        return User::factory()->create([
            'rol' => 'aux_costos', 'activo' => true, 'permisos_modulos' => ['operacion' => 'editar'],
        ]);
    }

    private function seedObra(string $cod): void
    {
        RegistroFinanciero::create(['codigo_proyecto' => $cod, 'nombre_proyecto' => 'Obra '.$cod,
            'cuenta_contable' => '41350100', 'cuenta_mayor' => 'Ingreso', 'estado_er' => 5000000,
            'valor_debito' => 0, 'valor_credito' => 0, 'mes' => 7, 'anio' => 2026]);
        RegistroFinanciero::create(['codigo_proyecto' => $cod, 'nombre_proyecto' => 'Obra '.$cod,
            'cuenta_contable' => '14200105', 'cuenta_mayor' => 'Costos por aplicar', 'estado_er' => -2000000,
            'valor_debito' => 0, 'valor_credito' => 0, 'mes' => 6, 'anio' => 2026]);
    }

    private function dist(): Distribucion
    {
        return Distribucion::create([
            'mes' => 7, 'anio' => 2026, 'departamento' => 'mantenimiento', 'tipo' => 'obras',
            'version' => 1, 'estado' => 'borrador', 'edicion_habilitada' => false, 'reemplazada' => false,
            'lock_version' => 1,
        ]);
    }

    private function aplicacionDe(Distribucion $d, string $cod, float $monto): void
    {
        AplicacionCosto::create(['distribucion_id' => $d->id, 'mes' => 7, 'anio' => 2026,
            'codigo_proyecto' => $cod, 'cuenta_14' => '14200105', 'cuenta_61' => '61300105',
            'categoria' => 'MAT', 'nombre' => 'c', 'monto_aplicar' => $monto, 'es_provision' => false,
            'estado' => 'borrador', 'user_id' => $this->operador()->id]);
    }

    private function sumObra(Distribucion $d, string $cod): float
    {
        return (float) AplicacionCosto::where('distribucion_id', $d->id)->where('codigo_proyecto', $cod)->sum('monto_aplicar');
    }

    #[Test]
    public function dos_personas_en_obras_distintas_suman_sin_pisarse(): void
    {
        $this->seedObra('C-1');
        $this->seedObra('C-2');
        $d = $this->dist();
        $this->aplicacionDe($d, 'C-1', 1000000); // A ya guardó la obra C-1

        // B (que entró después) edita SOLO C-2 y guarda (el form trae C-1 también, pero no editada).
        $this->actingAs($this->operador())->postJson(route('operativo.distribucion.guardar'), [
            'accion' => 'guardar', 'dist' => $d->id, 'mes' => 7, 'anio' => 2026, 'departamento' => 'mantenimiento',
            'lock_version' => 1, 'obras_editadas' => ['C-2'], 'obras_base' => ['C-2' => 0],
            'aplicar' => ['C-1' => ['14200105' => 1000000], 'C-2' => ['14200105' => 500000]],
        ])->assertOk()->assertJson(['ok' => true]);

        // C-1 (de A) se conserva y C-2 (de B) se agrega: ninguna se borra.
        $this->assertEqualsWithDelta(1000000, $this->sumObra($d, 'C-1'), 1);
        $this->assertEqualsWithDelta(500000, $this->sumObra($d, 'C-2'), 1);
    }

    #[Test]
    public function el_autoguardado_tambien_mergea_por_obra(): void
    {
        $this->seedObra('C-1');
        $this->seedObra('C-2');
        $d = $this->dist();
        $this->aplicacionDe($d, 'C-1', 1000000);

        $this->actingAs($this->operador())->postJson(route('operativo.distribucion.guardar'), [
            'auto' => '1', 'dist' => $d->id, 'mes' => 7, 'anio' => 2026, 'departamento' => 'mantenimiento',
            'lock_version' => 1, 'obras_editadas' => ['C-2'], 'obras_base' => ['C-2' => 0],
            'aplicar' => ['C-2' => ['14200105' => 300000]],
        ])->assertOk()->assertJson(['ok' => true]);

        $this->assertEqualsWithDelta(1000000, $this->sumObra($d, 'C-1'), 1); // intacta
        $this->assertEqualsWithDelta(300000, $this->sumObra($d, 'C-2'), 1);
    }

    #[Test]
    public function sin_dist_ni_candado_pero_editando_una_obra_mergea_y_no_borra_lo_del_otro(): void
    {
        // Caso real de pérdida: B abrió la página ANTES de que existiera el borrador, así que guarda
        // SIN ?dist y SIN lock_version. A ya había creado el borrador y guardado C-1. Antes, este
        // guardado "a ciegas" reutilizaba el borrador de A y borraba todo (legacy). Ahora, al marcar
        // la obra editada, mergea por obra: C-1 (de A) se conserva y C-2 (de B) se agrega.
        $this->seedObra('C-1');
        $this->seedObra('C-2');
        $d = $this->dist();
        $this->aplicacionDe($d, 'C-1', 1000000);

        $this->actingAs($this->operador())->postJson(route('operativo.distribucion.guardar'), [
            'accion' => 'guardar', 'mes' => 7, 'anio' => 2026, 'departamento' => 'mantenimiento',
            // sin 'dist', sin 'lock_version' (cliente que entró antes de que existiera el borrador)
            'obras_editadas' => ['C-2'], 'obras_base' => ['C-2' => 0],
            'aplicar' => ['C-2' => ['14200105' => 400000]],
        ])->assertOk()->assertJson(['ok' => true]);

        $this->assertEqualsWithDelta(1000000, $this->sumObra($d, 'C-1'), 1); // NO se borró
        $this->assertEqualsWithDelta(400000, $this->sumObra($d, 'C-2'), 1);
    }

    #[Test]
    public function sin_dist_ni_candado_y_sin_merge_no_puede_borrar_el_borrador_del_otro(): void
    {
        // Mismo origen, pero el envío NO marca obras editadas (guardado legacy "a ciegas"). Como el
        // borrador ya tiene trabajo de otra persona y el cliente no probó haberlo cargado, se trata
        // como candado desfasado: se RECHAZA (pide recargar) en vez de borrar lo del otro.
        $this->seedObra('C-1');
        $d = $this->dist();
        $this->aplicacionDe($d, 'C-1', 1000000);

        // Manual (no-auto): el servidor devuelve 302 con error en sesión y NO toca el borrador.
        $this->from(route('operativo.distribucion'))
            ->actingAs($this->operador())->post(route('operativo.distribucion.guardar'), [
            'accion' => 'guardar', 'mes' => 7, 'anio' => 2026, 'departamento' => 'mantenimiento',
            // sin 'dist', sin 'lock_version' y SIN obras_editadas → guardado legacy a ciegas
            'aplicar' => ['C-2' => ['14200105' => 400000]],
        ])->assertStatus(302)->assertSessionHas('error');

        // El trabajo de A sigue intacto: no se borró nada y C-2 no se guardó.
        $this->assertEqualsWithDelta(1000000, $this->sumObra($d, 'C-1'), 1);
        $this->assertEqualsWithDelta(0, $this->sumObra($d, 'C-2'), 1);

        // Y el autoguardado "a ciegas" sin merge sí responde 409 (para que el front avise y recargue).
        $this->actingAs($this->operador())->postJson(route('operativo.distribucion.guardar'), [
            'auto' => '1', 'mes' => 7, 'anio' => 2026, 'departamento' => 'mantenimiento',
            'aplicar' => ['C-2' => ['14200105' => 400000]],
        ])->assertStatus(409)->assertJson(['ok' => false, 'stale' => true]);
        $this->assertEqualsWithDelta(1000000, $this->sumObra($d, 'C-1'), 1);
    }

    #[Test]
    public function misma_obra_editada_por_dos_avisa_conflicto_sin_perder_el_resto(): void
    {
        $this->seedObra('C-1');
        $this->seedObra('C-2');
        $d = $this->dist();
        $this->aplicacionDe($d, 'C-1', 1000000); // valor ACTUAL de C-1 (lo dejó otra persona)
        $d->update(['lock_version' => 5]); // el servidor avanzó desde que B cargó (lock viejo = 1)

        // B cargó C-1 en 500.000 (base), pero el servidor ya tiene 1.000.000 → conflicto en C-1.
        // B además edita C-2 (sin conflicto): esa SÍ se guarda.
        $resp = $this->actingAs($this->operador())->postJson(route('operativo.distribucion.guardar'), [
            'accion' => 'guardar', 'dist' => $d->id, 'mes' => 7, 'anio' => 2026, 'departamento' => 'mantenimiento',
            'lock_version' => 1, // desfasado
            'obras_editadas' => ['C-1', 'C-2'], 'obras_base' => ['C-1' => 500000, 'C-2' => 0],
            'aplicar' => ['C-1' => ['14200105' => 999000], 'C-2' => ['14200105' => 700000]],
        ]);

        $resp->assertOk()->assertJson(['ok' => true]);
        $this->assertContains('C-1', $resp->json('conflictos')); // avisa solo de C-1

        // C-1 NO se sobreescribió (sigue en 1.000.000); C-2 sí se guardó (700.000).
        $this->assertEqualsWithDelta(1000000, $this->sumObra($d, 'C-1'), 1);
        $this->assertEqualsWithDelta(700000, $this->sumObra($d, 'C-2'), 1);
    }
}
