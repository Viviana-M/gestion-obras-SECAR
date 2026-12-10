<?php

namespace Tests\Feature;

use App\Models\Distribucion;
use App\Models\RegistroFinanciero;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AbrePeriodoCierre;
use Tests\TestCase;

/**
 * Guardar la distribución EXIGE un departamento: el del usuario (supervisor), el elegido en el filtro de
 * arriba, o el del borrador que se está editando. Un admin/director que guarda "sin filtro" (sin elegir
 * departamento) recibe un mensaje y NO se guarda —antes se deducía de la obra, lo que permitía guardar sin
 * filtro y mezclar departamentos / perder la mano de obra del otro.
 */
class DistribucionRequiereDepartamentoTest extends TestCase
{
    use RefreshDatabase;
    use AbrePeriodoCierre;

    private function admin(): User
    {
        return User::factory()->create([
            'rol' => 'admin', 'activo' => true,
            'permisos_modulos' => ['operacion' => 'editar', 'contabilidad' => 'editar'],
        ]);
    }

    private function rf(string $codigo, string $cuentaMayor, float $er, int $mes, int $anio, string $cc = '000000'): void
    {
        RegistroFinanciero::create([
            'codigo_proyecto' => $codigo, 'nombre_proyecto' => 'Proy '.$codigo,
            'cuenta_contable' => $cc, 'cuenta_mayor' => $cuentaMayor,
            'estado_er' => $er, 'valor_debito' => 0, 'valor_credito' => 0, 'mes' => $mes, 'anio' => $anio,
        ]);
    }

    #[Test]
    public function admin_sin_filtro_no_guarda_y_pide_elegir_departamento(): void
    {
        $this->abrirCierre(7, 2026);
        $this->rf('C-700', 'Ingreso', 5000, 7, 2026, '41350100');
        $this->rf('C-700', 'Costos por aplicar', -1000, 6, 2026, '14200105');

        $resp = $this->actingAs($this->admin())->post(route('operativo.distribucion.guardar'), [
            'accion' => 'guardar', 'mes' => 7, 'anio' => 2026, // sin 'departamento'
            'estado_obra' => ['C-700' => 'parcial'],
            'aplicar'     => ['C-700' => ['14200105' => 600]],
        ]);

        $resp->assertRedirect();
        $this->assertNotNull(session('error'));
        $this->assertStringContainsString('departamento', session('error'));
        $this->assertDatabaseMissing('distribuciones', ['mes' => 7, 'anio' => 2026, 'tipo' => 'obras']);
    }

    #[Test]
    public function admin_autoguardado_sin_filtro_responde_error_claro(): void
    {
        $this->abrirCierre(7, 2026);
        $this->rf('C-700', 'Costos por aplicar', -1000, 6, 2026, '14200105');

        $resp = $this->actingAs($this->admin())->postJson(route('operativo.distribucion.guardar'), [
            'auto' => '1', 'mes' => 7, 'anio' => 2026,
            'aplicar' => ['C-700' => ['14200105' => 500]],
        ]);

        $resp->assertStatus(422)->assertJson(['ok' => false]);
        $this->assertStringContainsString('departamento', $resp->json('error'));
        $this->assertSame(0, Distribucion::count());
    }

    #[Test]
    public function guardado_manual_por_ajax_sin_filtro_responde_422_con_mensaje(): void
    {
        // La pantalla guarda por fetch (AJAX, Accept JSON). El bloqueo debe venir como 422 con mensaje
        // para que el front lo muestre (no como redirect, que el fetch no sabría leer).
        $this->abrirCierre(7, 2026);
        $this->rf('C-700', 'Costos por aplicar', -1000, 6, 2026, '14200105');

        $resp = $this->actingAs($this->admin())->postJson(route('operativo.distribucion.guardar'), [
            'accion' => 'guardar', 'mes' => 7, 'anio' => 2026, // sin 'departamento', manual (sin auto)
            'aplicar' => ['C-700' => ['14200105' => 500]],
        ]);

        $resp->assertStatus(422)->assertJson(['ok' => false]);
        $this->assertStringContainsString('departamento', $resp->json('error'));
        $this->assertSame(0, Distribucion::count());
    }

    #[Test]
    public function admin_con_filtro_de_departamento_si_guarda(): void
    {
        $this->abrirCierre(7, 2026);
        $this->rf('C-700', 'Ingreso', 5000, 7, 2026, '41350100');
        $this->rf('C-700', 'Costos por aplicar', -1000, 6, 2026, '14200105');

        $this->actingAs($this->admin())->post(route('operativo.distribucion.guardar'), [
            'accion' => 'guardar', 'mes' => 7, 'anio' => 2026, 'departamento' => 'mantenimiento',
            'estado_obra' => ['C-700' => 'parcial'],
            'aplicar'     => ['C-700' => ['14200105' => 600]],
        ])->assertRedirect()->assertSessionMissing('error');

        $this->assertDatabaseHas('distribuciones', [
            'mes' => 7, 'anio' => 2026, 'departamento' => 'mantenimiento', 'tipo' => 'obras',
        ]);
    }

    #[Test]
    public function editar_un_borrador_abierto_usa_su_departamento_sin_pedir_filtro(): void
    {
        $this->abrirCierre(7, 2026);
        $this->rf('C-700', 'Ingreso', 5000, 7, 2026, '41350100');
        $this->rf('C-700', 'Costos por aplicar', -1000, 6, 2026, '14200105');

        // Borrador de mantenimiento ya abierto: su departamento es inequívoco.
        $d = Distribucion::create(['mes' => 7, 'anio' => 2026, 'departamento' => 'mantenimiento', 'tipo' => 'obras',
            'version' => 1, 'estado' => 'borrador', 'edicion_habilitada' => false, 'reemplazada' => false]);

        $this->actingAs($this->admin())->post(route('operativo.distribucion.guardar'), [
            'accion' => 'guardar', 'dist' => $d->id, 'mes' => 7, 'anio' => 2026, // sin 'departamento'
            'estado_obra' => ['C-700' => 'parcial'],
            'aplicar'     => ['C-700' => ['14200105' => 600]],
        ])->assertRedirect()->assertSessionMissing('error');

        $this->assertDatabaseHas('aplicaciones_costo', ['distribucion_id' => $d->id, 'codigo_proyecto' => 'C-700']);
    }
}
