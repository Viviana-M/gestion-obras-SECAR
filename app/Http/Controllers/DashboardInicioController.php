<?php

namespace App\Http\Controllers;

use App\Models\ObraEstado;
use App\Models\ProyectoCerrado;
use App\Models\RegistroFinanciero;
use Illuminate\Http\Request;

class DashboardInicioController extends Controller
{
    public function index(Request $request)
    {
        // El inicio financiero pertenece al módulo de gestión financiera: si el usuario
        // no lo puede ver (ni es admin), lo mandamos a SU página de inicio. Así, aunque
        // escriba /dashboard a mano, no ve los financieros.
        if (! $request->user()->puedeVerModulo('gestion_financiera')) {
            return redirect($request->user()->paginaInicio());
        }

        $anio1 = $request->get('anio1', date('Y') - 1);
        $anio2 = $request->get('anio2', date('Y'));

        $meses = ['Ene','Feb','Mar','Abr','May','Jun','Jul','Ago','Sep','Oct','Nov','Dic'];

        // Último mes con datos en cada año
        $ultimoMes2 = RegistroFinanciero::where('anio', $anio2)->max('mes') ?? 12;
        $ultimoMes1 = RegistroFinanciero::where('anio', $anio1)->max('mes') ?? 12;

        // Mes de corte — mínimo de ambos para comparar igual período
        $mesCorte = min($ultimoMes1, $ultimoMes2);

        // Datos para TARJETAS KPI — con corte del mismo período
        $datos1 = $this->datosPorMes($anio1, $mesCorte);
        $datos2 = $this->datosPorMes($anio2, $mesCorte);

        // Datos para GRÁFICO — sin corte, todos los meses disponibles
        $datosGrafico1 = $this->datosPorMes($anio1, 12);
        $datosGrafico2 = $this->datosPorMes($anio2, 12);

        // Totales KPI
        $totalIngreso1    = array_sum(array_column($datos1, 'ingreso'));
        $totalIngreso2    = array_sum(array_column($datos2, 'ingreso'));
        $totalCosto1      = array_sum(array_column($datos1, 'costo'));
        $totalCosto2      = array_sum(array_column($datos2, 'costo'));
        $totalPorAplicar1 = array_sum(array_column($datos1, 'por_aplicar'));
        $totalPorAplicar2 = array_sum(array_column($datos2, 'por_aplicar'));
        $totalUtilidad1   = $totalIngreso1 - $totalCosto1 - $totalPorAplicar1;
        $totalUtilidad2   = $totalIngreso2 - $totalCosto2 - $totalPorAplicar2;
        $margen1          = $totalIngreso1 > 0 ? round($totalUtilidad1 / $totalIngreso1 * 100, 1) : 0;
        $margen2          = $totalIngreso2 > 0 ? round($totalUtilidad2 / $totalIngreso2 * 100, 1) : 0;

        // ── PANEL DE PROYECTOS EN RIESGO (año analizado = $anio2) ──────────
        // Conjunto de obras CERRADAS (cualquier cierre contable o estado manual cerrada/total). No se
        // excluyen del panel: se MARCAN para que su tarjeta enlace a "Proyectos cerrados" (donde sí
        // aparecen) en vez de a "Margen por proyecto" (que solo muestra abiertas).
        $cerradasSet = ProyectoCerrado::pluck('codigo_proyecto')
            ->merge(ObraEstado::whereIn('estado', ['cerrada', 'cerrada_total'])->pluck('codigo_proyecto'))
            ->unique()->flip();

        // Prefijos de garantía/internos: no disparan alerta "sin ingreso".
        // 'MO' cubre MOA, MOB y MOC.
        $prefijosGarantia = ['GM', 'GI', 'MO'];
        $esGarantia = function ($cod) use ($prefijosGarantia) {
            foreach ($prefijosGarantia as $p) {
                if (str_starts_with($cod, $p)) return true;
            }
            return false;
        };

        // Ventana ACUMULADA AL CORTE (no solo el año), igual que "Margen por proyecto": el margen refleja
        // toda la vida de la obra. Antes se tomaba solo $anio2 y una obra con facturación en años previos
        // y costo este año salía como pérdida aunque en total gane.
        $corte = function ($q) use ($anio2, $mesCorte) {
            $q->where('anio', '<', $anio2)
              ->orWhere(fn ($s) => $s->where('anio', $anio2)->where('mes', '<=', $mesCorte));
        };

        // Ingreso (cuenta 41) y costo RECONOCIDO (cuenta 61) por obra.
        $riesgoRaw = RegistroFinanciero::where($corte)
            ->whereIn('cuenta_mayor', ['Ingreso', 'Costos aplicados'])
            ->selectRaw('codigo_proyecto, nombre_proyecto, cuenta_mayor, SUM(estado_er) as total')
            ->groupBy('codigo_proyecto', 'nombre_proyecto', 'cuenta_mayor')
            ->get();

        $proyAnio2 = [];
        foreach ($riesgoRaw as $r) {
            $cod = $r->codigo_proyecto;
            $proyAnio2[$cod] ??= ['codigo' => $cod, 'nombre' => $r->nombre_proyecto, 'ingreso' => 0, 'costo' => 0, 'por_aplicar' => 0];
            match ($r->cuenta_mayor) {
                'Ingreso'          => $proyAnio2[$cod]['ingreso'] += $r->total,
                'Costos aplicados' => $proyAnio2[$cod]['costo']   += abs($r->total),
                default            => null,
            };
        }

        // "Por distribuir" = saldo de la cuenta 1420 (lo MISMO que muestra "Margen por proyecto" como
        // saldo por distribuir), NO toda la cuenta 14. Se agrega por obra (puede haber obras que solo
        // tengan 1420, sin ingreso ni costo reconocido).
        $saldo1420 = RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
            ->where('cuenta_contable', 'like', '1420%')
            ->where($corte)
            ->selectRaw('codigo_proyecto, MAX(nombre_proyecto) as nombre, SUM(estado_er) as total')
            ->groupBy('codigo_proyecto')->get();
        foreach ($saldo1420 as $r) {
            $cod = $r->codigo_proyecto;
            $proyAnio2[$cod] ??= ['codigo' => $cod, 'nombre' => $r->nombre, 'ingreso' => 0, 'costo' => 0, 'por_aplicar' => 0];
            $proyAnio2[$cod]['por_aplicar'] = abs((float) $r->total);
        }

        // Prefijos de overhead/administrativos (no son obras): se ocultan del panel de riesgo.
        $prefijosOverhead = ['MTO', 'INS', 'ADM', 'LOG', 'VTD', 'COM'];
        $esOverhead = function ($cod) use ($prefijosOverhead) {
            $c = strtoupper((string) $cod);
            foreach ($prefijosOverhead as $p) {
                if (str_starts_with($c, $p)) return true;
            }
            return false;
        };

        $base = collect(array_values($proyAnio2))
            ->reject(fn($p) => $esOverhead($p['codigo']));

        // Grupo 1 — sin ingreso, con costo RECONOCIDO (cuenta 6) + POR RECONOCER (saldo 1420, inventario
        // en tránsito). El monto es la suma de ambos: lo que la obra tiene cargado y aún no facturó. El
        // 1420 es el mismo que "Margen por proyecto" usa como saldo por distribuir.
        $sinIngresoCol = $base
            ->reject(fn($p) => $esGarantia($p['codigo']))
            ->filter(fn($p) => $p['ingreso'] == 0 && ($p['costo'] + $p['por_aplicar']) > 0)
            ->map(fn($p) => [
                'codigo'       => $p['codigo'],
                'nombre'       => $p['nombre'],
                'costo_total'  => $p['costo'] + $p['por_aplicar'],
                'reconocido'   => $p['costo'],        // cuenta 6
                'por_reconocer'=> $p['por_aplicar'],  // saldo 1420 (inventario en tránsito)
            ])
            ->sortByDesc('costo_total')
            ->values();

        $sinIngresoCount = $sinIngresoCol->count();
        $sinIngresoTotal = $sinIngresoCol->sum('costo_total');
        $sinIngreso      = $sinIngresoCol->take(8)->values();

        // Grupo 2 — margen negativo (facturó pero pierde plata)
        $margenNegCol = $base
            ->filter(fn($p) => $p['ingreso'] > 0)
            ->map(function ($p) {
                // Margen RECONOCIDO: ingreso − costo en cuenta 6 (NO resta los "costos por aplicar", que
                // son inventario pendiente de distribuir). Así coincide con Margen por proyecto; antes
                // restaba el por_aplicar e inflaba la pérdida (p. ej. −$123M en vez del margen real −$6M).
                $util = $p['ingreso'] - $p['costo'];
                return [
                    'codigo'   => $p['codigo'],
                    'nombre'   => $p['nombre'],
                    'ingreso'  => $p['ingreso'],
                    'utilidad' => $util,
                    'margen'   => $p['ingreso'] > 0 ? round($util / $p['ingreso'] * 100, 1) : null,
                ];
            })
            ->filter(fn($p) => $p['utilidad'] < 0)
            ->sortBy('utilidad') // la mayor pérdida EN DINERO primero (utilidad más negativa)
            ->values();

        $margenNegCount = $margenNegCol->count();
        $margenNegativo = $margenNegCol->take(8)->values();

        // Cliente (Nombre Tercero de las líneas de ingreso del cierre) para las obras que se muestran,
        // así la mini-tarjeta de riesgo también lo lleva. Las "sin ingreso" no tienen ingreso → sin cliente.
        $codsRiesgo = $sinIngreso->pluck('codigo')->merge($margenNegativo->pluck('codigo'))->unique()->filter()->all();
        $clientesRiesgo = empty($codsRiesgo) ? collect() : RegistroFinanciero::where('cuenta_mayor', 'Ingreso')
            ->whereIn('codigo_proyecto', $codsRiesgo)
            ->whereNotNull('razon_social')->where('razon_social', '!=', '')
            ->selectRaw('codigo_proyecto, MAX(razon_social) as cli')
            ->groupBy('codigo_proyecto')->pluck('cli', 'codigo_proyecto');
        // Cada ítem lleva su cliente y si está CERRADA (para enlazar a la ruta correcta).
        $addCli = fn ($p) => $p + [
            'cliente' => $clientesRiesgo[$p['codigo']] ?? null,
            'cerrada' => $cerradasSet->has($p['codigo']),
        ];
        $sinIngreso     = $sinIngreso->map($addCli)->values();
        $margenNegativo = $margenNegativo->map($addCli)->values();
        // ───────────────────────────────────────────────────────────────

        $aniosDisponibles = RegistroFinanciero::selectRaw('DISTINCT anio')
            ->orderByDesc('anio')
            ->pluck('anio');

        $nombreMesCorte = $meses[$mesCorte - 1];

        return view('inicio', compact(
            'anio1', 'anio2', 'meses',
            'datos1', 'datos2',
            'datosGrafico1', 'datosGrafico2',
            'totalIngreso1', 'totalIngreso2',
            'totalCosto1', 'totalCosto2',
            'totalPorAplicar1', 'totalPorAplicar2',
            'totalUtilidad1', 'totalUtilidad2',
            'margen1', 'margen2',
            'sinIngreso', 'sinIngresoCount', 'sinIngresoTotal',
            'margenNegativo', 'margenNegCount',
            'aniosDisponibles',
            'mesCorte', 'nombreMesCorte'
        ));
    }

    private function datosPorMes($anio, $mesCorte = 12)
    {
        $raw = RegistroFinanciero::where('anio', $anio)
            ->where('mes', '<=', $mesCorte)
            ->whereIn('cuenta_mayor', ['Ingreso', 'Costos aplicados', 'Costos por aplicar'])
            ->selectRaw('mes, cuenta_mayor, SUM(estado_er) as total')
            ->groupBy('mes', 'cuenta_mayor')
            ->get();

        $datos = [];
        for ($m = 1; $m <= 12; $m++) {
            $datos[$m] = ['ingreso' => 0, 'costo' => 0, 'por_aplicar' => 0];
        }

        foreach ($raw as $r) {
            match ($r->cuenta_mayor) {
                'Ingreso'            => $datos[$r->mes]['ingreso']     += $r->total,
                'Costos aplicados'   => $datos[$r->mes]['costo']       += abs($r->total),
                'Costos por aplicar' => $datos[$r->mes]['por_aplicar'] += abs($r->total),
                default              => null,
            };
        }

        return $datos;
    }
}