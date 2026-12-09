<?php

namespace Tests\Feature;

use App\Models\ObraEstado;
use App\Models\ProyectoCerrado;
use App\Models\RegistroFinanciero;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Página de inicio = el primer módulo que el usuario puede ver (orden del menú),
 * no un destino fijo por rol.
 */
class PaginaInicioTest extends TestCase
{
    use RefreshDatabase;

    private function usuario(array $modulos, string $rol = 'aux'): User
    {
        return User::factory()->create([
            'rol' => $rol, 'activo' => true, 'permisos_modulos' => $modulos,
        ]);
    }

    #[Test]
    public function el_helper_devuelve_el_primer_modulo_visible_en_orden_de_menu(): void
    {
        $this->assertSame('/dashboard', $this->usuario(['gestion_financiera' => 'ver'])->paginaInicio());
        $this->assertSame('/operativo/distribucion', $this->usuario(['operacion' => 'editar'])->paginaInicio());
        $this->assertSame('/contable/homologaciones', $this->usuario(['contabilidad' => 'ver'])->paginaInicio());

        // Con varios módulos, gana el primero del menú (financiero antes que operación).
        $this->assertSame('/dashboard', $this->usuario(['operacion' => 'ver', 'gestion_financiera' => 'ver'])->paginaInicio());

        // Sin ningún módulo: a un lugar seguro (perfil).
        $this->assertSame('/profile', $this->usuario([])->paginaInicio());

        // Admin ve todo: cae en el primero.
        $this->assertSame('/dashboard', User::factory()->create(['rol' => 'admin', 'activo' => true])->paginaInicio());
    }

    #[Test]
    public function el_login_aterriza_en_el_primer_modulo_con_permiso(): void
    {
        $oper = $this->usuario(['operacion' => 'editar']);

        $this->post('/login', ['email' => $oper->email, 'password' => 'password'])
            ->assertRedirect('/operativo/distribucion');
    }

    #[Test]
    public function un_usuario_solo_operativo_no_puede_ver_el_dashboard_financiero(): void
    {
        $oper = $this->usuario(['operacion' => 'editar']);

        // Aunque escriba /dashboard a mano, lo mandan a su inicio.
        $this->actingAs($oper)->get('/dashboard')->assertRedirect('/operativo/distribucion');
        // Y la raíz también lleva a su inicio.
        $this->actingAs($oper)->get('/')->assertRedirect('/operativo/distribucion');
    }

    #[Test]
    public function un_usuario_financiero_si_ve_el_dashboard(): void
    {
        $fin = $this->usuario(['gestion_financiera' => 'ver']);

        $this->actingAs($fin)->get('/dashboard')->assertStatus(200);
        $this->actingAs($fin)->get('/')->assertRedirect('/dashboard');
    }

    #[Test]
    public function el_panel_de_riesgo_oculta_los_codigos_de_overhead(): void
    {
        // Inventario en tránsito (saldo 1420) sin ingreso.
        $rf = function (string $cod, float $er) {
            RegistroFinanciero::create([
                'codigo_proyecto' => $cod, 'nombre_proyecto' => 'Proy '.$cod, 'cuenta_contable' => '14200105',
                'cuenta_mayor' => 'Costos por aplicar', 'estado_er' => $er, 'valor_debito' => 0, 'valor_credito' => 0,
                'mes' => 7, 'anio' => 2026,
            ]);
        };
        // Obra real con inventario en tránsito y sin ingreso → sí aparece.
        $rf('C-100', -500000);
        // Overhead (MTO/INS/ADM) → NO debe aparecer.
        $rf('MTO00099', -900000);
        $rf('INS00099', -800000);
        $rf('ADM00099', -700000);

        $resp = $this->actingAs($this->usuario(['gestion_financiera' => 'ver']))
            ->get('/dashboard?anio1=2025&anio2=2026');
        $resp->assertOk();

        $sin = collect($resp->viewData('sinIngreso'))->pluck('codigo')->all();
        $this->assertContains('C-100', $sin);
        $this->assertNotContains('MTO00099', $sin);
        $this->assertNotContains('INS00099', $sin);
        $this->assertNotContains('ADM00099', $sin);
    }

    #[Test]
    public function el_margen_negativo_usa_el_margen_reconocido_sin_costos_por_aplicar(): void
    {
        $rf = function (string $cod, string $cm, float $er) {
            RegistroFinanciero::create([
                'codigo_proyecto' => $cod, 'nombre_proyecto' => 'Proy '.$cod, 'cuenta_contable' => '61300105',
                'cuenta_mayor' => $cm, 'estado_er' => $er, 'valor_debito' => 0, 'valor_credito' => 0,
                'mes' => 7, 'anio' => 2026,
            ]);
        };
        // Ingreso 10M, costo reconocido 16M (margen real −6M) y 117M por aplicar (NO entra al margen).
        $rf('C-200', 'Ingreso', 10_000_000);
        $rf('C-200', 'Costos aplicados', -16_000_000);
        $rf('C-200', 'Costos por aplicar', -117_000_000);

        $resp = $this->actingAs($this->usuario(['gestion_financiera' => 'ver']))
            ->get('/dashboard?anio1=2025&anio2=2026');
        $resp->assertOk();

        $neg = collect($resp->viewData('margenNegativo'))->keyBy('codigo');
        $this->assertArrayHasKey('C-200', $neg->all());
        // El valor en pesos es el MARGEN (−6M), no el costo total con el por aplicar (−123M).
        $this->assertEqualsWithDelta(-6_000_000, $neg['C-200']['utilidad'], 1);
        $this->assertEqualsWithDelta(-60.0, $neg['C-200']['margen'], 0.1);
    }

    #[Test]
    public function sin_ingreso_suma_costo_reconocido_y_saldo_1420(): void
    {
        $rf = function (string $cod, string $cm, float $er, string $cuenta) {
            RegistroFinanciero::create([
                'codigo_proyecto' => $cod, 'nombre_proyecto' => 'Proy '.$cod, 'cuenta_contable' => $cuenta,
                'cuenta_mayor' => $cm, 'estado_er' => $er, 'valor_debito' => 0, 'valor_credito' => 0,
                'mes' => 7, 'anio' => 2026,
            ]);
        };
        // Solo saldo 1420 (por reconocer), sin ingreso.
        $rf('R-050', 'Costos por aplicar', -29_630_000, '14200105');
        // Cuenta 14 que NO es 1420 (1455 contrapartida) → no cuenta.
        $rf('R-060', 'Costos por aplicar', -10_000_000, '14550105');
        // Solo costo reconocido (cuenta 6), sin ingreso.
        $rf('C-051', 'Costos aplicados', -5_000_000, '61300105');

        $sin = collect($this->actingAs($this->usuario(['gestion_financiera' => 'ver']))
            ->get('/dashboard?anio1=2025&anio2=2026')->viewData('sinIngreso'))->keyBy('codigo');

        // R-050: el total es el 1420 (por reconocer), reconocido 0.
        $this->assertEqualsWithDelta(29_630_000, $sin['R-050']['costo_total'], 1);
        $this->assertEqualsWithDelta(29_630_000, $sin['R-050']['por_reconocer'], 1);
        $this->assertEqualsWithDelta(0, $sin['R-050']['reconocido'], 1);
        // C-051: el total es el costo reconocido, por reconocer 0.
        $this->assertEqualsWithDelta(5_000_000, $sin['C-051']['costo_total'], 1);
        $this->assertEqualsWithDelta(5_000_000, $sin['C-051']['reconocido'], 1);
        $this->assertEqualsWithDelta(0, $sin['C-051']['por_reconocer'], 1);
        // La 1455 no cuenta.
        $this->assertArrayNotHasKey('R-060', $sin->all());
    }

    #[Test]
    public function el_margen_negativo_se_ordena_por_perdida_en_dinero(): void
    {
        $rf = function (string $cod, string $cm, float $er) {
            RegistroFinanciero::create([
                'codigo_proyecto' => $cod, 'nombre_proyecto' => 'Proy '.$cod, 'cuenta_contable' => '61300105',
                'cuenta_mayor' => $cm, 'estado_er' => $er, 'valor_debito' => 0, 'valor_credito' => 0,
                'mes' => 7, 'anio' => 2026,
            ]);
        };
        // C-A: % muy negativo pero poca plata (−$2M, −200%).
        $rf('C-A', 'Ingreso', 1_000_000); $rf('C-A', 'Costos aplicados', -3_000_000);
        // C-B: % menos negativo pero MUCHA plata (−$100M, −50%).
        $rf('C-B', 'Ingreso', 200_000_000); $rf('C-B', 'Costos aplicados', -300_000_000);

        $neg = collect($this->actingAs($this->usuario(['gestion_financiera' => 'ver']))
            ->get('/dashboard?anio1=2025&anio2=2026')->viewData('margenNegativo'))->pluck('codigo')->all();

        // Ordenado por pérdida EN DINERO: la de −$100M antes que la de −$2M.
        $this->assertSame(['C-B', 'C-A'], $neg);
    }

    #[Test]
    public function el_margen_del_panel_es_acumulado_no_solo_del_anio(): void
    {
        $rf = function (string $cod, string $cm, float $er, int $anio, int $mes) {
            RegistroFinanciero::create([
                'codigo_proyecto' => $cod, 'nombre_proyecto' => 'Proy '.$cod, 'cuenta_contable' => '61300105',
                'cuenta_mayor' => $cm, 'estado_er' => $er, 'valor_debito' => 0, 'valor_credito' => 0,
                'mes' => $mes, 'anio' => $anio,
            ]);
        };
        // Facturó fuerte en 2025 (ingreso 647M, costo 498M = margen +); en 2026 solo un costo chico.
        $rf('C-909', 'Ingreso', 647_000_000, 2025, 6);
        $rf('C-909', 'Costos aplicados', -498_000_000, 2025, 6);
        $rf('C-909', 'Costos aplicados', -3_000_000, 2026, 2);

        $resp = $this->actingAs($this->usuario(['gestion_financiera' => 'ver']))
            ->get('/dashboard?anio1=2025&anio2=2026');
        $resp->assertOk();

        $neg = collect($resp->viewData('margenNegativo'))->pluck('codigo')->all();
        $sin = collect($resp->viewData('sinIngreso'))->pluck('codigo')->all();

        // Acumulado el margen es positivo → NO aparece como pérdida ni como "sin ingreso"
        // (con el cálculo viejo solo-del-año habría salido en "con costo, sin ingreso").
        $this->assertNotContains('C-909', $neg);
        $this->assertNotContains('C-909', $sin);
    }

    #[Test]
    public function el_panel_de_riesgo_marca_las_cerradas_para_enlazar_a_proyectos_cerrados(): void
    {
        $user = $this->usuario(['gestion_financiera' => 'ver']);
        $rf = function (string $cod, string $cm, float $er) {
            RegistroFinanciero::create([
                'codigo_proyecto' => $cod, 'nombre_proyecto' => 'Proy '.$cod, 'cuenta_contable' => '61300105',
                'cuenta_mayor' => $cm, 'estado_er' => $er, 'valor_debito' => 0, 'valor_credito' => 0,
                'mes' => 7, 'anio' => 2026,
            ]);
        };
        // Abierta con margen negativo → aparece y NO está marcada como cerrada.
        $rf('C-300', 'Ingreso', 10_000_000); $rf('C-300', 'Costos aplicados', -16_000_000);
        // Cerrada (estado manual) con margen negativo → aparece y SÍ marcada como cerrada.
        $rf('C-400', 'Ingreso', 10_000_000); $rf('C-400', 'Costos aplicados', -16_000_000);
        ObraEstado::create(['codigo_proyecto' => 'C-400', 'estado' => 'cerrada']);
        // Cerrada (cierre contable) → aparece y marcada como cerrada.
        $rf('C-500', 'Ingreso', 5_000_000); $rf('C-500', 'Costos aplicados', -9_000_000);
        ProyectoCerrado::create(['codigo_proyecto' => 'C-500', 'tipo_cierre' => 'total', 'user_id' => $user->id]);

        $neg = collect($this->actingAs($user)->get('/dashboard?anio1=2025&anio2=2026')
            ->viewData('margenNegativo'))->keyBy('codigo');

        // Las tres se muestran (ya no se ocultan las cerradas).
        $this->assertEqualsCanonicalizing(['C-300', 'C-400', 'C-500'], $neg->keys()->all());
        // Y quedan marcadas según su estado, para enlazar a la ruta correcta.
        $this->assertFalse($neg['C-300']['cerrada']);
        $this->assertTrue($neg['C-400']['cerrada']);
        $this->assertTrue($neg['C-500']['cerrada']);
    }

    #[Test]
    public function el_admin_ve_el_dashboard(): void
    {
        $admin = User::factory()->create(['rol' => 'admin', 'activo' => true]);

        $this->actingAs($admin)->get('/dashboard')->assertStatus(200);
        $this->actingAs($admin)->get('/')->assertRedirect('/dashboard');
    }
}
