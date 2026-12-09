<?php

namespace Tests\Feature;

use App\Models\RegistroFinanciero;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AbrePeriodoCierre;
use Tests\TestCase;

/**
 * Guía rápida (tipo banco) de la pantalla de Distribución: se abre sola la primera vez
 * (localStorage) y con el botón «¿Cómo funciona esta pantalla?», para que la gente no se pierda.
 */
class DistribucionGuiaTest extends TestCase
{
    use RefreshDatabase;
    use AbrePeriodoCierre;

    private function operador(): User
    {
        return User::factory()->create([
            'rol' => 'aux_costos', 'activo' => true, 'permisos_modulos' => ['operacion' => 'editar'],
        ]);
    }

    #[Test]
    public function la_pantalla_trae_el_boton_de_guia_y_el_modal(): void
    {
        RegistroFinanciero::create(['codigo_proyecto' => 'C0001', 'nombre_proyecto' => 'Obra',
            'cuenta_contable' => '14200105', 'cuenta_mayor' => 'Costos por aplicar', 'estado_er' => -100,
            'valor_debito' => 0, 'valor_credito' => 0, 'mes' => 6, 'anio' => 2026]);

        $html = $this->actingAs($this->operador())
            ->get('/operativo/distribucion?mes=7&anio=2026&departamento=mantenimiento')
            ->assertOk()->getContent();

        // Botón de ayuda, modal con su clave de localStorage y los pasos clave.
        $this->assertStringContainsString('abrirGuiaDist()', $html);
        $this->assertStringContainsString('id="guia-dist-overlay"', $html);
        $this->assertStringContainsString('secar_distribucion_guia_v1', $html);
        $this->assertStringContainsString('Distribuir costos', $html);     // paso: abrir la OT
        $this->assertStringContainsString('Guardar · generar plano', $html); // paso: enviar el plano
    }
}
