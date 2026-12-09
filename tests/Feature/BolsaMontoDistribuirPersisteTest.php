<?php

namespace Tests\Feature;

use App\Models\BolsaMonto;
use App\Models\RegistroFinanciero;
use App\Models\Homologacion;
use App\Services\DistribucionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Reproduce el reporte: al editar el "A distribuir" de otros costos y guardar, el valor debe quedar
 * (y salir en el detalle). Verifica el read-back de BolsaMonto en detalleBolsaTerceros por la clave
 * (U.N., cuenta, tercero, DOCUMENTO completo) tras el cruce FIFO.
 */
class BolsaMontoDistribuirPersisteTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function el_a_distribuir_guardado_se_relee_en_el_detalle(): void
    {
        $anio = 2026; $mes = 10;

        // Línea de bolsa (otros costos) en octubre: documento CCC-2462, saldo $1.000.000.
        RegistroFinanciero::create([
            'codigo_proyecto' => 'MTO00099', 'nombre_proyecto' => 'Mantenimiento administración',
            'cuenta_contable' => '14209501', 'cuenta_mayor' => 'Costos por aplicar',
            'tercero_dcto' => '900111', 'razon_social' => 'PROVEEDOR X',
            'tipo_documento' => 'CCC', 'documento' => '2462', 'fecha_docto' => '2026-10-15',
            'estado_er' => -1_000_000, 'valor_debito' => 1_000_000, 'valor_credito' => 0,
            'mes' => $mes, 'anio' => $anio,
        ]);

        $periodo = Homologacion::periodo($anio, $mes);

        // Request 1 (pantalla): por defecto, "A distribuir" = saldo completo. Instancia propia
        // (cada request HTTP crea una nueva; el memo interno NO se comparte entre requests).
        $det = (new DistribucionService())->detalleBolsaTerceros(['MTO00099'], $periodo, $anio, $mes, 'todo');
        $linea = $det['MTO00099'][0];
        $this->assertEqualsWithDelta(1_000_000, $linea['monto_distribuir'], 1);
        $docCompleto = $linea['documento']; // CCC-00002462 (como lo muestra y reenvía el formulario)
        $this->assertSame('CCC-00002462', $docCompleto);

        // Operación edita el "A distribuir" a $600.000 y guarda (lo que persiste guardarBolsaMontos).
        BolsaMonto::create([
            'mes' => $mes, 'anio' => $anio, 'un_codigo' => 'MTO00099', 'cuenta_14' => '14209501',
            'tercero' => '900111', 'documento' => $docCompleto, 'monto_distribuir' => 600_000,
        ]);

        // Request 2 (descargar Excel): instancia NUEVA, como en un request posterior. El detalle
        // debe mostrar los $600.000 guardados, no el saldo completo.
        $det2 = (new DistribucionService())->detalleBolsaTerceros(['MTO00099'], $periodo, $anio, $mes, 'todo');
        $this->assertEqualsWithDelta(600_000, $det2['MTO00099'][0]['monto_distribuir'], 1,
            'El "A distribuir" guardado en BolsaMonto debe releerse en el detalle.');
    }
}
