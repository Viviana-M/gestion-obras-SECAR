<?php

namespace Tests\Feature;

use App\Models\ManoObraDirecta;
use App\Models\RegistroFinanciero;
use App\Services\DistribucionService;
use App\Models\Homologacion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * El personal de apoyo viene reversado en el cierre (neto 0 por tercero). En el cruce FIFO de la
 * bolsa debe consumirse PRIMERO para que su reverso limpie SU propio cargo y NO aparezca en otros
 * costos; el cargo del operativo (octubre) debe sobrevivir para distribuirse.
 */
class ApoyoNoApareceEnOtrosCostosTest extends TestCase
{
    use RefreshDatabase;

    private function rf(string $nit, string $razon, float $er, string $fecha, string $doc): void
    {
        RegistroFinanciero::create([
            'codigo_proyecto' => 'MTO00099', 'cuenta_contable' => '14200506', 'cuenta_mayor' => 'Costos por aplicar',
            'tercero_dcto' => $nit, 'razon_social' => $razon, 'fecha_docto' => $fecha,
            'tipo_documento' => 'NQ', 'documento' => $doc,
            'estado_er' => $er, 'valor_debito' => 0, 'valor_credito' => 0,
            'mes' => (int) substr($fecha, 4, 2), 'anio' => (int) substr($fecha, 0, 4), 'origen' => 'biable',
        ]);
    }

    public function test_apoyo_neto_cero_no_aparece_y_operativo_octubre_queda(): void
    {
        ManoObraDirecta::create(['cedula' => '94043151', 'nombre' => 'VALENCIA VILLABONA ARLEY', 'activo' => true]);

        // Operativo con cargo ANTIGUO (enero). Apoyo (Arley) con cargo de OCTUBRE + su reverso (neto 0).
        $this->rf('999', 'OPERATIVO VIEJO', -1000, '20260115', '1'); // cargo (saldo +1000), más antiguo
        $this->rf('94043151', 'VALENCIA VILLABONA ARLEY', -1000, '20261031', '2'); // cargo apoyo (saldo +1000), octubre
        $this->rf('94043151', 'VALENCIA VILLABONA ARLEY',  1000, '20261031', '3'); // reverso apoyo (saldo -1000)

        $svc = app(DistribucionService::class);
        $det = $svc->detalleBolsaTerceros(['MTO00099'], Homologacion::periodo(2026, 10), 2026, 10, 'todo');

        $saldoPorTercero = [];
        foreach ($det as $lineas) {
            foreach ($lineas as $l) {
                $saldoPorTercero[$l['tercero_dcto']] = ($saldoPorTercero[$l['tercero_dcto']] ?? 0) + (float) $l['saldo'];
            }
        }

        // Arley (apoyo, neto 0) NO debe quedar con saldo distribuible; el operativo (octubre) sí queda.
        $this->assertEqualsWithDelta(0, $saldoPorTercero['94043151'] ?? 0, 0.01, 'El apoyo no debe aparecer con saldo.');
        $this->assertEqualsWithDelta(1000, $saldoPorTercero['999'] ?? 0, 0.01, 'El operativo debe quedar para distribuir.');
    }
}
