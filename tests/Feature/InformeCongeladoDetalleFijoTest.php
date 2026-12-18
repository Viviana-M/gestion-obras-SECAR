<?php

namespace Tests\Feature;

use App\Http\Controllers\Operativo\DistribucionCostosController;
use App\Models\AplicacionCosto;
use App\Models\Distribucion;
use App\Models\DistribucionVersion;
use App\Models\ObraEstado;
use App\Models\Provision;
use App\Models\RegistroFinanciero;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

/**
 * El informe de costos CONGELADO no debe cambiar después de enviado: su detalle por obra se guarda en el
 * snapshot al enviar. Antes se recalculaba en vivo, así que si cambiaban las provisiones/mano de obra del
 * período, el detalle (y su total) se "movía" respecto al encabezado congelado.
 */
class InformeCongeladoDetalleFijoTest extends TestCase
{
    use RefreshDatabase;

    private function contadora(): User
    {
        return User::factory()->create([
            'rol' => 'aux_costos', 'activo' => true,
            'permisos_modulos' => ['operacion' => 'editar', 'contabilidad' => 'ver'],
        ]);
    }

    #[Test]
    public function el_detalle_por_obra_queda_congelado_y_no_se_mueve_si_cambian_las_provisiones(): void
    {
        $u = $this->contadora();

        ObraEstado::create(['codigo_proyecto' => 'O-INF', 'estado' => 'parcial']); // contabiliza
        RegistroFinanciero::create(['codigo_proyecto' => 'O-INF', 'nombre_proyecto' => 'Obra Inf',
            'cuenta_contable' => '41350100', 'cuenta_mayor' => 'Ingreso', 'estado_er' => 1_000_000,
            'valor_debito' => 0, 'valor_credito' => 0, 'mes' => 11, 'anio' => 2026]);

        $d = Distribucion::create(['mes' => 11, 'anio' => 2026, 'departamento' => 'instalaciones',
            'tipo' => 'obras', 'version' => 1, 'estado' => 'enviado', 'reemplazada' => false, 'enviado_por' => $u->id]);
        AplicacionCosto::create(['distribucion_id' => $d->id, 'mes' => 11, 'anio' => 2026,
            'codigo_proyecto' => 'O-INF', 'cuenta_14' => '14200105', 'cuenta_61' => '61',
            'monto_aplicar' => 100_000, 'es_provision' => false, 'estado' => 'enviado']);

        // Provisión existente AL ENVIAR (se congela).
        Provision::create(['codigo_proyecto' => 'O-INF', 'departamento' => 'instalaciones',
            'cuenta_14' => '14200530', 'cuenta_26' => '26050604', 'monto' => 50_000,
            'mes' => 11, 'anio' => 2026, 'estado' => 'activa']);

        // Congelar la versión (como al enviar).
        $ctrl = app(DistribucionCostosController::class);
        $m = new ReflectionMethod($ctrl, 'registrarVersion');
        $m->setAccessible(true);
        $req = Request::create('/', 'POST');
        $req->setUserResolver(fn () => $u);
        $m->invoke($ctrl, $d, 'enviado', $req);

        $version = DistribucionVersion::where('distribucion_id', $d->id)->firstOrFail();
        $this->assertArrayHasKey('detalle_obras', $version->snapshot, 'El detalle por obra debe congelarse en el snapshot.');
        $provCongelada = (float) $version->snapshot['detalle_obras']['totales']['prov'];
        $this->assertEqualsWithDelta(50_000, $provCongelada, 1);

        // DESPUÉS de enviar, se agrega otra provisión al mismo período (lo que antes "movía" el informe).
        Provision::create(['codigo_proyecto' => 'O-INF', 'departamento' => 'instalaciones',
            'cuenta_14' => '14200530', 'cuenta_26' => '26050604', 'monto' => 70_000,
            'mes' => 11, 'anio' => 2026, 'estado' => 'activa']);

        // El informe congelado sigue mostrando la provisión de AL ENVIAR (50.000), no 120.000.
        $det = $this->actingAs($u)
            ->get(route('operativo.distribucion.version', $version))
            ->assertOk()->viewData('detalleObras');

        $this->assertEqualsWithDelta(50_000, (float) $det['totales']['prov'], 1);
    }
}
