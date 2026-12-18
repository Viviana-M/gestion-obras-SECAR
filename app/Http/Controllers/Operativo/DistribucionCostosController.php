<?php

namespace App\Http\Controllers\Operativo;

use App\Http\Controllers\Controller;
use App\Models\RegistroFinanciero;
use App\Models\Homologacion;
use App\Models\FichaProyecto;
use App\Models\ProyectoCerrado;
use App\Models\ForecastOperativo;
use App\Models\AplicacionCosto;
use App\Models\ObraEstado;
use App\Models\ObservacionObra;
use App\Models\Distribucion;
use App\Models\BolsaAsignacion;
use App\Models\ItemDistribucion;
use App\Models\ReasignacionItem;
use App\Models\CierrePeriodo;
use App\Models\BolsaMonto;
use App\Models\UnBolsa;
use App\Models\User;
use App\Models\ManoObraAsignacion;
use App\Services\DistribucionService;
use App\Services\DistribucionManoObraService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Exports\ResumenDistribucionExport;
use App\Exports\FacturadoTipoExport;
use App\Exports\InactivasConSaldoExport;
use Maatwebsite\Excel\Facades\Excel;
use App\Models\DistribucionVersion;
use Barryvdh\DomPDF\Facade\Pdf;

class DistribucionCostosController extends Controller
{
    /** Bolsas de apoyo (ADM/COM/CNT) que NO son obras: se excluyen de la lista de distribución en TODAS
     *  las vistas (incluida admin/director, que no filtra por prefijo de departamento). */
    private const BOLSAS_APOYO_EXCLUIDAS = ['ADM00099', 'COM00099', 'CNT00099'];

    /** Eventos de versión que dejan el informe CONGELADO (foto inmutable al enviar). Son los únicos que:
     *  (a) guardan bolsas/notas/detalle en el snapshot, (b) muestran el "Informe de costos" congelado, y
     *  (c) se pueden RESTAURAR (volver a dejar esa versión como la vigente). Los borradores ('guardado')
     *  NO entran: no se pueden restaurar. 'restaurado' es el evento que deja una restauración en bitácora. */
    private const EVENTOS_CONGELADOS = ['enviado', 'reenviado', 'restaurado'];

    private array $categorias = DistribucionService::CATEGORIAS;

    private DistribucionService $svc;

    /** Memo por request: evita recomputar agregaciones idénticas (sumaMes/sumaAcum/MO) que el panel
     *  "Estado del cierre" y el resumen repiten varias veces en la misma carga de la pantalla. */
    private array $memo = [];

    public function __construct()
    {
        $this->svc = new DistribucionService();
    }

    public function consultas(Request $request)
    {
        // El guardado es global (un plano por período + departamento). Aquí se muestra UNA sola lista:
        // un registro por (mes, año, departamento) que agrupa todo lo distribuido (inventario + bolsa +
        // mano de obra + provisiones) y, si existe, el borrador de "otros costos" por cuenta. El origen
        // se distingue con etiquetas dentro de la misma fila, no con secciones separadas. Esto es solo
        // presentación: la trazabilidad (versiones, guardado_por, enviado_por, fechas) no se toca.
        $dists = Distribucion::orderByDesc('version')->orderByDesc('created_at')->get();

        // Visibilidad por departamento: un usuario restringido (p. ej. "Dir instalaciones") solo ve y
        // gestiona las distribuciones de SU departamento. Admin / contabilidad / gerencia ven todas.
        $deptosVisibles = $request->user()?->departamentosVisibles();
        if ($deptosVisibles !== null) {
            $dists = $dists->filter(fn ($d) => in_array($d->departamento, $deptosVisibles, true))->values();
        }

        $usuarios = User::pluck('name', 'id');

        $finales = DistribucionVersion::whereIn('evento', self::EVENTOS_CONGELADOS)
            ->orderByDesc('id')->get(['id', 'distribucion_id'])
            ->unique('distribucion_id')->keyBy('distribucion_id');

        $depDeUn = \App\Models\UnBolsa::pluck('departamento', 'codigo'); // codigo UN => departamento

        // Agrupar por período + departamento. Como viene ordenado por versión desc, el PRIMER registro
        // de cada tipo (obras / áreas) en el grupo es el vigente (mayor versión) y es el representativo.
        $grupos = [];
        foreach ($dists as $d) {
            $k = $d->mes.'|'.$d->anio.'|'.($d->departamento ?? '');
            if (! isset($grupos[$k])) {
                $grupos[$k] = ['mes' => (int) $d->mes, 'anio' => (int) $d->anio, 'departamento' => $d->departamento,
                    'obras' => null, 'areas' => null, 'obras_dist_ids' => []];
            }
            $tipo = ($d->tipo ?? 'obras') === 'areas' ? 'areas' : 'obras';

            // Ids de las distribuciones de OBRAS del grupo (vigente + reemplazadas): sirven para listar el
            // historial de GUARDADOS (cada guardado quedó como una versión con su foto de los números).
            if ($tipo === 'obras') {
                $grupos[$k]['obras_dist_ids'][] = $d->id;
            }

            if ($grupos[$k][$tipo] !== null) continue; // ya tomamos el vigente (mayor versión) de este tipo

            if ($tipo === 'areas') {
                $unsDep = $depDeUn->filter(fn ($dep) => $dep === $d->departamento)->keys();
                $montos = \App\Models\BolsaMonto::where('mes', $d->mes)->where('anio', $d->anio)
                    ->whereIn('un_codigo', $unsDep);
                $grupos[$k]['areas'] = [
                    'id' => $d->id, 'estado' => $d->estado,
                    'cuentas' => (clone $montos)->count(),
                    'a_distribuir' => (float) (clone $montos)->sum('monto_distribuir'),
                    'guardado_at' => $d->updated_at, 'guardado_por' => $usuarios[$d->guardado_por] ?? '—',
                ];
            } else {
                // Total distribuido que EN EFECTO se lleva al plano: solo cerradas/parciales (las abiertas
                // no se contabilizan). Mismo criterio que el resumen y el panel.
                $c = $this->distribuidoContabilizable($d);
                $aplicado  = $c['aplicado']; // inventario + otros costos (contabilizable)
                $provision = $c['provision'];
                $mo        = $c['mo'];
                $grupos[$k]['obras'] = [
                    'id' => $d->id, 'version' => $d->version, 'estado' => $d->estado,
                    'habilitada' => $d->edicion_habilitada,
                    'aplicado' => $aplicado, 'provision' => $provision, 'mo' => $mo,
                    'total' => $c['total'], // total distribuido (incluye provisión y MO), solo contabilizable
                    'obras' => $c['obras'],
                    'guardado_at' => $d->updated_at, 'guardado_por' => $usuarios[$d->guardado_por] ?? '—',
                    'enviado_at' => $d->enviado_at, 'version_final_id' => $finales[$d->id]->id ?? null,
                ];
            }
        }

        // Historial de GUARDADOS: cada versión (guardado/enviado/reenviado) de las distribuciones de obras
        // del grupo, con la foto de sus números (total distribuido y MC% del snapshot). Así un borrador
        // guardado varias veces por distintas personas muestra cada guardado (quién, cuándo, cuánto).
        $obrasDistIds = collect($grupos)->pluck('obras_dist_ids')->flatten()->filter()->unique()->values();
        // Se extraen SOLO los números que se muestran (total distribuido, MC%, N° obras) del snapshot con
        // json_extract, para no cargar los snapshots completos (pesados) en la lista.
        $eventosPorDist = $obrasDistIds->isEmpty()
            ? collect()
            : DistribucionVersion::whereIn('distribucion_id', $obrasDistIds->all())
                ->whereIn('evento', array_merge(['guardado'], self::EVENTOS_CONGELADOS))
                ->orderByDesc('id')
                ->selectRaw(
                    'id, distribucion_id, evento, user_nombre, created_at, '
                    .'json_extract(snapshot, \'$.todo.mc_pct\') as mc_pct, '
                    .'json_extract(snapshot, \'$.todo.cat."Distribuido por operaciones"\') as distribuido, '
                    .'json_extract(snapshot, \'$.obras_count\') as obras_count'
                )
                ->get()
                ->groupBy('distribucion_id');

        // Una fila unificada por (período, departamento), con los datos de ambos orígenes y sus etiquetas.
        $filas = collect($grupos)->map(function ($g) use ($eventosPorDist) {
            $o = $g['obras']; $a = $g['areas'];
            $guardadoAt  = $o['guardado_at'] ?? $a['guardado_at'] ?? null;
            $guardadoPor = $o['guardado_por'] ?? $a['guardado_por'] ?? '—';
            if ($o && $a && $a['guardado_at'] && (! $o['guardado_at'] || $a['guardado_at'] > $o['guardado_at'])) {
                $guardadoAt = $a['guardado_at']; $guardadoPor = $a['guardado_por'];
            }

            $historial = collect($g['obras_dist_ids'] ?? [])
                ->flatMap(fn ($id) => $eventosPorDist->get($id, collect()))
                ->sortByDesc('id')->values()
                ->map(fn ($ev) => [
                    'id'          => $ev->id,
                    'evento'      => (string) $ev->evento,
                    'usuario'     => $ev->user_nombre ?: '—',
                    'guardado_at' => $ev->created_at,
                    'total'       => (float) ($ev->distribuido ?? 0),
                    'mc_pct'      => $ev->mc_pct !== null ? (float) $ev->mc_pct : null,
                    'obras'       => $ev->obras_count !== null ? (int) $ev->obras_count : null,
                ])->all();
            $obrasHistVals = array_filter(array_column($historial, 'obras'), fn ($v) => $v !== null);
            $maxObrasHist = empty($obrasHistVals) ? 0 : max($obrasHistVals);
            // Aviso ámbar: el vigente luce incompleto si tiene bastantes menos obras que una versión
            // anterior del mismo grupo (menos de la mitad del máximo histórico y ≥ 3 obras de diferencia).
            $obrasVigente = $o['obras'] ?? 0;
            $incompleto = $o !== null && $maxObrasHist > 0
                && $obrasVigente < $maxObrasHist * 0.5
                && ($maxObrasHist - $obrasVigente) >= 3;

            return [
                'mes' => $g['mes'], 'anio' => $g['anio'], 'departamento' => $g['departamento'],
                'obras' => $o, 'areas' => $a,
                'historial' => $historial,
                'max_obras_historial' => $maxObrasHist,
                'incompleto' => $incompleto,
                'tiene_costos' => $o !== null,
                'tiene_otros'  => $a !== null,
                'guardado_at'  => $guardadoAt, 'guardado_por' => $guardadoPor,
                'orden'        => $g['anio'] * 100 + $g['mes'],
            ];
        })->sortByDesc('orden')->values();

        return view('operativo.distribucion-consultas', ['filas' => $filas]);
    }

    /**
     * Total DISTRIBUIDO que en efecto se lleva al plano de una distribución: solo obras cerradas/parciales
     * (las abiertas no se contabilizan). Devuelve aplicado (inventario+otros costos), MO, provisión, total
     * y el número de obras que cuentan. Es el mismo criterio del resumen y del panel "Estado del cierre".
     */
    private function distribuidoContabilizable(Distribucion $d): array
    {
        $mes = (int) $d->mes; $anio = (int) $d->anio; $dep = (string) $d->departamento;

        $cerradasPC    = ProyectoCerrado::pluck('codigo_proyecto')->flip();
        $estadoManualR = ObraEstado::pluck('estado', 'codigo_proyecto');
        $ingresoMes    = $this->sumaMes('Ingreso', $anio, $mes);
        $cont = function ($cod) use ($cerradasPC, $estadoManualR, $ingresoMes): bool {
            if (isset($cerradasPC[$cod])) return true;
            $e = $estadoManualR[$cod] ?? null;
            if ($e !== null) return in_array((string) $e, ['parcial', 'cerrada', 'cerrada_total', 'cerrada_parcial'], true);
            return abs((float) ($ingresoMes[$cod] ?? 0)) >= 0.5;
        };

        $aplicado = 0.0; $obras = [];
        foreach (AplicacionCosto::where('distribucion_id', $d->id)->where('es_provision', false)
                    ->where('monto_aplicar', '>', 0)
                    ->selectRaw('codigo_proyecto, SUM(monto_aplicar) as m')->groupBy('codigo_proyecto')->get() as $r) {
            if ($cont((string) $r->codigo_proyecto)) { $aplicado += (float) $r->m; $obras[(string) $r->codigo_proyecto] = true; }
        }

        $mo = 0.0;
        foreach ($this->manoObraDistribuidaPorObra($mes, $anio, $dep) as $cod => $m) {
            if ($cont((string) $cod)) $mo += (float) $m;
        }

        // Solo las provisiones DEL MES (nuevas suman, reverso del mes resta); las arrastradas no recuentan.
        $prov = (float) $this->provisionesDelMes($mes, $anio)
            ->filter(fn ($p) => \App\Models\User::departamentoDeCodigo((string) $p->codigo_proyecto) === $dep
                && $cont((string) $p->codigo_proyecto))
            ->sum('monto_neto');

        return [
            'aplicado' => round($aplicado, 2), 'mo' => round($mo, 2), 'provision' => round($prov, 2),
            'obras' => count($obras), 'total' => round($aplicado + $mo + $prov, 2),
        ];
    }

    /**
     * Consulta de obras para ingenieros de operación: réplica EN VIVO de las tarjetas de proyecto de
     * la distribución, en SOLO LECTURA. Reutiliza exactamente la misma fuente de datos que index()
     * (de modo que si los valores cambian al distribuir, aquí también), y la misma tarjeta en modo
     * readonly, pero sin acciones de distribución. El acceso editable queda en la pantalla de
     * distribución (requiere operación:editar); esta consulta solo requiere operación:ver.
     */
    public function consultaObras(Request $request)
    {
        $data = $this->index($request)->getData();
        $data['readonly'] = true;

        return view('operativo.consulta-obras', $data);
    }

    /**
     * Consulta "Obras por corte": TODAS las obras del departamento a una fecha de corte (mes/año), con
     * sus valores REALES distribuidos en ese corte (valor distribuido, otros costos, mano de obra,
     * provisiones, total), el saldo pendiente de distribuir, el estado y el margen del mes ($ y %), con
     * semáforo. A diferencia de la pantalla de distribución (que PRE-carga el pendiente como propuesta),
     * aquí se muestra lo efectivamente distribuido en la versión vigente del corte.
     */
    public function consultaCorte(Request $request)
    {
        $u = $request->user();
        [$mesDef, $anioDef] = $this->ultimoPeriodoConDatos();
        $mes  = (int) $request->get('mes', $mesDef);
        $anio = (int) $request->get('anio', $anioDef);

        // Departamento: el del usuario restringido manda; admin/contabilidad elige (por defecto el primero
        // que pueda ver). La consulta es SIEMPRE por un departamento (el Excel indica cuál).
        $dep = $this->departamentoConsultaCorte($u, $request->get('departamento'));

        $d = $this->consultaCorteData($mes, $anio, $dep);

        return view('operativo.consulta-corte', [
            'filas'        => $d['filas'],
            'totales'      => $d['totales'],
            'mes'          => $mes,
            'anio'         => $anio,
            'departamento' => $dep,
            'tieneVigente' => (bool) $d['vigente'],
            'depUsuario'   => $u?->departamentoUnico(),
        ]);
    }

    public function consultaCorteExcel(Request $request)
    {
        $u = $request->user();
        [$mesDef, $anioDef] = $this->ultimoPeriodoConDatos();
        $mes  = (int) $request->get('mes', $mesDef);
        $anio = (int) $request->get('anio', $anioDef);
        $dep  = $this->departamentoConsultaCorte($u, $request->get('departamento'));

        $d = $this->consultaCorteData($mes, $anio, $dep);

        $meses = ['', 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto',
            'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
        $depLabel = DistribucionService::DEPARTAMENTOS[$dep] ?? ucfirst($dep);

        $headers = ['OT', 'Nombre de la OT', 'Cliente', 'Valor distribuido (acum.)', 'Otros costos (acum.)',
            'Mano de obra (acum.)', 'Provisiones (acum.)', 'Total distribuido (acum.)', 'Saldo pendiente de distribuir',
            'Estado', 'Margen acumulado ($)', 'Margen acumulado (%)'];

        // Filas de datos (números crudos) + mapa de celdas a pintar con el semáforo (columna L = Margen %).
        $filasX = [];
        $pintar = [];
        $filaExcel = 6; // fila 1-5 = título/subtítulo/extracción/blanco/encabezado; los datos arrancan en 6
        foreach ($d['filas'] as $f) {
            $filasX[] = [
                $f['codigo'], $f['nombre'], $f['cliente'],
                round($f['distribuido']), round($f['otros']), round($f['mo']), round($f['provision']),
                round($f['total']), round($f['pendiente']),
                $this->estadoLabel($f['estado']),
                round($f['margen_pesos']),
                $f['margen_pct'] === null ? '—' : $f['margen_pct'],
            ];
            [$bg, $fg] = DistribucionService::COLORES_SEMAFORO[$f['nivel']] ?? ['FFFFFF', '000000'];
            $pintar[] = ['fila' => $filaExcel, 'col' => 'L', 'bg' => ltrim($bg, '#'), 'fg' => ltrim($fg, '#')];
            $filaExcel++;
        }

        $t = $d['totales'];
        $totalRow = ['TOTALES', '', '', round($t['distribuido']), round($t['otros']), round($t['mo']),
            round($t['provision']), round($t['total']), round($t['pendiente']), '',
            round($t['margen_pesos']), $t['margen_pct'] === null ? '—' : $t['margen_pct']];

        $export = new \App\Exports\ConsultaCorteExport(
            titulo: 'Consulta de obras por corte (acumulado)',
            subtitulo: 'Corte acumulado al: '.($meses[$mes] ?? $mes).' '.$anio.'   ·   '.$depLabel,
            headers: $headers,
            filas: $filasX,
            totalRow: $totalRow,
            pintar: $pintar,
            usuario: (string) ($u?->name ?: $u?->email ?: 'Usuario'),
            extraidoEn: now(),
        );

        $nombre = 'Obras_por_corte_'.$dep.'_'.$mes.'_'.$anio.'.xlsx';
        return \Maatwebsite\Excel\Facades\Excel::download($export, $nombre);
    }

    /** Departamento efectivo para la consulta por corte, respetando la visibilidad del usuario. */
    private function departamentoConsultaCorte(?User $u, ?string $elegido): string
    {
        $unico = $u?->departamentoUnico();
        if ($unico) return $unico;                           // usuario restringido: su departamento
        if (in_array($elegido, ['mantenimiento', 'instalaciones'], true)
            && ($u === null || $u->puedeVerDepartamento($elegido))) {
            return $elegido;
        }
        // Admin/contabilidad sin elegir: el primero que pueda ver (por defecto mantenimiento).
        $vis = $u?->departamentosVisibles();
        if (is_array($vis) && ! empty($vis)) return $vis[0];
        return 'mantenimiento';
    }

    private function estadoLabel(string $estado): string
    {
        return ['abierta' => 'Abierta', 'parcial' => 'Parcial', 'cerrada' => 'Cerrada'][$estado] ?? ucfirst($estado);
    }

    /**
     * Datos de la consulta "Obras por corte": por cada obra del departamento, los valores ACUMULADOS hasta
     * el corte (mes/año) — valor distribuido, otros costos, mano de obra, provisiones, total, ingreso y
     * margen —, el saldo pendiente de distribuir, y el estado (con la regla de reapertura). Acumulado =
     * sumado desde el inicio de la obra hasta ese corte (no solo el mes).
     *
     * @return array{mes:int,anio:int,departamento:string,vigente:bool,filas:array,totales:array}
     */
    private function consultaCorteData(int $mes, int $anio, string $dep): array
    {
        $esDep = fn ($cod) => \App\Models\User::departamentoDeCodigo((string) $cod) === $dep;
        // Corte acumulado: todo período anterior al corte, o del corte mismo.
        $hastaCorte = function ($q) use ($anio, $mes) {
            $q->where('anio', '<', $anio)->orWhere(fn ($s) => $s->where('anio', $anio)->where('mes', '<=', $mes));
        };

        // Distribuciones VIGENTES (la de mayor versión no reemplazada de CADA mes) hasta el corte: fuente
        // del ACUMULADO de lo distribuido (valor distribuido propio y otros costos de bolsa).
        $vigentesPorMes = Distribucion::where('departamento', $dep)->where('tipo', 'obras')
            ->where('reemplazada', false)->where($hastaCorte)
            ->orderByDesc('version')->get()
            ->groupBy(fn ($d) => $d->anio.'-'.$d->mes)
            ->map(fn ($g) => $g->first());
        $vigenteIds     = $vigentesPorMes->map(fn ($d) => $d->id)->values()->all();
        $vigenteCorteId = optional($vigentesPorMes->get($anio.'-'.$mes))->id; // la del corte (para el pendiente)

        // Valor distribuido (propio, 14→6) y otros costos (bolsa) ACUMULADOS por obra. Aparte, lo distribuido
        // SOLO en el corte (propio), para calcular el saldo que aún queda por distribuir.
        $porObra = []; $propioCorte = [];
        if (! empty($vigenteIds)) {
            foreach (AplicacionCosto::whereIn('distribucion_id', $vigenteIds)->where('monto_aplicar', '>', 0)->get() as $l) {
                $cod = (string) $l->codigo_proyecto;
                $porObra[$cod] ??= ['propio' => 0.0, 'bolsa' => 0.0];
                $m = (float) $l->monto_aplicar;
                $l->origen_bolsa ? $porObra[$cod]['bolsa'] += $m : $porObra[$cod]['propio'] += $m;
                if ($vigenteCorteId && (int) $l->distribucion_id === (int) $vigenteCorteId && ! $l->origen_bolsa) {
                    $propioCorte[$cod] = ($propioCorte[$cod] ?? 0.0) + $m;
                }
            }
        }

        // Mano de obra ACUMULADA (todas las asignaciones del depto hasta el corte) por obra destino.
        $moUns = UnBolsa::where('departamento', $dep)->pluck('codigo')->all();
        $moPorObra = [];
        if (! empty($moUns)) {
            foreach (ManoObraAsignacion::whereIn('bolsa_un', $moUns)->where($hastaCorte)
                     ->selectRaw('obra_destino, SUM(monto) as t')->groupBy('obra_destino')->get() as $r) {
                $moPorObra[(string) $r->obra_destino] = (float) $r->t;
            }
        }

        // Provisiones ACTIVAS al corte (se arrastran: son el saldo acumulado por pagar) por obra del depto.
        $provPorObra = [];
        foreach (\App\Models\Provision::activasEn($mes, $anio)->get() as $p) {
            $cod = (string) $p->codigo_proyecto;
            if (! $esDep($cod)) continue;
            $provPorObra[$cod] = ($provPorObra[$cod] ?? 0.0) + (float) $p->monto;
        }

        // Ingreso ACUMULADO al corte y saldo pendiente en 1420 (ya es acumulado) por obra.
        $ingAcum   = $this->sumaAcum('Ingreso', $anio, $mes);
        $costoAcum = $this->sumaAcum('Costos aplicados', $anio, $mes);
        $pend14 = RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
            ->where('cuenta_contable', 'like', \App\Services\DistribucionService::PREFIJO_BOLSA.'%')
            ->where($hastaCorte)
            ->selectRaw('codigo_proyecto, SUM(estado_er) as saldo')
            ->groupBy('codigo_proyecto')->pluck('saldo', 'codigo_proyecto');

        // Universo = TODAS las obras del departamento con cualquier actividad o saldo acumulado al corte.
        $cerradasDep = ObraEstado::whereIn('estado', ['cerrada', 'cerrada_total', 'cerrada_parcial', 'parcial'])
            ->pluck('codigo_proyecto');
        $pendDep = $pend14->filter(fn ($s, $c) => abs((float) $s) >= 1)->keys();
        $codigos = collect(array_keys($porObra))
            ->merge(array_keys($provPorObra))->merge(array_keys($moPorObra))
            ->merge(collect($ingAcum)->keys())->merge(collect($costoAcum)->keys())
            ->merge($cerradasDep)->merge($pendDep)
            ->map(fn ($c) => (string) $c)->filter($esDep)->unique();

        // Excluir bolsas (U.N.) y bolsas de apoyo: no son obras.
        $bolsaCodigos = array_flip(UnBolsa::codigos());
        $codigos = $codigos->reject(fn ($c) => isset($bolsaCodigos[$c]) || in_array($c, self::BOLSAS_APOYO_EXCLUIDAS, true))
            ->sort()->values()->all();

        $fichas    = FichaProyecto::whereIn('codigo_proyecto', $codigos)->get()->keyBy('codigo_proyecto');
        $nombreMov = RegistroFinanciero::whereIn('codigo_proyecto', $codigos)->pluck('nombre_proyecto', 'codigo_proyecto');
        $cerradasPC    = ProyectoCerrado::pluck('codigo_proyecto')->flip();
        $estadoManualR = ObraEstado::pluck('estado', 'codigo_proyecto');
        $fechaCierreR  = ProyectoCerrado::whereNotNull('fecha_cierre')->pluck('fecha_cierre', 'codigo_proyecto')
            ->merge(ObraEstado::whereNotNull('fecha_cierre')->pluck('fecha_cierre', 'codigo_proyecto'));
        $cerradaEsteMes = function ($cod) use ($fechaCierreR, $mes, $anio): bool {
            $f = $fechaCierreR[$cod] ?? null;
            if (! $f) return false;
            $c = \Illuminate\Support\Carbon::parse($f);
            return (int) $c->year === (int) $anio && (int) $c->month === (int) $mes;
        };

        $filas = [];
        $tot = ['distribuido' => 0.0, 'otros' => 0.0, 'mo' => 0.0, 'provision' => 0.0, 'total' => 0.0,
            'pendiente' => 0.0, 'ingreso' => 0.0, 'margen_pesos' => 0.0, 'margen_pct' => null];

        foreach ($codigos as $cod) {
            $a = $porObra[$cod] ?? ['propio' => 0.0, 'bolsa' => 0.0];
            $distribuido = round((float) $a['propio'], 2);   // acumulado al corte
            $otros       = round((float) $a['bolsa'], 2);     // acumulado
            $mo          = round((float) ($moPorObra[$cod] ?? 0), 2);   // acumulado
            $prov        = round((float) ($provPorObra[$cod] ?? 0), 2); // saldo activo al corte
            $totalDist   = round($distribuido + $otros + $mo + $prov, 2);

            $ing   = (float) ($ingAcum[$cod] ?? 0);           // ingreso ACUMULADO al corte
            $mc    = round($ing - $totalDist, 2);             // margen acumulado = ingreso acum − costo distribuido acum
            $mcPct = $ing != 0 ? round($mc / $ing * 100, 1) : null;

            $saldo = (float) ($pend14[$cod] ?? 0);
            $pend  = $saldo < 0 ? abs($saldo) : 0.0;          // pendiente total en 1420 al corte
            // El 1420 ya refleja lo distribuido en meses anteriores (aplicado); resta solo lo del corte
            // (borrador aún no aplicado) para mostrar lo que realmente queda por distribuir.
            $rest  = round(max(0.0, $pend - (float) ($propioCorte[$cod] ?? 0)), 2);

            // Estado efectivo (con la regla de reapertura): cerrada / parcial / abierta.
            $em = (string) ($estadoManualR[$cod] ?? '');
            $esCerrada = isset($cerradasPC[$cod]) || in_array($em, ['cerrada', 'cerrada_total'], true);
            $reabierta = $esCerrada && abs($ing) >= 0.5 && ! $cerradaEsteMes($cod);
            if ($esCerrada && ! $reabierta) {
                $estado = 'cerrada';
            } elseif ($esCerrada || in_array($em, ['parcial', 'cerrada_parcial'], true) || abs($ing) >= 0.5) {
                $estado = 'parcial';
            } else {
                $estado = 'abierta';
            }

            $nivel = \App\Services\DistribucionService::nivelMargen($mcPct, $dep);

            $filas[] = [
                'codigo' => $cod,
                'nombre' => $fichas[$cod]->nombre_obra ?? $nombreMov[$cod] ?? $cod,
                'cliente' => $fichas[$cod]->cliente ?? '',
                'distribuido' => $distribuido, 'otros' => $otros, 'mo' => $mo, 'provision' => $prov,
                'total' => $totalDist, 'pendiente' => $rest, 'estado' => $estado,
                'reabierta' => $reabierta,
                'margen_pesos' => $mc, 'margen_pct' => $mcPct, 'nivel' => $nivel,
            ];

            $tot['distribuido'] += $distribuido; $tot['otros'] += $otros; $tot['mo'] += $mo;
            $tot['provision'] += $prov; $tot['total'] += $totalDist; $tot['pendiente'] += $rest;
            $tot['ingreso'] += $ing; $tot['margen_pesos'] += $mc;
        }

        $tot['margen_pct'] = $tot['ingreso'] != 0 ? round($tot['margen_pesos'] / $tot['ingreso'] * 100, 1) : null;

        return ['mes' => $mes, 'anio' => $anio, 'departamento' => $dep, 'vigente' => ! empty($vigenteIds),
            'filas' => $filas, 'totales' => $tot];
    }

    /**
     * Consulta de PROVISIONES (cuenta 26) por tercero, en solo lectura. Muestra el saldo de provisión
     * de cada tercero (Libro 1 = débito − crédito), acumulado al corte del período, con filtros por
     * departamento, período y buscador, y opción de desglose por proyecto/U.N. Depende de que la
     * cuenta 26 venga cargada por el importador (se clasifica como cuenta_mayor = 'Provisiones').
     */
    public function consultaProvisiones(Request $request)
    {
        $u = $request->user();
        [$mesDef, $anioDef] = $this->ultimoPeriodoConDatos();
        $mes  = (int) $request->get('mes', $mesDef);
        $anio = (int) $request->get('anio', $anioDef);
        $departamento = $request->get('departamento');
        $q = trim((string) $request->get('q', ''));

        $d = $this->provisionesData($mes, $anio, $u, $departamento, $q);

        return view('operativo.consulta-provisiones', [
            'filas'        => $d['filas'],
            'total'        => $d['total'],
            'mes'          => $mes,
            'anio'         => $anio,
            'departamento' => $departamento,
            'depUsuario'   => $u?->departamentoUnico(),
            'q'            => $q,
        ]);
    }

    /** Descarga a Excel de la consulta de provisiones (mismas columnas y filtros que la pantalla). */
    public function consultaProvisionesExcel(Request $request)
    {
        $u = $request->user();
        [$mesDef, $anioDef] = $this->ultimoPeriodoConDatos();
        $mes  = (int) $request->get('mes', $mesDef);
        $anio = (int) $request->get('anio', $anioDef);
        $departamento = $request->get('departamento');
        $q = trim((string) $request->get('q', ''));

        $d = $this->provisionesData($mes, $anio, $u, $departamento, $q);

        $head  = ['Obra', 'Nombre', 'Saldo provisión'];
        $filas = [$head];
        foreach ($d['filas'] as $f) {
            $filas[] = [$f['codigo'], $f['nombre'] ?: '—', round($f['saldo'])];
        }
        $filas[] = ['TOTAL', '', round($d['total'])];

        $depTag = $departamento ?: ($u?->departamentoUnico() ?: 'todos');

        return Excel::download(
            new \App\Exports\ProvisionesTerceroExport($filas),
            'Provisiones_'.$depTag.'_'.$anio.sprintf('%02d', $mes).'.xlsx'
        );
    }

    /**
     * Saldo de provisión (cuenta 26) por tercero, acumulado al corte (mes/año), respetando el
     * departamento del usuario/filtro y el buscador de tercero. Devuelve filas por tercero con su
     * desglose por proyecto/U.N. y el total general.
     *
     * @return array{filas: array<int, array{nit:?string,razon:?string,saldo:float,proyectos:array}>, total: float}
     */
    private function provisionesData(int $mes, int $anio, ?\App\Models\User $u, ?string $departamento, string $q): array
    {
        // U.N. con provisiones (cuenta 26) en el corte, filtradas por departamento ANTES del cruce
        // (el cruce es dentro de cada U.N., así que acotar las U.N. no altera su resultado).
        $codigos = RegistroFinanciero::where('cuenta_mayor', 'Provisiones')
            ->where(function ($x) use ($anio, $mes) {
                $x->where('anio', '<', $anio)
                  ->orWhere(fn ($s) => $s->where('anio', $anio)->where('mes', '<=', $mes));
            })
            ->distinct()->pluck('codigo_proyecto')->all();

        $codLista = $this->soloDepartamentoPermitido(
            array_map(fn ($c) => ['codigo' => (string) $c], $codigos), $u, $departamento
        );
        $codigos = array_column($codLista, 'codigo');

        // Mismo cruce FIFO que la cuenta 14: dentro de cada (U.N., cuenta), el crédito de SECAR y los
        // negativos consumen los débitos (MO primero) y sobrevive el saldo real. Filas por (U.N., cuenta, tercero).
        $rows = $this->svc->provisionesCruzadas($codigos, $anio, $mes);

        // Nombres de U.N. (fallback al nombre_proyecto del movimiento).
        $nombresFicha = \App\Models\FichaProyecto::whereIn('codigo_proyecto', $codigos)->pluck('nombre_obra', 'codigo_proyecto');

        // Agregación POR OBRA (U.N.) con desglose por cuenta/tercero.
        $porObra = [];
        foreach ($rows as $r) {
            $cod = $r['un'];
            $nombre = ($nombresFicha[$cod] ?? null) ?: $r['nombre_proyecto'];
            $porObra[$cod] ??= ['codigo' => $cod, 'nombre' => (string) $nombre, 'saldo' => 0.0, 'detalle' => []];
            $porObra[$cod]['saldo'] += $r['saldo'];
            // Desglose por (cuenta, tercero): varios documentos del mismo tercero/cuenta se suman.
            $dk = $r['cuenta'].'|'.($r['tercero_dcto'] ?: '—').'|'.($r['razon_social'] ?? '');
            $porObra[$cod]['detalle'][$dk] ??= [
                'cuenta' => $r['cuenta'], 'nit' => $r['tercero_dcto'] ?: null, 'razon' => $r['razon_social'] ?: null, 'saldo' => 0.0,
            ];
            $porObra[$cod]['detalle'][$dk]['saldo'] += $r['saldo'];
        }

        // Buscador de OBRA (código o nombre), aplicado tras el cruce.
        if ($q !== '') {
            $porObra = array_filter($porObra, fn ($o) => stripos($o['codigo'].' '.$o['nombre'], $q) !== false);
        }

        // Oculta obras con saldo $0 y, dentro de cada obra, las líneas de detalle en $0.
        $filas = [];
        foreach ($porObra as $o) {
            if (round($o['saldo']) == 0) continue;
            $o['detalle'] = array_values(array_filter($o['detalle'], fn ($d) => round($d['saldo']) != 0));
            usort($o['detalle'], fn ($a, $b) => abs($b['saldo']) <=> abs($a['saldo']));
            $filas[] = $o;
        }
        usort($filas, fn ($a, $b) => abs($b['saldo']) <=> abs($a['saldo']));

        $total = array_sum(array_column($filas, 'saldo'));

        return ['filas' => $filas, 'total' => $total];
    }

    public function index(Request $request)
    {
        $distId       = $request->get('dist');
        $distribucion = $distId ? Distribucion::find($distId) : null;

        // Un usuario restringido a un departamento no puede abrir/editar un borrador de OTRO (ni por ?dist=).
        // Se ignora el parámetro (arranca una base de su propio departamento) en vez de mostrar el ajeno.
        if ($distribucion && ! $request->user()?->puedeVerDepartamento($distribucion->departamento)) {
            $distribucion = null;
            $distId = null;
        }

        // Al entrar SIN ?dist (p. ej. desde el menú) se RETOMA el borrador abierto del período y
        // departamento del usuario, en vez de abrir una base nueva (que se veía "como se entregó").
        // Se carga EN LÍNEA (sin redirigir) para no cambiar el tipo de respuesta de index(). Solo en la
        // pantalla editable (no cuando index() lo llama consultaObras) y salvo que se pida una base nueva.
        if (! $distribucion && ! $request->boolean('nuevo') && $request->routeIs('operativo.distribucion')) {
            $distribucion = $this->borradorAbiertoDelUsuario($request);
            if ($distribucion) {
                $distId = $distribucion->id;
            }
        }

        if ($distribucion) {
            $mes  = (int) $distribucion->mes;
            $anio = (int) $distribucion->anio;
        } else {
            // Por defecto (sin filtro explícito) se muestra el ÚLTIMO período con información
            // cargada, no el mes en curso: si lo último fue junio, arranca en junio.
            [$defMes, $defAnio] = $this->ultimoPeriodoConDatos();
            $mes  = (int) $request->get('mes', $defMes);
            $anio = (int) $request->get('anio', $defAnio);
        }
        $tipo         = $request->get('tipo', 'todos');
        $estadoFiltro = $request->get('estado', 'todos');
        $vista        = $request->get('vista', 'todo');

        // Período YA ENVIADO (solo lectura, sin edición habilitada): la pantalla de Distribución es para
        // TRABAJAR; el congelado se ve en su PROPIA ventana (Informe de costos). Aquí NO se renderiza el
        // modo congelado "encima" (que calculaba las bolsas en vivo y se movía al aplicar el plano): se
        // muestra un aviso con el botón al informe aparte.
        if ($distribucion && $distribucion->estado === 'enviado' && ! $distribucion->edicion_habilitada
            && $request->routeIs('operativo.distribucion')) {
            $informeVer = DistribucionVersion::where('distribucion_id', $distribucion->id)
                ->whereIn('evento', self::EVENTOS_CONGELADOS)
                ->orderByDesc('id')->first();

            return view('operativo.distribucion-enviado', [
                'envio'            => $distribucion,
                'mes'              => $mes,
                'anio'             => $anio,
                'departamento'     => $distribucion->departamento,
                'informeVersionId' => $informeVer?->id,
                'puedeEditar'      => $request->user()->puedeEditarModulo('operacion')
                                      && CierrePeriodo::estaAbierto($mes, $anio),
            ]);
        }

        // Período contable (AAAAMM). Define QUÉ VERSIÓN de la homologación aplica:
        // si contabilidad cambió una cuenta, un período anterior sigue usando la suya.
        $periodo = Homologacion::periodo($anio, $mes);

        $homol = Homologacion::mapaEn($periodo);

        // Corte ACUMULADO al mes filtrado (mismo criterio que sumaAcum y que el
        // saldo de las bolsas): todos los períodos anteriores + el mes actual.
        // Así, al filtrar un mes histórico, la cuenta 14 refleja su estado real
        // a esa fecha, sin contaminarse con reclasificaciones de meses posteriores.
        $corteAcum = function ($q) use ($anio, $mes) {
            $q->where(function ($sub) use ($anio, $mes) {
                $sub->where('anio', '<', $anio)
                    ->orWhere(function ($s) use ($anio, $mes) {
                        $s->where('anio', $anio)->where('mes', '<=', $mes);
                    });
            });
        };

        // El "saldo por distribuir" y el estado abierto/cerrado se calculan SOLO sobre cuentas 1420
        // (costo por aplicar). La familia 1455 (inventario/cruce) NO entra: es inventario en tránsito,
        // mismo criterio que la bolsa. Así un proyecto sin saldo real en 1420 no aparece como abierto.
        $pref1420 = \App\Services\DistribucionService::PREFIJO_BOLSA.'%';
        $saldos14Query = RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
            ->where('cuenta_contable', 'like', $pref1420)
            ->selectRaw('codigo_proyecto, nombre_proyecto, cuenta_contable, MAX(descripcion) as descripcion, SUM(estado_er) as saldo')
            ->groupBy('codigo_proyecto', 'nombre_proyecto', 'cuenta_contable')
            ->havingRaw('ROUND(ABS(SUM(estado_er)), 0) >= 1'); // material: redondeado a peso ≥ $1 (sin centavos)

        if ($vista === 'mes') {
            $saldos14Query->where('anio', $anio)->where('mes', $mes);
        } else {
            $corteAcum($saldos14Query);
        }

        $saldos14 = $saldos14Query->get();

        // (Antes se exigía saldo NETO ≥ $1 en 1420 por proyecto para listar una obra; ahora el universo
        // incluye también las órdenes con ingreso o ficha activa aunque su neto sea 0, así que ese filtro
        // se retiró. Las cerradas se descartan más abajo por su estado.)

        $ingresoMes   = $this->sumaMes('Ingreso', $anio, $mes);
        $ingresoAcum  = $this->sumaAcum('Ingreso', $anio, $mes);
        $costoAplMes  = $this->sumaMes('Costos aplicados', $anio, $mes);
        $costoAplAcum = $this->sumaAcum('Costos aplicados', $anio, $mes);

        // Antigüedad de cada cuenta 14 (período más antiguo con pendiente), para el
        // reparto FIFO topado al facturado del mes. El reparto en sí se calcula más
        // abajo, sobre el saldo NETO abierto de cada cuenta (no el bruto por período).
        $periodoQuery = RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
            ->where('cuenta_contable', 'like', $pref1420) // antigüedad solo de las cuentas 1420 (las que se distribuyen)
            ->selectRaw('codigo_proyecto, cuenta_contable, MIN(anio*100+mes) as periodo')
            ->groupBy('codigo_proyecto', 'cuenta_contable');
        if ($vista === 'mes') {
            $periodoQuery->where('anio', $anio)->where('mes', $mes);
        } else {
            $corteAcum($periodoQuery);
        }
        $periodoCuenta = [];  // [cod|cuenta_14] => período más antiguo (anio*100+mes)
        foreach ($periodoQuery->get() as $r) {
            $periodoCuenta[$r->codigo_proyecto.'|'.$r->cuenta_contable] = (int) $r->periodo;
        }

        // Inventario en obra = saldo de cuenta 14 acumulado AL MES FILTRADO (es un stock,
        // no un flujo), para la proyección. Mismo corte que el saldo mostrado, para que
        // un mes histórico no se contamine con movimientos posteriores.
        $inventario14 = RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
            ->where($corteAcum)
            ->selectRaw('codigo_proyecto, SUM(estado_er) as saldo')
            ->groupBy('codigo_proyecto')
            ->pluck('saldo', 'codigo_proyecto');

        // Datos comerciales de la ficha: nombre del proyecto, cliente, valor de oferta
        // y costo presupuestado.
        $fichas = FichaProyecto::get(['codigo_proyecto', 'nombre_obra', 'cliente', 'margen_ofertado', 'valor_contratado', 'costo_estimado', 'activa'])
            ->keyBy('codigo_proyecto');

        $cerradas = ProyectoCerrado::pluck('codigo_proyecto')->flip();
        $estadosObra = ForecastOperativo::where('anio', $anio)
            ->selectRaw('codigo_proyecto, MAX(estado_obra) as estado_obra')
            ->groupBy('codigo_proyecto')
            ->pluck('estado_obra', 'codigo_proyecto');

        $estadoManual = ObraEstado::pluck('estado', 'codigo_proyecto');

        // Fechas de cierre por obra (de ambos registros: cierre contable ProyectoCerrado y cierre
        // desde la distribución ObraEstado). Sirve para mostrar en la distribución SOLO las órdenes
        // cerradas EN EL MES que se está trabajando; las cerradas en meses anteriores quedan fuera.
        $fechaCierre = ProyectoCerrado::whereNotNull('fecha_cierre')->pluck('fecha_cierre', 'codigo_proyecto')
            ->merge(ObraEstado::whereNotNull('fecha_cierre')->pluck('fecha_cierre', 'codigo_proyecto'));
        $cerradaEsteMes = function ($cod) use ($fechaCierre, $mes, $anio): bool {
            $f = $fechaCierre[$cod] ?? null;
            if (! $f) return false;
            $c = \Illuminate\Support\Carbon::parse($f);
            return (int) $c->year === (int) $anio && (int) $c->month === (int) $mes;
        };

        // Obras DISTRIBUIDAS en el mes en curso (tienen líneas de AplicacionCosto de este mes/año en
        // cualquier borrador/versión): tenían saldo en la 1420 que se distribuyó. Aunque queden cerradas
        // y su neto en 0, deben verse en la distribución del mes para poder totalizar. (A diferencia de
        // un simple movimiento de 1420 que netea 0 por un reverso/reclasificación, aquí hubo reparto.)
        $distribuidasEsteMes = AplicacionCosto::where('mes', $mes)->where('anio', $anio)
            ->where('monto_aplicar', '>', 0)
            ->distinct()->pluck('codigo_proyecto');
        $distribuidaEsteMes = $distribuidasEsteMes->flip();

        // Observaciones del coordinador para este mes/año
        $observaciones = ObservacionObra::where('anio', $anio)->where('mes', $mes)
            ->pluck('observacion', 'codigo_proyecto');

        // Líneas guardadas DE ESTE borrador (si estoy editando uno). Se separan las
        // aplicaciones propias de la obra (origen_bolsa null) de las que vienen de una
        // bolsa (origen_bolsa) para no repoblar por error los inputs de la obra.
        $guardado = $distribucion
            ? AplicacionCosto::where('distribucion_id', $distribucion->id)
                ->whereNull('origen_bolsa')->get()->groupBy('codigo_proyecto')
            : collect();

        // Asignaciones de bolsa de ESTE borrador (para pintar los chips y descontar
        // el disponible de cada bolsa).
        $asignBolsa = $distribucion
            ? BolsaAsignacion::where('distribucion_id', $distribucion->id)->get()
            : collect();
        $asignPorObra  = $asignBolsa->groupBy('codigo_proyecto');
        $asignPorBolsa = $asignBolsa->groupBy('bolsa_codigo')->map(fn ($g) => (float) $g->sum('monto'));

        // Trazabilidad del borrador: códigos que YA se trabajaron en ESTE borrador (aplicaciones —propias
        // o de bolsa— o asignaciones de bolsa). Deben conservarse en la lista aunque ahora estén cerrados
        // o sin saldo, para no perder el rastro de lo que se distribuyó.
        $enBorrador = $distribucion
            ? array_flip(
                AplicacionCosto::where('distribucion_id', $distribucion->id)->distinct()->pluck('codigo_proyecto')
                    ->merge($asignBolsa->pluck('codigo_proyecto'))
                    ->filter()->unique()->values()->all()
            )
            : [];

        $obras = [];
        foreach ($saldos14 as $s) {
            $cod = $s->codigo_proyecto;
            if (!isset($obras[$cod])) {
                $obras[$cod] = $this->nuevaObra(
                    $cod, $s->nombre_proyecto, $cerradas, $estadosObra, $fichas,
                    $ingresoMes, $ingresoAcum, $costoAplMes, $costoAplAcum
                );
            }

            $saldo = round((float) $s->saldo, 2);
            $h     = $homol[(string) $s->cuenta_contable] ?? null;
            $estructura = $h->estructura ?? 'OTROS COSTO';
            if (!isset($this->categorias[$estructura])) $estructura = 'OTROS COSTO';

            $pendiente = $saldo < 0 ? abs($saldo) : 0;
            $reversado = $saldo > 0 ? $saldo : 0;

            $obras[$cod]['cat'][$estructura]['pendiente'] += $pendiente;
            $obras[$cod]['cat'][$estructura]['reversado'] += $reversado;
            $obras[$cod]['cat'][$estructura]['subs'][] = [
                'cuenta_14' => (string) $s->cuenta_contable,
                'cuenta_61' => (string) ($h->cuenta_61 ?? 'SIN HOMOLOGAR'),
                'nombre'    => $h->nombre ?? $s->descripcion,
                'pendiente' => $pendiente,
                'reversado' => $reversado,
                'aplicar'   => $pendiente,
            ];
            $obras[$cod]['total_pendiente'] += $pendiente;
            $obras[$cod]['total_reversado'] += $reversado;
        }

        // Universo ampliado de órdenes: además de las que tienen saldo en 1420 (arriba), traer también
        // TODA orden que siga ABIERTA o PARCIAL al corte, tenga o no ingreso y tenga o no costo. El criterio
        // es el ESTADO de la orden, no el saldo: una OT facturada hace meses sin costo este mes sigue abierta
        // y DEBE verse. Las que aún no estén en $obras se crean en 0 (nuevaObra las deja neutras: no alteran
        // bolsa ni márgenes). Se saltan las bolsas (UN) y las bolsas de apoyo excluidas; el estado 'cerrada'
        // se descarta después, en el filtro. Las bolsas de área (UN) son el ORIGEN del costo, no obras.
        $bolsaCodigos = array_flip(UnBolsa::codigos());
        // La ampliación aplica a la vista ACUMULADA (la que usa el cliente). La vista 'mes' conserva su
        // semántica: solo las órdenes con movimiento de cuenta 14 en ese mes.
        if ($vista !== 'mes') {
            // Fuentes del universo de órdenes NO cerradas (con o sin ingreso, con o sin costo):
            //  (1) ingreso ACUMULADO al corte → facturó alguna vez y no se ha saldado/cerrado ("OT
            //      facturada sin costo"), antes quedaba invisible por exigir ingreso DEL MES;
            //  (2) ficha activa en el maestro;
            //  (3) estado operativo (ForecastOperativo) y (4) estado manual (ObraEstado) que NO sean cierre
            //      TOTAL: así una OT marcada abierta/parcial —o cerrada_parcial, que sigue teniendo parte
            //      abierta— aparece aunque no tenga ingreso ni costo todavía.
            // El estado real se recalcula por obra más abajo; solo las 'cerrada' totales caen en el filtro,
            // así que ser levemente incluyente aquí es inocuo (una que termine cerrada se descarta sola).
            $esCerrado = fn ($est) => in_array($est, ['cerrada', 'cerrada_total'], true);
            $codigosExtra = collect($ingresoAcum->keys())
                ->merge($fichas->filter(fn ($f) => (bool) $f->activa)->keys())
                ->merge($estadosObra->reject($esCerrado)->keys())
                ->merge($estadoManual->reject($esCerrado)->keys())
                // Órdenes CERRADAS EN ESTE MES (fecha de cierre dentro del mes/año que se distribuye):
                // se incluyen aunque no tengan otra actividad, para verlas en la distribución del mes.
                ->merge($fechaCierre->keys()->filter(fn ($c) => $cerradaEsteMes((string) $c)))
                // Órdenes DISTRIBUIDAS este mes (el saldo de 1420 que se repartió): aunque queden cerradas
                // y su neto en 0, deben verse para totalizar.
                ->merge($distribuidasEsteMes)
                ->unique();
            foreach ($codigosExtra as $cod) {
                $cod = (string) $cod;
                if ($cod === '' || isset($obras[$cod])) continue;
                if (isset($bolsaCodigos[$cod]) || in_array($cod, self::BOLSAS_APOYO_EXCLUIDAS, true)) continue;
                $obras[$cod] = $this->nuevaObra(
                    $cod, $fichas[$cod]->nombre_obra ?? $cod, $cerradas, $estadosObra, $fichas,
                    $ingresoMes, $ingresoAcum, $costoAplMes, $costoAplAcum
                );
            }
        }

        // Trazabilidad: las obras ya trabajadas en ESTE borrador deben estar en la lista aunque no tengan
        // saldo/ingreso ni ficha activa (se crean en 0 y conservan lo guardado). La exclusión de cerradas
        // del filtro respeta esta excepción. No se re-agregan las bolsas de apoyo.
        foreach (array_keys($enBorrador) as $cod) {
            $cod = (string) $cod;
            if ($cod === '' || isset($obras[$cod])) continue;
            if (isset($bolsaCodigos[$cod]) || in_array($cod, self::BOLSAS_APOYO_EXCLUIDAS, true)) continue;
            $obras[$cod] = $this->nuevaObra(
                $cod, $fichas[$cod]->nombre_obra ?? $cod, $cerradas, $estadosObra, $fichas,
                $ingresoMes, $ingresoAcum, $costoAplMes, $costoAplAcum
            );
        }

        // Provisiones ACTIVAS al período (se arrastran cada mes hasta reversarlas): se MUESTRAN todas
        // (informativas, para poder reversarlas). El COSTO del mes, en cambio, solo cuenta las DEL MES.
        $provisionesPorObra = $this->provisionesActivas($mes, $anio)->groupBy('codigo_proyecto');
        // Provisión NETA que SÍ suma al costo de este mes por obra (nuevas +, reverso del mes −).
        $provNetoPorObra = $this->provisionDelMesPorObra($mes, $anio);
        // Períodos con plano ENVIADO a contabilidad: una provisión de un período ya enviado solo se
        // puede REVERSAR; si su período aún no se ha enviado es "del mes · no enviada" y se ELIMINA.
        $periodosEnviados = \App\Models\Distribucion::where('estado', 'enviado')
            ->get(['mes', 'anio', 'departamento'])
            ->mapWithKeys(fn ($d) => [$d->mes.'|'.$d->anio.'|'.$d->departamento => true])->all();
        $periodosEnviadosAny = \App\Models\Distribucion::where('estado', 'enviado')
            ->get(['mes', 'anio'])->mapWithKeys(fn ($d) => [$d->mes.'|'.$d->anio => true])->all();

        // Obras con PROVISIÓN formal activa arrastrada (cuenta 26) que aún no estén en la lista: deben
        // verse aunque no tengan saldo 1420, ingreso ni ficha, porque su única "actividad" del mes puede
        // ser justo esa provisión que se arrastra desde un mes anterior y hay que seguir mostrando (hasta
        // reversarla). Se omiten las bolsas (UN) y las bolsas de apoyo; las cerradas caen luego en el
        // filtro, como el resto. (El plano/resumen ya re-incluye las provisiones vía Provision::activasEn.)
        foreach ($provisionesPorObra->keys() as $codProv) {
            $codProv = (string) $codProv;
            if ($codProv === '' || isset($obras[$codProv])) continue;
            if (isset($bolsaCodigos[$codProv]) || in_array($codProv, self::BOLSAS_APOYO_EXCLUIDAS, true)) continue;
            $obras[$codProv] = $this->nuevaObra(
                $codProv, $fichas[$codProv]->nombre_obra ?? $codProv, $cerradas, $estadosObra, $fichas,
                $ingresoMes, $ingresoAcum, $costoAplMes, $costoAplAcum
            );
        }

        foreach ($obras as $cod => &$o) {
            $o['provisiones'] = [];
            $g = $guardado[$cod] ?? collect();
            $savedAplicar = $g->where('es_provision', false)->keyBy('cuenta_14');

            // La obra está "distribuida" si YA tiene filas guardadas en ESTE borrador. Si NO (obra nueva,
            // o un borrador que nunca la distribuyó), se precarga el pendiente COMPLETO (requisito de
            // negocio: la pantalla precarga todo el pendiente; operaciones ajusta hacia abajo). Una obra
            // ya distribuida conserva lo guardado, incluidas las cuentas que el usuario dejó en 0.
            $obraDistribuida   = $distribucion && $savedAplicar->isNotEmpty();
            $o['precargada']   = ! $obraDistribuida;   // el front la marca "editada" para que el guardado la incluya

            // Proyecto sin ingreso en el mes: arranca en 0 (no se propone el pendiente),
            // salvo que ya tenga un valor guardado en el borrador.
            $sinIngreso = abs((float) $o['ingreso_mes']) < 0.5;

            // Operaciones trabaja desde el TOTAL: al cargar la distribución se precarga
            // el SALDO PENDIENTE COMPLETO de cada cuenta 14 (ellos ajustan hacia abajo).
            // El único límite es el saldo abierto de la cuenta (no se topa al facturado).
            foreach ($o['cat'] as $k => &$c) {
                foreach ($c['subs'] as &$sub) {
                    $sub['periodo'] = $periodoCuenta[$cod.'|'.$sub['cuenta_14']] ?? 0;
                    // "tope" del input = saldo pendiente completo (usado por "Aplicar todo").
                    $sub['tope']    = (float) $sub['pendiente'];

                    if (isset($savedAplicar[$sub['cuenta_14']])) {
                        $sub['aplicar'] = (float) $savedAplicar[$sub['cuenta_14']]->monto_aplicar;
                    } elseif ($obraDistribuida) {
                        // Obra ya distribuida: una cuenta sin fila = el usuario la dejó en 0.
                        $sub['aplicar'] = 0;
                    } else {
                        // Obra nueva / no distribuida: precargar el total pendiente (tengan o no ingreso).
                        $sub['aplicar'] = (float) $sub['pendiente'];
                    }
                }
                unset($sub);
            }
            unset($c);

            foreach ($provisionesPorObra[$cod] ?? [] as $p) {
                $enviada = isset($periodosEnviados[$p->mes.'|'.$p->anio.'|'.$p->departamento])
                    || (empty($p->departamento) && isset($periodosEnviadosAny[$p->mes.'|'.$p->anio]));
                $o['provisiones'][] = [
                    'id'          => $p->id,
                    'cuenta_14'   => $p->cuenta_14,
                    'cuenta_26'   => $p->cuenta_26,
                    'monto'       => (float) $p->monto,
                    'descripcion' => $p->descripcion,
                    'desde'       => sprintf('%02d/%d', $p->mes, $p->anio),
                    'nueva'       => ($p->mes === $mes && $p->anio === $anio), // registrada este mes
                    'enviada'     => $enviada, // ya entró en un plano enviado → solo reversable (no eliminable)
                ];
            }

            $sumA = 0;
            foreach ($o['cat'] as $c) foreach ($c['subs'] as $s) $sumA += $s['aplicar'];
            $o['sum_aplicar'] = $sumA;
            // Al COSTO del mes solo suma la provisión DEL MES (nuevas +, reverso del mes −). Las arrastradas
            // de meses anteriores se muestran igual (informativas) pero NO suman: ya se cargaron en su mes.
            $o['sum_prov']    = round((float) ($provNetoPorObra[$cod] ?? 0), 2);

            // Asignaciones de bolsa guardadas para esta obra: cuentan como costo del mes.
            // Se arrastra el detalle (cuentas 14 y períodos) para mostrar trazabilidad.
            $o['asignaciones_bolsa'] = ($asignPorObra[$cod] ?? collect())
                ->map(fn ($a) => [
                    'bolsa'   => $a->bolsa_codigo,
                    'monto'   => (float) $a->monto,
                    'detalle' => is_array($a->detalle) ? $a->detalle : [],
                ])
                ->values()->all();
            $o['sum_bolsa'] = array_sum(array_column($o['asignaciones_bolsa'], 'monto'));

            // Inventario en obra (cuenta 14 total) e inventario de almacén (0 por ahora)
            $saldoInv14 = (float) ($inventario14[$cod] ?? 0);
            $o['inventario_obra']    = $saldoInv14 < 0 ? abs($saldoInv14) : 0;
            $o['inventario_almacen'] = 0; // en actualización: pendiente módulo de almacén

            // ¿Obra CERRADA (contable o manual) de un mes ANTERIOR que vuelve a facturar ESTE mes?
            // Pedido del cliente: un proyecto cerrado que vuelve a facturar se REABRE y se muestra como
            // parcial (con alerta). Solo si su cierre NO es de este mismo mes (no se pelea con un cierre
            // recién hecho este mes).
            $reabrePorFactura = $this->reabiertaPorFacturacion((float) $o['ingreso_mes'], $cerradaEsteMes($cod));

            // Un cierre contable (registro en proyectos_cerrados) manda sobre todo: la obra queda Cerrada,
            // SALVO que vuelva a facturar este mes (entonces se reabre como parcial). Sin cierre contable,
            // el estado se resuelve por estado manual → ingreso del mes → ficha.
            if (isset($cerradas[$cod])) {
                if ($reabrePorFactura) {
                    $o['estado']    = 'parcial';
                    $o['reabierta'] = true;   // estaba cerrada contablemente y volvió a facturar
                } else {
                    $o['estado'] = 'cerrada';
                }
            } else {
                if (isset($estadoManual[$cod])) {
                    // Estado fijado a mano / guardado en el borrador (abierta/parcial/cerrada): MANDA.
                    // Antes el default por ingreso lo pisaba y, al reabrir el borrador, una obra puesta
                    // en "Parcial" volvía a "Abierta". El estado guardado se respeta tal cual. EXCEPCIÓN:
                    // una cerrada de un mes anterior que vuelve a facturar se reabre como parcial (alerta).
                    $em = (string) $estadoManual[$cod];
                    if (in_array($em, ['cerrada', 'cerrada_total'], true) && $reabrePorFactura) {
                        $o['estado']    = 'parcial';
                        $o['reabierta'] = true;
                    } else {
                        $o['estado'] = $em;
                    }
                } elseif ($o['estado'] !== 'cerrada') {
                    // Sin estado guardado: default por ingreso del mes (parcial si facturó, abierta si no).
                    $o['estado'] = abs((float) $o['ingreso_mes']) >= 0.5 ? 'parcial' : 'abierta';
                }

                // Cierre por ficha inactiva ("Activa" = No), cuidando el saldo de la cuenta 14:
                //  - sin saldo pendiente en cuenta 14 → se puede cerrar (estado = cerrada);
                //  - con saldo en cuenta 14 → NO se cierra; se marca para revisarla aparte.
                if (! $o['activa'] && $o['estado'] !== 'cerrada') {
                    $tieneSaldo14 = ($o['inventario_obra'] > 0.5) || ((float) $o['total_pendiente'] > 0.5);
                    if ($tieneSaldo14) {
                        $o['inactiva_con_saldo'] = true;   // queda abierta, para revisión
                    } else {
                        $o['estado'] = 'cerrada';           // inactiva y sin saldo: cerrar
                    }
                }
            }

            $this->calcularMargenes($o);
            // Departamento de la obra (por prefijo) para el semáforo de márgenes.
            $o['depto_margen'] = \App\Models\User::departamentoDeCodigo($cod);
            $o['tipo']   = $this->tipoObra($cod);
            $o['metodo'] = $o['estado'] === 'abierta'
                ? 'Reclasificar OT áreas → OT operación' : 'Cuenta 14 → 61';
            $o['observacion'] = (string) ($observaciones[$cod] ?? '');

            // Órdenes sin ingreso en el mes (p. ej. solo visita/mano de obra del supervisor):
            // Operaciones puede cargarles costo SIN autorización. El costo entra desde la
            // bolsa de área y se reclasifica 14→14 hacia la OT. La aplicación directa 14→61 sí
            // exige ingreso (no se reconoce costo contra la 6 sin facturación).
            $o['sin_ingreso']           = abs((float) $o['ingreso_mes']) < 0.5;
            $o['requiere_autorizacion'] = false; // ya no se exige autorización de gerencia
            $o['autorizado']            = false;
            $o['autorizacion_estado']   = null;
            $o['autorizacion_motivo']   = null;
            $o['autorizacion_coment']   = null;
            $o['autorizacion_monto']    = null;
            $o['bloqueado_ingreso']     = false; // la tarjeta nunca se bloquea
        }
        unset($o);

        // Filtro por departamento. El supervisor ve solo su departamento.
        // El director/admin ve todo, salvo que elija un departamento en el filtro.
        $usuario = $request->user();
        $depUsuario = $usuario?->departamentoUnico();               // 'mantenimiento' | 'instalaciones' | null
        $depElegido = $request->get('departamento');               // lo que elige el director/admin

        // Departamento efectivo: el del supervisor manda; si no, el elegido por el director.
        $depEfectivo = $depUsuario ?: ($depElegido ?: null);

        if ($depEfectivo) {
            $prefijosDepto = \App\Models\User::prefijosDeDepartamento($depEfectivo);
        } elseif ($usuario && $usuario->tieneFiltroDepartamento()) {
            // Tiene ambos deptos y no eligió: por seguridad ve solo sus prefijos permitidos
            $prefijosDepto = $usuario->departamentosPermitidos();
        } else {
            $prefijosDepto = null; // admin sin elegir = ve todo
        }

        // ($bolsaCodigos se definió arriba, junto al universo ampliado de órdenes.)

        // Obras marcadas inactivas en el maestro pero que AÚN tienen saldo en cuenta 14:
        // no se cierran; se listan aparte para revisarlas antes de cerrarlas.
        $inactivasConSaldo = [];
        foreach ($obras as $o) {
            if (empty($o['inactiva_con_saldo']) || isset($bolsaCodigos[$o['codigo']])) {
                continue;
            }
            $inactivasConSaldo[] = [
                'codigo'          => $o['codigo'],
                'nombre'          => $o['nombre'],
                'cliente'         => $o['cliente'],
                'inventario_obra' => $o['inventario_obra'],
                'total_pendiente' => $o['total_pendiente'],
            ];
        }
        usort($inactivasConSaldo, fn ($a, $b) => $b['inventario_obra'] <=> $a['inventario_obra']);
        // Acota el aviso ("Hay N obras…") al departamento filtrado en pantalla (y al permitido del usuario).
        $inactivasConSaldo = $this->soloDepartamentoPermitido($inactivasConSaldo, $usuario, $depEfectivo);

        $obras = array_filter($obras, function ($o) use ($tipo, $estadoFiltro, $prefijosDepto, $bolsaCodigos, $enBorrador, $cerradaEsteMes, $distribuidaEsteMes) {
            if (isset($bolsaCodigos[$o['codigo']])) return false;
            // Bolsas de apoyo (ADM00099, …): nunca son obras de distribución, en ninguna vista.
            if (in_array($o['codigo'], self::BOLSAS_APOYO_EXCLUIDAS, true)) return false;
            // Las órdenes CERRADas quedan fuera de la distribución base (las cerradas con saldo viven en
            // Contabilidad → Proyectos inactivos con saldo). EXCEPCIONES en las que SÍ se conservan:
            //  - si la obra YA se trabajó en ESTE borrador (trazabilidad de lo distribuido), o
            //  - si se CERRÓ EN ESTE MES (fecha de cierre dentro del mes/año que se distribuye), o
            //  - si se DISTRIBUYÓ ESTE MES (tenía saldo de 1420 que se repartió), aunque su neto sea 0.
            // El cierre del mes y lo distribuido son parte integral del proceso y se necesitan para
            // totalizar. Las cerradas en meses anteriores sin distribución este mes sí se omiten.
            if ($o['estado'] === 'cerrada'
                && ! isset($enBorrador[$o['codigo']])
                && ! $cerradaEsteMes($o['codigo'])
                && ! isset($distribuidaEsteMes[$o['codigo']])) {
                return false;
            }
            if ($tipo !== 'todos' && $o['tipo'] !== $tipo) return false;
            if ($estadoFiltro !== 'todos' && $o['estado'] !== $estadoFiltro) return false;

            // Filtro por departamento: la obra debe empezar por uno de los prefijos permitidos
            if ($prefijosDepto !== null) {
                $cod = strtoupper($o['codigo']);
                $ok = false;
                foreach ($prefijosDepto as $pref) {
                    if (str_starts_with($cod, $pref)) { $ok = true; break; }
                }
                if (!$ok) return false;
            }

            return true;
        });

        // Orden CONSECUTIVO ALFANUMÉRICO por código (C0001, C0002, …): orden natural (C2 antes que C10)
        // y agrupado por prefijo. Es solo presentación; afecta la Distribución y la Consulta de Obras
        // (comparten index()) y queda consistente con los reportes, que ya ordenan por código.
        uasort($obras, fn($a, $b) => strnatcasecmp($a['codigo'], $b['codigo']));

        // Detalle de ítems por cuenta (Fase B/C): los ítems del período de cada obra,
        // agrupados por cuenta de costo, con su neto (salidas − reintegros).
        $this->adjuntarItemsPorCuenta($obras, $mes, $anio);

        // Catálogo para el desplegable de provisiones: las cuentas vigentes EN ESTE PERÍODO.
        $catalogo = Homologacion::vigentesEn($periodo)
            ->orderBy('cuenta_14')
            ->get(['cuenta_14', 'cuenta_61', 'nombre', 'estructura']);

        $bloqueado = $distribucion && $distribucion->estado === 'enviado' && !$distribucion->edicion_habilitada;

        // Panel: DOS bolsas grandes (Mantenimiento e Instalaciones). Cada una con su total
        // (saldo de todas sus UN), su "a distribuir" (suma de montos editados en el cierre) y
        // el disponible = a_distribuir − lo ya asignado en este borrador.
        //
        // En una vista ENVIADA/congelada, las bolsas se pintan desde el SNAPSHOT tomado al enviar (no en
        // vivo): así aplicar el plano —que mueve 14→6 y baja el saldo de la cuenta 14— no cambia las
        // cifras de Otros costos de la vista congelada. En un borrador editable se calcula en vivo.
        $bolsas = null;
        $informeVersionId = null;   // versión enviada a la que apunta el botón "Ver informe de costos (congelado)"
        if ($bloqueado && $distribucion) {
            $snapEnviado = DistribucionVersion::where('distribucion_id', $distribucion->id)
                ->whereIn('evento', self::EVENTOS_CONGELADOS)
                ->orderByDesc('id')->first();
            $informeVersionId = $snapEnviado?->id;
            $snap = $snapEnviado?->snapshot ?? [];
            if (! empty($snap['bolsas']) && is_array($snap['bolsas'])) {
                $bolsas = array_values($snap['bolsas']);
            }
        }
        if ($bolsas === null) {
            $bolsas = $this->svc->bolsasGrandes($depEfectivo, $periodo, $anio, $mes, $vista);
        }
        foreach ($bolsas as &$bp) {
            $bp['asignado']   = (float) ($asignPorBolsa[$bp['codigo']] ?? 0);
            $bp['disponible'] = max(0.0, round($bp['a_distribuir'] - $bp['asignado'], 2));

            // Pool RESTANTE por (UN|cuenta) para el consumo FIFO en vivo del front: se parte
            // del "a distribuir" y se descuenta lo ya consumido en asignaciones previas del borrador.
            $rest = [];
            foreach ($bp['lineas'] as $l) {
                $k = $l['un_codigo'].'|'.$l['cuenta_14'];
                $rest[$k] = [
                    'un_codigo' => $l['un_codigo'], 'cuenta_14' => $l['cuenta_14'], 'cuenta_61' => $l['cuenta_61'],
                    'periodo'   => $l['periodo'],   'pendiente' => (float) $l['monto_distribuir'],
                ];
            }
            foreach ($asignBolsa->where('bolsa_codigo', $bp['codigo']) as $a) {
                foreach ((array) (is_array($a->detalle) ? $a->detalle : []) as $d) {
                    $k = ($d['un_codigo'] ?? '').'|'.($d['cuenta_14'] ?? '');
                    if (isset($rest[$k])) {
                        $rest[$k]['pendiente'] -= (float) $d['monto'];
                    }
                }
            }
            $bp['pool'] = array_values(array_filter($rest, fn ($r) => $r['pendiente'] > 0.5));
        }
        unset($bp);
        unset($bp);

        // Detalle por TERCERO de cada bolsa (tabla plana del "Ver detalle por cuenta"), con el cruce
        // FIFO de SECAR ya atribuido. Se agrupa por departamento (= codigo de la bolsa grande).
        $unBolsas  = UnBolsa::where('activo', true)
            ->when($depEfectivo, fn ($q) => $q->where('departamento', $depEfectivo))
            ->get(['codigo', 'departamento']);
        $deptoDeUnB = $unBolsas->pluck('departamento', 'codigo');
        $detalleUn  = $this->svc->detalleBolsaTerceros($unBolsas->pluck('codigo')->all(), $periodo, $anio, $mes, $vista);
        $detalleBolsas = [];   // [departamento => [líneas por tercero]]
        foreach ($detalleUn as $un => $lineasUn) {
            $dep = $deptoDeUnB[$un] ?? null;
            if (! $dep) continue;
            foreach ($lineasUn as $lnU) {
                // Nómina (cuenta de mano de obra): se distribuye por la bolsa de mano de obra, no como
                // otros costos; no se muestra en este detalle de otros costos.
                if (! empty($lnU['es_mo'])) continue;
                $detalleBolsas[$dep][] = $lnU;
            }
        }

        // Candidatos destino para reasignar ítems (búsqueda por código/nombre/cliente).
        $destinos = FichaProyecto::get(['codigo_proyecto', 'nombre_obra', 'cliente'])
            ->map(fn ($f) => ['codigo' => $f->codigo_proyecto, 'nombre' => (string) $f->nombre_obra, 'cliente' => (string) $f->cliente])
            ->values();

        // ─── Mano de obra directa por PERSONA: ahora se asigna DENTRO de cada obra destino ───
        // Costo completo por persona (maestro Mano de obra directa), agrupado por departamento, y las
        // asignaciones ya guardadas por obra (para pre-cargar las líneas dentro de cada tarjeta).
        $moDeptos = $depEfectivo ? [$depEfectivo] : array_keys(DistribucionService::DEPARTAMENTOS);
        $moPersonasDep = [];   // [depto => [cedula => {nom,doc,total}]]
        $moUns = [];
        foreach ($moDeptos as $d) {
            $codigosD = UnBolsa::where('activo', true)->where('departamento', $d)->pluck('codigo')->all();
            $moUns = array_merge($moUns, $codigosD);
            // MO realmente EXTRAÍDA de la bolsa por persona (no el bruto de nómina): si un reverso de SECAR
            // ya consumió parte del sueldo/SS en la bolsa, esa parte no queda para distribuir. Así el panel
            // por persona suma lo mismo que la tarjeta de "Mano de obra".
            $ext = [];
            $this->svc->detalleBolsaTerceros($codigosD, $periodo, $anio, $mes, $vista, $ext);
            $porCed = [];
            foreach ($this->svc->manoObraDirectaPorPersona($codigosD, $anio, $mes, $d) as $ced => $p) {
                $bruto = (float) $p['total'];
                $extr  = round((float) ($ext[(string) $ced] ?? 0.0), 2);
                if ($extr <= 0.005) continue; // su MO fue consumida por reversos: nada por distribuir
                $ratio = $bruto > 0.005 ? $extr / $bruto : 0.0;    // escalar el desglose a lo extraído
                $conc  = array_map(fn ($c) => ['concepto' => $c['concepto'], 'monto' => round(((float) $c['monto']) * $ratio, 2)], $p['conceptos'] ?? []);
                $porCed[(string) $ced] = ['nom' => $p['nombre'], 'doc' => $p['doc'], 'total' => $extr, 'conceptos' => $conc];
            }
            $moPersonasDep[$d] = $porCed;
        }

        // Asignaciones guardadas del período POR OBRA → [{ced,nom,monto}] (prefill de las líneas).
        $moAsigPorObra = [];
        foreach (ManoObraAsignacion::whereIn('bolsa_un', $moUns)->where('mes', $mes)->where('anio', $anio)->get() as $a) {
            $ced = (string) ($a->persona ?: $a->tercero);
            $obra = (string) $a->obra_destino;
            $moAsigPorObra[$obra][$ced]['ced'] = $ced;
            $moAsigPorObra[$obra][$ced]['nom'] = (string) $a->tercero_nombre;
            $moAsigPorObra[$obra][$ced]['monto'] = ($moAsigPorObra[$obra][$ced]['monto'] ?? 0) + (float) $a->monto;
        }
        $moAsigPorObra = array_map('array_values', $moAsigPorObra);

        // El "queda" por tercero debe reflejar TODAS las asignaciones GUARDADAS del mes/departamento,
        // sin importar el filtro de tipo en pantalla. El front descuenta en vivo solo las líneas del
        // DOM (obras visibles); por eso aquí se netea el total de cada persona con la MO ya guardada en
        // obras que NO están en pantalla (otro tipo, otro estado). Así, al cambiar de tipo, el saldo
        // no se reinicia al total.
        $obrasEnPantalla = array_flip(array_map('strval', array_keys($obras)));
        $moGuardadaFueraDePantalla = [];   // [cédula => monto guardado en obras no visibles]
        foreach ($moAsigPorObra as $obra => $lineas) {
            if (isset($obrasEnPantalla[(string) $obra])) continue; // visible: el JS ya lo descuenta del DOM
            foreach ($lineas as $ln) {
                $ced = (string) ($ln['ced'] ?? '');
                if ($ced === '') continue;
                $moGuardadaFueraDePantalla[$ced] = ($moGuardadaFueraDePantalla[$ced] ?? 0) + (float) ($ln['monto'] ?? 0);
            }
        }
        foreach ($moPersonasDep as $dMo => &$personasMo) {
            foreach ($personasMo as $cedMo => &$pMo) {
                $fuera = (float) ($moGuardadaFueraDePantalla[(string) $cedMo] ?? 0);
                if ($fuera > 0) {
                    $pMo['total'] = max(0.0, round((float) $pMo['total'] - $fuera, 2));
                }
            }
            unset($pMo);
        }
        unset($personasMo);

        // MO distribuida por obra (lo guardado) → se suma al total "En esta distribución" de la tarjeta,
        // para que el número coincida con su tooltip (inventario + provisiones + bolsa + mano de obra).
        foreach ($obras as $cod => &$oMo) {
            $oMo['sum_mo'] = round((float) array_sum(array_column($moAsigPorObra[$cod] ?? [], 'monto')), 2);
        }
        unset($oMo);

        [$moMesAnt, $moAnioAnt] = $mes <= 1 ? [12, $anio - 1] : [$mes - 1, $anio];
        $moHayMesAnterior = ! empty($moUns) && ManoObraAsignacion::whereIn('bolsa_un', $moUns)
            ->where('mes', $moMesAnt)->where('anio', $moAnioAnt)->exists();

        // Info por obra (ingreso, costo aplicado, inventario) para recalcular costo real/margen en vivo.
        $moObrasInfo = [];
        foreach ($fichas as $cod => $f) {
            if (! $f->activa || isset($bolsaCodigos[$cod])) continue;
            $inv = (float) ($inventario14[$cod] ?? 0);
            $moObrasInfo[(string) $cod] = [
                'nombre'     => (string) $f->nombre_obra,
                'ingreso'    => round((float) ($ingresoAcum[$cod] ?? 0), 2),
                'costo_apl'  => round(abs((float) ($costoAplAcum[$cod] ?? 0)), 2),
                'inventario' => $inv < 0 ? round(abs($inv), 2) : 0.0,
            ];
        }

        // Panel "Estado del cierre · en vivo": ingreso/costo por depto (y el total del mes),
        // con el MISMO cálculo de "Ver resumen". El front recalcula el depto filtrado en vivo.
        $estadoCierre = $this->estadoCierreMes($mes, $anio);

        // Obras que estaban CERRADAS y se reabrieron como parciales por volver a facturar este mes
        // (para el aviso superior). Solo las que de verdad se muestran (ya filtradas por departamento).
        $reabiertas = array_values(array_map(
            fn ($o) => ['codigo' => $o['codigo'], 'nombre' => $o['nombre'] ?? ''],
            array_filter($obras, fn ($o) => ! empty($o['reabierta']))
        ));

        return view('operativo.distribucion', [
            'obras'        => $obras,
            'reabiertas'   => $reabiertas,
            'bolsas'       => $bolsas,
            'ingresoPorDepto'      => $estadoCierre['ingreso'],
            'costoGuardadoPorDepto'=> $estadoCierre['costo'],
            'costoDetPorDepto'     => $estadoCierre['det'],
            'porDistribuirPorDepto'=> $estadoCierre['pordist'],
            'vdtIngreso'   => $estadoCierre['vdt'],   // ingreso de VDT (venta directa), solo para el panel
            'detalleBolsas'=> $detalleBolsas,
            'destinos'     => $destinos,
            'categorias'   => $this->categorias,
            'catalogo'     => $catalogo,
            'mes'          => $mes,
            'anio'         => $anio,
            'tipo'         => $tipo,
            'estadoFiltro' => $estadoFiltro,
            'vista'        => $vista,
            'depUsuario'   => $depUsuario,
            'depEfectivo'  => $depEfectivo,
            'envio'        => $distribucion,
            'distId'       => $distribucion?->id,
            'bloqueado'    => $bloqueado,
            'informeVersionId' => $informeVersionId,   // para el botón "Ver informe de costos (congelado)"
            'edicionAbierta' => CierrePeriodo::estaAbierto($mes, $anio),
            'kpiPendiente' => array_sum(array_column($obras, 'total_pendiente')),
            'kpiObras'     => count($obras),
            'kpiAlertas'   => count(array_filter($obras, fn($o) => $o['semaforo'] === 'rojo')),
            'inactivasConSaldo' => $inactivasConSaldo,
            // Datos para asignar mano de obra directa DENTRO de cada obra destino (línea por línea).
            'moPersonasDep' => $moPersonasDep, 'moAsigPorObra' => $moAsigPorObra, 'moObrasInfo' => $moObrasInfo,
            'moHayMesAnterior' => $moHayMesAnterior, 'moMesAnt' => $moMesAnt, 'moAnioAnt' => $moAnioAnt,
        ]);
    }

    /**
     * Listado de obras marcadas INACTIVAS en el maestro que TODAVÍA tienen saldo en la
     * cuenta 14 (no se cierran hasta revisarlas). Visible para Operación y Contabilidad.
     */
    public function obrasInactivas(Request $request)
    {
        $u = $request->user();
        abort_unless($u && ($u->puedeVerModulo('operacion') || $u->puedeVerModulo('contabilidad')), 403,
            'No tienes permiso para ver este listado.');

        [$mesDef, $anioDef] = $this->ultimoPeriodoConDatos();
        $mes  = (int) $request->get('mes', $mesDef);
        $anio = (int) $request->get('anio', $anioDef);
        $departamento = $request->get('departamento');

        $lista = $this->inactivasConSaldoData($mes, $anio, $u, $departamento);

        return view('operativo.inactivas-con-saldo', [
            'lista' => $lista, 'mes' => $mes, 'anio' => $anio, 'departamento' => $departamento,
            'total' => array_sum(array_column($lista, 'saldo_14')),
        ]);
    }

    /** Descarga a Excel del listado de obras inactivas con saldo en cuenta 14. */
    public function obrasInactivasExcel(Request $request)
    {
        $u = $request->user();
        abort_unless($u && ($u->puedeVerModulo('operacion') || $u->puedeVerModulo('contabilidad')), 403,
            'No tienes permiso para ver este listado.');

        [$mesDef, $anioDef] = $this->ultimoPeriodoConDatos();
        $mes  = (int) $request->get('mes', $mesDef);
        $anio = (int) $request->get('anio', $anioDef);
        $departamento = $request->get('departamento');

        $lista = $this->inactivasConSaldoData($mes, $anio, $u, $departamento);

        $filas = [['Código', 'Obra', 'Cliente', 'Saldo cuenta 14']];
        foreach ($lista as $f) {
            $filas[] = [$f['codigo'], $f['nombre'], $f['cliente'], round($f['saldo_14'], 2)];
        }
        $filas[] = ['', '', 'TOTAL', round(array_sum(array_column($lista, 'saldo_14')), 2)];

        // Hoja "Detalle": el despliegue completo por obra hasta el movimiento (cuenta, concepto,
        // tercero, documento, período, débito, crédito y neto = −SUM(estado_er)).
        $detalle = [['Obra', 'Cuenta', 'Concepto', 'Tercero', 'Documento', 'Período', 'Débito', 'Crédito', 'Neto']];
        foreach ($lista as $f) {
            foreach ($this->detalleMovimientos($f['codigo'], null, $mes, $anio) as $d) {
                $detalle[] = [$f['codigo'], $d['cuenta'], $d['concepto'], $d['tercero'], $d['documento'], $d['periodo'],
                    round($d['debito'], 2), round($d['credito'], 2), round($d['neto'], 2)];
            }
        }

        return Excel::download(new InactivasConSaldoExport($filas, $detalle), "Obras_inactivas_con_saldo_{$mes}_{$anio}.xlsx");
    }

    /**
     * Obras cuya ficha está inactiva (activa = false) y que tienen saldo en la cuenta 14
     * (|neto| > 0) al corte acumulado del mes/año. Consulta autónoma (no depende del
     * pipeline de la pantalla de distribución).
     *
     * @return array<int, array{codigo:string,nombre:string,cliente:string,saldo_14:float}>
     */
    private function inactivasConSaldoData(int $mes, int $anio, ?\App\Models\User $u = null, ?string $departamento = null): array
    {
        $saldos = RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
            ->where(function ($q) use ($anio, $mes) {
                $q->where('anio', '<', $anio)
                  ->orWhere(fn ($x) => $x->where('anio', $anio)->where('mes', '<=', $mes));
            })
            ->selectRaw('codigo_proyecto, SUM(estado_er) as neto')
            ->groupBy('codigo_proyecto')
            ->havingRaw('ABS(SUM(estado_er)) > 0.5')
            ->pluck('neto', 'codigo_proyecto');

        if ($saldos->isEmpty()) {
            return [];
        }

        $fichas = FichaProyecto::whereIn('codigo_proyecto', $saldos->keys()->all())
            ->where('activa', false)
            ->get(['codigo_proyecto', 'nombre_obra', 'cliente'])
            ->keyBy('codigo_proyecto');

        // Un cierre contable ya resuelve la obra: no debe reaparecer como pendiente por el residuo.
        $cerradas = ProyectoCerrado::pluck('codigo_proyecto')->flip();

        $lista = [];
        foreach ($fichas as $cod => $f) {
            if (isset($cerradas[$cod])) continue;
            $lista[] = [
                'codigo'   => (string) $cod,
                'nombre'   => (string) $f->nombre_obra,
                'cliente'  => (string) $f->cliente,
                'saldo_14' => abs((float) $saldos[$cod]),
            ];
        }
        usort($lista, fn ($a, $b) => $b['saldo_14'] <=> $a['saldo_14']);

        // Solo las obras del departamento filtrado (y del que el usuario tiene acceso).
        return $this->soloDepartamentoPermitido($lista, $u, $departamento);
    }

    /**
     * NIVEL 1 del despliegue: saldo en cuenta 14 de una obra inactiva NETEADO POR CUENTA. Una fila
     * por cuenta_contable con Débito, Crédito y Neto (= −SUM(estado_er) = débito − crédito), al
     * corte acumulado, con HAVING ABS(SUM(estado_er)) > 0.5, de mayor a menor por neto absoluto. La
     * suma de los netos cuadra con el "Saldo cuenta 14" de la obra (sin volcar todos los documentos).
     *
     * @return array<int, array{cuenta:string,concepto:string,debito:float,credito:float,neto:float}>
     */
    private function detalleInactivaData(string $codigo, int $mes, int $anio): array
    {
        $rows = RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
            ->where('codigo_proyecto', $codigo)
            ->where(function ($q) use ($anio, $mes) {
                $q->where('anio', '<', $anio)
                  ->orWhere(fn ($x) => $x->where('anio', $anio)->where('mes', '<=', $mes));
            })
            ->selectRaw('cuenta_contable, SUM(valor_debito) as debito, SUM(valor_credito) as credito, SUM(estado_er) as neto')
            ->groupBy('cuenta_contable')
            ->havingRaw('ABS(SUM(estado_er)) > 0.5')
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $conceptos = Homologacion::mapaEn(Homologacion::periodo($anio, $mes));

        $cuentas = [];
        foreach ($rows as $r) {
            $cuenta = (string) $r->cuenta_contable;
            $cuentas[] = [
                'cuenta'   => $cuenta,
                'concepto' => (string) ($conceptos[$cuenta]->nombre ?? ''),
                'debito'   => round((float) $r->debito, 2),
                'credito'  => round((float) $r->credito, 2),
                'neto'     => round(-1 * (float) $r->neto, 2), // −SUM(estado_er) = débito − crédito
            ];
        }
        usort($cuentas, fn ($a, $b) => abs($b['neto']) <=> abs($a['neto']));

        return $cuentas;
    }

    /**
     * NIVEL 2 del despliegue: los movimientos de UNA cuenta (o de todas, para el Excel) de una obra,
     * neteados por tercero + documento + período, para rastrear el residuo hasta el movimiento.
     * Neto = −SUM(estado_er). HAVING ABS(SUM(estado_er)) > 0.5, de mayor a menor por neto absoluto.
     *
     * @return array<int, array{cuenta:string,concepto:string,tercero:string,documento:string,periodo:string,debito:float,credito:float,neto:float}>
     */
    private function detalleMovimientos(string $codigo, ?string $cuenta, int $mes, int $anio): array
    {
        $rows = RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
            ->where('codigo_proyecto', $codigo)
            ->when($cuenta !== null && $cuenta !== '', fn ($q) => $q->where('cuenta_contable', $cuenta))
            ->where(function ($q) use ($anio, $mes) {
                $q->where('anio', '<', $anio)
                  ->orWhere(fn ($x) => $x->where('anio', $anio)->where('mes', '<=', $mes));
            })
            ->selectRaw('cuenta_contable, tercero_dcto, razon_social, documento, mes, anio, '
                .'SUM(valor_debito) as debito, SUM(valor_credito) as credito, SUM(estado_er) as neto')
            ->groupBy('cuenta_contable', 'tercero_dcto', 'razon_social', 'documento', 'mes', 'anio')
            ->havingRaw('ABS(SUM(estado_er)) > 0.5')
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $conceptos = Homologacion::mapaEn(Homologacion::periodo($anio, $mes));

        $detalle = [];
        foreach ($rows as $r) {
            $c = (string) $r->cuenta_contable;
            $detalle[] = [
                'cuenta'    => $c,
                'concepto'  => (string) ($conceptos[$c]->nombre ?? ''),
                'tercero'   => trim((string) $r->razon_social) ?: trim((string) $r->tercero_dcto),
                'documento' => (string) $r->documento,
                'periodo'   => sprintf('%02d/%d', (int) $r->mes, (int) $r->anio),
                'debito'    => round((float) $r->debito, 2),
                'credito'   => round((float) $r->credito, 2),
                'neto'      => round(-1 * (float) $r->neto, 2),
            ];
        }
        // Ordena por cuenta y, dentro de cada una, por neto absoluto descendente.
        usort($detalle, fn ($a, $b) => [$a['cuenta'], abs($b['neto'])] <=> [$b['cuenta'], abs($a['neto'])]);

        return $detalle;
    }

    /**
     * Detalle (bajo demanda) del saldo en cuenta 14 de una obra inactiva. Respeta el departamento
     * del usuario. Sin `cuenta`: nivel 1 (por cuenta). Con `cuenta`: nivel 2 (movimientos de esa cuenta).
     */
    public function obrasInactivasDetalle(Request $request)
    {
        $u = $request->user();
        abort_unless($u && ($u->puedeVerModulo('operacion') || $u->puedeVerModulo('contabilidad')), 403,
            'No tienes permiso para ver este listado.');

        $codigo = (string) $request->get('codigo', '');
        abort_if($codigo === '', 404);
        // Respeta el filtro por departamento: si la obra no es de su departamento, no la puede ver.
        abort_unless($this->soloDepartamentoPermitido([['codigo' => $codigo]], $u) !== [], 403,
            'Esa obra no pertenece a tu departamento.');

        [$mesDef, $anioDef] = $this->ultimoPeriodoConDatos();
        $mes    = (int) $request->get('mes', $mesDef);
        $anio   = (int) $request->get('anio', $anioDef);
        $cuenta = (string) $request->get('cuenta', '');

        if ($cuenta !== '') {
            return response()->json(['detalle' => $this->detalleMovimientos($codigo, $cuenta, $mes, $anio)]);
        }

        return response()->json(['cuentas' => $this->detalleInactivaData($codigo, $mes, $anio)]);
    }

    /**
     * Acota una lista de obras (arrays con clave 'codigo') al departamento permitido del usuario,
     * con el MISMO patrón por prefijo que ya usa el resto de esta pantalla (reutiliza los helpers
     * User::tieneFiltroDepartamento y User::departamentosPermitidos). Admin / acceso total: sin filtro.
     *
     * @param  array<int, array{codigo:string, ...}>  $lista
     * @return array<int, array<string,mixed>>
     */
    private function soloDepartamentoPermitido(array $lista, ?\App\Models\User $u, ?string $departamentoElegido = null): array
    {
        // Mismo criterio que la distribución principal: el supervisor manda con su departamento
        // único; si es director/admin, se aplica el departamento elegido en el filtro de pantalla.
        $depUsuario  = $u?->departamentoUnico();                 // 'mantenimiento' | 'instalaciones' | null
        $depEfectivo = $depUsuario ?: ($departamentoElegido ?: null);

        if ($depEfectivo && in_array($depEfectivo, ['mantenimiento', 'instalaciones'], true)) {
            $prefijos = \App\Models\User::prefijosDeDepartamento($depEfectivo);
        } elseif ($u && $u->tieneFiltroDepartamento()) {
            $prefijos = $u->departamentosPermitidos();           // ve ambos y no eligió: sus prefijos
        } else {
            return $lista;                                       // admin sin filtro: ve todo
        }
        $prefijos = array_filter(array_map('strtoupper', $prefijos));

        return array_values(array_filter($lista, function ($o) use ($prefijos) {
            $cod = strtoupper((string) ($o['codigo'] ?? ''));
            foreach ($prefijos as $p) {
                if (str_starts_with($cod, $p)) {
                    return true;
                }
            }
            return false;
        }));
    }

    /** Último período (mes, año) con información cargada en RegistroFinanciero (BIABLE). */
    private function ultimoPeriodoConDatos(): array
    {
        $row = RegistroFinanciero::orderByDesc('anio')->orderByDesc('mes')->first(['anio', 'mes']);

        return $row ? [(int) $row->mes, (int) $row->anio] : [(int) date('n'), (int) date('Y')];
    }

    /**
     * Punto 2: guardar los "montos a distribuir" (y observaciones) por cuenta de las
     * bolsas grandes, en el cierre. El disponible de la bolsa = suma de estos montos.
     * Solo con el cierre del período abierto.
     */
    public function guardarBolsaMontos(Request $request)
    {
        abort_unless($request->user()->puedeEditarModulo('operacion'), 403,
            'No tienes permiso para editar en Operación.');

        $mes  = (int) $request->input('mes');
        $anio = (int) $request->input('anio');
        if (! CierrePeriodo::estaAbierto($mes, $anio)) {
            $m = 'El cierre de '.$mes.'/'.$anio.' no está abierto: no puedes editar los montos a distribuir.';
            return ($request->expectsJson() || $request->ajax())
                ? response()->json(['ok' => false, 'error' => $m], 422)
                : back()->with('error', $m);
        }

        $montos   = (array) $request->input('monto', []);   // ["UN|cuenta|tercero|documento" => valor]
        $obs      = (array) $request->input('obs', []);
        $reverso  = (array) $request->input('reverso', []); // llaves de líneas de reversado marcadas
        $revDest  = (array) $request->input('reverso_destino', []); // "cuenta:XXXX" | "otra" | ""
        $revUn    = (array) $request->input('reverso_un', []);      // código de U.N. cuando el destino es "otra"
        $departamento = $request->input('departamento');

        // Reemplazo por departamento: se borran los montos guardados del período de las UN de esa
        // bolsa y se reinsertan los enviados POR TERCERO. Así se limpian también los registros
        // antiguos por cuenta (tercero = '') y el disponible/plano (agregado por cuenta) no se duplica.
        $unsDelDepto = in_array($departamento, ['mantenimiento', 'instalaciones'], true)
            ? UnBolsa::where('activo', true)->where('departamento', $departamento)->pluck('codigo')->all()
            : [];
        if (! empty($unsDelDepto)) {
            BolsaMonto::where('mes', $mes)->where('anio', $anio)->whereIn('un_codigo', $unsDelDepto)->delete();
        }

        // Se guardan las líneas con "a distribuir" (monto[]) y también las de reversado marcadas
        // (reverso[]) aunque no tengan monto. La observación de una línea de reverso lleva la U.N.
        // destino de la contrapartida (reclasificación 14→14) que el plano del mes usará.
        $n = 0;
        foreach (array_unique(array_merge(array_keys($montos), array_keys($reverso))) as $key) {
            [$un, $cuenta, $tercero, $documento] = array_pad(explode('|', (string) $key, 4), 4, '');
            if ($un === '' || $cuenta === '') continue;
            $esReverso = ! empty($reverso[$key]);
            // Destino de la contrapartida (solo para reverso): "cuenta:XXXX" (misma U.N.) o "un:YYYY".
            $destino = null;
            if ($esReverso) {
                $sel = trim((string) ($revDest[$key] ?? ''));
                if ($sel === 'otra') {
                    $u = trim((string) ($revUn[$key] ?? ''));
                    $destino = $u !== '' ? 'un:'.$u : null;
                } elseif (str_starts_with($sel, 'cuenta:')) {
                    $destino = $sel;
                }
            }
            BolsaMonto::updateOrCreate(
                ['mes' => $mes, 'anio' => $anio, 'un_codigo' => $un, 'cuenta_14' => $cuenta, 'tercero' => $tercero, 'documento' => $documento],
                [
                    // El input llega con formato de dinero ("1.500.000"): dejamos solo dígitos.
                    'monto_distribuir'   => max(0.0, (float) preg_replace('/[^\d]/', '', (string) ($montos[$key] ?? 0))),
                    'reverso_solicitado' => $esReverso,
                    'reverso_destino'    => $destino,
                    'observaciones'      => trim((string) ($obs[$key] ?? '')) ?: null,
                    'user_id'            => $request->user()?->id,
                ]
            );
            $n++;
        }

        // Guardar el borrador de "otros costos" (áreas / bolsas) como una distribución
        // propia, para que quede en "Mis distribuciones" → Otros costos, separada de la
        // distribución de obras. El detalle (cuenta, tercero, monto, observación) vive en
        // BolsaMonto; esta distribución es el encabezado consultable del mes/departamento.
        if (in_array($departamento, ['mantenimiento', 'instalaciones'], true)) {
            Distribucion::updateOrCreate(
                ['mes' => $mes, 'anio' => $anio, 'departamento' => $departamento, 'tipo' => 'areas'],
                ['version' => 1, 'estado' => 'borrador', 'edicion_habilitada' => false,
                 'guardado_por' => $request->user()?->id]
            );
        }

        $msg = "Montos a distribuir actualizados ({$n} líneas). Se guardó en Mis distribuciones → Otros costos.";
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['ok' => true, 'n' => $n, 'msg' => $msg]);
        }
        return back()->with('success', $msg);
    }

    /**
     * Exporta a Excel el detalle por documento de una bolsa (las mismas columnas de la tabla plana),
     * con el cruce FIFO por (U.N., cuenta) ya aplicado. Por defecto solo las líneas con saldo (no las $0).
     */
    public function exportarDetalleBolsa(Request $request)
    {
        $u = $request->user();
        abort_unless($u && $u->puedeVerModulo('operacion'), 403, 'No tienes permiso para ver este detalle.');

        [$defMes, $defAnio] = $this->ultimoPeriodoConDatos();
        $mes  = (int) $request->get('mes', $defMes);
        $anio = (int) $request->get('anio', $defAnio);
        $vista = $request->get('vista', 'todo');
        $departamento = $request->get('departamento');
        $incluirCero = (bool) $request->get('cruzadas', false);

        $periodo = Homologacion::periodo($anio, $mes);
        $uns = UnBolsa::where('activo', true)
            ->when(in_array($departamento, ['mantenimiento', 'instalaciones'], true), fn ($q) => $q->where('departamento', $departamento))
            ->pluck('codigo')->all();
        $detalleUn = $this->svc->detalleBolsaTerceros($uns, $periodo, $anio, $mes, $vista);

        $headers = ['U.N.', 'Fecha', 'Desc. U.N.', 'Nombre del proyecto', 'Auxiliar', 'Desc. auxiliar',
            'Nit movto.', 'Razón social tercero', 'Docto.', 'Saldo', 'A distribuir', 'Queda mes sig.', 'Observaciones'];

        $filas = [];
        $sumSaldo = 0.0; $sumDist = 0.0; $sumQueda = 0.0; $conSaldo = 0;
        foreach ($detalleUn as $lineas) {
            foreach ($lineas as $l) {
                if (! $incluirCero && $l['cero']) continue;
                // Nómina (cuenta de mano de obra): se distribuye por la bolsa de mano de obra, no como
                // otros costos. No debe aparecer en este detalle/Excel de otros costos.
                if (! empty($l['es_mo'])) continue;
                $alerta = ! empty($l['alerta']);
                if ($alerta && ! empty($l['reverso_solicitado'])) {
                    // Reverso solicitado: la contrapartida (14→14) viaja en la observación del plano.
                    $rd = (string) ($l['reverso_destino'] ?? '');
                    $destTxt = str_starts_with($rd, 'un:') ? ('U.N. '.substr($rd, 3))
                        : (str_starts_with($rd, 'cuenta:') ? ('cuenta '.substr($rd, 7).' (misma U.N.)') : 'destino sin indicar');
                    $obs = trim('REVERSO SOLICITADO — reclasificar a '.$destTxt.'. '.$l['observaciones']);
                } elseif ($alerta) {
                    $obs = trim('Reversado de más — revisar con contabilidad. '.$l['observaciones']);
                } else {
                    $obs = $l['observaciones'];
                }
                $queda = round($l['saldo'] - $l['monto_distribuir'], 2);
                $filas[] = [
                    $l['un_codigo'], $l['fecha'] ?? '', $l['un_nombre'], $l['nombre_proyecto'], $l['cuenta_14'], $l['nombre'],
                    $l['tercero_dcto'], $l['razon_social'], $l['documento'],
                    round($l['saldo'], 2), round($l['monto_distribuir'], 2), $queda, $obs,
                ];
                $sumSaldo += (float) $l['saldo'];
                $sumDist  += (float) $l['monto_distribuir'];
                $sumQueda += $queda;
                if (round((float) $l['saldo']) != 0) $conSaldo++;
            }
        }

        $nombreBolsa = DistribucionService::DEPARTAMENTOS[$departamento] ?? 'Todos los Otros costos';
        $usuario = (string) ($u->name ?: $u->email ?: 'Usuario');

        $export = new \App\Exports\DetalleBolsaExport(
            titulo: 'Detalle de Otros Costos por Cuenta',
            subtitulo: 'Otros costos: '.$nombreBolsa.'   ·   Saldos en Libro 1 (PCGA)',
            headers: $headers,
            filas: $filas,
            totales: ['saldo' => $sumSaldo, 'distribuir' => $sumDist, 'queda' => $sumQueda],
            lineasConSaldo: $conSaldo,
            usuario: $usuario,
            extraidoEn: now(),
        );

        $nombre = 'Detalle_OtrosCostos_'.($departamento ?: 'todas')."_{$mes}_{$anio}.xlsx";
        return Excel::download($export, $nombre);
    }

    /**
     * Persiste la mano de obra directa asignada dentro de las obras (líneas mano_obra[obra][]),
     * reemplazando la del período del departamento. El costo por persona se toma del mismo cálculo
     * que el resto (manoObraDirectaPorPersona) y el total aplicado se capa en silencio a su costo.
     *
     * @param  array  $manoObra  [ obra => [ {cedula,nombre,monto}, … ] ]
     */
    private function guardarManoObra(string $departamento, int $mes, int $anio, array $manoObra, ?int $userId, ?array $soloObras = null): void
    {
        $codigos  = UnBolsa::where('activo', true)->where('departamento', $departamento)->pluck('codigo')->all();
        $personas = $this->svc->manoObraDirectaPorPersona($codigos, $anio, $mes, $departamento);

        // Agrupa por cédula → [obra => monto], limpiando el separador de miles.
        $mapa = [];
        foreach ($manoObra as $obra => $lineas) {
            foreach ((array) $lineas as $l) {
                $ced   = trim((string) ($l['cedula'] ?? ''));
                $monto = (float) preg_replace('/[^\d]/', '', (string) ($l['monto'] ?? 0));
                if ($ced === '' || $monto <= 0.005) continue;
                $mapa[$ced][(string) $obra]['monto'] = ($mapa[$ced][(string) $obra]['monto'] ?? 0) + $monto;
                $mapa[$ced][(string) $obra]['obs']   = null;
            }
        }
        // Tope por persona: si lo asignado supera su costo total, se reparte a prorrata (cap en silencio).
        foreach ($mapa as $ced => $obras) {
            $total = (float) ($personas[$ced]['total'] ?? 0);
            $suma  = array_sum(array_column($obras, 'monto'));
            if ($suma > $total && $suma > 0) {
                $f = $total / $suma;
                foreach ($obras as $o => $x) $mapa[$ced][$o]['monto'] = round($x['monto'] * $f, 2);
            }
        }

        DB::transaction(function () use ($codigos, $mes, $anio, $personas, $mapa, $userId, $soloObras) {
            // Merge por obra: si $soloObras viene, solo se reemplaza la MO de ESAS obras (se conserva la
            // del resto). En legacy ($soloObras === null) se reemplaza toda la MO del período/depto.
            $del = ManoObraAsignacion::whereIn('bolsa_un', $codigos)->where('mes', $mes)->where('anio', $anio);
            if ($soloObras !== null) {
                $del->whereIn('obra_destino', $soloObras ?: ['__none__']);
            }
            $del->delete();

            $filas = $this->svc->filasAsignacionMo($personas, $mapa, $mes, $anio, 'manual', $userId);
            if ($soloObras !== null) {
                $permit = array_flip($soloObras);
                $filas = array_values(array_filter($filas, fn ($f) => isset($permit[(string) ($f['obra_destino'] ?? '')])));
            }
            if (! empty($filas)) ManoObraAsignacion::insert($filas);
        });
    }

    /**
     * Crear una provisión (costo en tránsito) para una obra. Se registra UNA vez en el
     * período abierto y se arrastra activa cada mes hasta que la reversen. Contablemente:
     * Débito cuenta 14 elegida / Crédito cuenta 26 (contrapartida de provisión).
     */
    public function crearProvision(Request $request)
    {
        abort_unless($request->user()->puedeEditarModulo('operacion'), 403,
            'No tienes permiso para editar en Operación.');

        $datos = $request->validate([
            'codigo_proyecto' => 'required|string',
            'cuenta_14'       => 'required|string',
            'monto'           => 'required',
            'mes'             => 'required|integer|between:1,12',
            'anio'            => 'required|integer|min:2020',
            'departamento'    => 'nullable|string',
            'descripcion'     => 'nullable|string',
        ]);

        $mes = (int) $datos['mes']; $anio = (int) $datos['anio'];
        if (! CierrePeriodo::estaAbierto($mes, $anio)) {
            $m = 'El cierre de '.$mes.'/'.$anio.' no está abierto: no puedes crear provisiones.';
            return $request->wantsJson() ? response()->json(['ok' => false, 'error' => $m], 422) : back()->with('error', $m);
        }
        $monto = (float) preg_replace('/[^\d]/', '', (string) $datos['monto']); // llega con formato de dinero
        if ($monto <= 0) {
            $m = 'La provisión debe tener un monto mayor a 0.';
            return $request->wantsJson() ? response()->json(['ok' => false, 'error' => $m], 422) : back()->with('error', $m);
        }

        $prov = \App\Models\Provision::create([
            'codigo_proyecto' => $datos['codigo_proyecto'],
            'departamento'    => $datos['departamento'] ?: ($request->user()?->departamentoUnico()),
            'cuenta_14'       => $datos['cuenta_14'],
            'cuenta_26'       => \App\Http\Controllers\Contable\PlanoContableController::CUENTA_PROVISION,
            'monto'           => $monto,
            'descripcion'     => $datos['descripcion'] ?? null,
            'mes'             => $mes, 'anio' => $anio, 'estado' => 'activa',
            'user_id'         => $request->user()?->id,
        ]);

        if ($request->wantsJson()) {
            return response()->json(['ok' => true, 'provision' => [
                'id' => $prov->id, 'codigo_proyecto' => $prov->codigo_proyecto,
                'cuenta_14' => $prov->cuenta_14, 'cuenta_26' => $prov->cuenta_26,
                'monto' => (float) $prov->monto, 'descripcion' => $prov->descripcion,
                'desde' => sprintf('%02d/%d', $prov->mes, $prov->anio),
            ]]);
        }
        return back()->with('success', 'Provisión creada. Se conservará cada mes hasta que la reverses.');
    }

    /**
     * Reversar una provisión: hace el asiento inverso (Débito 26 / Crédito 61) en el
     * período abierto y deja de arrastrarse a partir de ese mes.
     */
    public function reversarProvision(Request $request, \App\Models\Provision $provision)
    {
        abort_unless($request->user()->puedeEditarModulo('operacion'), 403,
            'No tienes permiso para editar en Operación.');

        $datos = $request->validate([
            'mes'  => 'required|integer|between:1,12',
            'anio' => 'required|integer|min:2020',
        ]);
        $mes = (int) $datos['mes']; $anio = (int) $datos['anio'];

        if (! CierrePeriodo::estaAbierto($mes, $anio)) {
            $m = 'El cierre de '.$mes.'/'.$anio.' no está abierto: no puedes reversar provisiones.';
            return $request->wantsJson() ? response()->json(['ok' => false, 'error' => $m], 422) : back()->with('error', $m);
        }
        if ($provision->estado === 'reversada') {
            $m = 'Esa provisión ya fue reversada.';
            return $request->wantsJson() ? response()->json(['ok' => false, 'error' => $m], 422) : back()->with('error', $m);
        }

        $provision->update([
            'estado' => 'reversada',
            'reversada_mes' => $mes, 'reversada_anio' => $anio,
            'reversada_por' => $request->user()?->id,
        ]);

        if ($request->wantsJson()) {
            return response()->json(['ok' => true]);
        }
        return back()->with('success', 'Provisión reversada. Se generó el asiento inverso (26 → 61) en '.$mes.'/'.$anio.'.');
    }

    /**
     * Eliminar una provisión "del mes · no enviada": borrado directo, SIN generar reverso. Solo se
     * permite si la provisión NO ha entrado todavía en un plano enviado a contabilidad (si ya se envió,
     * debe reversarse). Requiere el cierre de su período abierto.
     */
    public function eliminarProvision(Request $request, \App\Models\Provision $provision)
    {
        abort_unless($request->user()->puedeEditarModulo('operacion'), 403,
            'No tienes permiso para editar en Operación.');

        $mes = (int) $provision->mes; $anio = (int) $provision->anio;
        if (! CierrePeriodo::estaAbierto($mes, $anio)) {
            $m = 'El cierre de '.$mes.'/'.$anio.' no está abierto: no puedes eliminar esta provisión.';
            return $request->wantsJson() ? response()->json(['ok' => false, 'error' => $m], 422) : back()->with('error', $m);
        }
        if ($provision->fueEnviada()) {
            $m = 'Esa provisión ya fue enviada a contabilidad: no se puede eliminar, debe reversarse.';
            return $request->wantsJson() ? response()->json(['ok' => false, 'error' => $m], 422) : back()->with('error', $m);
        }

        $provision->delete(); // borrado directo: no estaba en ningún plano, no hay nada que reversar

        if ($request->wantsJson()) {
            return response()->json(['ok' => true]);
        }
        return back()->with('success', 'Provisión eliminada (no había sido enviada a contabilidad).');
    }

    /**
     * Borrador ABIERTO (editable) del período y departamento que le corresponde al usuario, o null.
     * Sirve para RETOMAR el trabajo guardado al entrar a la distribución sin ?dist.
     */
    private function borradorAbiertoDelUsuario(Request $request): ?Distribucion
    {
        [$defMes, $defAnio] = $this->ultimoPeriodoConDatos();
        $mes  = (int) $request->get('mes', $defMes);
        $anio = (int) $request->get('anio', $defAnio);

        $usuario = $request->user();
        // Supervisor: su propio departamento. Director/admin: el del filtro (si no eligió, no se fuerza).
        $dep = $usuario?->departamentoUnico() ?: $request->get('departamento');
        if (! $dep) {
            return null;
        }

        return $this->borradorAbierto($mes, $anio, $dep);
    }

    /**
     * El borrador de obras ABIERTO (estado 'borrador', o 'enviado' con edición habilitada) y NO
     * reemplazado del período/departamento. Si hay varios (por duplicados antiguos), el más reciente.
     */
    private function borradorAbierto(int $mes, int $anio, string $departamento): ?Distribucion
    {
        $base = fn () => Distribucion::where('mes', $mes)->where('anio', $anio)
            ->where('departamento', $departamento)->where('tipo', 'obras');

        // Candidato EDITABLE vigente (reemplazada=0): borrador, o enviado con edición habilitada.
        $editable = $base()->where('reemplazada', false)
            ->where(function ($q) {
                $q->where('estado', 'borrador')
                  ->orWhere(fn ($s) => $s->where('estado', 'enviado')->where('edicion_habilitada', true));
            })
            ->orderByDesc('version')->orderByDesc('created_at')
            ->first();

        // Candidato ENVIADO congelado vigente (reemplazada=0, sin edición habilitada): solo lectura.
        $enviada = $base()->where('reemplazada', false)
            ->where('estado', 'enviado')->where('edicion_habilitada', false)
            ->orderByDesc('version')->orderByDesc('created_at')
            ->first();

        // Lo ENVIADO es lo autoritativo: al entrar a un mes ya enviado NUNCA se retoma un borrador
        // anterior. Si coexisten, gana el de MAYOR versión: un borrador nuevo tras reabrir (versión
        // mayor que la enviada) se edita; un borrador viejo (versión menor) no se reabre y se muestra
        // la enviada congelada (bug real: tras enviar v11 se retomaba el borrador v10).
        if ($editable && $enviada) {
            return $editable->version >= $enviada->version ? $editable : $enviada;
        }
        if ($editable) {
            return $editable;
        }
        if ($enviada) {
            return $enviada;
        }

        // Sin vigente: retomar la ÚLTIMA versión de borrador aunque esté reemplazada=1, para NO abrir
        // base vacía y perder el trabajo (caso real: todas las versiones quedaron reemplazadas).
        return $base()->where('estado', 'borrador')
            ->orderByDesc('version')->orderByDesc('created_at')
            ->first();
    }

    /**
     * Departamentos DISTINTOS deducibles de las obras que vienen con datos en el envío (claves de
     * aplicar / estado_obra / provision / asignacion_bolsa / mano_obra), según la regla de prefijos
     * (User::departamentoDeCodigo). Ignora los códigos que no mapean a ningún departamento.
     *
     * @return list<string>  subconjunto de ['mantenimiento','instalaciones']
     */
    private function departamentosEnPayload(Request $request): array
    {
        $codigos = array_merge(
            array_keys((array) $request->input('aplicar', [])),
            array_keys((array) $request->input('estado_obra', [])),
            array_keys((array) $request->input('provision', [])),
            array_keys((array) $request->input('asignacion_bolsa', [])),
            array_keys((array) $request->input('mano_obra', [])),
        );

        $deps = [];
        foreach (array_unique($codigos) as $cod) {
            $d = User::departamentoDeCodigo((string) $cod);
            if ($d !== null) {
                $deps[$d] = true;
            }
        }

        return array_keys($deps);
    }

    public function guardar(Request $request)
{
    abort_unless($request->user()->puedeEditarModulo('operacion'), 403,
        'No tienes permiso para editar en Operación.');

        $accion = $request->input('accion', 'guardar');
        $distId = $request->input('dist');
        $mes    = (int) $request->mes;
        $anio   = (int) $request->anio;

        // Autoguardado (AJAX): responde JSON en vez de redirigir y nunca "envía"
        // (siempre queda como borrador). Es la red de seguridad que persiste en la BD.
        $esAuto = $request->boolean('auto');
        if ($esAuto) {
            $accion = 'guardar';
        }
        // Error: JSON 422 para peticiones AJAX (autoguardado y el guardado manual por fetch, que es como
        // guarda la pantalla) para que el front muestre el mensaje; redirect con flash para POST normal.
        $responderError = fn (string $m) => ($esAuto || $request->ajax() || $request->wantsJson())
            ? response()->json(['ok' => false, 'error' => $m], 422)
            : back()->with('error', $m);

        // Refuerzo de solo lectura: solo se puede editar si Contabilidad abrió el cierre
        // de ese mes. Impide guardar/enviar/asignar manipulando el formulario.
        if (! CierrePeriodo::estaAbierto($mes, $anio)) {
            return $responderError(
                'El cierre de '.$mes.'/'.$anio.' no está abierto. La distribución es de solo lectura hasta que Contabilidad abra el cierre de ese mes.');
        }

        $aplicar    = $request->aplicar ?? [];
        $provision  = $request->provision ?? [];
        $estadoObra = $request->estado_obra ?? [];

        $distribucion = $distId ? Distribucion::find($distId) : null;

        // El cliente edita un borrador CONCRETO (dist) que ya no existe: lo eliminaron. NO se recrea
        // —eso "revivía" lo borrado y multiplicaba versiones—: se detiene el guardado y se pide
        // recargar. Solo un alta explícita (sin dist) puede crear una distribución nueva.
        if ($distId && ! $distribucion) {
            $m = 'Este borrador ya no existe (se eliminó). Recarga la página para seguir.';
            return $esAuto || $request->wantsJson()
                ? response()->json(['ok' => false, 'error' => $m, 'motivo' => 'borrador_inexistente'], 409)
                : back()->with('error', $m);
        }

        if ($distribucion && $distribucion->estado === 'enviado' && !$distribucion->edicion_habilitada) {
            return $responderError('Este borrador ya fue enviado a contabilidad. Pídele a contabilidad que habilite la edición.');
        }

        // Un usuario restringido a un departamento no puede guardar sobre un borrador de OTRO (ni por URL).
        if ($distribucion && ! $request->user()->puedeVerDepartamento($distribucion->departamento)) {
            return $responderError('No puedes editar distribuciones de otro departamento.');
        }

        // ── Departamento del plano (se resuelve ANTES del merge/candado para poder reutilizar el
        //    borrador correcto) ──
        // - supervisor: su propio departamento
        // - director/admin: el que venga del filtro (campo 'departamento')
        $usuario = $request->user();
        $departamento = $usuario?->departamentoUnico() ?: $request->input('departamento');

        // Fallback (admin/director sin filtro): NO obligar a filtrar. Deducir el departamento
        // (1) del borrador existente si ya lo tiene, o (2) de las obras que vienen con datos en el
        // envío, con la regla de prefijos (User::departamentoDeCodigo). Solo se usa cuando queda
        // vacío: supervisor y admin-con-filtro siguen igual. No cambia el reparto ni el cálculo.
        // Al editar un borrador CONCRETO ya abierto, su departamento es inequívoco: se usa ese.
        if (!in_array($departamento, ['mantenimiento', 'instalaciones'], true)
            && $distribucion && in_array($distribucion->departamento, ['mantenimiento', 'instalaciones'], true)) {
            $departamento = $distribucion->departamento;
        }

        // Guardar EXIGE un departamento: el del usuario (supervisor), el elegido en el filtro de arriba, o
        // el del borrador que se está editando. NO se deduce en silencio de la obra, porque "sin filtro" se
        // podía guardar mezclando departamentos y perdiendo la mano de obra del otro. Sin departamento, se
        // bloquea con un mensaje claro para que elija uno.
        if (!in_array($departamento, ['mantenimiento', 'instalaciones'], true)) {
            return $responderError('No se guardó: elegí un departamento en el filtro de arriba (mantenimiento o instalaciones) antes de guardar. El plano y la mano de obra se guardan por departamento.');
        }

        // Guardado POR DEPARTAMENTO: si el envío trae obras del PLANO (inventario/estado/provisión/bolsa)
        // de OTRO departamento —típico al trabajar "sin filtro"—, se bloquea. Si no, esas obras se
        // mezclarían en un solo borrador y, además, la mano de obra del otro departamento se perdería en
        // silencio (la MO se guarda por departamento: su personal/bolsas no son los del resuelto). El
        // usuario debe filtrar y guardar cada departamento por separado. No aplica en 'enviar'.
        // La MANO DE OBRA no entra en esta detección: su obra destino puede ser de otro departamento
        // legítimamente (un operario de un área trabajando en una obra de la otra) y se guarda por persona.
        if (in_array($departamento, ['mantenimiento', 'instalaciones'], true) && $accion !== 'enviar') {
            $codigosPlano = array_merge(
                array_keys((array) $request->input('aplicar', [])),
                array_keys((array) $request->input('estado_obra', [])),
                array_keys((array) $request->input('provision', [])),
                array_keys((array) $request->input('asignacion_bolsa', [])),
            );
            $otroDepto = [];
            foreach (array_unique($codigosPlano) as $cod) {
                $d = User::departamentoDeCodigo((string) $cod);
                if ($d !== null && $d !== $departamento) $otroDepto[$d] = true;
            }
            if (! empty($otroDepto)) {
                return $responderError(
                    'Estás guardando obras de mantenimiento y de instalaciones al mismo tiempo. El plano y la '
                    .'mano de obra se guardan por departamento: filtrá por un departamento arriba y guardá cada '
                    .'uno por separado, para no mezclarlos ni perder la mano de obra del otro.');
            }
        }

        // El cliente puede guardar SIN ?dist (entró por el menú, o abrió la página ANTES de que
        // existiera el borrador). En ese caso se REUTILIZA el borrador abierto del mismo mes/
        // departamento ANTES de decidir merge/candado: así, si otra persona ya guardó trabajo en él,
        // este guardado lo mergea obra por obra en vez de borrarlo. (La transacción reutiliza el mismo
        // borrador; resolverlo aquí es lo que permite que el candado y el merge "vean" ese trabajo.)
        if (! $distribucion && in_array($departamento, ['mantenimiento', 'instalaciones'], true)) {
            $distribucion = Distribucion::where('mes', $mes)->where('anio', $anio)
                ->where('departamento', $departamento)->where('tipo', 'obras')
                ->where('estado', 'borrador')->where('reemplazada', false)
                ->orderByDesc('version')->orderByDesc('created_at')
                ->first();
        }

        // Guardado COLABORATIVO (merge por obra): el front manda las obras que el usuario tocó. Se
        // guardan SOLO esas y se conserva el resto, para que dos personas en obras distintas no se
        // pisen. En 'enviar' (plano final) o si el front no manda la lista, se usa el guardado completo
        // de siempre (legacy).
        $editadas  = array_values(array_unique(array_map('strval', (array) $request->input('obras_editadas', []))));

        // Guardado PARCIAL por FILTRO: cuando la pantalla está filtrada (p. ej. "garantías", o por
        // estado/vista), el servidor solo renderiza —y el front solo envía— las obras visibles. Guardar
        // NO debe reemplazar todo el borrador por ese subconjunto (el aviso "quedaría con 8 de 165"). Se
        // tratan TODAS las obras enviadas como alcance del merge: se actualizan ellas y se conserva el
        // resto del borrador. Así se puede guardar "garantías" sobre el borrador que ya se lleva.
        if ($request->boolean('guardado_parcial') && $accion !== 'enviar') {
            $obrasEnviadas = array_unique(array_merge(
                array_map('strval', array_keys((array) $aplicar)),
                array_map('strval', array_keys((array) $request->input('estado_obra', []))),
                array_map('strval', array_keys((array) $request->input('asignacion_bolsa', []))),
                array_map('strval', array_keys((array) $request->input('mano_obra', []))),
                array_map('strval', array_keys((array) $request->input('observacion', [])))
            ));
            $editadas = array_values(array_unique(array_merge($editadas, $obrasEnviadas)));
        }
        // El merge protege trabajo YA GUARDADO de otra persona. El PRIMER guardado de un borrador nuevo
        // (sin AplicacionCosto todavía) no tiene nada que proteger: debe persistir COMPLETO (legacy), o
        // la precarga / "Aplicar todo" se guardaría solo parcialmente. A partir del 2º guardado (ya hay
        // obras guardadas) vuelve el merge por obra para la edición colaborativa.
        $yaTieneGuardado = $distribucion
            && AplicacionCosto::where('distribucion_id', $distribucion->id)->exists();
        $mergeMode = ! empty($editadas) && $accion !== 'enviar' && $yaTieneGuardado;

        // Candado optimista: el formulario trae el lock_version del borrador tal como estaba al cargarlo.
        $lockCliente = $request->input('lock_version');
        $lockAusente = $lockCliente === null || $lockCliente === '';

        // Cliente "a ciegas y parcial": va a guardar sobre un borrador que YA tiene trabajo, NO probó
        // haber cargado su versión vigente (no manda lock_version porque entró antes de que el borrador
        // existiera) y SU envío NO incluye todas las obras ya guardadas. Un guardado legacy (borrar
        // todo + reinsertar lo mío) dejaría por fuera —borraría— el trabajo de otra persona. Se trata
        // como candado DESFASADO para forzar el merge por obra o la recarga. Si el envío SÍ trae todas
        // las obras del borrador (guardado de formulario completo), no deja nada por fuera y se permite.
        $obrasBorrador = $yaTieneGuardado
            ? AplicacionCosto::where('distribucion_id', $distribucion->id)->distinct()
                ->pluck('codigo_proyecto')->map(fn ($c) => (string) $c)->all()
            : [];
        $obrasPayload = array_map('strval', array_keys((array) $aplicar));
        $obrasPayload = array_unique(array_merge(
            $obrasPayload, array_map('strval', array_keys((array) $request->input('asignacion_bolsa', [])))
        ));
        $dejariaPorFuera = $lockAusente && $yaTieneGuardado
            && ! empty(array_diff($obrasBorrador, $obrasPayload));

        $lockStale = $distribucion && (
            (! $lockAusente && (int) $distribucion->lock_version !== (int) $lockCliente)
            || $dejariaPorFuera
        );

        // AUTOGUARDADO: es una red de seguridad en segundo plano. Si otra pestaña/persona ya guardó
        // (candado desfasado) y este envío NO puede mergear por obra (p. ej. no marcó obras editadas),
        // no se pisa por detrás: se rechaza y se pide recargar. Cuando SÍ hay merge por obra, el
        // autoguardado también mergea (solo toca las obras tocadas; conserva el resto), igual que el
        // guardado manual, para no obligar a recargar y perder lo recién tecleado.
        if ($esAuto && $lockStale && ! $mergeMode) {
            $m = 'Otra pestaña guardó cambios. Recarga para no pisar su trabajo.';
            return response()->json(['ok' => false, 'error' => $m, 'motivo' => 'conflicto', 'stale' => true], 409);
        }

        // En modo legacy se BLOQUEA para no pisar. En modo COLABORATIVO NO se bloquea: se mergea por
        // obra y solo se avisa de las obras editadas que otra persona también cambió (se calcula abajo).
        if ($lockStale && ! $mergeMode) {
            $m = 'Otra persona guardó cambios en este borrador. Recarga la página para no sobrescribir su trabajo.';
            return $esAuto
                ? response()->json(['ok' => false, 'error' => $m, 'stale' => true], 409)
                : back()->with('error', $m);
        }

        // (El departamento y la reutilización del borrador ya se resolvieron ARRIBA, antes de decidir
        //  el merge y el candado, para que ambos "vean" el trabajo que otra persona ya haya guardado.)

        // ── Candado colaborativo: conflicto SOLO si una obra editada también la cambió otra persona ──
        // Se compara el total GUARDADO de cada obra editada contra la "base" que el front cargó
        // (obras_base[cod]); si difiere y el lock está desfasado, esa obra la tocó alguien más: se
        // excluye del guardado (se conserva lo del otro) y se avisa puntual. El resto sí se guarda.
        $moUnsDep = UnBolsa::where('activo', true)->where('departamento', $departamento)->pluck('codigo')->all();
        $conflictos = [];
        if ($mergeMode && $lockStale && $distribucion) {
            $base = (array) $request->input('obras_base', []);
            foreach ($editadas as $cod) {
                if (! array_key_exists($cod, $base)) continue; // sin base no se compara
                $savedTotal = (float) AplicacionCosto::where('distribucion_id', $distribucion->id)
                    ->where('codigo_proyecto', $cod)->sum('monto_aplicar');
                if (! empty($moUnsDep)) {
                    $savedTotal += (float) ManoObraAsignacion::whereIn('bolsa_un', $moUnsDep)
                        ->where('mes', $mes)->where('anio', $anio)->where('obra_destino', $cod)->sum('monto');
                }
                if (abs($savedTotal - (float) $base[$cod]) > 1) {
                    $conflictos[] = $cod;
                }
            }
        }
        // Conjunto que SÍ se guarda (merge): las editadas menos las en conflicto. En legacy: null = todo.
        $editadasSet = $mergeMode ? array_values(array_diff($editadas, $conflictos)) : null;

        // ── GUARD anti-pérdida (SOLO guardado legacy "reemplazar todo"): un guardado chico no debe
        // borrar un borrador grande. NO aplica en modo merge (conserva lo no editado) NI en 'enviar'
        // (acción final deliberada, con su propio confirm y sin confirmar_reemplazo → quedaría trabado). ──
        if (! $mergeMode && $accion !== 'enviar') {
            $limpiarMontoG = fn ($m) => is_numeric($m) ? (float) $m : (float) preg_replace('/[^\d]/', '', (string) $m);
            // Referencia = el borrador VIGENTE real (reemplazada=0, estado borrador), usando SUS obras
            // y SU total (no el máximo histórico de versiones viejas, que infla y da falsos positivos).
            $vigente = Distribucion::where('mes', $mes)->where('anio', $anio)
                ->where('departamento', $departamento)->where('tipo', 'obras')
                ->where('reemplazada', false)->where('estado', 'borrador')
                ->orderByDesc('version')->first();
            $obrasPrevias = 0; $totalPrevio = 0.0;
            if ($vigente) {
                $agg = AplicacionCosto::where('distribucion_id', $vigente->id)
                    ->selectRaw('COUNT(DISTINCT codigo_proyecto) as obras, SUM(monto_aplicar) as total')->first();
                $obrasPrevias = (int) ($agg->obras ?? 0);
                $totalPrevio  = (float) ($agg->total ?? 0);
            }

            $codsEntrantes = [];
            $totalNuevo = 0.0;
            foreach ((array) $aplicar as $cod => $cuentas) {
                $s = array_sum(array_map($limpiarMontoG, (array) $cuentas));
                if ($s > 0.5) { $codsEntrantes[$cod] = true; $totalNuevo += $s; }
            }
            foreach ((array) $request->input('asignacion_bolsa', []) as $cod => $lineas) {
                foreach ((array) $lineas as $l) {
                    $m = $limpiarMontoG($l['monto'] ?? 0);
                    if ($m > 0.5) { $codsEntrantes[$cod] = true; $totalNuevo += $m; }
                }
            }
            $obrasNuevas = count($codsEntrantes);

            $hayTrabajoPrevio = $obrasPrevias >= 3 || $totalPrevio > 0.5;
            $encoge = $hayTrabajoPrevio && (
                ($obrasPrevias > 0 && $obrasNuevas < $obrasPrevias * 0.5) ||
                ($totalPrevio > 0.5 && $totalNuevo < $totalPrevio * 0.5)
            );
            if ($encoge && ($esAuto || ! $request->boolean('confirmar_reemplazo'))) {
                $aviso = "No se guardó: este borrador quedaría con {$obrasNuevas} obra(s) (\$"
                    . number_format($totalNuevo, 0, ',', '.') . ") cuando el actual tiene {$obrasPrevias} obra(s) (\$"
                    . number_format($totalPrevio, 0, ',', '.') . "). "
                    . ($esAuto ? "Retoma el borrador existente desde «Mis distribuciones»." : "¿Seguro que quieres reemplazarlo?");
                if ($esAuto || $request->wantsJson()) {
                    return response()->json([
                        'ok' => false, 'error' => $aviso, 'shrink' => true,
                        'obras_nuevas' => $obrasNuevas, 'obras_previas' => $obrasPrevias,
                        'total_nuevo'  => round($totalNuevo), 'total_previo' => round($totalPrevio),
                    ], 409);
                }
                return back()->with('error', $aviso)->withInput();
            }
        }

        // ── Mano de obra directa asignada DENTRO de cada obra (líneas mano_obra[obra][]) ──
        // Se persiste junto con la distribución. En modo merge, solo las obras editadas (sin conflicto).
        if ($request->has('mano_obra_activa') && in_array($departamento, ['mantenimiento', 'instalaciones'], true)) {
            $this->guardarManoObra($departamento, $mes, $anio, (array) $request->input('mano_obra', []), $request->user()?->id, $editadasSet);
        }

        // La aplicación directa 14→61 reconoce costo contra la facturación, así que solo
        // aplica a órdenes CON ingreso en el mes. Las órdenes sin ingreso no reciben
        // aplicación directa, pero SÍ pueden recibir costo desde la bolsa de área (se
        // reclasifica 14→14 hacia la OT, más abajo) — ya no se exige autorización.
        $ingresoMesG = $this->sumaMes('Ingreso', $anio, $mes);
        $sinIngreso  = fn ($cod) => abs((float) ($ingresoMesG[$cod] ?? 0)) < 0.5;

        // Refuerzo para proyectos CON ingreso: no aplicar más que el saldo abierto de
        // cada cuenta 14. Operaciones controla los valores: se guarda lo que dejen (ya
        // NO se topa al facturado del mes; el límite es el saldo de la cuenta).
        $saldos14G = RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
            // Corte acumulado al mes distribuido: no se puede reclasificar costo de
            // períodos posteriores al que se está distribuyendo (mismo criterio que la vista).
            ->where(function ($q) use ($anio, $mes) {
                $q->where('anio', '<', $anio)
                    ->orWhere(function ($s) use ($anio, $mes) {
                        $s->where('anio', $anio)->where('mes', '<=', $mes);
                    });
            })
            ->selectRaw('codigo_proyecto, cuenta_contable, SUM(estado_er) as saldo, MIN(anio*100+mes) as periodo')
            ->groupBy('codigo_proyecto', 'cuenta_contable')
            ->get();
        $pendNetoG = [];   // saldo abierto (neto) por cuenta
        $periodoCuentaG = []; // antigüedad por cuenta
        foreach ($saldos14G as $r) {
            $key = $r->codigo_proyecto.'|'.$r->cuenta_contable;
            $neto = (float) $r->saldo;
            $pendNetoG[$key]      = $neto < 0 ? abs($neto) : 0.0;
            $periodoCuentaG[$key] = (int) $r->periodo;
        }
        foreach ($aplicar as $cod => $cuentas) {
            $ing = (float) ($ingresoMesG[$cod] ?? 0);
            if (abs($ing) < 0.5) continue; // sin ingreso: lo maneja el bloqueo de autorización
            // Se guarda lo que dejó operaciones, recortando solo al saldo abierto de la cuenta.
            $capadas = [];
            foreach ((array) $cuentas as $c14 => $monto) {
                // El input puede llegar con separador de miles ("2.779.139"): deja solo dígitos.
                $limpio = (float) preg_replace('/[^\d]/', '', (string) $monto);
                $monto = min($limpio, $pendNetoG[$cod.'|'.$c14] ?? 0.0);
                if ($monto <= 0.5) continue;
                $capadas[(string) $c14] = $monto;
            }
            $aplicar[$cod] = $capadas;
        }

        // ── Asignaciones desde bolsas de área (origen del costo) ──
        // Formato del form: asignacion_bolsa[cod][idx] = ['bolsa'=>..., 'monto'=>...].
        // Se agregan por (obra, bolsa) y se validan contra el saldo real de la bolsa:
        // no se puede asignar más que su disponible (refuerzo de servidor del tope).
        // El "bolsa" del form ahora es el DEPARTAMENTO (bolsa grande: mantenimiento/instalaciones).
        $asignInput = $request->input('asignacion_bolsa', []);
        $asignPorObraBolsa = [];
        foreach ((array) $asignInput as $cod => $items) {
            // Las órdenes sin ingreso SÍ reciben costo desde la bolsa (14→14): no se filtran.
            foreach ((array) $items as $it) {
                $bolsa = trim((string) ($it['bolsa'] ?? ''));
                $monto = (float) ($it['monto'] ?? 0);
                if ($bolsa === '' || $monto <= 0.5) continue;
                $asignPorObraBolsa[$cod][$bolsa] = ($asignPorObraBolsa[$cod][$bolsa] ?? 0) + $monto;
            }
        }

        $periodoG = Homologacion::periodo($anio, $mes);
        // Bolsas grandes (por departamento): sus líneas UN+cuenta ya vienen capadas al
        // "monto a distribuir" editado en el cierre; el disponible = suma de esos montos.
        $grandes = collect($this->svc->bolsasGrandes(null, $periodoG, $anio, $mes))->keyBy('codigo');
        $poolBolsa   = []; // [depto] => [ {un_codigo,cuenta_14,periodo,monto} ]  (mutable, se drena FIFO)
        $infoGrande  = []; // [depto][un|cuenta] => línea (cuenta_61, estructura, nombre)
        $dispBolsaAD = []; // [depto] => a_distribuir (disponible)
        foreach ($grandes as $d => $g) {
            $dispBolsaAD[$d] = (float) $g['a_distribuir'];
            foreach ($g['lineas'] as $l) {
                $poolBolsa[$d][] = [
                    'un_codigo' => $l['un_codigo'], 'cuenta_14' => $l['cuenta_14'],
                    'periodo' => $l['periodo'], 'monto' => (float) $l['monto_distribuir'],
                ];
                $infoGrande[$d][$l['un_codigo'].'|'.$l['cuenta_14']] = $l;
            }
        }

        // Tope por bolsa grande: recortar lo que exceda el disponible (suma de montos a distribuir).
        $restanteBolsa = $dispBolsaAD;
        $asignFinal = [];
        $recortes = [];
        foreach ($asignPorObraBolsa as $cod => $porBolsa) {
            foreach ($porBolsa as $bolsa => $monto) {
                $disp = $restanteBolsa[$bolsa] ?? 0;
                $usar = min($monto, max(0.0, $disp));
                if ($usar <= 0.5) { $recortes[$bolsa] = true; continue; }
                if ($usar < $monto - 0.5) $recortes[$bolsa] = true;
                $asignFinal[$cod][$bolsa] = round($usar, 2);
                $restanteBolsa[$bolsa]    = $disp - $usar;
            }
        }

        // Todo el guardado (crear/actualizar el borrador, estados de obra, borrar y
        // reinsertar las líneas de AplicacionCosto, observaciones y la versión) va en
        // una sola transacción: si algo falla a mitad, no queda un plano parcial.
        $noCerradas = [];
        $msg = '';

        DB::transaction(function () use (
            &$distribucion, &$noCerradas, &$msg,
            $departamento, $mes, $anio, $estadoObra, $aplicar, $provision, $accion, $request, $sinIngreso,
            $asignFinal, $poolBolsa, $infoGrande, $esAuto, $mergeMode, $editadasSet
        ) {
            // En modo merge solo se tocan las obras editadas (sin conflicto); el resto se conserva.
            $guardaObra = fn ($cod) => ! $mergeMode || in_array((string) $cod, $editadasSet, true);
            $editadasScope = $mergeMode ? ($editadasSet ?: ['__none__']) : null;
            if (!$distribucion) {
                // Sin ?dist: en vez de crear un borrador NUEVO cada vez (que generaba duplicados del
                // mismo mes/departamento), se REUTILIZA el borrador existente si ya hay uno. Solo se
                // reutiliza un 'borrador' nunca enviado: un 'enviado' (aunque tenga edición habilitada)
                // que se reenvía sin ?dist conserva el flujo de NUEVA versión (marca la anterior).
                $distribucion = Distribucion::where('mes', $mes)->where('anio', $anio)
                    ->where('departamento', $departamento)->where('tipo', 'obras')
                    ->where('estado', 'borrador')->where('reemplazada', false)
                    ->orderByDesc('version')->orderByDesc('created_at')
                    ->first();
            }
            if (!$distribucion) {
                // Numeración separada por departamento Y por tipo (obras). Antes se tomaba el max de TODO
                // el departamento, así que la distribución de "Otros costos" (tipo areas) inflaba el
                // contador y la PRIMERA distribución de obras salía como v2 (sin historial que desplegar).
                $version = (Distribucion::where('mes', $mes)->where('anio', $anio)
                            ->where('departamento', $departamento)->where('tipo', 'obras')->max('version') ?? 0) + 1;
                $distribucion = Distribucion::create([
                    'mes' => $mes, 'anio' => $anio, 'departamento' => $departamento,
                    'tipo' => 'obras', // distribución de obras (inventario en tránsito)
                    'version' => $version, 'estado' => 'borrador',
                    'edicion_habilitada' => false, 'guardado_por' => $request->user()?->id,
                ]);
            } else {
                $distribucion->guardado_por = $request->user()?->id;
            }

            $cerrar = array_keys(array_filter($estadoObra, fn($e) => $e === 'cerrada'));
            $pendientePorObra = collect();
            if (!empty($cerrar)) {
                // El pendiente para cerrar se mide con el MISMO criterio que la pantalla: solo 1420
                // (lo distribuible) y con el corte acumulado al mes. Las otras 14xx (1455 inventario
                // en tránsito) NO se distribuyen, así que no deben impedir el cierre.
                $pendientePorObra = RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
                    ->where('cuenta_contable', 'like', \App\Services\DistribucionService::PREFIJO_BOLSA.'%')
                    ->where(function ($q) use ($anio, $mes) {
                        $q->where('anio', '<', $anio)
                            ->orWhere(fn ($s) => $s->where('anio', $anio)->where('mes', '<=', $mes));
                    })
                    ->whereIn('codigo_proyecto', $cerrar)
                    ->selectRaw('codigo_proyecto, SUM(estado_er) as saldo')
                    ->groupBy('codigo_proyecto')
                    ->pluck('saldo', 'codigo_proyecto');
            }

            // Parseo robusto del monto aplicado: puede llegar numérico (ya capado) o como texto con
            // separador de miles ("1.000.000"); floatval crudo daría 1.0 → degradaba el cierre.
            $limpiarMonto = fn ($m) => is_numeric($m) ? (float) $m : (float) preg_replace('/[^\d]/', '', (string) $m);

            foreach ($estadoObra as $cod => $est) {
                if (! $guardaObra($cod)) continue; // merge: solo las obras editadas
                if (!in_array($est, ['abierta', 'parcial', 'cerrada'])) continue;
                if ($est === 'cerrada') {
                    $saldo     = (float) ($pendientePorObra[$cod] ?? 0);
                    $pendAbs   = $saldo < 0 ? abs($saldo) : 0;
                    $reversado = $saldo > 0 ? $saldo : 0;
                    $aplicado  = array_sum(array_map($limpiarMonto, (array) ($aplicar[$cod] ?? [])));
                    if ($reversado > 0.5 || $aplicado < $pendAbs - 0.5) {
                        $est = 'parcial';
                        $noCerradas[] = $cod;
                    }
                }
                // Fecha de cierre: al CERRAR desde la distribución se registra (por defecto el último día
                // del mes que se distribuye) para poder mostrar las cerradas de ESE mes y ocultarlas los
                // meses siguientes. Solo se fija en el PRIMER cierre (no se pisa una fecha anterior); al
                // reabrir (abierta/parcial) se limpia.
                $attrs = ['estado' => $est, 'user_id' => $request->user()?->id];
                if ($est === 'cerrada') {
                    $oe = ObraEstado::where('codigo_proyecto', $cod)->first();
                    if (! $oe || ! $oe->fecha_cierre) {
                        $attrs['fecha_cierre'] = \Illuminate\Support\Carbon::create($anio, $mes, 1)->endOfMonth()->toDateString();
                    }
                } else {
                    $attrs['fecha_cierre'] = null;
                }
                ObraEstado::updateOrCreate(['codigo_proyecto' => $cod], $attrs);
            }

            // IMPORTANTE: la cuenta 61 y la estructura que se copian a AplicacionCosto quedan
            // CONGELADAS. Deben ser las del período que se está distribuyendo, no las de hoy.
            $periodo = Homologacion::periodo($anio, $mes);
            $homol   = Homologacion::mapaEn($periodo);

            // Merge: borra solo las líneas de las obras editadas; legacy: borra todas.
            $delAC = AplicacionCosto::where('distribucion_id', $distribucion->id);
            if ($editadasScope !== null) $delAC->whereIn('codigo_proyecto', $editadasScope);
            $delAC->delete();

            foreach ($aplicar as $cod => $cuentas) {
                if (! $guardaObra($cod)) continue; // merge: solo las obras editadas
                // Política de costeo (decisión de contabilidad): se distribuye TODO el inventario 1420,
                // también en obras SIN ingreso del mes (se reconoce el costo ahora aunque el margen del
                // mes dé negativo). Antes se saltaban las sin-ingreso y el borrador quedaba incompleto.
                foreach ($cuentas as $c14 => $monto) {
                    $monto = (float) $monto;
                    if ($monto <= 0) continue;
                    $h = $homol[(string) $c14] ?? null;
                    AplicacionCosto::create([
                        'distribucion_id' => $distribucion->id,
                        'mes' => $mes, 'anio' => $anio, 'codigo_proyecto' => $cod,
                        'cuenta_14' => $c14, 'cuenta_61' => $h->cuenta_61 ?? 'SIN HOMOLOGAR',
                        'categoria' => $h->estructura ?? null, 'nombre' => $h->nombre ?? null,
                        'monto_aplicar' => $monto, 'es_provision' => false,
                        'estado' => 'borrador', 'user_id' => $request->user()?->id,
                    ]);
                }
            }

            // Las provisiones ya NO se guardan aquí: son persistentes (tabla provisiones),
            // se crean/reversan con sus propios botones y se arrastran mes a mes.

            // ── Asignaciones de bolsa: persistir y reflejar en el costo del proyecto ──
            // (las líneas origen_bolsa de aplicaciones_costo ya se borraron con el delete
            //  general de arriba). Cada asignación se baja a las cuentas 14 reales de la
            //  bolsa (FIFO, drenando el pool) para que el plano acredite las cuentas
            //  correctas y el resumen la cuente como costo del mes de la obra.
            $delBA = BolsaAsignacion::where('distribucion_id', $distribucion->id);
            if ($editadasScope !== null) $delBA->whereIn('codigo_proyecto', $editadasScope);
            $delBA->delete();

            foreach ($asignFinal as $cod => $porBolsa) {
                if (! $guardaObra($cod)) continue; // merge: solo las obras editadas
                foreach ($porBolsa as $bolsa => $monto) { // $bolsa = departamento (bolsa grande)
                    $info = $infoGrande[$bolsa] ?? [];
                    // Consumo FIFO real (más antiguo primero) sobre el pool de la bolsa grande:
                    // devuelve porciones por (UN, cuenta) — la UN real de origen.
                    $porciones = $this->svc->drenarBolsaGrande($poolBolsa[$bolsa], (float) $monto);

                    $detalle = [];
                    foreach ($porciones as $p) {
                        if ($p['monto'] <= 0.005) continue;
                        $un  = $p['un_codigo'];
                        $c14 = $p['cuenta_14'];
                        $l   = $info[$un.'|'.$c14] ?? [];
                        $c61 = $l['cuenta_61'] ?? 'SIN HOMOLOGAR';

                        // Trazabilidad: de qué UN, cuenta 14 y período salió cada porción.
                        $detalle[] = [
                            'un_codigo' => (string) $un,
                            'cuenta_14' => (string) $c14,
                            'cuenta_61' => (string) $c61,
                            'periodo'   => (int) ($l['periodo'] ?? 0),
                            'monto'     => round($p['monto'], 2),
                        ];

                        // El plano acredita la cuenta 14 de la UN REAL de origen: origen_bolsa = UN.
                        AplicacionCosto::create([
                            'distribucion_id' => $distribucion->id,
                            'mes' => $mes, 'anio' => $anio, 'codigo_proyecto' => $cod,
                            'cuenta_14' => $c14, 'origen_bolsa' => $un,
                            'cuenta_61' => $c61,
                            'categoria' => $l['estructura'] ?? null,
                            'nombre'    => $l['nombre'] ?? null,
                            'monto_aplicar' => round($p['monto'], 2), 'es_provision' => false,
                            'descripcion' => 'Desde bolsa '.(\App\Services\DistribucionService::DEPARTAMENTOS[$bolsa] ?? $bolsa).' · UN '.$un,
                            'estado' => 'borrador', 'user_id' => $request->user()?->id,
                        ]);
                    }

                    BolsaAsignacion::create([
                        'distribucion_id' => $distribucion->id,
                        'mes' => $mes, 'anio' => $anio, 'departamento' => $departamento,
                        'bolsa_codigo' => $bolsa, 'codigo_proyecto' => $cod, // bolsa_codigo = departamento
                        'monto' => round((float) $monto, 2), 'detalle' => $detalle,
                        'user_id' => $request->user()?->id,
                    ]);
                }
            }

            // Conciliación FIFO: marcar reconocidos los ítems comerciales que cubre esta
            // reclasificación 14→61 (los más antiguos primero, por obra y cuenta).
            $this->reconocerItemsFifo($distribucion, $mes, $anio);

            // Guardar observaciones del coordinador (por obra, mes y año)
            $observacionesInput = $request->input('observacion', []);
            foreach ($observacionesInput as $cod => $texto) {
                if (! $guardaObra($cod)) continue; // merge: solo las obras editadas
                $texto = trim((string) $texto);
                ObservacionObra::updateOrCreate(
                    ['codigo_proyecto' => $cod, 'mes' => $mes, 'anio' => $anio],
                    ['observacion' => $texto !== '' ? $texto : null, 'user_id' => $request->user()?->id]
                );
            }

            if ($accion === 'enviar') {
                $distribucion->estado = 'enviado';
                $distribucion->reemplazada = false; // esta pasa a ser la vigente
                $distribucion->edicion_habilitada = false;
                $distribucion->enviado_at = now();
                $distribucion->enviado_por = $request->user()?->id;
                $msg = 'Borrador enviado a contabilidad. Queda en solo lectura.';
            } else {
                $msg = 'Borrador guardado.';
            }
            // Sube el contador del candado optimista en CADA guardado (aunque solo cambien las líneas
            // hijas), para que otra sesión con una marca vieja no pueda pisar este guardado.
            $distribucion->lock_version = (int) ($distribucion->lock_version ?? 0) + 1;
            $distribucion->save();

            // Al enviar, cualquier OTRA versión del mismo mes/año/departamento (enviada anterior o
            // borrador previo) queda reemplazada: el plano de contabilidad no tiene dudas de cuál es
            // la vigente, y al entrar NUNCA se retoma un borrador anterior (solo se muestra la enviada).
            if ($accion === 'enviar') {
                Distribucion::where('mes', $distribucion->mes)
                    ->where('anio', $distribucion->anio)
                    ->where('departamento', $distribucion->departamento)
                    ->where('tipo', 'obras')
                    ->where('id', '!=', $distribucion->id)
                    ->whereIn('estado', ['borrador', 'enviado'])
                    ->update(['reemplazada' => true]);
            }

            // Registrar la versión en la bitácora (foto congelada de este momento).
            // En autoguardado NO se registra, para no llenar la bitácora de snapshots.
            if (! $esAuto) {
                $evento = $accion === 'enviar' ? 'enviado' : 'guardado';
                $this->registrarVersion($distribucion, $evento, $request);
            }
        });

        if (!empty($noCerradas)) {
            $msg .= ' Nota: ' . implode(', ', $noCerradas) . ' no se pudieron cerrar (saldo abierto en cuenta 14); quedaron en parcial.';
        }
        if (!empty($recortes)) {
            $msg .= ' Nota: se recortaron asignaciones que superaban el saldo disponible de la(s) bolsa(s): ' . implode(', ', array_keys($recortes)) . '.';
        }
        if (! empty($conflictos)) {
            $msg .= ' Atención: la(s) obra(s) ' . implode(', ', $conflictos)
                . ' las modificó otra persona desde que cargaste; NO se sobreescribieron (revisalas). El resto sí se guardó.';
        }

        // AJAX: el autoguardado y el "Guardar cambios" manual responden JSON (sin recargar), para que
        // el usuario quede en la misma OT. "Enviar · generar plano" (accion=enviar) sigue con redirect
        // (pasa a solo lectura: ahí sí corresponde recargar).
        if ($esAuto || ($request->wantsJson() && $accion !== 'enviar')) {
            return response()->json([
                'ok'   => true,
                'dist' => $distribucion->id,
                'hora' => now()->format('h:i a'),
                // Nuevo contador del candado optimista, para que el cliente lo refresque y no se
                // auto-rechace en el siguiente guardado.
                'lock_version' => (int) $distribucion->lock_version,
                'msg'  => $msg,      // mensaje de éxito + notas (no cerradas / recortes / conflicto)
                'conflictos' => $conflictos, // obras que modificó otra persona (no se sobreescribieron)
                'auto' => $esAuto,
            ]);
        }

        return redirect()->route('operativo.distribucion', ['dist' => $distribucion->id])->with('success', $msg);
    }

   public function eliminar(Distribucion $distribucion)
{
    abort_unless(request()->user()->puedeEditarModulo('operacion'), 403,
        'No tienes permiso para editar en Operación.');

    // Un usuario restringido a un departamento NO puede eliminar distribuciones de otro (ni por URL directa).
    if (! request()->user()->puedeVerDepartamento($distribucion->departamento)) {
        return back()->with('error', 'No puedes eliminar distribuciones de otro departamento.');
    }

    if ($distribucion->estado === 'enviado') {
        return back()->with('error', 'No puedes eliminar un borrador ya enviado a contabilidad.');
    }

    $mes  = (int) $distribucion->mes;
    $anio = (int) $distribucion->anio;
    $dep  = (string) $distribucion->departamento;
    $tipo = (string) $distribucion->tipo;

    // Los "Otros costos" (tipo areas) quedan siempre como 'borrador', pero alimentan el plano de obras.
    // Si el plano de obras de ESE mes/área ya fue ENVIADO a contabilidad, no se tocan: borrar sus montos
    // alteraría la base de lo enviado. Solo se pueden eliminar mientras el mes/área no esté enviado.
    if ($tipo === 'areas'
        && Distribucion::where('mes', $mes)->where('anio', $anio)
            ->where('departamento', $dep)->where('tipo', 'obras')
            ->where('estado', 'enviado')->exists()) {
        return back()->with('error', 'No puedes eliminar los Otros costos: el plano de '.$mes.'/'.$anio.' ('.$dep.') ya fue enviado a contabilidad.');
    }

    $reseteo = false;

    DB::transaction(function () use ($distribucion, $mes, $anio, $dep, $tipo, &$reseteo) {
        // Obras que ESTE borrador trabajó (para revertir sus parciales): se captura ANTES de borrar.
        $obrasDist = AplicacionCosto::where('distribucion_id', $distribucion->id)
            ->distinct()->pluck('codigo_proyecto')
            ->merge(BolsaAsignacion::where('distribucion_id', $distribucion->id)->distinct()->pluck('codigo_proyecto'))
            ->map(fn ($c) => (string) $c)->filter()->unique()->values()->all();

        // Líneas del plano (inventario propio y "otros costos" desde bolsa) de ESTE borrador.
        AplicacionCosto::where('distribucion_id', $distribucion->id)->delete();
        // Asignaciones de bolsa (los "otros costos") de ESTE borrador: antes quedaban huérfanas.
        BolsaAsignacion::where('distribucion_id', $distribucion->id)->delete();

        // "Otros costos" (tipo areas): el encabezado es esta distribución, pero el detalle —los montos a
        // distribuir— vive en BolsaMonto por mes/año/UN del departamento (no lleva distribucion_id). Al
        // eliminar el borrador de Otros costos hay que borrar también ese detalle, o la tabla seguiría
        // mostrando el total ("Otros costos $X · N cta(s)").
        if ($tipo === 'areas' && in_array($dep, ['mantenimiento', 'instalaciones'], true)) {
            $unsDep = UnBolsa::where('departamento', $dep)->pluck('codigo')->all();
            if (! empty($unsDep)) {
                BolsaMonto::whereIn('un_codigo', $unsDep)->where('mes', $mes)->where('anio', $anio)->delete();
            }
        }

        $distribucion->delete();

        // Notas, mano de obra y estados de obra NO llevan distribucion_id: son del período+departamento y la
        // pantalla los vuelve a precargar aunque se borre el borrador. Al eliminar se revierten para dejar el
        // mes/área TAL CUAL antes de la distribución —incluida la mano de obra distribuida, que si no quedaba
        // "colgada" del período sin forma de borrarla—. Solo cuando NO queda un plano de obras vivo que los
        // use: así no se pisa el trabajo de una versión de obras que siga vigente.
        if (in_array($dep, ['mantenimiento', 'instalaciones'], true)) {
            $hayObrasViva = Distribucion::where('mes', $mes)->where('anio', $anio)
                ->where('departamento', $dep)->where('tipo', 'obras')
                ->where('reemplazada', false)
                ->exists();
            if (! $hayObrasViva) {
                // $obrasDist solo tiene valor en el borrador de obras; en el de Otros costos va vacío
                // (las parciales se revierten por las obras que trabajó el plano de obras, aquí no hay).
                $this->resetPeriodoDepartamento($mes, $anio, $dep, $obrasDist);
                $reseteo = true;
            }
        }
    });

    $msg = $reseteo
        ? 'Borrador eliminado. El mes/área quedó como antes del borrador: se limpiaron los otros costos, la mano de obra y las notas, y se revirtieron los cierres/parciales marcados en ese mes (sin reabrir cierres de meses anteriores).'
        : 'Borrador eliminado. Se borraron sus datos; la mano de obra y las notas se conservan porque hay otro borrador de obras vivo de ese mes/área que las usa.';

    return back()->with('success', $msg);
}

/**
 * Deja el mes/departamento como antes de la distribución: borra la mano de obra (bolsas del depto) y las
 * notas del período/área, y revierte SOLO los estados marcados en ESE mes (cerradas cuya fecha de cierre es
 * del mes, y parciales de las obras recibidas en $obrasParcial), sin reabrir cierres de meses anteriores.
 */
private function resetPeriodoDepartamento(int $mes, int $anio, string $dep, array $obrasParcial = []): void
{
    // Mano de obra del departamento (sus bolsas/UN) en el período.
    $moUns = UnBolsa::where('activo', true)->where('departamento', $dep)->pluck('codigo')->all();
    if (! empty($moUns)) {
        ManoObraAsignacion::whereIn('bolsa_un', $moUns)->where('mes', $mes)->where('anio', $anio)->delete();
    }
    // Notas de las obras de ESTE departamento en el período (otras áreas no se tocan).
    $codsDep = ObservacionObra::where('mes', $mes)->where('anio', $anio)
        ->pluck('codigo_proyecto')
        ->filter(fn ($c) => User::departamentoDeCodigo((string) $c) === $dep)
        ->values()->all();
    if (! empty($codsDep)) {
        ObservacionObra::where('mes', $mes)->where('anio', $anio)
            ->whereIn('codigo_proyecto', $codsDep)->delete();
    }
    // Estados: CERRADAS cuya fecha de cierre es de ESTE mes → reabrir. Las de meses anteriores no se tocan.
    ObraEstado::where('estado', 'cerrada')
        ->whereYear('fecha_cierre', $anio)->whereMonth('fecha_cierre', $mes)
        ->get()
        ->filter(fn ($e) => User::departamentoDeCodigo((string) $e->codigo_proyecto) === $dep)
        ->each(fn ($e) => $e->delete());
    // PARCIALES de las obras que trabajó el borrador de obras → reabrir.
    if (! empty($obrasParcial)) {
        ObraEstado::where('estado', 'parcial')
            ->whereIn('codigo_proyecto', $obrasParcial)
            ->get()
            ->filter(fn ($e) => User::departamentoDeCodigo((string) $e->codigo_proyecto) === $dep)
            ->each(fn ($e) => $e->delete());
    }
}

    /**
     * Fase D: reasignar un ítem de una obra a otra. Mueve el ítem (cambia codigo_obra:
     * baja el costo en el origen y sube en el destino), deja trazabilidad y se refleja
     * en el plano como una reclasificación 14→14 (misma cuenta, cambia la UN).
     */
    public function reasignarItem(Request $request, ItemDistribucion $item)
    {
        abort_unless($request->user()->puedeEditarModulo('operacion'), 403,
            'No tienes permiso para editar en Operación.');

        $datos = $request->validate([
            'destino' => 'required|string|max:60',
            'motivo'  => 'nullable|string|max:500',
        ]);

        $origen  = $item->codigo_obra;
        $destino = trim($datos['destino']);
        if ($destino === '' || strcasecmp($destino, $origen) === 0) {
            return back()->with('error', 'La obra destino debe ser distinta de la de origen.');
        }

        DB::transaction(function () use ($item, $origen, $destino, $datos, $request) {
            ReasignacionItem::create([
                'item_distribucion_id' => $item->id,
                'mes' => $item->mes, 'anio' => $item->anio,
                'codigo_obra_origen' => $origen, 'codigo_obra_destino' => $destino,
                'cuenta' => $item->cuenta, 'item' => $item->item,
                'costo' => abs((float) $item->costo), 'naturaleza' => $item->naturaleza,
                'motivo' => $datos['motivo'] ?? null,
                'user_id' => $request->user()?->id, 'user_nombre' => $request->user()?->name,
            ]);

            // Mover el ítem a la obra destino. Se reinicia el reconocimiento: ahora
            // pertenece a otra obra y deberá reconocerse con la distribución del destino.
            $item->codigo_obra      = $destino;
            $item->reconocido       = false;
            $item->monto_reconocido = 0;
            $item->reconocido_at    = null;
            $item->distribucion_id  = null;
            $item->save();
        });

        return redirect()->route('operativo.distribucion', array_filter([
            'mes' => $item->mes, 'anio' => $item->anio, 'dist' => $request->input('dist'),
        ]))->with('success', "Ítem reasignado de {$origen} a {$destino}. Reclasificación de UN (14→14) reflejada en el plano.");
    }

    public function resumen(Request $request)
    {
        $mes  = (int) $request->input('mes', date('n'));
        $anio = (int) $request->input('anio', date('Y'));

        // Departamento del informe: del supervisor, o el elegido por el director/admin
        $usuario = $request->user();
        $departamento = $usuario?->departamentoUnico() ?: $request->input('departamento', 'mantenimiento');
        if (!in_array($departamento, ['mantenimiento', 'instalaciones'])) {
            $departamento = 'mantenimiento';
        }

        // El resumen (pantalla y Excel) se arma con EXACTAMENTE los mismos datos: lo que
        // el operador escribió en "aplicar" y las asignaciones de bolsa. El botón de
        // descarga reenvía este mismo payload (ver los hidden en la vista), así el Excel
        // no recalcula con datos distintos.
        $aplicar    = $request->input('aplicar', []);
        $asignBolsa = $this->agruparAsignBolsa($request->input('asignacion_bolsa', []));

        $datos = $this->construirResumen($mes, $anio, $departamento, $aplicar, $asignBolsa);

        $nombresMes = [1=>'Enero',2=>'Febrero',3=>'Marzo',4=>'Abril',5=>'Mayo',6=>'Junio',7=>'Julio',8=>'Agosto',9=>'Septiembre',10=>'Octubre',11=>'Noviembre',12=>'Diciembre'];
        $periodo = ($nombresMes[$mes] ?? '').' '.$anio;

        if ($request->input('descargar') == '1') {
            $archivo = 'Resumen_'.ucfirst($departamento).'_'.str_replace(' ', '_', $periodo).'.xlsx';
            return Excel::download(new ResumenDistribucionExport(
                $datos['tabla'], $datos['todo'], $datos['tipos'], $datos['categorias'], $periodo
            ), $archivo);
        }

        return view('operativo.distribucion-resumen', array_merge($datos, [
            'mes'          => $mes,
            'anio'         => $anio,
            'departamento' => $departamento,
            'periodo'      => $periodo,
            'descargar'    => false,
            'aplicar'      => $aplicar,     // para reenviar el mismo payload en la descarga
            'asignBolsa'   => $asignBolsa,
        ]));
    }

    /**
     * Resumen GENERAL (consolidado de ambos departamentos), de solo lectura, para conciliar que el
     * ingreso total cuadre con el sistema. Incluye una fila informativa de VTD (ventas), que no
     * pertenece a ningún departamento y no se distribuye. Lee lo distribuido GUARDADO (distribuciones
     * enviadas del mes), no un payload del operador.
     */
    public function resumenGeneral(Request $request)
    {
        $mes  = (int) $request->input('mes', date('n'));
        $anio = (int) $request->input('anio', date('Y'));

        $datos = $this->construirResumen($mes, $anio, 'todos');

        $nombresMes = [1=>'Enero',2=>'Febrero',3=>'Marzo',4=>'Abril',5=>'Mayo',6=>'Junio',7=>'Julio',8=>'Agosto',9=>'Septiembre',10=>'Octubre',11=>'Noviembre',12=>'Diciembre'];
        $periodo = ($nombresMes[$mes] ?? '').' '.$anio;

        if ($request->input('descargar') == '1') {
            $archivo = 'Resumen_general_'.str_replace(' ', '_', $periodo).'.xlsx';
            return Excel::download(new ResumenDistribucionExport(
                $datos['tabla'], $datos['todo'], $datos['tipos'], $datos['categorias'], $periodo,
                (float) ($datos['vtd_ingreso'] ?? 0)
            ), $archivo);
        }

        return view('operativo.distribucion-resumen', array_merge($datos, [
            'mes'          => $mes,
            'anio'         => $anio,
            'departamento' => 'todos',
            'periodo'      => $periodo,
            'descargar'    => false,
            'general'      => true,
        ]));
    }

    /**
     * Informe: total FACTURADO del período agrupado por tipo de obra (según tipoObra()).
     * Filtrable por mes/año y (para director/admin) por departamento. Descargable en Excel.
     */
    public function facturado(Request $request)
    {
        $mes  = (int) $request->input('mes', date('n'));
        $anio = (int) $request->input('anio', date('Y'));

        $usuario     = $request->user();
        $depUsuario  = $usuario?->departamentoUnico();
        $depElegido  = $request->input('departamento');
        $depEfectivo = $depUsuario ?: ($depElegido ?: null);
        $prefijos    = $depEfectivo ? User::prefijosDeDepartamento($depEfectivo) : null;

        $labels = [
            'obras'      => 'Obras',
            'contrato'   => 'Contratos',
            'reparacion' => 'Reparaciones',
            'garantia'   => 'Garantías',
            'otro'       => 'Otros',
        ];
        $porTipo = array_fill_keys(array_keys($labels), 0.0);
        $total   = 0.0;

        $bolsaCodigos = array_flip(UnBolsa::codigos()); // las bolsas no son facturación
        $ingresoMes   = $this->sumaMes('Ingreso', $anio, $mes);

        foreach ($ingresoMes as $cod => $val) {
            if (isset($bolsaCodigos[$cod])) continue;
            if ($prefijos !== null) {
                $c = strtoupper((string) $cod); $ok = false;
                foreach ($prefijos as $p) if (str_starts_with($c, $p)) { $ok = true; break; }
                if (!$ok) continue;
            }
            $tk = $this->tipoObra((string) $cod);
            if (!isset($porTipo[$tk])) $porTipo[$tk] = 0.0;
            $porTipo[$tk] += (float) $val;
            $total += (float) $val;
        }

        // Filas para la vista/Excel: solo los tipos con facturación (orden del menú).
        $filas = [];
        foreach ($labels as $tk => $label) {
            if (abs($porTipo[$tk]) > 0.5) {
                $filas[] = ['tipo' => $tk, 'label' => $label, 'total' => $porTipo[$tk]];
            }
        }

        $nombresMes = [1=>'Enero',2=>'Febrero',3=>'Marzo',4=>'Abril',5=>'Mayo',6=>'Junio',7=>'Julio',8=>'Agosto',9=>'Septiembre',10=>'Octubre',11=>'Noviembre',12=>'Diciembre'];
        $periodo = ($nombresMes[$mes] ?? '').' '.$anio;

        if ($request->input('descargar') == '1') {
            $suf = $depEfectivo ? '_'.ucfirst($depEfectivo) : '';
            $archivo = 'Facturado_por_tipo'.$suf.'_'.str_replace(' ', '_', $periodo).'.xlsx';
            return Excel::download(new FacturadoTipoExport($filas, $total, $periodo), $archivo);
        }

        return view('operativo.facturado', [
            'mes'         => $mes,
            'anio'        => $anio,
            'periodo'     => $periodo,
            'depUsuario'  => $depUsuario,
            'depEfectivo' => $depEfectivo,
            'filas'       => $filas,
            'total'       => $total,
        ]);
    }

    /**
     * Adjunta a cada obra el detalle de ítems por cuenta (vista de CONCILIACIÓN, no
     * aditiva): el costo ya está en la cuenta; aquí solo se listan los ítems que la
     * componen y se contrasta la suma de ítems (salidas − reintegros) contra el total
     * real de la cuenta (costo del período ya en la cuenta 6). La diferencia detecta
     * ítems faltantes o sin cruzar.
     * $o['items_por_cuenta'] = [cuenta => ['suma_items','total_cuenta','diferencia','cuadra','items'=>[]]].
     */
    private function adjuntarItemsPorCuenta(array &$obras, int $mes, int $anio): void
    {
        foreach ($obras as $cod => &$o) {
            $o['items_por_cuenta'] = [];
        }
        unset($o);

        if (empty($obras)) {
            return;
        }
        $codigos = array_keys($obras);

        // Saldo real por (obra, cuenta 14): la conciliación es contra la CUENTA 14
        // ('Costos por aplicar'), NO contra la cuenta 6. Los ítems se agrupan por su
        // cuenta 14 (la de la llave), así que el total debe salir de la misma cuenta 14
        // para que las llaves coincidan. Mismo corte acumulado al mes que el saldo de la obra.
        $totales = RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
            ->whereIn('codigo_proyecto', $codigos)
            ->where(function ($q) use ($anio, $mes) {
                $q->where('anio', '<', $anio)
                    ->orWhere(function ($s) use ($anio, $mes) {
                        $s->where('anio', $anio)->where('mes', '<=', $mes);
                    });
            })
            ->selectRaw('codigo_proyecto, cuenta_contable, SUM(estado_er) as total')
            ->groupBy('codigo_proyecto', 'cuenta_contable')
            ->get();
        foreach ($totales as $t) {
            $cod = $t->codigo_proyecto;
            if (!isset($obras[$cod])) continue;
            $cta = (string) $t->cuenta_contable;
            $obras[$cod]['items_por_cuenta'][$cta] = ['suma_items' => 0.0, 'total_cuenta' => abs((float) $t->total), 'reconocido_total' => 0.0, 'items' => []];
        }

        // Ítems ACUMULADOS al mes filtrado por (obra, cuenta): mismo corte que el saldo
        // de la cuenta 14, para que la suma de ítems pendientes cuadre con el saldo
        // acumulado de la cuenta (no solo con el movimiento del propio mes).
        $items = ItemDistribucion::whereIn('codigo_obra', $codigos)
            ->where(function ($q) use ($anio, $mes) {
                $q->where('anio', '<', $anio)
                    ->orWhere(function ($s) use ($anio, $mes) {
                        $s->where('anio', $anio)->where('mes', '<=', $mes);
                    });
            })
            ->orderBy('cuenta')->orderBy('fecha')->orderBy('id')
            ->get();
        foreach ($items as $it) {
            $cod = $it->codigo_obra;
            if (!isset($obras[$cod])) continue;
            $cta = (string) $it->cuenta;
            if ($cta === '') continue; // ítem sin cuenta (no cruzó la llave): se reporta en el cargue, no en la conciliación
            if (!isset($obras[$cod]['items_por_cuenta'][$cta])) {
                $obras[$cod]['items_por_cuenta'][$cta] = ['suma_items' => 0.0, 'total_cuenta' => 0.0, 'reconocido_total' => 0.0, 'items' => []];
            }
            $obras[$cod]['items_por_cuenta'][$cta]['suma_items'] += $it->costoNeto();
            $obras[$cod]['items_por_cuenta'][$cta]['items'][] = [
                'id'               => $it->id,
                'item'             => (string) $it->item,
                'tipo_inventario'  => (string) $it->tipo_inventario,
                'movimiento'       => trim((string) $it->codigo_movimiento . ' ' . (string) $it->tipo_movimiento),
                'tercero'          => (string) $it->tercero,
                'cantidad'         => $it->cantidad,
                'fecha'            => $it->fecha ? $it->fecha->format('d/m/Y') : '',
                'numero_documento' => (string) $it->numero_documento,
                'costo'            => abs((float) $it->costo),
                'reintegro'        => $it->esReintegro(),
                'reconocido'       => (bool) $it->reconocido,
                'monto_reconocido' => (float) $it->monto_reconocido,
                'pendiente'        => $it->pendiente(),
            ];
        }

        // Conciliación contra la CUENTA 14 usando el ESTADO CONTABLE REAL.
        // El "reconocido" (14→61 ya reclasificado) NO se toma del reconocimiento propio de la
        // app —contabilidad lo hace en BIABLE—, sino del hecho de que el saldo de la cuenta 14
        // ya bajó: Reconocido = suma de ítems − saldo pendiente de la cuenta 14. Se reparte
        // FIFO (los ítems más antiguos quedan reconocidos; los más nuevos, que suman el saldo
        // de la cuenta 14, quedan pendientes). Así Pendiente = saldo cuenta 14 → cuadra.
        foreach ($obras as $cod => &$o) {
            if (empty($o['items_por_cuenta'])) continue;
            ksort($o['items_por_cuenta']);
            foreach ($o['items_por_cuenta'] as $cta => &$g) {
                $g['suma_items']       = round($g['suma_items'], 2);
                $g['reconocido_total'] = round(max(0.0, $g['suma_items'] - $g['total_cuenta']), 2);
                $g['pendiente_total']  = round($g['suma_items'] - $g['reconocido_total'], 2);
                $g['diferencia']       = round($g['total_cuenta'] - $g['pendiente_total'], 2);
                $g['cuadra']           = abs($g['diferencia']) <= 0.5;

                // FIFO por fecha: marcar reconocidos los ítems más antiguos hasta cubrir el
                // monto reconocido; el resto (los más nuevos) quedan pendientes.
                $rem = $g['reconocido_total'];
                foreach ($g['items'] as &$it) {
                    $c = (float) $it['costo'];
                    if ($rem >= $c - 0.005) {
                        $it['reconocido'] = true;  $it['monto_reconocido'] = $c;              $it['pendiente'] = 0.0;
                        $rem -= $c;
                    } elseif ($rem > 0.005) {
                        $it['reconocido'] = false; $it['monto_reconocido'] = round($rem, 2);  $it['pendiente'] = round($c - $rem, 2);
                        $rem = 0.0;
                    } else {
                        $it['reconocido'] = false; $it['monto_reconocido'] = 0.0;             $it['pendiente'] = $c;
                    }
                }
                unset($it);
            }
            unset($g);
        }
        unset($o);
    }

    /**
     * Conciliación FIFO: al reclasificar 14→61, marca reconocidos los ítems comerciales
     * pendientes de cada (obra, cuenta) del período, del más antiguo al más nuevo, hasta
     * cubrir el monto aplicado. Reconocimiento parcial vía monto_reconocido. Idempotente:
     * al re-guardar/reenviar deshace primero lo que esta distribución había reconocido.
     */
    private function reconocerItemsFifo(Distribucion $distribucion, int $mes, int $anio): void
    {
        ItemDistribucion::where('distribucion_id', $distribucion->id)->update([
            'reconocido' => false, 'monto_reconocido' => 0, 'reconocido_at' => null, 'distribucion_id' => null,
        ]);

        // Monto reclasificado (14→61) por (obra, cuenta 14): solo aplicaciones PROPIAS de
        // la obra (no provisiones ni costo de bolsas, que no salen del inventario de ítems).
        // Los ítems se agrupan por su cuenta 14 (la de la llave), así que el reconocimiento
        // consume los ítems de esa misma cuenta 14.
        $aplicado = AplicacionCosto::where('distribucion_id', $distribucion->id)
            ->where('es_provision', false)->whereNull('origen_bolsa')
            ->selectRaw('codigo_proyecto, cuenta_14, SUM(monto_aplicar) as total')
            ->groupBy('codigo_proyecto', 'cuenta_14')
            ->get();

        foreach ($aplicado as $ap) {
            $restante = (float) $ap->total;
            if ($restante <= 0.5) continue;

            $items = ItemDistribucion::where('codigo_obra', $ap->codigo_proyecto)
                ->where('cuenta', $ap->cuenta_14)
                ->where('mes', $mes)->where('anio', $anio)
                ->orderBy('fecha')->orderBy('id')
                ->get();

            foreach ($items as $it) {
                if ($restante <= 0.005) break;
                $pendiente = abs((float) $it->costo) - (float) $it->monto_reconocido;
                if ($pendiente <= 0.005) continue; // ya reconocido (por otra distribución)
                $usar = min($pendiente, $restante);
                $it->monto_reconocido = (float) $it->monto_reconocido + $usar;
                $it->reconocido       = $it->monto_reconocido >= abs((float) $it->costo) - 0.005;
                $it->reconocido_at    = now();
                $it->distribucion_id  = $distribucion->id;
                $it->save();
                $restante -= $usar;
            }
        }
    }

    /** Convierte el input del form (asignacion_bolsa[cod][idx]=['bolsa','monto']) a [cod => [bolsa => monto]]. */
    private function agruparAsignBolsa($input): array
    {
        $out = [];
        foreach ((array) $input as $cod => $items) {
            foreach ((array) $items as $it) {
                $bolsa = trim((string) ($it['bolsa'] ?? ''));
                $monto = (float) ($it['monto'] ?? 0);
                if ($bolsa === '' || $monto <= 0.5) continue;
                $out[$cod][$bolsa] = ($out[$cod][$bolsa] ?? 0) + $monto;
            }
        }
        return $out;
    }

    // Lógica compartida: arma la tabla del resumen para un departamento concreto.
    // $asignBolsa = [cod => [bolsa => monto]] (costo asignado desde bolsas de área).
    /**
     * MO distribuida (guardada) por obra en un período/departamento: suma de ManoObraAsignacion de
     * las UN de bolsa del departamento. MISMA fuente que la pantalla (moAsigPorObra), de modo que la
     * tarjeta, el Excel por obra y el resumen den el mismo número por OT.
     *
     * @return array<string,float>  [codigo_proyecto => monto]
     */
    private function manoObraDistribuidaPorObra(int $mes, int $anio, ?string $departamento): array
    {
        $memoKey = 'moDist|'.$mes.'|'.$anio.'|'.($departamento ?? 'todos');
        if (array_key_exists($memoKey, $this->memo)) {
            return $this->memo[$memoKey];
        }
        return $this->memo[$memoKey] = $this->manoObraDistribuidaPorObraRaw($mes, $anio, $departamento);
    }

    private function manoObraDistribuidaPorObraRaw(int $mes, int $anio, ?string $departamento): array
    {
        $deptos = $departamento ? [$departamento] : array_keys(DistribucionService::DEPARTAMENTOS);
        $moUns  = UnBolsa::where('activo', true)->whereIn('departamento', $deptos)->pluck('codigo')->all();
        if (empty($moUns)) {
            return [];
        }

        $out = [];
        foreach (ManoObraAsignacion::whereIn('bolsa_un', $moUns)->where('mes', $mes)->where('anio', $anio)->get() as $a) {
            $obra = (string) $a->obra_destino;
            if ($obra === '') {
                continue;
            }
            $out[$obra] = ($out[$obra] ?? 0) + (float) $a->monto;
        }

        return array_map(fn ($v) => round($v, 2), $out);
    }

    /**
     * Provisión distribuida (14→26) de un período/departamento: suma de Provision::activasEn de las
     * obras cuyo prefijo pertenece al departamento. MISMA fuente que el Excel por obra y el resumen.
     */
    private function provisionDistribuidaPorDepartamento(int $mes, int $anio, ?string $departamento): float
    {
        // Solo DEL MES (nuevas suman, reverso del mes resta); las arrastradas de meses previos no recuentan.
        return (float) $this->provisionesDelMes($mes, $anio)
            ->filter(fn ($p) => $departamento === null
                || User::departamentoDeCodigo((string) $p->codigo_proyecto) === $departamento)
            ->sum('monto_neto');
    }

    private function construirResumen(int $mes, int $anio, string $departamento, array $aplicar = [], array $asignBolsa = []): array
    {
        // 'todos' = resumen GENERAL consolidado (ambos departamentos), de solo lectura, para conciliar que
        // el ingreso total cuadre con el sistema. En ese modo lo distribuido se lee de lo GUARDADO (las
        // distribuciones enviadas del mes), no del formulario del operador, y se agrega una fila VTD.
        $esGeneral = ($departamento === 'todos');
        if ($departamento === 'instalaciones') {
            $tipos = ['obras' => 'Obras', 'garantia' => 'Garantías'];
            $prefijos = ['GI', 'O'];
        } elseif ($esGeneral) {
            $tipos = ['obras' => 'Obras', 'contrato' => 'Contratos', 'reparacion' => 'Reparaciones', 'garantia' => 'Garantías'];
            $prefijos = ['C', 'R', 'MO', 'GM', 'GI', 'O'];
        } else {
            $tipos = ['obras' => 'Obras', 'contrato' => 'Contratos', 'reparacion' => 'Reparaciones', 'garantia' => 'Garantías'];
            $prefijos = ['C', 'R', 'MO', 'GM'];
        }
        // El costo del resumen se presenta en tres buckets diferenciados (la clave es también la
        // etiqueta que se lee en el Excel): el costo base ya en cuenta 6, lo distribuido por
        // operaciones (inventario + otros costos + MO + provisión) y los ajustes de contabilidad
        // (reversos/compensaciones). Así se distingue lo que distribuyó operaciones de los ajustes.
        $CAT_BASE   = 'Costo base (cuenta 6)';
        $CAT_DIST   = 'Distribuido por operaciones';
        $CAT_AJUSTE = 'Ajustes de contabilidad (reversos)';
        $categorias = [$CAT_BASE => $CAT_BASE, $CAT_DIST => $CAT_DIST, $CAT_AJUSTE => $CAT_AJUSTE];

        $esDelDepto = function ($cod) use ($prefijos) {
            $c = strtoupper((string) $cod);
            foreach ($prefijos as $p) if (str_starts_with($c, $p)) return true;
            return false;
        };


        // CLAVE: el resumen de un mes pasado debe clasificar los costos con la homologación
        // que estaba vigente ENTONCES. Si usáramos la de hoy, cambiar una cuenta reclasificaría
        // retroactivamente informes ya entregados.
        $periodoContable = Homologacion::periodo($anio, $mes);

        $homolAll = $this->memo['homolVig|' . $periodoContable] ??= Homologacion::vigentesEn($periodoContable)
            ->get(['cuenta_14', 'cuenta_61', 'estructura']);

        $mapa14 = $homolAll->keyBy(fn($h) => (string) $h->cuenta_14);

        $extraer14 = function ($desc) {
            if (!$desc) return null;
            if (preg_match('/(\d{6,})\s*$/', trim($desc), $m)) return $m[1];
            return null;
        };

        $ingresoMes = $this->sumaMes('Ingreso', $anio, $mes);

        // Solo CUENTAN como "distribuido" (costo que se contabiliza 14→61) las obras CERRADAS o PARCIALES.
        // Las ABIERTAS no (su reparto de otros costos es 14→14, no costo en cuenta 6). El estado efectivo
        // es el mismo que muestra la pantalla: cierre contable → cuenta; estado manual (ObraEstado) → ese;
        // sin estado manual → parcial si facturó este mes (ingreso), abierta si no.
        $cerradasPC    = ProyectoCerrado::pluck('codigo_proyecto')->flip();
        $estadoManualR = ObraEstado::pluck('estado', 'codigo_proyecto');
        $contabiliza = function ($cod) use ($cerradasPC, $estadoManualR, $ingresoMes): bool {
            if (isset($cerradasPC[$cod])) return true;
            $e = $estadoManualR[$cod] ?? null;
            if ($e !== null) return in_array((string) $e, ['parcial', 'cerrada', 'cerrada_total', 'cerrada_parcial'], true);
            return abs((float) ($ingresoMes[$cod] ?? 0)) >= 0.5; // sin estado manual: parcial si facturó
        };

        // Costo ya en cuenta 6, con el origen para separar base vs. ajuste contable (reverso).
        $costoC6Cat = $this->memo['costoC6Cat|' . $anio . '|' . $mes] ??= RegistroFinanciero::where('cuenta_mayor', 'Costos aplicados')
            ->where('anio', $anio)->where('mes', $mes)
            ->selectRaw('codigo_proyecto, origen, cuenta_contable, descripcion, SUM(estado_er) as total')
            ->groupBy('codigo_proyecto', 'origen', 'cuenta_contable', 'descripcion')
            ->get();

        $tabla = [];
        foreach ($tipos as $tk => $tl) {
            $tabla[$tk] = ['ingreso' => 0.0, 'cat' => [], 'detalle' => []];
            foreach ($categorias as $ck => $cl) {
                $tabla[$tk]['cat'][$ck] = 0.0;
                $tabla[$tk]['detalle'][$ck] = [];   // aquí van las líneas de cada celda
            }
        }

        // 1) Ingreso del mes por tipo
        foreach ($ingresoMes as $cod => $val) {
            if (!$esDelDepto($cod)) continue;
            $tk = $this->tipoObra((string) $cod);
            if (!isset($tabla[$tk])) continue;
            $tabla[$tk]['ingreso'] += (float) $val;
        }

        // 2) Costo ya en cuenta 6: base (operaciones) vs. ajuste contable (reverso/compensación).
        foreach ($costoC6Cat as $r) {
            if (!$esDelDepto($r->codigo_proyecto)) continue;
            $tk = $this->tipoObra((string) $r->codigo_proyecto);
            if (!isset($tabla[$tk])) continue;
            $esAjuste = in_array($r->origen, ['reverso_plano', 'ajuste_plano'], true);
            $ck = $esAjuste ? $CAT_AJUSTE : $CAT_BASE;
            $c14 = $extraer14($r->descripcion);
            $monto = abs((float) $r->total);
            $tabla[$tk]['cat'][$ck] += $monto;
            $tabla[$tk]['detalle'][$ck][] = [
                'proyecto' => (string) $r->codigo_proyecto,
                'cuenta_14' => $c14 ?: '—',
                'cuenta_61' => (string) $r->cuenta_contable,
                'monto'    => $monto,
                'origen'   => $esAjuste ? 'ajuste' : 'ya6',
            ];
        }

        // 3) Costo que se aplica ahora (14 -> 6)
        foreach ($aplicar as $cod => $cuentas) {
            if (!$esDelDepto($cod)) continue;
            if (!$contabiliza((string) $cod)) continue; // abiertas no cuentan (no se contabilizan)
            $tk = $this->tipoObra((string) $cod);
            if (!isset($tabla[$tk])) continue;
            foreach ($cuentas as $c14 => $monto) {
                $monto = (float) $monto;
                if ($monto <= 0) continue;
                $h  = $mapa14[(string) $c14] ?? null;
                $tabla[$tk]['cat'][$CAT_DIST] += $monto;
                $tabla[$tk]['detalle'][$CAT_DIST][] = [
                    'proyecto' => (string) $cod,
                    'cuenta_14' => (string) $c14,
                    'cuenta_61' => (string) ($h->cuenta_61 ?? 'SIN HOMOLOGAR'),
                    'monto'    => $monto,
                    'origen'   => 'aplic',  // inventario en tránsito aplicado ahora
                ];
            }
        }

        // 4) Costo asignado desde bolsas de área (14 -> 6), repartido a las cuentas 14
        //    reales de la bolsa por FIFO (mismo criterio que al guardar) y clasificado
        //    por su estructura. Así el resumen incluye lo que se ve en la pantalla.
        if (!empty($asignBolsa)) {
            // El "bolsa" es ahora el departamento (bolsa grande). Se drena su pool de
            // líneas UN+cuenta (capadas al monto a distribuir) en FIFO, igual que al guardar.
            $grandes = collect($this->svc->bolsasGrandes(null, $periodoContable, $anio, $mes))->keyBy('codigo');
            $pool = [];
            foreach ($grandes as $d => $g) {
                $pool[$d] = array_map(fn ($l) => [
                    'un_codigo' => $l['un_codigo'], 'cuenta_14' => $l['cuenta_14'],
                    'periodo' => $l['periodo'], 'monto' => (float) $l['monto_distribuir'],
                ], $g['lineas']);
            }
            foreach ($asignBolsa as $cod => $porBolsa) {
                if (!$esDelDepto($cod)) continue;
                if (!$contabiliza((string) $cod)) continue; // abiertas no cuentan
                $tk = $this->tipoObra((string) $cod);
                if (!isset($tabla[$tk])) continue;
                foreach ($porBolsa as $bolsa => $monto) {
                    if (!isset($pool[$bolsa])) continue;
                    foreach ($this->svc->drenarBolsaGrande($pool[$bolsa], (float) $monto) as $p) {
                        $m = $p['monto'];
                        if ($m <= 0.005) continue;
                        $c14 = $p['cuenta_14'];
                        $h  = $mapa14[(string) $c14] ?? null;
                        $tabla[$tk]['cat'][$CAT_DIST] += $m;
                        $tabla[$tk]['detalle'][$CAT_DIST][] = [
                            'proyecto'  => (string) $cod,
                            'cuenta_14' => (string) $c14,
                            'cuenta_61' => (string) ($h->cuenta_61 ?? 'SIN HOMOLOGAR'),
                            'monto'     => $m,
                            'origen'    => 'bolsa',  // asignado desde una bolsa de área
                        ];
                    }
                }
            }
        }

        // 4b) GENERAL: lo distribuido GUARDADO (inventario + otros costos) de las distribuciones ENVIADAS
        //     del mes. Reemplaza al payload del operador (que aquí no existe) para que el consolidado cuadre.
        if ($esGeneral) {
            $distIds = Distribucion::where('mes', $mes)->where('anio', $anio)
                ->where('estado', 'enviado')->where('reemplazada', false)->pluck('id');
            if ($distIds->isNotEmpty()) {
                foreach (AplicacionCosto::whereIn('distribucion_id', $distIds)
                            ->where('es_provision', false)->where('monto_aplicar', '>', 0)->get() as $a) {
                    $cod = (string) $a->codigo_proyecto;
                    if (!$esDelDepto($cod) || !$contabiliza($cod)) continue;
                    $tk = $this->tipoObra($cod);
                    if (!isset($tabla[$tk])) continue;
                    $h = $mapa14[(string) $a->cuenta_14] ?? null;
                    $m = (float) $a->monto_aplicar;
                    $tabla[$tk]['cat'][$CAT_DIST] += $m;
                    $tabla[$tk]['detalle'][$CAT_DIST][] = [
                        'proyecto'  => $cod,
                        'cuenta_14' => (string) $a->cuenta_14,
                        'cuenta_61' => (string) ($h->cuenta_61 ?? 'SIN HOMOLOGAR'),
                        'monto'     => $m,
                        'origen'    => $a->origen_bolsa ? 'bolsa' : 'aplic',
                    ];
                }
            }
        }

        // 5) Provisiones DEL MES (14→26): costo "sin aplicar" pero parte del total distribuido de la OT.
        //    Solo las registradas ESTE mes suman; el reverso de ESTE mes resta; las arrastradas de meses
        //    anteriores NO recuentan (ya se cargaron en su mes; aquí solo se muestran, informativas).
        foreach ($this->provisionesDelMes($mes, $anio) as $p) {
            $cod = (string) $p->codigo_proyecto;
            if (!$esDelDepto($cod)) continue;
            if (!$contabiliza($cod)) continue; // abiertas no cuentan
            $tk = $this->tipoObra($cod);
            if (!isset($tabla[$tk])) continue;
            $monto = (float) $p->monto_neto; // signo: + nueva, − reverso del mes
            if ($monto == 0) continue;
            $tabla[$tk]['cat'][$CAT_DIST] += $monto;
            $tabla[$tk]['detalle'][$CAT_DIST][] = [
                'proyecto'  => $cod,
                'cuenta_14' => (string) $p->cuenta_14,
                'cuenta_61' => (string) $p->cuenta_26,
                'monto'     => $monto,
                'origen'    => $monto < 0 ? 'provision_reverso' : 'provision',
            ];
        }

        // 6) Mano de obra distribuida (guardada del período/departamento): misma fuente que la tarjeta.
        //    En general se toman AMBOS departamentos.
        $moMap = $esGeneral
            ? array_replace(
                $this->manoObraDistribuidaPorObra($mes, $anio, 'mantenimiento'),
                $this->manoObraDistribuidaPorObra($mes, $anio, 'instalaciones'))
            : $this->manoObraDistribuidaPorObra($mes, $anio, $departamento);
        foreach ($moMap as $cod => $monto) {
            $cod = (string) $cod;
            if (!$esDelDepto($cod) || $monto == 0) continue;
            if (!$contabiliza($cod)) continue; // abiertas no cuentan
            $tk = $this->tipoObra($cod);
            if (!isset($tabla[$tk])) continue;
            $tabla[$tk]['cat'][$CAT_DIST] += (float) $monto;
            $tabla[$tk]['detalle'][$CAT_DIST][] = [
                'proyecto'  => $cod,
                'cuenta_14' => '—',
                'cuenta_61' => '—',
                'monto'     => (float) $monto,
                'origen'    => 'mo',
            ];
        }

        foreach ($tabla as $tk => &$t) {
            $t['costo_total'] = array_sum($t['cat']);
            $t['mc_pesos']    = $t['ingreso'] - $t['costo_total'];
            $t['mc_pct']      = $t['ingreso'] != 0 ? round($t['mc_pesos'] / $t['ingreso'] * 100, 1) : null;
        }
        unset($t);

        $todo = ['ingreso' => 0.0, 'cat' => [], 'costo_total' => 0.0];
        foreach ($categorias as $ck => $cl) $todo['cat'][$ck] = 0.0;
        foreach ($tabla as $t) {
            $todo['ingreso'] += $t['ingreso'];
            foreach ($t['cat'] as $ck => $v) $todo['cat'][$ck] += $v;
        }
        $todo['costo_total'] = array_sum($todo['cat']);
        $todo['mc_pesos']    = $todo['ingreso'] - $todo['costo_total'];
        $todo['mc_pct']      = $todo['ingreso'] != 0 ? round($todo['mc_pesos'] / $todo['ingreso'] * 100, 1) : null;

        $tabla = array_filter($tabla, fn($t) => $t['ingreso'] != 0 || $t['costo_total'] != 0);

        // GENERAL: ingreso de VTD (ventas, overhead: no pertenece a ningún departamento). Es INFORMATIVO,
        // para conciliar que el ingreso total cuadre con el sistema. No tiene costo ni se distribuye.
        $vtdIngreso = 0.0;
        if ($esGeneral) {
            foreach ($ingresoMes as $cod => $val) {
                $c = strtoupper((string) $cod);
                if (str_starts_with($c, 'VTD') || str_starts_with($c, 'VDT')) {
                    $vtdIngreso += (float) $val;
                }
            }
        }

        return [
            'tabla'       => $tabla,
            'todo'        => $todo,
            'tipos'       => $tipos,
            'categorias'  => $categorias,
            'vtd_ingreso' => round($vtdIngreso, 2),
            'es_general'  => $esGeneral,
        ];
    }

    /**
     * Estado del cierre (Ingreso, Costo y desglose) por DEPARTAMENTO para el panel "en vivo" de la
     * pantalla de distribución. REGLA DE ORO: el total de costo es exactamente el de "Ver resumen"
     * (reutiliza construirResumen con el aplicar GUARDADO). El desglose separa lo que el front edita
     * en vivo (inventario + otros costos + mano de obra + provisión) de la parte fija (base + ajustes
     * de contabilidad), para que: costo = inventario + otros + MO + provisión + base = costo_total.
     *
     * @return array{ingreso: array<string,float>, costo: array<string,float>, det: array<string,array>}
     */
    private function estadoCierreMes(int $mes, int $anio): array
    {
        $ingreso = [];
        $costo   = [];
        $det     = [];
        $porDist = [];   // "Por distribuir": saldo 1420 original (congelado) por departamento

        // Solo cuentan (se contabilizan 14→61) las cerradas/parciales; las abiertas no entran en el
        // desglose del panel (mismo criterio que construirResumen: estado manual, o parcial si facturó).
        $cerradasPC    = ProyectoCerrado::pluck('codigo_proyecto')->flip();
        $estadoManualR = ObraEstado::pluck('estado', 'codigo_proyecto');
        $ingresoMesC   = $this->sumaMes('Ingreso', $anio, $mes);
        $contabiliza = function ($cod) use ($cerradasPC, $estadoManualR, $ingresoMesC): bool {
            if (isset($cerradasPC[$cod])) return true;
            $e = $estadoManualR[$cod] ?? null;
            if ($e !== null) return in_array((string) $e, ['parcial', 'cerrada', 'cerrada_total', 'cerrada_parcial'], true);
            return abs((float) ($ingresoMesC[$cod] ?? 0)) >= 0.5;
        };

        foreach (array_keys(DistribucionService::DEPARTAMENTOS) as $dep) {
            $prefijos = \App\Models\User::prefijosDeDepartamento($dep);

            // Inventario (propio) + otros costos (bolsa) de la versión VIGENTE del depto (reemplazada=0:
            // el borrador abierto o la enviada congelada). Así el panel toma lo autoritativo, no un
            // borrador reemplazado que quedó con una versión mayor.
            $baseDist = fn () => Distribucion::where('mes', $mes)->where('anio', $anio)
                ->where('tipo', 'obras')->where('departamento', $dep);
            $ultima = $baseDist()->where('reemplazada', false)
                    ->orderByDesc('version')->orderByDesc('created_at')->first()
                ?? $baseDist()->orderByDesc('version')->orderByDesc('created_at')->first();
            $aplicarSaved = [];
            $invSaved = 0.0;
            $otrosSaved = 0.0;
            if ($ultima) {
                foreach (AplicacionCosto::where('distribucion_id', $ultima->id)->get() as $l) {
                    $cod = (string) $l->codigo_proyecto;
                    $m   = (float) $l->monto_aplicar;
                    if ($m <= 0 || ! $this->empiezaPorAlguno($cod, $prefijos)) continue;
                    if (! $contabiliza($cod)) continue; // abiertas no cuentan
                    $c14 = (string) $l->cuenta_14;
                    $aplicarSaved[$cod][$c14] = ($aplicarSaved[$cod][$c14] ?? 0) + $m;
                    $l->origen_bolsa ? $otrosSaved += $m : $invSaved += $m;
                }
            }

            // Mismo cálculo que "Ver resumen": con el aplicar guardado, el costo_total ya incluye base,
            // ajustes de contabilidad, provisión y mano de obra. Es la cifra que NO puede diferir.
            $r = $this->construirResumen($mes, $anio, $dep, $aplicarSaved, []);
            $ingreso[$dep] = round((float) $r['todo']['ingreso'], 2);
            $costo[$dep]   = round((float) $r['todo']['costo_total'], 2);

            // Provisión y MO del depto (mismas fuentes que construirResumen), para el desglose.
            // Solo provisiones DEL MES (nuevas suman, reverso del mes resta); las arrastradas no recuentan.
            $provSaved = (float) $this->provisionesDelMes($mes, $anio)
                ->filter(fn ($p) => $this->empiezaPorAlguno((string) $p->codigo_proyecto, $prefijos)
                    && $contabiliza((string) $p->codigo_proyecto))
                ->sum('monto_neto');
            $moSaved = 0.0;
            foreach ($this->manoObraDistribuidaPorObra($mes, $anio, $dep) as $cod => $m) {
                if ($this->empiezaPorAlguno((string) $cod, $prefijos) && $contabiliza((string) $cod)) $moSaved += (float) $m;
            }

            // Base + ajustes = lo que NO se edita en vivo (costo ya en 6 + reversos de contabilidad).
            $base = round($costo[$dep] - ($invSaved + $otrosSaved + $provSaved + $moSaved), 2);

            $det[$dep] = [
                'inventario' => round($invSaved, 2),
                'otros'      => round($otrosSaved, 2),
                'mano_obra'  => round($moSaved, 2),
                'provision'  => round($provSaved, 2),
                'base'       => $base,
            ];

            // "Por distribuir": saldo pendiente de la cuenta 1420 del departamento (inventario en
            // tránsito + otros costos), acumulado al corte, contando SOLO los cargos ORIGINALES (no las
            // aplicaciones de plano/reversos). Es el universo a distribuir, "congelado" (no cambia aunque
            // contabilidad aplique el plano); el "distribuido" va sumando hasta igualarlo.
            $unsDep = \App\Models\UnBolsa::where('departamento', $dep)->pluck('codigo')->flip();
            $pend1420 = RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
                ->where('cuenta_contable', 'like', '1420%')
                ->whereNotIn('origen', ['distribucion_plano', 'ajuste_plano', 'reverso_apoyo'])
                ->where(function ($q) use ($anio, $mes) {
                    $q->where('anio', '<', $anio)
                      ->orWhere(fn ($s) => $s->where('anio', $anio)->where('mes', '<=', $mes));
                })
                ->selectRaw('codigo_proyecto, SUM(estado_er) as er')
                ->groupBy('codigo_proyecto')
                ->get();
            $suma = 0.0;
            foreach ($pend1420 as $r) {
                $cod = (string) $r->codigo_proyecto;
                if ($this->empiezaPorAlguno($cod, $prefijos) || isset($unsDep[$cod])) {
                    $suma += -1 * (float) $r->er; // saldo pendiente = −(débito − crédito)
                }
            }
            $porDist[$dep] = round(max(0.0, $suma), 2);
        }

        // VDT (venta directa / ventas): overhead que NO pertenece a ningún departamento y NO se distribuye.
        // Solo su INGRESO se expone, para que el "Ingreso del mes" del panel cuadre con el ERP. No entra al
        // costo ni al margen (que quedan sobre lo distribuible MT+IN).
        $vdt = 0.0;
        foreach ($ingresoMesC as $cod => $val) {
            $c = strtoupper((string) $cod);
            if (str_starts_with($c, 'VTD') || str_starts_with($c, 'VDT')) {
                $vdt += (float) $val;
            }
        }

        return ['ingreso' => $ingreso, 'costo' => $costo, 'det' => $det, 'pordist' => $porDist, 'vdt' => round($vdt, 2)];
    }

    /**
     * Arma el snapshot del resumen de una distribución (público para poder regenerar snapshots
     * históricos desde el comando distribucion:regenerar-snapshots). Reutiliza construirResumen,
     * de modo que el snapshot nuevo ya incluye provisión y mano de obra en el costo.
     */
    public function armarSnapshotResumen(Distribucion $distribucion): array
    {
        $mes  = (int) $distribucion->mes;
        $anio = (int) $distribucion->anio;
        $departamento = $distribucion->departamento ?: 'mantenimiento';

        $lineas = AplicacionCosto::where('distribucion_id', $distribucion->id)
            ->where('es_provision', false)
            ->selectRaw('codigo_proyecto, cuenta_14, SUM(monto_aplicar) as total')
            ->groupBy('codigo_proyecto', 'cuenta_14')
            ->get();

        $aplicar = [];
        foreach ($lineas as $l) {
            $aplicar[$l->codigo_proyecto][$l->cuenta_14] = (float) $l->total;
        }

        $datos = $this->construirResumen($mes, $anio, $departamento, $aplicar);
        $datos['mes']          = $mes;
        $datos['anio']         = $anio;
        $datos['departamento'] = $departamento;
        $datos['obras_count']  = count($aplicar); // N° de obras distribuidas (para el historial de guardados)

        return $datos;
    }

    private function registrarVersion(Distribucion $distribucion, string $evento, Request $request): void
    {
        $snapshot = $this->armarSnapshotResumen($distribucion);

        // Al ENVIAR, congelar también el estado de las bolsas (Otros costos / MO) tal como está en este
        // momento (antes de que contabilidad aplique el plano). La vista bloqueada lo pinta desde aquí,
        // así aplicar —que mueve 14→6 y baja el saldo de la cuenta 14— no altera las cifras congeladas.
        if (in_array($evento, self::EVENTOS_CONGELADOS, true)) {
            $snapshot['bolsas'] = $this->svc->bolsasGrandes(
                $distribucion->departamento,
                Homologacion::periodo((int) $distribucion->anio, (int) $distribucion->mes),
                (int) $distribucion->anio,
                (int) $distribucion->mes
            );

            // Congelar también las NOTAS del coordinador (observaciones_obra) del período, de las obras
            // de este departamento. El informe congelado lee ESTAS notas, no las actuales: así quedan
            // tal como estaban al enviar aunque después se editen. Clave: codigo_proyecto → observación.
            $mes  = (int) $distribucion->mes;
            $anio = (int) $distribucion->anio;
            $dep  = $distribucion->departamento;
            $snapshot['notas'] = ObservacionObra::where('mes', $mes)->where('anio', $anio)
                ->get()
                ->filter(fn ($o) => \App\Models\User::departamentoDeCodigo((string) $o->codigo_proyecto) === $dep)
                ->mapWithKeys(fn ($o) => [$o->codigo_proyecto => (string) $o->observacion])
                ->all();

            // Congelar el DETALLE POR OBRA tal como está AL ENVIAR (inventario, otros costos, mano de obra,
            // provisión, margen, pendiente, estado). Antes el informe congelado recalculaba este detalle EN
            // VIVO, así que si después cambiaban las provisiones o la mano de obra del período, el detalle
            // —y su total— se "movía" respecto al encabezado congelado. Congelándolo, el informe enviado ya
            // no cambia. (Envíos previos a este cambio no lo tienen y siguen recalculándose en vivo.)
            $snapshot['detalle_obras'] = $this->detalleObrasDistribucion(
                $distribucion, is_array($snapshot['notas'] ?? null) ? $snapshot['notas'] : null, true
            );
        }

        DistribucionVersion::create([
            'distribucion_id' => $distribucion->id,
            'evento'          => $evento,
            'user_id'         => $request->user()?->id,
            'user_nombre'     => $request->user()?->name,
            'snapshot'        => $snapshot,
        ]);
    }

    /**
     * Detalle POR OBRA de una distribución (datos estructurados, congelados): lo aplicado en cada obra
     * (inventario propio y otros costos de bolsa), su mano de obra y provisión distribuidas, el costo
     * total del mes, el margen, el inventario en tránsito pendiente/restante, el estado y la nota del
     * coordinador. Fuente: AplicacionCosto de ESTA distribución (congelado) + provisión/MO del período.
     * Lo usan el Excel por obra y el Informe de costos (congelado) en pantalla, para que cuadren.
     *
     * @return array{obras: array<int,array<string,mixed>>, totales: array<string,float|null>}
     */
    private function detalleObrasDistribucion(Distribucion $distribucion, ?array $notasCongeladas = null, bool $soloDistribuidas = false): array
    {
        $mes = (int) $distribucion->mes;
        $anio = (int) $distribucion->anio;
        $dep = $distribucion->departamento;

        // Lo aplicado por obra en esta distribución (propio = reduce su 14; bolsa = de áreas).
        $lineas = AplicacionCosto::where('distribucion_id', $distribucion->id)->get();
        $porObra = [];
        foreach ($lineas as $l) {
            $cod = $l->codigo_proyecto;
            $porObra[$cod] ??= ['propio' => 0.0, 'bolsa' => 0.0, 'total' => 0.0];
            $m = (float) $l->monto_aplicar;
            $l->origen_bolsa ? $porObra[$cod]['bolsa'] += $m : $porObra[$cod]['propio'] += $m;
            $porObra[$cod]['total'] += $m;
        }

        // Provisión (14→26) y mano de obra distribuida por obra, del mismo período/departamento.
        // Misma definición que la tarjeta y el resumen → el "TOTAL distribuido" cuadra entre los tres.
        $esDep = fn ($cod) => \App\Models\User::departamentoDeCodigo((string) $cod) === $dep;
        // Solo provisiones DEL MES (nuevas suman, reverso del mes resta); las arrastradas no recuentan.
        $provPorObra = array_filter(
            $this->provisionDelMesPorObra($mes, $anio),
            fn ($v, $cod) => $esDep($cod), ARRAY_FILTER_USE_BOTH
        );
        $moPorObra = array_filter(
            $this->manoObraDistribuidaPorObra($mes, $anio, $dep),
            fn ($v, $cod) => $esDep($cod), ARRAY_FILTER_USE_BOTH
        );

        $ingMes   = $this->sumaMes('Ingreso', $anio, $mes);
        $costoMes = $this->sumaMes('Costos aplicados', $anio, $mes);

        if ($soloDistribuidas) {
            // Informe congelado: SOLO las obras que se DISTRIBUYERON en esta distribución (inventario y
            // otros costos vía AplicacionCosto, provisión o mano de obra del período). No se listan las
            // cerradas en $0 sin movimiento ni las que solo facturaron sin distribuir.
            $codigos = array_values(array_unique(array_merge(
                array_keys($porObra), array_keys($provPorObra), array_keys($moPorObra)
            )));
        } else {
            // Universo = el MISMO que el resumen (obras del departamento con movimiento del mes), para que
            // el Excel cuadre con él. Toda obra del departamento con cualquiera de: aplicación en la
            // distribución, provisión, MO, estado cerrada, ingreso del mes o costo del mes (cta 6).
            // Ej. OC008666: ingreso + un reverso en la 6 pero distribución 0 → igual debe aparecer.
            $cerradasDep = ObraEstado::where('estado', 'cerrada')->pluck('codigo_proyecto')
                ->filter(fn ($c) => $esDep($c))->values()->all();
            $ingDep   = collect($ingMes)->keys()->filter($esDep)->values()->all();
            $costoDep = collect($costoMes)->keys()->filter($esDep)->values()->all();
            $codigos = array_values(array_unique(array_merge(
                array_keys($porObra), array_keys($provPorObra), array_keys($moPorObra),
                $cerradasDep, $ingDep, $costoDep
            )));
        }

        // El informe (relación por obra) lista SOLO las obras que hacen parte de la distribución: las
        // cerradas/parciales (lo que se contabiliza 14→61). Las ABIERTAS no se listan, aunque tengan
        // inventario/ingreso. Estado efectivo: cierre contable → cuenta; estado manual (ObraEstado) → ese;
        // sin estado → parcial si facturó este mes, abierta si no.
        $cerradasPC    = ProyectoCerrado::pluck('codigo_proyecto')->flip();
        $estadoManualR = ObraEstado::pluck('estado', 'codigo_proyecto');
        $codigos = array_values(array_filter($codigos, function ($cod) use ($cerradasPC, $estadoManualR, $ingMes) {
            if (isset($cerradasPC[$cod])) return true;
            $e = $estadoManualR[$cod] ?? null;
            if ($e !== null) return in_array((string) $e, ['parcial', 'cerrada', 'cerrada_total', 'cerrada_parcial'], true);
            return abs((float) ($ingMes[$cod] ?? 0)) >= 0.5;
        }));
        sort($codigos);

        $pend14 = RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
            ->whereIn('codigo_proyecto', $codigos)
            ->where(function ($q) use ($anio, $mes) {
                $q->where('anio', '<', $anio)
                    ->orWhere(fn ($s) => $s->where('anio', $anio)->where('mes', '<=', $mes));
            })
            ->selectRaw('codigo_proyecto, SUM(estado_er) as saldo')
            ->groupBy('codigo_proyecto')->pluck('saldo', 'codigo_proyecto');
        $fichas    = FichaProyecto::whereIn('codigo_proyecto', $codigos)->get()->keyBy('codigo_proyecto');
        $nombreMov = RegistroFinanciero::whereIn('codigo_proyecto', $codigos)->pluck('nombre_proyecto', 'codigo_proyecto');
        $estados   = ObraEstado::whereIn('codigo_proyecto', $codigos)->pluck('estado', 'codigo_proyecto');
        // Fecha de cierre (contable + manual) para reabrir SOLO cierres de meses anteriores que vuelven a
        // facturar (misma regla que la pantalla de distribución).
        $fechaCierreR = ProyectoCerrado::whereNotNull('fecha_cierre')->pluck('fecha_cierre', 'codigo_proyecto')
            ->merge(ObraEstado::whereNotNull('fecha_cierre')->pluck('fecha_cierre', 'codigo_proyecto'));
        $cerradaEsteMesR = function ($cod) use ($fechaCierreR, $mes, $anio): bool {
            $f = $fechaCierreR[$cod] ?? null;
            if (! $f) return false;
            $c = \Illuminate\Support\Carbon::parse($f);
            return (int) $c->year === (int) $anio && (int) $c->month === (int) $mes;
        };
        // Notas del coordinador por obra. Si se reciben notas CONGELADAS (snapshot tomado al enviar), se
        // usan ESAS — así el informe no cambia aunque después se editen las observaciones. Si no (envío
        // previo al congelado, o reporte en vivo), se leen las observaciones_obra actuales del período.
        $notas = $notasCongeladas !== null
            ? collect($notasCongeladas)
            : ObservacionObra::where('mes', $mes)->where('anio', $anio)
                ->whereIn('codigo_proyecto', $codigos)->pluck('observacion', 'codigo_proyecto');

        // Costo del mes en cuenta 6 separado por origen: base (operaciones: biable, envíos previos)
        // vs. AJUSTE CONTABLE (reversos/compensaciones aplicados por contabilidad). El ajuste no es
        // distribución de operaciones, pero sí afecta el costo total del mes (ej. OC008666).
        $ORIGEN_AJUSTE = ['reverso_plano', 'ajuste_plano'];
        $costoBaseMes = RegistroFinanciero::where('cuenta_mayor', 'Costos aplicados')
            ->where('anio', $anio)->where('mes', $mes)->whereNotIn('origen', $ORIGEN_AJUSTE)
            ->selectRaw('codigo_proyecto, SUM(estado_er) as total')
            ->groupBy('codigo_proyecto')->pluck('total', 'codigo_proyecto');
        $ajusteMes = RegistroFinanciero::where('cuenta_mayor', 'Costos aplicados')
            ->where('anio', $anio)->where('mes', $mes)->whereIn('origen', $ORIGEN_AJUSTE)
            ->selectRaw('codigo_proyecto, SUM(estado_er) as total')
            ->groupBy('codigo_proyecto')->pluck('total', 'codigo_proyecto');

        $obras = [];
        $t = ['ing' => 0.0, 'c6base' => 0.0, 'propio' => 0.0, 'bolsa' => 0.0, 'mo' => 0.0, 'prov' => 0.0,
              'distTot' => 0.0, 'ajuste' => 0.0, 'costoTot' => 0.0, 'mc' => 0.0, 'pend' => 0.0, 'rest' => 0.0];

        foreach ($codigos as $cod) {
            $a = $porObra[$cod] ?? ['propio' => 0.0, 'bolsa' => 0.0, 'total' => 0.0];
            $ing   = (float) ($ingMes[$cod] ?? 0);
            $c6base = abs((float) ($costoBaseMes[$cod] ?? 0)); // costo base en cta 6 (sin reversos)
            $ajuste = abs((float) ($ajusteMes[$cod] ?? 0));    // ajuste contable (reverso/compensación)
            $saldo = (float) ($pend14[$cod] ?? 0);
            $pend = $saldo < 0 ? abs($saldo) : 0.0;   // saldo negativo = pendiente por aplicar
            $rest = max(0.0, $pend - $a['propio']);   // lo que queda en la 14 propia de la obra

            $prov = (float) ($provPorObra[$cod] ?? 0);
            $mo   = (float) ($moPorObra[$cod] ?? 0);
            // TOTAL distribuido por operaciones (NO incluye el ajuste contable).
            $distTot  = $a['propio'] + $a['bolsa'] + $mo + $prov;
            // Costo total del mes = base cta 6 + lo distribuido + ajuste contable (todo reduce margen).
            $costoTot = $c6base + $distTot + $ajuste;
            $mc       = $ing - $costoTot;
            $mcPct    = $ing != 0 ? ($mc / $ing * 100) : null;

            // La lista ya está filtrada a contabilizables (cerradas/parciales): lo que no es cerrada,
            // es parcial. El estado efectivo: cierre contable o ObraEstado cerrada → cerrada; el resto parcial.
            // EXCEPCIÓN (pedido del cliente): una cerrada de un mes anterior que vuelve a facturar este mes
            // se REABRE y se muestra como parcial (misma regla que la pantalla de distribución).
            $em = (string) ($estados[$cod] ?? '');
            $esCerrada = isset($cerradasPC[$cod]) || in_array($em, ['cerrada', 'cerrada_total'], true);
            $reabierta = $esCerrada && abs($ing) >= 0.5 && ! $cerradaEsteMesR($cod);
            $estado = ($esCerrada && ! $reabierta) ? 'cerrada' : 'parcial';

            $nivel = \App\Services\DistribucionService::nivelMargen($mcPct, \App\Models\User::departamentoDeCodigo($cod));

            $obras[] = [
                'codigo'     => $cod,
                'nombre'     => $fichas[$cod]->nombre_obra ?? $nombreMov[$cod] ?? '',
                'cliente'    => $fichas[$cod]->cliente ?? '',
                'estado'     => $estado,
                'reabierta'  => $reabierta, // estaba cerrada y volvió a facturar → se muestra parcial
                'ingreso'    => $ing,
                'inventario' => $a['propio'],
                'otros'      => $a['bolsa'],
                'mo'         => $mo,
                'provision'  => $prov,
                'dist_total' => $distTot,
                'ajuste'     => $ajuste,
                'costo_total'=> $costoTot,
                'mc'         => $mc,
                'mc_pct'     => $mcPct,
                'nivel'      => $nivel,
                'pend'       => $pend,
                'rest'       => $rest,
                'nota'       => $notas[$cod] ?? null,
            ];

            $t['ing'] += $ing; $t['c6base'] += $c6base; $t['propio'] += $a['propio']; $t['bolsa'] += $a['bolsa'];
            $t['mo'] += $mo; $t['prov'] += $prov; $t['distTot'] += $distTot; $t['ajuste'] += $ajuste;
            $t['costoTot'] += $costoTot; $t['mc'] += $mc; $t['pend'] += $pend; $t['rest'] += $rest;
        }

        $t['mc_pct'] = $t['ing'] != 0 ? ($t['mc'] / $t['ing'] * 100) : null;

        return ['obras' => $obras, 'totales' => $t];
    }

    /**
     * Reporte Excel POR OBRA de una distribución: lo aplicado en cada obra (propio y
     * desde bolsas) y cómo quedó (ingreso, costo, margen del mes, inventario en tránsito
     * pendiente/restante y estado). Se genera desde una distribución guardada.
     */
    public function reporteObras(Request $request, Distribucion $distribucion)
    {
        abort_unless($request->user()->puedeVerModulo('operacion'), 403,
            'No tienes permiso para ver Operación.');

        $mes = (int) $distribucion->mes;
        $anio = (int) $distribucion->anio;
        $dep = $distribucion->departamento;

        $detalle = $this->detalleObrasDistribucion($distribucion);
        $r = $this->filasReporteObras($detalle);

        $nombresMes = [1=>'Enero',2=>'Febrero',3=>'Marzo',4=>'Abril',5=>'Mayo',6=>'Junio',7=>'Julio',8=>'Agosto',9=>'Septiembre',10=>'Octubre',11=>'Noviembre',12=>'Diciembre'];
        $periodo = ($nombresMes[$mes] ?? $mes).'_'.$anio.'_'.ucfirst((string) $dep);
        return Excel::download(
            new \App\Exports\ReporteObrasExport($r['filas'], $r['pintar'], $r['moneyCols']),
            'Distribucion_por_obra_'.$periodo.'.xlsx'
        );
    }

    /**
     * Arma las filas (encabezado + datos + fila TOTAL), el mapa de celdas a pintar con el semáforo y las
     * columnas de dinero del reporte POR OBRA, a partir del detalle de una distribución. Compartido por la
     * descarga por obra y por el informe congelado (libro de varias hojas).
     *
     * @param  array{obras: array<int,array<string,mixed>>, totales: array<string,mixed>}  $detalle
     * @return array{filas: array<int,array<int,mixed>>, pintar: array<int,array<string,mixed>>, moneyCols: array<int,string>}
     */
    private function filasReporteObras(array $detalle): array
    {
        // Números CRUDOS en las columnas de valores (el formato de miles lo pone Excel);
        // escribir texto "600.000" haría que Excel lo lea como 600. El % va como texto.
        // Los COMPONENTES distribuidos (propio, otros costos, MO, provisión) van ANTES del margen
        // y afectan el costo total → el margen baja con MO/provisión, igual que la tarjeta.
        $head = ['Código', 'Proyecto', 'Cliente', 'Estado', 'Ingreso del mes',
            'Inventario en tránsito aplicado al costo', 'Otros Costos', 'Costos MO', 'Provisión',
            'TOTAL distribuido en la OT', 'Ajuste contable (reverso)', 'Costo total del mes',
            'Margen del mes ($)', 'Margen del mes (%)', 'Inventario en transito por aplicar', 'Saldo Inventario en Tránsito'];
        $filas  = [$head];
        $pintar = [];       // celdas de "Margen del mes (%)" (col N) a pintar con el semáforo
        $fila   = 1;        // fila 1 = encabezado; los datos arrancan en la 2
        $fmtPct = fn ($v) => $v === null ? '—' : number_format($v, 1, ',', '.').'%';
        $hex    = fn ($nivel) => [
            ltrim(\App\Services\DistribucionService::COLORES_SEMAFORO[$nivel][0], '#'),
            ltrim(\App\Services\DistribucionService::COLORES_SEMAFORO[$nivel][1], '#'),
        ];

        foreach ($detalle['obras'] as $o) {
            $fila++;
            [$b, $f] = $hex($o['nivel']);
            $pintar[] = ['fila' => $fila, 'col' => 'N', 'bg' => $b, 'fg' => $f];

            $filas[] = [
                $o['codigo'], $o['nombre'], $o['cliente'], ucfirst($o['estado']),
                round($o['ingreso']), round($o['inventario']), round($o['otros']), round($o['mo']), round($o['provision']),
                round($o['dist_total']), round($o['ajuste']), round($o['costo_total']), round($o['mc']), $fmtPct($o['mc_pct']),
                round($o['pend']), round($o['rest']),
            ];
        }

        $t = $detalle['totales'];
        $filas[] = ['TOTAL', '', '', '', round($t['ing']), round($t['propio']),
            round($t['bolsa']), round($t['mo']), round($t['prov']), round($t['distTot']),
            round($t['ajuste']), round($t['costoTot']), round($t['mc']), $fmtPct($t['mc_pct']),
            round($t['pend']), round($t['rest'])];

        // Columnas de dinero (número crudo); la N (Margen %) va como texto y pintada con el semáforo.
        $moneyCols = ['E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M', 'O', 'P'];

        return ['filas' => $filas, 'pintar' => $pintar, 'moneyCols' => $moneyCols];
    }

    /**
     * Filas de la hoja "Por obra" del INFORME CONGELADO: las MISMAS columnas que muestra la pantalla del
     * informe (sin Cliente ni Ajuste, con Notas del coordinador), en el mismo orden, para que el Excel sea
     * un espejo de lo que se ve. Devuelve filas (encabezado + datos + TOTAL), celdas a pintar (col L =
     * Margen %) y columnas de dinero.
     *
     * @param  array{obras: array<int,array<string,mixed>>, totales: array<string,mixed>}  $detalle
     * @return array{filas: array<int,array<int,mixed>>, pintar: array<int,array<string,mixed>>, moneyCols: array<int,string>}
     */
    private function filasInformeObras(array $detalle): array
    {
        $head = ['Código', 'Proyecto', 'Estado', 'Ingreso del mes', 'Inventario en tránsito',
            'Otros costos', 'Mano de obra', 'Provisión', 'TOTAL distribuido', 'Costo total del mes',
            'Margen del mes ($)', 'Margen (%)', 'Inv. por aplicar', 'Saldo en tránsito', 'Notas del coordinador'];
        $filas  = [$head];
        $pintar = [];       // columna L (Margen %) pintada con el semáforo
        $fila   = 1;
        $fmtPct = fn ($v) => $v === null ? '—' : number_format($v, 1, ',', '.').'%';
        $hex    = fn ($nivel) => [
            ltrim(\App\Services\DistribucionService::COLORES_SEMAFORO[$nivel][0], '#'),
            ltrim(\App\Services\DistribucionService::COLORES_SEMAFORO[$nivel][1], '#'),
        ];

        foreach ($detalle['obras'] as $o) {
            $fila++;
            [$b, $f] = $hex($o['nivel']);
            $pintar[] = ['fila' => $fila, 'col' => 'L', 'bg' => $b, 'fg' => $f];

            $filas[] = [
                $o['codigo'], $o['nombre'], ucfirst($o['estado']),
                round($o['ingreso']), round($o['inventario']), round($o['otros']), round($o['mo']), round($o['provision']),
                round($o['dist_total']), round($o['costo_total']), round($o['mc']), $fmtPct($o['mc_pct']),
                round($o['pend']), round($o['rest']), $o['nota'] ?: '—',
            ];
        }

        $t = $detalle['totales'];
        $filas[] = ['TOTAL', '', '', round($t['ing']), round($t['propio']), round($t['bolsa']),
            round($t['mo']), round($t['prov']), round($t['distTot']), round($t['costoTot']),
            round($t['mc']), $fmtPct($t['mc_pct']), round($t['pend']), round($t['rest']), ''];

        $moneyCols = ['D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'M', 'N'];

        return ['filas' => $filas, 'pintar' => $pintar, 'moneyCols' => $moneyCols];
    }

    /**
     * Reporte Excel de las OBRAS CON SALDO ABIERTO/PARCIAL en la cuenta 14 (inventario en
     * tránsito), para enviar a Contabilidad y Operaciones a validar. Trae todo lo de la
     * tarjeta (código, proyecto, cliente, ingresos, costos, provisión, saldo de la 14 y
     * márgenes del mes/acumulado/proyección) con los márgenes pintados con el semáforo.
     */
    public function reporteSaldos(Request $request)
    {
        abort_unless($request->user()->puedeVerModulo('operacion'), 403,
            'No tienes permiso para ver Operación.');

        [$defMes, $defAnio] = $this->ultimoPeriodoConDatos();
        $mes  = (int) $request->get('mes', $defMes);
        $anio = (int) $request->get('anio', $defAnio);

        // Departamento efectivo (el del supervisor manda; si no, el que eligió el director).
        $usuario     = $request->user();
        $depEfectivo = $usuario?->departamentoUnico() ?: $request->get('departamento');
        $prefijos    = $depEfectivo ? \App\Models\User::prefijosDeDepartamento($depEfectivo) : null;

        $corteAcum = function ($q) use ($anio, $mes) {
            $q->where(function ($sub) use ($anio, $mes) {
                $sub->where('anio', '<', $anio)
                    ->orWhere(fn ($s) => $s->where('anio', $anio)->where('mes', '<=', $mes));
            });
        };

        // MISMO filtro que el listado de pantalla: obras con saldo NETO real en cuentas 1420
        // (acumulado al mes), excluyendo 1455 (inventario), las obras en blanco/$0 y las de centavos
        // (todo lo que, redondeado a peso, da $0). Así el conteo del Excel coincide con el de pantalla.
        $pref1420 = \App\Services\DistribucionService::PREFIJO_BOLSA.'%';

        // Neto por obra: solo cuenta si |neto|, redondeado a peso, es ≥ $1.
        $neto = RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
            ->where('cuenta_contable', 'like', $pref1420)
            ->where($corteAcum)
            ->selectRaw('codigo_proyecto, SUM(estado_er) as saldo')
            ->groupBy('codigo_proyecto')
            ->havingRaw('ROUND(ABS(SUM(estado_er)), 0) >= 1')
            ->pluck('saldo', 'codigo_proyecto');

        // La obra debe tener AL MENOS una cuenta 1420 con saldo material (que, redondeado a peso, sea
        // ≥ $1) — exactamente como arma el listado la pantalla. Esto descarta las obras formadas solo de
        // centavos (sus movimientos individuales redondean a $0), que es lo que hacía que el Excel
        // trajera obras de más frente a la pantalla.
        $cuentasMaterial = RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
            ->where('cuenta_contable', 'like', $pref1420)
            ->where($corteAcum)
            ->selectRaw('codigo_proyecto, cuenta_contable')
            ->groupBy('codigo_proyecto', 'cuenta_contable')
            ->havingRaw('ROUND(ABS(SUM(estado_er)), 0) >= 1')
            ->pluck('codigo_proyecto')->unique()->flip();

        // Las bolsas de área (UN) son el ORIGEN del costo, no obras: nunca se listan (igual que en pantalla).
        $bolsaCods = array_flip(\App\Models\UnBolsa::codigos());
        $codigos = collect($neto->keys())
            ->filter(fn ($cod) => isset($cuentasMaterial[(string) $cod]))
            ->filter(fn ($cod) => ! isset($bolsaCods[(string) $cod]))
            ->filter(fn ($cod) => ! $prefijos || $this->empiezaPorAlguno((string) $cod, $prefijos))
            ->values()->all();
        sort($codigos);

        $ingMes   = $this->sumaMes('Ingreso', $anio, $mes);
        $ingAcum  = $this->sumaAcum('Ingreso', $anio, $mes);
        $costoMes = $this->sumaMes('Costos aplicados', $anio, $mes);
        $costoAcum= $this->sumaAcum('Costos aplicados', $anio, $mes);
        $fichas   = FichaProyecto::whereIn('codigo_proyecto', $codigos)->get()->keyBy('codigo_proyecto');
        $nombreMov= RegistroFinanciero::whereIn('codigo_proyecto', $codigos)->pluck('nombre_proyecto', 'codigo_proyecto');
        $cerradas = ProyectoCerrado::pluck('codigo_proyecto')->flip();
        $estadoManual = ObraEstado::pluck('estado', 'codigo_proyecto');
        $provPorObra  = $this->provisionesActivas($mes, $anio)
            ->groupBy('codigo_proyecto')->map(fn ($g) => (float) $g->sum('monto'));

        // Aplicado ya guardado en la última distribución de obras del período (propio y bolsa).
        $ultimaDist = Distribucion::where('mes', $mes)->where('anio', $anio)
            ->where('tipo', 'obras')
            ->when($depEfectivo, fn ($q) => $q->where('departamento', $depEfectivo))
            ->orderByDesc('version')->first();
        $aplicadoPropio = []; $aplicadoBolsa = [];
        if ($ultimaDist) {
            foreach (AplicacionCosto::where('distribucion_id', $ultimaDist->id)->get() as $l) {
                $cod = $l->codigo_proyecto; $m = (float) $l->monto_aplicar;
                if ($l->origen_bolsa) $aplicadoBolsa[$cod] = ($aplicadoBolsa[$cod] ?? 0) + $m;
                else                  $aplicadoPropio[$cod] = ($aplicadoPropio[$cod] ?? 0) + $m;
            }
        }

        $fmtPct = fn ($v) => $v === null ? '—' : number_format($v, 1, ',', '.').'%';
        $hex    = fn ($nivel) => [
            ltrim(\App\Services\DistribucionService::COLORES_SEMAFORO[$nivel][0], '#'),
            ltrim(\App\Services\DistribucionService::COLORES_SEMAFORO[$nivel][1], '#'),
        ];

        $head = ['Código', 'Proyecto', 'Cliente', 'Estado', 'Saldo cuenta 14 (pendiente)',
            'Ingresos del mes', 'Costo aplicado del mes', 'Inventario en tránsito aplicado',
            'Provisión (costo sin aplicar)', 'Margen del mes ($)', 'Rentabilidad % MC',
            'Facturado acumulado', 'Costo acumulado (con distribución)', 'Margen acumulado ($)', 'MC % acumulado',
            'Valor oferta comercial', 'Diferencia por facturar', 'Avance de facturación',
            'Inventario en tránsito', 'Costo total', 'Costo presupuestado', 'Avance ejecución obra',
            'MC % ofertado', 'MC % proyección'];
        $filas  = [$head];
        $pintar = [];       // celdas de margen a pintar con el semáforo
        $fila   = 1;        // fila 1 = encabezado; los datos arrancan en la 2

        foreach ($codigos as $cod) {
            $saldo14 = (float) ($neto[$cod] ?? 0);
            $pend    = $saldo14 < 0 ? abs($saldo14) : 0.0;

            // Estado (igual que la tarjeta): cerrada si está cerrada; si no, por ingreso. NO se excluyen
            // las cerradas: la pantalla (filtro de estado "todos") también las lista mientras tengan
            // saldo real en 1420, así el conteo del Excel coincide con el de pantalla.
            $estado = (isset($cerradas[$cod]) || ($estadoManual[$cod] ?? null) === 'cerrada')
                ? 'cerrada'
                : (abs((float) ($ingMes[$cod] ?? 0)) >= 0.5 ? 'parcial' : 'abierta');

            $o = [
                'ingreso_mes'    => (float) ($ingMes[$cod] ?? 0),
                'ingreso_acum'   => (float) ($ingAcum[$cod] ?? 0),
                'costo_apl_mes'  => abs((float) ($costoMes[$cod] ?? 0)),
                'costo_apl_acum' => abs((float) ($costoAcum[$cod] ?? 0)),
                'sum_aplicar'    => (float) ($aplicadoPropio[$cod] ?? 0),
                'sum_bolsa'      => (float) ($aplicadoBolsa[$cod] ?? 0),
                'sum_prov'       => (float) ($provPorObra[$cod] ?? 0),
                'inventario_obra'    => $saldo14 < 0 ? abs($saldo14) : 0.0,
                'inventario_almacen' => 0,
                'valor_oferta'   => (float) ($fichas[$cod]->valor_contratado ?? 0),
                'costo_presup'   => (float) ($fichas[$cod]->costo_estimado ?? 0),
                'ofertado'       => $this->normalizarMargen($fichas[$cod]->margen_ofertado ?? null),
            ];
            $this->calcularMargenes($o);

            $dep  = \App\Models\User::departamentoDeCodigo($cod);
            $nMes = \App\Services\DistribucionService::nivelMargen($o['mc_mes_pct'], $dep);
            $nAcu = \App\Services\DistribucionService::nivelMargen($o['mc_acum_cierre_pct'], $dep);
            $nPro = \App\Services\DistribucionService::nivelMargen($o['pr_mc_proy'], $dep);
            // Regla especial: si el ofertado es menor al proyectado, la proyección va en verde.
            if ($o['pr_mc_proy'] !== null && $o['pr_mc_ofertado'] !== null && $o['pr_mc_ofertado'] < $o['pr_mc_proy']) {
                $nPro = 'verde';
            }

            $fila++;
            [$b, $f] = $hex($nMes); $pintar[] = ['fila' => $fila, 'col' => 'K', 'bg' => $b, 'fg' => $f];
            [$b, $f] = $hex($nAcu); $pintar[] = ['fila' => $fila, 'col' => 'O', 'bg' => $b, 'fg' => $f];
            [$b, $f] = $hex($nPro); $pintar[] = ['fila' => $fila, 'col' => 'X', 'bg' => $b, 'fg' => $f];

            $filas[] = [
                $cod,
                $fichas[$cod]->nombre_obra ?? $nombreMov[$cod] ?? '',
                $fichas[$cod]->cliente ?? '',
                ucfirst($estado),
                round($pend),
                round($o['ingreso_mes']), round($o['costo_mes_c6']), round($o['aplicado_mes']),
                round($o['costo_sin_aplicar']), round($o['mc_mes_pesos']), $fmtPct($o['mc_mes_pct']),
                round($o['ingreso_acum']), round($o['costo_acum_cierre']), round($o['margen_acum_cierre_pesos']), $fmtPct($o['mc_acum_cierre_pct']),
                round($o['pr_valor_oferta']), round($o['pr_dif_facturar']), $fmtPct($o['pr_avance_fact']),
                round($o['pr_inv_obra']), round($o['pr_costo_total']), round($o['pr_costo_presup']), $fmtPct($o['pr_avance_ejec']),
                $fmtPct($o['pr_mc_ofertado']), $fmtPct($o['pr_mc_proy']),
            ];
        }

        $moneyCols = ['E','F','G','H','I','J','L','M','N','P','Q','S','T','U'];
        $nombresMes = [1=>'Enero',2=>'Febrero',3=>'Marzo',4=>'Abril',5=>'Mayo',6=>'Junio',7=>'Julio',8=>'Agosto',9=>'Septiembre',10=>'Octubre',11=>'Noviembre',12=>'Diciembre'];
        $periodo = ($nombresMes[$mes] ?? $mes).'_'.$anio.($depEfectivo ? '_'.ucfirst((string) $depEfectivo) : '');

        return Excel::download(
            new \App\Exports\ReporteSaldos14Export($filas, $pintar, $moneyCols),
            'Saldos_cuenta_14_'.$periodo.'.xlsx'
        );
    }

    /** ¿El código empieza por alguno de los prefijos dados? */
    private function empiezaPorAlguno(string $cod, array $prefijos): bool
    {
        $c = strtoupper($cod);
        foreach ($prefijos as $p) {
            if (str_starts_with($c, strtoupper($p))) return true;
        }
        return false;
    }

    /**
     * Consulta de una distribución de "otros costos" (áreas / bolsas): muestra, por
     * cuenta, el valor a cargar en el mes, la cuenta, su nombre, el tercero y la
     * observación. El detalle se arma con las bolsas grandes del período (BolsaMonto).
     */
    public function consultarAreas(Distribucion $distribucion)
    {
        abort_unless(request()->user()->puedeVerModulo('operacion'), 403,
            'No tienes permiso para ver Operación.');

        $mes  = (int) $distribucion->mes;
        $anio = (int) $distribucion->anio;
        $dep  = $distribucion->departamento;
        $periodo = Homologacion::periodo($anio, $mes);

        $bolsa  = collect($this->svc->bolsasGrandes($dep, $periodo, $anio, $mes))->first();
        $lineas = $bolsa['lineas'] ?? [];
        $total  = (float) ($bolsa['a_distribuir'] ?? 0);

        return view('operativo.distribucion-areas-consulta', [
            'distribucion' => $distribucion,
            'lineas'       => $lineas,
            'total'        => $total,
            'mes'          => $mes,
            'anio'         => $anio,
            'dep'          => $dep,
        ]);
    }

    public function trazabilidad(Distribucion $distribucion)
    {
        $versiones = $distribucion->versiones()->get();
        return view('operativo.distribucion-trazabilidad', [
            'distribucion' => $distribucion,
            'versiones'    => $versiones,
        ]);
    }

    public function verVersion(Request $request, DistribucionVersion $version)
    {
        $snap = $version->snapshot ?? [];
        $formato = $request->get('formato', 'html');

        $nombresMes = [1=>'Enero',2=>'Febrero',3=>'Marzo',4=>'Abril',5=>'Mayo',6=>'Junio',7=>'Julio',8=>'Agosto',9=>'Septiembre',10=>'Octubre',11=>'Noviembre',12=>'Diciembre'];
        $periodo = ($nombresMes[$snap['mes'] ?? 0] ?? '').' '.($snap['anio'] ?? '');

        $datos = [
            'tabla'      => $snap['tabla'] ?? [],
            'todo'       => $snap['todo'] ?? ['ingreso'=>0,'cat'=>[],'costo_total'=>0,'mc_pesos'=>0,'mc_pct'=>null],
            'tipos'      => $snap['tipos'] ?? [],
            'categorias' => $snap['categorias'] ?? [],
            'mes'        => $snap['mes'] ?? 0,
            'anio'       => $snap['anio'] ?? '',
            'departamento' => $snap['departamento'] ?? '',
            'periodo'    => $periodo,
            'version'    => $version,
            // Bolsas CONGELADAS al enviar (Otros costos / MO). Nunca en vivo: así el informe no se mueve
            // cuando contabilidad aplica el plano. Puede faltar en envíos previos a esta función.
            'bolsas'     => is_array($snap['bolsas'] ?? null) ? array_values($snap['bolsas']) : [],
            'informe'    => (bool) in_array($version->evento, self::EVENTOS_CONGELADOS, true),
            // Detalle POR OBRA congelado: se reconstruye desde AplicacionCosto de la distribución
            // enviada (congelado, no cambia al aplicar el plano) + provisión / MO del período. Las NOTAS
            // se toman del snapshot tomado AL ENVIAR (congeladas); si el envío es previo al congelado y no
            // hay snapshot de notas, se usan las actuales y la vista avisa que no están congeladas.
            // Detalle POR OBRA: se usa el CONGELADO del snapshot (tal cual al enviar) para que el informe no
            // cambie. Solo los envíos PREVIOS a este congelado no lo tienen: esos se recalculan en vivo.
            'detalleObras' => (isset($snap['detalle_obras']) && is_array($snap['detalle_obras']) && isset($snap['detalle_obras']['obras']))
                ? $snap['detalle_obras']
                : (($version->distribucion && in_array($version->evento, self::EVENTOS_CONGELADOS, true))
                    ? $this->detalleObrasDistribucion($version->distribucion, is_array($snap['notas'] ?? null) ? $snap['notas'] : null, true)
                    : null),
            'notasCongeladas' => is_array($snap['notas'] ?? null),
        ];

        if ($formato === 'excel') {
            // Libro del informe congelado: Resumen (por tipo) + Detalle por obra (las MISMAS columnas que
            // muestra la pantalla). Antes solo bajaba la tabla superior (resumen).
            $det = (is_array($datos['detalleObras'] ?? null) && isset($datos['detalleObras']['obras']))
                ? $datos['detalleObras']
                : ['obras' => [], 'totales' => ['ing'=>0,'propio'=>0,'bolsa'=>0,'mo'=>0,'prov'=>0,
                    'distTot'=>0,'ajuste'=>0,'costoTot'=>0,'mc'=>0,'mc_pct'=>null,'pend'=>0,'rest'=>0]];
            $r = $this->filasInformeObras($det);

            $archivo = 'Informe_'.str_replace(' ', '_', $periodo).'_v'.$version->id.'.xlsx';
            return Excel::download(new \App\Exports\InformeCongeladoExport(
                $datos['tabla'], $datos['todo'], $datos['tipos'], $datos['categorias'], $periodo,
                $r['filas'], $r['pintar'], $r['moneyCols']
            ), $archivo);
        }

        if ($formato === 'pdf') {
            $pdf = Pdf::loadView('operativo.distribucion-resumen-pdf', $datos)->setPaper('a4', 'landscape');
            return $pdf->download('Resumen_'.str_replace(' ', '_', $periodo).'_v'.$version->id.'.pdf');
        }

        $datos['descargar'] = false;
        $datos['soloLectura'] = true;
        return view('operativo.distribucion-resumen', $datos);
    }

    /**
     * RESTAURAR una versión: volver a dejar esa distribución como la VIGENTE del período y departamento.
     * La distribución elegida conserva intactas sus líneas (inventario + otros costos), así que al quedar
     * vigente el resumen y el plano vuelven a reflejar ESA foto. Las demás versiones del grupo quedan
     * reemplazadas. Funciona en DOS modos según la versión que se restaura:
     *
     *   - CONGELADA (enviado/reenviado/restaurado): vuelve como ENVIADA (solo lectura). La FOTO se congela
     *     tal como estaba en esa versión, incluida su PROVISIÓN por obra: el informe restaurado NO se
     *     recalcula en vivo, copia el snapshot congelado de esa versión. (Las provisiones de la tabla NO se
     *     modifican: solo se congela lo que el informe MUESTRA.) Queda en bitácora como 'restaurado'.
     *
     *   - BORRADOR ('guardado'): vuelve como BORRADOR EDITABLE (no se envía a contabilidad). Así se puede
     *     retomar un borrador anterior para seguir trabajándolo. Queda en bitácora como 'guardado'.
     *
     * NOTA: restaurar un borrador cuando el período tenía un envío vigente lo deja de nuevo en borrador
     * (el envío anterior queda reemplazado); es volver a la edición de esa versión.
     */
    public function restaurarVersion(Request $request, DistribucionVersion $version)
    {
        abort_unless($request->user()->puedeEditarModulo('operacion'), 403,
            'No tienes permiso para editar Operación.');

        // Se pueden restaurar versiones congeladas (envíos) y borradores ('guardado'). Otros eventos de
        // bitácora (reabierto/bloqueado) no son estados restaurables.
        $esCongelada = in_array($version->evento, self::EVENTOS_CONGELADOS, true);
        abort_unless($esCongelada || $version->evento === 'guardado', 422,
            'Esta versión no se puede restaurar.');

        $dist = $version->distribucion;
        abort_unless($dist !== null, 404, 'La distribución de esta versión ya no existe.');
        abort_unless(($dist->tipo ?? 'obras') !== 'areas', 422,
            'Esta versión no corresponde a una distribución de obras.');

        // Visibilidad por departamento (un director restringido solo gestiona el suyo).
        abort_unless($request->user()->puedeVerDepartamento($dist->departamento), 403,
            'No puedes restaurar distribuciones de otro departamento.');

        $mes  = (int) $dist->mes;
        $anio = (int) $dist->anio;
        $dep  = $dist->departamento;

        // Un BORRADOR no puede pisar un período ya ENVIADO a contabilidad: si hay un envío vigente, restaurar
        // un borrador lo dejaría de nuevo en borrador (des-enviaría). Se bloquea; para volver a borrador hay
        // que reabrir el envío primero. (Restaurar OTRO envío sí reemplaza al vigente: ese es el flujo normal.)
        if (! $esCongelada) {
            $hayEnvioVigente = Distribucion::where('mes', $mes)->where('anio', $anio)
                ->where('departamento', $dep)->where('tipo', 'obras')
                ->where('reemplazada', false)->where('estado', 'enviado')->exists();
            abort_if($hayEnvioVigente, 422,
                'No puedes restaurar un borrador: el período ya está enviado a contabilidad. Reábrelo primero si necesitas volver a borrador.');
        }

        DB::transaction(function () use ($dist, $version, $esCongelada, $mes, $anio, $dep, $request) {
            $base = fn () => Distribucion::where('mes', $mes)->where('anio', $anio)
                ->where('departamento', $dep)->where('tipo', 'obras');

            // La restaurada pasa a ser la de MAYOR versión del grupo, para que también sea la representativa
            // en "Mis distribuciones" (que toma la de mayor versión), no solo la vigente (reemplazada=0).
            $maxVersion = (int) $base()->max('version');

            // Todas las demás del grupo quedan reemplazadas: no hay dudas de cuál es la vigente.
            $base()->where('id', '!=', $dist->id)->update(['reemplazada' => true]);

            $dist->reemplazada = false;         // vuelve a ser la vigente
            $dist->version = $maxVersion + 1;   // la deja arriba (representativa)
            $dist->lock_version = (int) ($dist->lock_version ?? 0) + 1;

            if ($esCongelada) {
                // Vuelve ENVIADA (congelada, solo lectura).
                $dist->estado = 'enviado';
                $dist->edicion_habilitada = false;
                $dist->enviado_at = now();
                $dist->enviado_por = $request->user()?->id;
                $dist->save();

                // Bitácora: COPIAR la foto congelada de la versión restaurada (resumen, bolsas, notas y
                // detalle por obra CON su provisión), para que el informe quede idéntico a esa versión y no
                // se recalcule en vivo. Si fuese un envío previo al congelado (sin snapshot), se arma en vivo.
                DistribucionVersion::create([
                    'distribucion_id' => $dist->id,
                    'evento'          => 'restaurado',
                    'user_id'         => $request->user()?->id,
                    'user_nombre'     => $request->user()?->name,
                    'snapshot'        => ! empty($version->snapshot) ? $version->snapshot : $this->armarSnapshotResumen($dist),
                ]);
            } else {
                // Vuelve como BORRADOR EDITABLE (no se envía a contabilidad).
                $dist->estado = 'borrador';
                $dist->edicion_habilitada = true;
                $dist->save();

                // Bitácora: queda como un guardado normal (foto de resumen en vivo del borrador vigente).
                DistribucionVersion::create([
                    'distribucion_id' => $dist->id,
                    'evento'          => 'guardado',
                    'user_id'         => $request->user()?->id,
                    'user_nombre'     => $request->user()?->name,
                    'snapshot'        => $this->armarSnapshotResumen($dist),
                ]);
            }
        });

        return redirect()->route('operativo.distribucion.consultas')->with('ok', $esCongelada
            ? 'Distribución restaurada: la versión enviada vuelve a ser la vigente. Las provisiones del mes no se modificaron.'
            : 'Borrador restaurado: esa versión vuelve a ser el borrador vigente y editable.');
    }

    private function nuevaObra($cod, $nombre, $cerradas, $estadosObra, $fichas,
                               $ingresoMes, $ingresoAcum, $costoAplMes, $costoAplAcum): array
    {
        if (isset($cerradas[$cod])) {
            $estado = 'cerrada';
        } else {
            $eo = $estadosObra[$cod] ?? 'abierta';
            $estado = $eo === 'cerrada_parcial' ? 'parcial'
                    : ($eo === 'cerrada_total' ? 'cerrada' : 'abierta');
        }

        $cat = [];
        foreach ($this->categorias as $k => $label) {
            $cat[$k] = ['pendiente' => 0, 'reversado' => 0, 'subs' => []];
        }

        return [
            // Nombre del proyecto de la ficha; si no hay, el que ya venía (razón social /
            // nombre_proyecto de los movimientos), para no dejarlo vacío.
            'codigo' => $cod, 'nombre' => ($fichas[$cod]->nombre_obra ?? null) ?: $nombre, 'estado' => $estado, 'cat' => $cat,
            'cliente' => $fichas[$cod]->cliente ?? null,
            'total_pendiente' => 0, 'total_reversado' => 0,
            'ingreso_mes'    => (float) ($ingresoMes[$cod] ?? 0),
            'ingreso_acum'   => (float) ($ingresoAcum[$cod] ?? 0),
            'costo_apl_mes'  => abs((float) ($costoAplMes[$cod] ?? 0)),
            'costo_apl_acum' => abs((float) ($costoAplAcum[$cod] ?? 0)),
            'ofertado'       => $this->normalizarMargen($fichas[$cod]->margen_ofertado ?? null),
            'valor_oferta'   => (float) ($fichas[$cod]->valor_contratado ?? 0),
            'costo_presup'   => (float) ($fichas[$cod]->costo_estimado ?? 0),
            'inventario_obra'    => 0,
            'inventario_almacen' => 0,
            // Columna "Activa" del maestro (si no hay ficha, se asume activa).
            'activa'             => (bool) ($fichas[$cod]->activa ?? true),
            'inactiva_con_saldo' => false,
        ];
    }

    // ── Cálculos delegados al DistribucionService (lógica extraída del controlador) ──

    private function calcularMargenes(array &$o): void
    {
        $this->svc->calcularMargenes($o);
    }

    /** Provisiones activas del período (memoizado por request): el resumen y el panel la piden varias veces.
     *  Son TODAS las vigentes (del mes + arrastradas de meses anteriores) — se usa SOLO para MOSTRARLAS
     *  (informativas, para poder reversarlas), nunca para sumar al costo. Para el costo del mes ver
     *  provisionesDelMes(). */
    private function provisionesActivas(int $mes, int $anio)
    {
        return $this->memo['provActivas|'.$mes.'|'.$anio] ??= \App\Models\Provision::activasEn($mes, $anio)->get();
    }

    /**
     * Provisiones que AFECTAN EL COSTO de este mes (mismo criterio que el plano contable):
     *   - Registrada ESTE mes       → suma  (+monto): es un costo nuevo del mes (DB 61 / CR 26).
     *   - Reversada ESTE mes        → resta (−monto): el reverso baja el costo (DB 26 / CR 61).
     *   - Arrastrada de meses previos → NO cuenta (0): ya se cargó en su mes; aquí es solo informativa.
     * Cada provisión devuelta trae `monto_neto` con el signo correcto. Memoizado por request.
     */
    private function provisionesDelMes(int $mes, int $anio)
    {
        return $this->memo['provDelMes|'.$mes.'|'.$anio] ??= \App\Models\Provision::query()
            ->where(function ($q) use ($mes, $anio) {
                $q->where(fn ($x) => $x->where('mes', $mes)->where('anio', $anio))
                  ->orWhere(fn ($x) => $x->where('estado', 'reversada')
                        ->where('reversada_mes', $mes)->where('reversada_anio', $anio));
            })
            ->get()
            ->map(function ($p) use ($mes, $anio) {
                $neto = 0.0;
                if ((int) $p->mes === $mes && (int) $p->anio === $anio) $neto += (float) $p->monto;          // nueva
                if ($p->estado === 'reversada' && (int) $p->reversada_mes === $mes && (int) $p->reversada_anio === $anio) {
                    $neto -= (float) $p->monto;                                                              // reverso del mes
                }
                $p->monto_neto = $neto;
                return $p;
            })
            ->filter(fn ($p) => abs((float) $p->monto_neto) > 0.005)
            ->values();
    }

    /**
     * ¿Una obra CERRADA (contable o manual) se REABRE como parcial por volver a facturar este mes?
     * Pedido del cliente: un proyecto cerrado que presenta facturación se reabre y se muestra parcial.
     * Condición: facturó este mes Y su cierre es de un mes ANTERIOR (no se reabre un cierre recién hecho
     * este mismo mes). No cambia ningún dato guardado: es solo el estado que se MUESTRA en la distribución.
     */
    private function reabiertaPorFacturacion(float $ingresoMesObra, bool $cerradaEsteMes): bool
    {
        return abs($ingresoMesObra) >= 0.5 && ! $cerradaEsteMes;
    }

    /** Provisión NETA del mes por obra [codigo_proyecto => neto] (del mes suma, reverso del mes resta). */
    private function provisionDelMesPorObra(int $mes, int $anio): array
    {
        $out = [];
        foreach ($this->provisionesDelMes($mes, $anio) as $p) {
            $cod = (string) $p->codigo_proyecto;
            $out[$cod] = ($out[$cod] ?? 0.0) + (float) $p->monto_neto;
        }
        return $out;
    }

    private function sumaMes(string $cm, int $anio, int $mes)
    {
        return $this->memo['sumaMes|'.$cm.'|'.$anio.'|'.$mes] ??= $this->svc->sumaMes($cm, $anio, $mes);
    }

    private function sumaAcum(string $cm, int $anio, int $mes)
    {
        return $this->memo['sumaAcum|'.$cm.'|'.$anio.'|'.$mes] ??= $this->svc->sumaAcum($cm, $anio, $mes);
    }

    private function repartoFifo(array $lineas, float $tope): array
    {
        return $this->svc->repartoFifo($lineas, $tope);
    }

    private function normalizarMargen($v): ?float
    {
        return $this->svc->normalizarMargen($v);
    }

    private function tipoObra(string $cod): string
    {
        return $this->svc->tipoObra($cod);
    }
}