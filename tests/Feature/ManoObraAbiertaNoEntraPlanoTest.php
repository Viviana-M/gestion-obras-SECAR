<?php

namespace Tests\Feature;

use App\Models\Homologacion;
use App\Models\ManoObraAsignacion;
use App\Models\ObraEstado;
use App\Models\RegistroFinanciero;
use App\Services\DistribucionManoObraService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * La mano de obra solo se reconoce como costo (14→61) en el plano para obras que CONTABILIZAN
 * (cerradas/parciales/facturaron), igual que el inventario y que el resumen de distribución. En obras
 * ABIERTAS no entra al plano, para que el plano cuadre con el resumen (evita el desfase reportado).
 */
class ManoObraAbiertaNoEntraPlanoTest extends TestCase
{
    use RefreshDatabase;

    private function homolYbolsa(): void
    {
        Homologacion::create(['cuenta_14' => '14200530', 'cuenta_61' => '73950505',
            'nombre' => 'MO', 'estructura' => 'MOI', 'vigente_desde' => 202001]);
    }

    private function asignar(string $obra): void
    {
        ManoObraAsignacion::create(['bolsa_un' => 'MTO00099', 'cuenta_14' => '14200530', 'persona' => '111',
            'tercero' => '111', 'tercero_nombre' => 'Juan', 'obra_destino' => $obra, 'monto' => 300000,
            'mes' => 10, 'anio' => 2026, 'origen' => 'manual']);
    }

    private function moTotal(): float
    {
        $svc = new DistribucionManoObraService();
        return (float) collect($svc->lineasPlano('MTO00099', 10, 2026))->sum('debito');
    }

    #[Test]
    public function la_mano_de_obra_de_una_obra_abierta_no_entra_al_plano(): void
    {
        $this->homolYbolsa();
        $this->asignar('OB-ABIERTA'); // sin estado ni ingreso → abierta

        $this->assertEqualsWithDelta(0, $this->moTotal(), 1);
    }

    #[Test]
    public function la_mano_de_obra_de_una_obra_parcial_si_entra_al_plano(): void
    {
        $this->homolYbolsa();
        $this->asignar('OB-PARCIAL');
        ObraEstado::create(['codigo_proyecto' => 'OB-PARCIAL', 'estado' => 'parcial']);

        $this->assertEqualsWithDelta(300000, $this->moTotal(), 1);
    }

    #[Test]
    public function la_mano_de_obra_de_una_obra_que_facturo_si_entra_al_plano(): void
    {
        $this->homolYbolsa();
        $this->asignar('OB-FACTURO');
        // Facturó este mes (sin estado manual) → parcial → contabiliza.
        RegistroFinanciero::create(['codigo_proyecto' => 'OB-FACTURO', 'nombre_proyecto' => 'Obra',
            'cuenta_contable' => '41350100', 'cuenta_mayor' => 'Ingreso', 'estado_er' => 500000,
            'valor_debito' => 0, 'valor_credito' => 0, 'mes' => 10, 'anio' => 2026]);

        $this->assertEqualsWithDelta(300000, $this->moTotal(), 1);
    }
}
