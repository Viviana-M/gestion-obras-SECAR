<?php

namespace App\Http\Controllers\Financiero;

use App\Http\Controllers\Controller;
use App\Models\FichaProyecto;
use App\Models\ObraEstado;
use App\Models\ProyectoCerrado;
use App\Models\RegistroFinanciero;
use App\Models\User;
use App\Services\DistribucionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Consulta de proyectos para GERENCIA (solo lectura). Lista de obras con su responsable (de la ficha)
 * y su margen real (MC%); al expandir cada obra muestra su esquema de costos por categoría con PART.%
 * (participación sobre el ingreso), y permite comparar el margen ofertado vs real.
 */
class ConsultaProyectosController extends Controller
{
    private DistribucionService $svc;

    private const CATS = ['MOI', 'EQU-MAT-SUM', 'MOE', 'MOFIJAOPER', 'OTROS COSTO'];

    /**
     * Prefijos de códigos de overhead/administrativos que NO son obras (administración, comercial,
     * ventas, logística): se excluyen del margen por proyecto. Se compara por INICIAL del código
     * (empieza con), así no depende del número de ceros (ADM0099, ADM00099, etc. caen todos).
     */
    private const PREFIJOS_EXCLUIDOS = ['AD', 'COM', 'VTD', 'VDT', 'LOG'];

    public function __construct()
    {
        $this->svc = new DistribucionService();
    }

    /** Margen por proyecto: obras ABIERTAS/parciales (con saldo por distribuir). */
    public function index(Request $request)
    {
        return $this->pantalla($request, false);
    }

    /** Proyectos cerrados: misma vista de tarjetas, pero consultando los CERRADOS. */
    public function cerrados(Request $request)
    {
        return $this->pantalla($request, true);
    }

    private function pantalla(Request $request, bool $soloCerradas)
    {
        [$mes, $anio] = $this->periodo($request);
        $departamento = $request->get('departamento');
        $tipo         = $request->get('tipo', 'todos');
        $responsable  = $request->get('responsable');
        $q            = trim((string) $request->get('q', ''));
        $ocultarCeros = $request->boolean('ocultar_ceros');

        $d = $this->datos($mes, $anio, $departamento, $tipo, $responsable, $q, $ocultarCeros, $soloCerradas);

        return view('financiero.consulta-proyectos', [
            'obras'        => $d['obras'],
            'totales'      => $d['totales'],
            'responsables' => $d['responsables'],
            'cats'         => DistribucionService::CATEGORIAS,
            'mes'          => $mes,
            'anio'         => $anio,
            'departamento' => $departamento,
            'tipo'         => $tipo,
            'responsable'  => $responsable,
            'q'            => $q,
            'ocultarCeros' => $ocultarCeros,
            // Config de pantalla (Margen vs Cerrados), reutilizando la misma vista.
            'esCerrados'   => $soloCerradas,
            'titulo'       => $soloCerradas ? 'Proyectos cerrados' : 'Margen por proyecto',
            'rutaIndex'    => $soloCerradas ? 'financiero.proyectos.cerrados' : 'financiero.proyectos',
            'rutaExcel'    => $soloCerradas ? 'financiero.proyectos.cerrados.excel' : 'financiero.proyectos.excel',
        ]);
    }

    public function excel(Request $request)
    {
        return $this->descargarExcel($request, false);
    }

    public function cerradosExcel(Request $request)
    {
        return $this->descargarExcel($request, true);
    }

    private function descargarExcel(Request $request, bool $soloCerradas)
    {
        [$mes, $anio] = $this->periodo($request);
        $d = $this->datos($mes, $anio, $request->get('departamento'), $request->get('tipo', 'todos'),
            $request->get('responsable'), trim((string) $request->get('q', '')), $request->boolean('ocultar_ceros'), $soloCerradas);

        // Si llegan códigos seleccionados (multiselección en pantalla), el Excel baja SOLO esos y
        // recalcula los totales para el grupo elegido.
        $sel = array_filter(array_map('strval', (array) $request->get('codigos', [])));
        if ($sel) {
            $set = array_flip($sel);
            $d['obras'] = array_values(array_filter($d['obras'], fn ($o) => isset($set[(string) $o['codigo']])));
            $t = ['ingreso' => 0.0, 'cat' => array_fill_keys(self::CATS, 0.0), 'total_costo' => 0.0, 'mc' => 0.0,
                  'ingreso_mes' => 0.0, 'total_costo_mes' => 0.0, 'mc_mes' => 0.0];
            foreach ($d['obras'] as $o) {
                $t['ingreso'] += $o['ingreso']; $t['total_costo'] += $o['total_costo']; $t['mc'] += $o['mc'];
                foreach (self::CATS as $ck) $t['cat'][$ck] += $o['cat'][$ck] ?? 0;
                $t['ingreso_mes'] += $o['ingreso_mes'] ?? 0; $t['total_costo_mes'] += $o['total_costo_mes'] ?? 0;
                $t['mc_mes'] += $o['mc_mes'] ?? 0;
            }
            $t['mc_pct']     = abs($t['ingreso']) > 0.5 ? round($t['mc'] / $t['ingreso'] * 100, 1) : null;
            $t['mc_pct_mes'] = abs($t['ingreso_mes']) > 0.5 ? round($t['mc_mes'] / $t['ingreso_mes'] * 100, 1) : null;
            $d['totales'] = $t;
        }

        $labels = DistribucionService::CATEGORIAS;
        $head = ['Código', 'Obra', 'Cliente', 'Responsable', 'Tipo', 'Ingreso'];
        foreach (self::CATS as $ck) $head[] = $labels[$ck];
        $head = array_merge($head, ['Total costo', 'Margen contribución', 'MC %', 'Ofertado %',
            // Columnas del MES (cómo va el mes, aparte del acumulado al corte).
            'Ingreso (mes)', 'Total costo (mes)', 'Margen (mes)', 'MC % (mes)']);
        $filas = [$head];

        $fmtPct = fn ($v) => $v === null ? '—' : number_format($v, 1, ',', '.').'%';
        foreach ($d['obras'] as $o) {
            $fila = [$o['codigo'], $o['nombre'], $o['cliente'], $o['responsable'] ?: '— Sin asignar —',
                ucfirst($o['tipo']), round($o['ingreso'])];
            foreach (self::CATS as $ck) $fila[] = round($o['cat'][$ck] ?? 0);
            $fila[] = round($o['total_costo']);
            $fila[] = round($o['mc']);
            $fila[] = $fmtPct($o['mc_pct']);
            $fila[] = $fmtPct($o['ofertado']);
            // Mes
            $fila[] = round($o['ingreso_mes'] ?? 0);
            $fila[] = round($o['total_costo_mes'] ?? 0);
            $fila[] = round($o['mc_mes'] ?? 0);
            $fila[] = $fmtPct($o['mc_pct_mes'] ?? null);
            $filas[] = $fila;
        }
        $t = $d['totales'];
        $filaT = ['TOTAL', '', '', '', '', round($t['ingreso'])];
        foreach (self::CATS as $ck) $filaT[] = round($t['cat'][$ck] ?? 0);
        $filaT = array_merge($filaT, [round($t['total_costo']), round($t['mc']), $fmtPct($t['mc_pct']), '',
            round($t['ingreso_mes'] ?? 0), round($t['total_costo_mes'] ?? 0), round($t['mc_mes'] ?? 0),
            $fmtPct($t['mc_pct_mes'] ?? null)]);
        $filas[] = $filaT;

        $depTag = $request->get('departamento') ?: 'todos';
        $pref   = $soloCerradas ? 'Proyectos_cerrados_' : 'Proyectos_gerencia_';

        return Excel::download(
            new \App\Exports\ConsultaProyectosExport($filas),
            $pref.$depTag.'_'.$anio.sprintf('%02d', $mes).'.xlsx'
        );
    }

    /**
     * Importar responsables (carga masiva): sube el Excel maestro de OTs y actualiza, cruzando por
     * codigo_proyecto (columna OT), el Supervisor responsable (responsable_obra) y el Comercial
     * (responsable_comercial) en ficha_proyectos. Así gerencia recarga los responsables sin tinker.
     */
    public function importarResponsables(Request $request)
    {
        abort_unless($request->user()?->esGerencia(), 403, 'Solo gerencia puede importar responsables.');

        $request->validate(['archivo' => 'required|file|mimes:xlsx,xls|max:51200']);

        @set_time_limit(0);
        @ini_set('memory_limit', '1024M');

        $dir = storage_path('app/responsables');
        if (! is_dir($dir)) mkdir($dir, 0755, true);
        $nombre = uniqid().'.'.$request->file('archivo')->getClientOriginalExtension();
        $request->file('archivo')->move($dir, $nombre);
        $full = $dir.'/'.$nombre;

        // Normaliza encabezados/valores a MAYÚSCULAS SIN ACENTOS: strtoupper es por bytes y NO sube las
        // vocales acentuadas (p. ej. "Código" → "CóDIGO"), así que la columna "Código" del Excel de
        // gerencia no coincidía con "CÓDIGO" y el archivo se rechazaba. Quitamos acentos y usamos mb_*.
        $norm = function ($s) {
            $s = trim(preg_replace('/\s+/', ' ', (string) $s));
            $s = strtr($s, [
                'á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','Á'=>'A','É'=>'E','Í'=>'I','Ó'=>'O','Ú'=>'U',
                'ñ'=>'n','Ñ'=>'N','ü'=>'u','Ü'=>'U',
            ]);
            return mb_strtoupper($s, 'UTF-8');
        };
        $esOt = fn ($h) => in_array($h, ['OT', 'ORDEN DE TRABAJO', 'ORDEN TRABAJO', 'CODIGO', 'CÓDIGO', 'CODIGO PROYECTO', 'CÓDIGO PROYECTO'], true);
        $esSup = fn ($h) => in_array($h, ['SUPERVISOR RESPONSABLE', 'SUPERVISOR', 'RESPONSABLE', 'RESPONSABLE OBRA', 'RESPONSABLE DE OBRA'], true);
        $esCom = fn ($h) => in_array($h, ['COMERCIAL', 'RESPONSABLE COMERCIAL'], true);
        // Valor de responsable "vacío": celdas en blanco, solo guiones/espacios, o el sentinela
        // "— Sin asignar —" que el propio Excel exportado trae para las obras sin responsable.
        $limpiarResp = function ($v) use ($norm) {
            $t = trim((string) $v);
            if ($t === '' || trim($t, "-—– \t") === '') return null;      // vacío o solo guiones
            if (str_contains($norm($t), 'SIN ASIGNAR')) return null;       // "— Sin asignar —"
            return $t;
        };

        $actualizados = 0;
        $vistas = [];
        $huboColumnas = false;

        try {
            $reader = IOFactory::createReaderForFile($full);
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($full);

            DB::transaction(function () use ($spreadsheet, $norm, $esOt, $esSup, $esCom, $limpiarResp, &$actualizados, &$vistas, &$huboColumnas) {
                foreach ($spreadsheet->getSheetNames() as $sheetName) {
                    $rows = $spreadsheet->getSheetByName($sheetName)->toArray(null, true, false, false);

                    // Fila de encabezados: la primera que tenga una columna de OT.
                    $headerIdx = null;
                    foreach ($rows as $i => $r) {
                        foreach ($r as $cell) {
                            if ($esOt($norm($cell))) { $headerIdx = $i; break 2; }
                        }
                    }
                    if ($headerIdx === null) continue;

                    $map = [];
                    foreach ($rows[$headerIdx] as $idx => $cell) {
                        $h = $norm($cell);
                        if ($esOt($h) && ! isset($map['ot']))       $map['ot']  = $idx;
                        elseif ($esSup($h) && ! isset($map['sup'])) $map['sup'] = $idx;
                        elseif ($esCom($h) && ! isset($map['com'])) $map['com'] = $idx;
                    }
                    // Necesita la OT y al menos una columna de responsable.
                    if (! isset($map['ot']) || (! isset($map['sup']) && ! isset($map['com']))) continue;
                    $huboColumnas = true;

                    for ($i = $headerIdx + 1; $i < count($rows); $i++) {
                        $r  = $rows[$i];
                        $ot = isset($r[$map['ot']]) ? trim((string) $r[$map['ot']]) : '';
                        if ($ot === '' || isset($vistas[$ot])) continue;
                        $vistas[$ot] = true;

                        $datos = [];
                        if (isset($map['sup'])) $datos['responsable_obra']      = $limpiarResp($r[$map['sup']] ?? '');
                        if (isset($map['com'])) $datos['responsable_comercial'] = $limpiarResp($r[$map['com']] ?? '');
                        if (empty($datos)) continue;

                        FichaProyecto::updateOrCreate(['codigo_proyecto' => $ot], $datos);
                        $actualizados++;
                    }
                }
            });
        } finally {
            @unlink($full);
        }

        if (! $huboColumnas) {
            return back()->with('error', 'No se encontró la columna OT ni «Supervisor responsable»/«Comercial» en el archivo.');
        }

        return back()->with('success', "Responsables actualizados: {$actualizados} obra(s).");
    }

    /** Período efectivo: el elegido, o el último con información cargada. */
    private function periodo(Request $request): array
    {
        $row = RegistroFinanciero::orderByDesc('anio')->orderByDesc('mes')->first(['anio', 'mes']);
        $mes  = (int) $request->get('mes', $row->mes ?? (int) date('n'));
        $anio = (int) $request->get('anio', $row->anio ?? (int) date('Y'));

        return [$mes, $anio];
    }

    /**
     * Arma la lista de obras con su esquema de costos, responsable y ofertado, aplicando los filtros.
     *
     * @return array{obras: array<int,array<string,mixed>>, totales: array<string,mixed>, responsables: array<int,string>}
     */
    private function datos(int $mes, int $anio, ?string $departamento, string $tipo, ?string $responsable, string $q, bool $ocultarCeros = false, bool $soloCerradas = false): array
    {
        // Cerradas AL CORTE del mes: cierre contable con fecha_cierre <= fin del mes (o sin fecha), más
        // estado manual cerrada/cerrada_total (sin fecha → se consideran cerradas en cualquier mes). Así
        // el filtro de mes es "a esa fecha": una obra cerrada en agosto estaba ABIERTA en julio.
        $finMes = \Illuminate\Support\Carbon::create($anio, $mes, 1)->endOfMonth()->toDateString();
        $cerradas = ProyectoCerrado::where(function ($q) use ($finMes) {
                $q->whereNull('fecha_cierre')->orWhereDate('fecha_cierre', '<=', $finMes);
            })->pluck('codigo_proyecto')->flip();
        $estadoManual = ObraEstado::pluck('estado', 'codigo_proyecto');
        $cerradaManual = fn ($cod) => in_array($estadoManual[$cod] ?? null, ['cerrada', 'cerrada_total'], true);

        if ($soloCerradas) {
            // Pantalla "Proyectos cerrados": universo = obras cerradas HASTA ese mes.
            $codsCerr = ObraEstado::whereIn('estado', ['cerrada', 'cerrada_total'])->pluck('codigo_proyecto')->all();
            $codigos = array_values(array_unique(array_merge($cerradas->keys()->all(), $codsCerr)));
        } else {
            // Margen por proyecto: proyectos con saldo por distribuir al corte = "abiertos a ese mes".
            $codigos = $this->svc->codigosConSaldoPorDistribuir($anio, $mes);
            // Incluir también las PARCIALES marcadas por el operador aunque ya no tengan saldo por
            // distribuir (p. ej. una garantía parcial que ya distribuyó todo): una parcial pertenece a
            // "Margen por proyecto" (abiertas/parciales), no a "Proyectos cerrados". Las que además estén
            // cerradas contablemente se descartan más abajo con el filtro de cerradas.
            $parciales = ObraEstado::whereIn('estado', ['parcial', 'cerrada_parcial'])
                ->pluck('codigo_proyecto')->all();
            $codigos = array_values(array_unique(array_merge($codigos, $parciales)));
        }

        // Esquema P&L (ingreso/costos) ACUMULADO al corte: el margen real de cada obra a la fecha
        // elegida (el corte por mes solo distorsiona, porque los costos llegan desfasados del ingreso).
        $esquema = $this->svc->esquemaPorObra($anio, $mes);
        // Esquema P&L SOLO DEL MES: lo que entró de ingreso/costo en ese mes, para que el financiero vea
        // cómo va el mes aparte del acumulado de la obra.
        $esquemaMes = $this->svc->esquemaPorObra($anio, $mes, true);
        $vacio   = ['ingreso' => 0.0, 'cat' => array_fill_keys(self::CATS, 0.0), 'total_costo' => 0.0, 'mc' => 0.0, 'mc_pct' => null];

        // Búsqueda puntual (q de ≥3 caracteres): en Margen, incluir también las obras que coincidan
        // AUNQUE no tengan saldo por distribuir (ej. abrir desde el panel de riesgo una obra que ya
        // distribuyó todo su inventario). Se buscan entre las obras con ingreso/costo del corte.
        if (! $soloCerradas && mb_strlen($q) >= 3) {
            $qU = mb_strtoupper($q);
            $extra = array_values(array_filter(array_keys($esquema),
                fn ($c) => str_contains(mb_strtoupper((string) $c), $qU)));
            if ($extra) {
                $codigos = array_values(array_unique(array_merge($codigos, $extra)));
            }
        }

        $fichas  = FichaProyecto::whereIn('codigo_proyecto', $codigos)
            ->get(['codigo_proyecto', 'nombre_obra', 'cliente', 'responsable_obra', 'responsable_comercial', 'margen_ofertado'])
            ->keyBy('codigo_proyecto');
        // Nombre OT del CIERRE (biable): nombre_proyecto = "Nombre Unidad de Negocio". Todas las líneas
        // de una OT traen el mismo, así que MAX toma ese valor.
        $nombres = RegistroFinanciero::whereIn('codigo_proyecto', $codigos)
            ->selectRaw('codigo_proyecto, MAX(nombre_proyecto) as n')->groupBy('codigo_proyecto')->pluck('n', 'codigo_proyecto');
        // Cliente = "Nombre Tercero" de las líneas de INGRESO (cuenta 4) del cierre: el tercero al que se
        // factura. En las líneas de costo el tercero es un empleado/proveedor, no el cliente.
        $clientes = RegistroFinanciero::where('cuenta_mayor', 'Ingreso')
            ->whereIn('codigo_proyecto', $codigos)
            ->whereNotNull('razon_social')->where('razon_social', '!=', '')
            ->selectRaw('codigo_proyecto, MAX(razon_social) as cli')
            ->groupBy('codigo_proyecto')->pluck('cli', 'codigo_proyecto');
        // M.O. fija (supervisores) distribuida por Operaciones (ManoObraAsignacion), acumulada al corte:
        // el valor que se envió para registrar en el plano. Reemplaza a la MO de la 61 cuando exista.
        $moSup = $this->svc->moSupervisoresPorObra($anio, $mes, $codigos);
        // La misma MO fija, pero SOLO del mes (para el margen del mes).
        $moSupMes = $this->svc->moSupervisoresPorObra($anio, $mes, $codigos, true);

        // Fecha de INICIO del proyecto = primer movimiento registrado (MIN fecha_docto). Si no hay
        // fecha de documento, se cae al primer período con movimiento (mes/año).
        $inicio = RegistroFinanciero::whereIn('codigo_proyecto', $codigos)
            ->selectRaw('codigo_proyecto, MIN(fecha_docto) as fdoc, MIN(anio*100+mes) as periodo')
            ->groupBy('codigo_proyecto')->get()
            ->mapWithKeys(function ($r) {
                if (! empty($r->fdoc)) {
                    return [$r->codigo_proyecto => \Illuminate\Support\Carbon::parse($r->fdoc)->format('d/m/Y')];
                }
                if ($r->periodo) {
                    $p = (int) $r->periodo;
                    return [$r->codigo_proyecto => sprintf('%02d/%04d', $p % 100, intdiv($p, 100))];
                }
                return [$r->codigo_proyecto => null];
            });

        // Lista de responsables disponibles (para el filtro), de las obras en el corte.
        $responsables = $fichas->pluck('responsable_obra')->map(fn ($r) => trim((string) $r))
            ->filter()->unique()->sort()->values()->all();

        // M.O. fija (supervisores): si Operaciones distribuyó MO para esta obra, ESE valor reemplaza lo de
        // la cuenta 61 (es justo lo que el plano postea; así no se duplica al aplicarlo). Si no hay MO
        // distribuida, se deja lo que ya trae BIABLE (la 61). Recalcula total y margen. Se usa igual para
        // el acumulado y para el mes.
        $aplicarMo = function (array $pnl, float $mo): array {
            if ($mo > 0.5) {
                $pnl['cat']['MOFIJAOPER'] = $mo;
                $pnl['total_costo'] = array_sum($pnl['cat']);
                $pnl['mc']     = $pnl['ingreso'] - $pnl['total_costo'];
                $pnl['mc_pct'] = abs($pnl['ingreso']) > 0.5 ? round($pnl['mc'] / $pnl['ingreso'] * 100, 1) : null;
            }
            return $pnl;
        };

        $obras = [];
        $tot = ['ingreso' => 0.0, 'cat' => array_fill_keys(self::CATS, 0.0), 'total_costo' => 0.0, 'mc' => 0.0,
                'ingreso_mes' => 0.0, 'cat_mes' => array_fill_keys(self::CATS, 0.0), 'total_costo_mes' => 0.0, 'mc_mes' => 0.0];

        foreach ($codigos as $cod) {
            $pnl    = $aplicarMo($esquema[$cod] ?? $vacio, (float) ($moSup[$cod] ?? 0));       // acumulado al corte
            $pnlMes = $aplicarMo($esquemaMes[$cod] ?? $vacio, (float) ($moSupMes[$cod] ?? 0)); // solo el mes

            // Excluir overhead/administrativos (no son obras): códigos que empiezan con AD/COM/VDT/LOG.
            $codU = strtoupper(trim((string) $cod));
            if (collect(self::PREFIJOS_EXCLUIDOS)->contains(fn ($px) => str_starts_with($codU, $px))) continue;

            // Estado de la obra AL CORTE del mes (para el badge y el filtro): Abierta / Parcial / Cerrado.
            $em = $estadoManual[$cod] ?? null;
            $esCerrada = isset($cerradas[$cod]) || $cerradaManual($cod);
            $estadoObra = $esCerrada ? 'cerrada'
                        : (in_array($em, ['cerrada_parcial', 'parcial'], true) ? 'parcial' : 'abierta');

            // Margen por proyecto: solo Abiertas/Parciales. Proyectos cerrados: solo las Cerradas.
            if (! $soloCerradas && $esCerrada) continue;
            if ($soloCerradas && ! $esCerrada) continue;

            // Opción de gerencia: ocultar proyectos sin movimiento en el mes (ingreso y costo en $0).
            if ($ocultarCeros && abs($pnl['ingreso']) < 0.5 && abs($pnl['total_costo']) < 0.5) continue;

            $dep = User::departamentoDeCodigo($cod);
            if ($departamento && $dep !== $departamento) continue;

            $tk = $this->svc->tipoObra($cod);
            if ($tipo !== 'todos' && $tk !== $tipo) continue;

            $ficha = $fichas[$cod] ?? null;
            $resp  = trim((string) ($ficha->responsable_obra ?? ''));
            if ($responsable && $resp !== $responsable) continue;

            // Nombre OT y Cliente SIEMPRE del cierre (biable); la ficha solo si el cierre no trae dato.
            $nombre  = ($nombres[$cod] ?? '') ?: ($ficha->nombre_obra ?? '');
            $cliente = ($clientes[$cod] ?? '') ?: ($ficha->cliente ?? '');
            if ($q !== '' && stripos($cod.' '.$nombre.' '.$cliente.' '.$resp, $q) === false) continue;

            $obras[] = [
                'codigo'       => (string) $cod,
                'nombre'       => (string) $nombre,
                'cliente'      => (string) $cliente,
                'responsable'  => $resp ?: null,
                'resp_comercial' => trim((string) ($ficha->responsable_comercial ?? '')) ?: null,
                'tipo'         => $tk,
                'estado_obra'  => $estadoObra,
                'inicio'       => $inicio[$cod] ?? null,
                'departamento' => $dep,
                'ingreso'      => $pnl['ingreso'],
                'cat'          => $pnl['cat'],
                'total_costo'  => $pnl['total_costo'],
                'mc'           => $pnl['mc'],
                'mc_pct'       => $pnl['mc_pct'],
                // Mismo esquema, pero solo del mes (cómo va el mes aparte del acumulado).
                'ingreso_mes'     => $pnlMes['ingreso'],
                'cat_mes'         => $pnlMes['cat'],
                'total_costo_mes' => $pnlMes['total_costo'],
                'mc_mes'          => $pnlMes['mc'],
                'mc_pct_mes'      => $pnlMes['mc_pct'],
                'ofertado'     => $ficha && $ficha->margen_ofertado !== null ? (float) $ficha->margen_ofertado : null,
            ];

            $tot['ingreso']     += $pnl['ingreso'];
            $tot['total_costo'] += $pnl['total_costo'];
            $tot['mc']          += $pnl['mc'];
            foreach (self::CATS as $ck) $tot['cat'][$ck] += $pnl['cat'][$ck] ?? 0;
            $tot['ingreso_mes']     += $pnlMes['ingreso'];
            $tot['total_costo_mes'] += $pnlMes['total_costo'];
            $tot['mc_mes']          += $pnlMes['mc'];
            foreach (self::CATS as $ck) $tot['cat_mes'][$ck] += $pnlMes['cat'][$ck] ?? 0;
        }

        // Orden por Código de Proyecto (ascendente).
        usort($obras, fn ($a, $b) => strcmp((string) $a['codigo'], (string) $b['codigo']));

        $tot['mc_pct']     = abs($tot['ingreso']) > 0.5 ? round($tot['mc'] / $tot['ingreso'] * 100, 1) : null;
        $tot['mc_pct_mes'] = abs($tot['ingreso_mes']) > 0.5 ? round($tot['mc_mes'] / $tot['ingreso_mes'] * 100, 1) : null;

        return ['obras' => $obras, 'totales' => $tot, 'responsables' => $responsables];
    }
}
