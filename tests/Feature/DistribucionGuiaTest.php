<?php

namespace Tests\Feature;

use App\Models\RegistroFinanciero;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AbrePeriodoCierre;
use Tests\TestCase;

/**
 * Recorrido guiado (coach-marks) de la pantalla de Distribución: resalta el elemento real donde hay
 * que dar clic, arranca solo la primera vez (localStorage) y con el botón «❔ Recorrido guiado».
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
    public function la_pantalla_trae_el_recorrido_guiado_y_sus_anclas(): void
    {
        RegistroFinanciero::create(['codigo_proyecto' => 'C0001', 'nombre_proyecto' => 'Obra',
            'cuenta_contable' => '14200105', 'cuenta_mayor' => 'Costos por aplicar', 'estado_er' => -100,
            'valor_debito' => 0, 'valor_credito' => 0, 'mes' => 6, 'anio' => 2026]);

        $html = $this->actingAs($this->operador())
            ->get('/operativo/distribucion?mes=7&anio=2026&departamento=mantenimiento')
            ->assertOk()->getContent();

        // Botón que dispara el recorrido y la clave de localStorage para la 1ª vez.
        $this->assertStringContainsString('id="btn-guia-dist"', $html);
        $this->assertStringContainsString('iniciarTourDist()', $html);
        $this->assertStringContainsString('secar_distribucion_guia_v2', $html);

        // Anclas reales que el recorrido resalta (los selectores deben existir en la página).
        $this->assertStringContainsString('id="form-filtros"', $html);     // paso 1: filtros
        $this->assertStringContainsString('id="barra-superior"', $html);   // paso 2: bolsas
        $this->assertStringContainsString('id="distbtn-C0001"', $html);    // paso 3: abrir la OT
        $this->assertStringContainsString('id="btn-aplicar-todo"', $html); // paso 4: aplicar todo
    }
}
