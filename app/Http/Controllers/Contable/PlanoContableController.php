<?php

namespace App\Http\Controllers\Contable;

use App\Http\Controllers\Controller;
use App\Models\AplicacionCosto;
use App\Models\BolsaMonto;
use App\Models\Homologacion;
use App\Models\ObraEstado;
use App\Models\Distribucion;
use App\Models\ReasignacionItem;
use App\Models\UnBolsa;
use App\Models\User;
use App\Services\DistribucionService;
use App\Services\RepartoFifoTerceros;
use App\Support\GeneraPlanoSiesa;
use App\Support\AplicaPlanoCuenta14;
use Illuminate\Http\Request;

class PlanoContableController extends Controller
{
    use GeneraPlanoSiesa;
    use AplicaPlanoCuenta14;

    /** NIT de SECAR: es el tercero de la cabecera del documento. */
    private const NIT_SECAR = '890319324';

    /** Tipo de documento en SIESA. Fijo. */
    private const TIPO_DOC = 'CCC';

    /** Centro de costos por departamento. Solo va en las lineas de cuenta 6. */
    private const CENTRO_COSTOS = [
        'mantenimiento' => '30020105',
        'instalaciones' => '30010103',
    ];

    /** Contrapartida de las provisiones (costo en transito). */
    public const CUENTA_PROVISION = '26050604';

    private const MESES = [
        1 => 'ENERO', 2 => 'FEBRERO', 3 => 'MARZO', 4 => 'ABRIL', 5 => 'MAYO', 6 => 'JUNIO',
        7 => 'JULIO', 8 => 'AGOSTO', 9 => 'SEPTIEMBRE', 10 => 'OCTUBRE', 11 => 'NOVIEMBRE', 12 => 'DICIEMBRE',
    ];

    /** UN (bolsas) activas de un departamento. */
    private function unsDeDepto(string $depto): array
    {
        return UnBolsa::where('activo', true)->where('departamento', $depto)->pluck('codigo')->all();
    }

    /**
     * Total del cruce 14→61 de MANO DE OBRA del departamento/período: exactamente lo que aplica/descarga
     * el plano de MO (suma de los débitos de cuenta 6 de todas las UN del departamento). Es el otro
     * asiento del cierre, aparte del plano de costos; sumados dan el total distribuido 14→61.
     */
    private function totalManoObra(string $depto, int $mes, int $anio): float
    {
        $svc = app(\App\Services\DistribucionManoObraService::class);
        $total = 0.0;
        foreach ($this->unsDeDepto($depto) as $un) {
            foreach ($svc->lineasPlano($un, $mes, $anio) as $l) {
                $total += (float) $l['debito'];
            }
        }
        return round($total, 2);
    }

    public function index(Request $request)
    {
        $mes  = (int) $request->get('mes', date('n'));
        $anio = (int) $request->get('anio', date('Y'));

        $aplican  = ObraEstado::whereIn('estado', ['cerrada', 'parcial'])->pluck('codigo_proyecto');
        $usuarios = User::pluck('name', 'id');

        $versiones = Distribucion::where('mes', $mes)->where('anio', $anio)
            ->where('estado', 'enviado')
            ->where('reemplazada', false) // solo la versión vigente (no las reemplazadas por reenvío)
            ->orderBy('departamento')->orderByDesc('version')->get();

        $data = $versiones->map(function ($d) use ($aplican, $usuarios) {
            $lineas = AplicacionCosto::where('distribucion_id', $d->id)
                ->where('monto_aplicar', '>', 0)
                ->where(function ($q) use ($aplican) {
                    $q->whereIn('codigo_proyecto', $aplican)
                      ->orWhereNotNull('origen_bolsa');
                })
                ->orderBy('codigo_proyecto')->get();
            // El plano a SIESA incluye la provisión (DB 61 / CR 26). El total del encabezado también
            // debe incluirla para cuadrar con el cierre y con el costo (61) que se descarga/aplica.
            $aplicado  = (float) $lineas->sum('monto_aplicar'); // inventario + bolsa (14→61)
            $provTotal = $this->totalProvisionPlano((int) $d->mes, (int) $d->anio, (string) $d->departamento);
            $moTotal   = $this->totalManoObra((string) $d->departamento, (int) $d->mes, (int) $d->anio);
            $totalCostos = $aplicado + $provTotal;           // plano de costos (inventario+bolsa+provisión)
            return [
                'id'           => $d->id,
                'version'      => $d->version,
                'departamento' => $d->departamento,
                'enviado_at'   => $d->enviado_at,
                'enviado_por'  => $usuarios[$d->enviado_por] ?? '-',
                'habilitada'   => $d->edicion_habilitada,
                'lineas'       => $lineas,
                'aplicado'     => $aplicado,                 // inventario + bolsa (desglose)
                'provision'    => $provTotal,                // provisión que entra al plano (desglose)
                'total'        => $totalCostos,              // total del plano de COSTOS (61) = cuadra con el cierre
                'mo_total'     => $moTotal,                  // plano de MANO DE OBRA (asiento aparte)
                'total_14_61'  => round($totalCostos + $moTotal, 2), // cruce 14→61 completo = costos + MO
                'obras'        => $lineas->pluck('codigo_proyecto')->unique()->count(),
            ];
        });

        return view('contable.plano-contable', compact('mes', 'anio', 'data'));
    }

    /**
     * Genera el archivo de importacion de SIESA: CUATRO hojas.
     * El tercero de cada linea NO es SECAR: es el PROVEEDOR al que se le compro,
     * resuelto por FIFO contra las lineas de la cuenta 14.
     */
    public function exportarPlano(Request $request, Distribucion $distribucion)
    {
        $datos = $request->validate([
            'documento'   => ['required', 'integer', 'min:1'],
            'observacion' => ['nullable', 'string', 'max:255'],
        ], [
            'documento.required' => 'Contabilidad debe indicar el numero de documento del asiento.',
        ]);

        $numeroDoc = (int) $datos['documento'];
        $mes       = (int) $distribucion->mes;
        $anio      = (int) $distribucion->anio;
        $depto     = (string) $distribucion->departamento;

        try {
            $movimientos = $this->armarMovimientosDistribucion($distribucion, $numeroDoc);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        $fecha       = $this->ultimoDiaDelMes($anio, $mes);
        $observacion = $datos['observacion']
            ?? 'CIERRE DE COSTOS OBRAS ' . mb_strtoupper($depto) . ' MES DE ' . (self::MESES[$mes] ?? '') . ' ' . $anio;

        $archivo = $this->generarExcel($movimientos, $numeroDoc, $fecha, $observacion);

        $nombre = 'PLANO_' . mb_strtoupper($depto) . '_' . (self::MESES[$mes] ?? '') . '_' . $anio
                . '_v' . $distribucion->version . '.xlsx';

        return response()->download($archivo, $nombre)->deleteFileAfterSend(true);
    }

    /**
     * APLICA la distribución en la cuenta 14 del sistema: crea los movimientos equivalentes que
     * afectan "Costos por aplicar" (crédito a la 14 y reclasificaciones 14→14) en
     * `registro_financieros` con origen 'distribucion_plano', para que el pendiente baje de
     * inmediato en Operaciones y cuadre con el ERP sin recargar BIABLE. Idempotente: re-aplicar la
     * misma distribución reemplaza sus movimientos. El período destino por defecto es el de la
     * distribución, pero contabilidad puede cambiarlo.
     */
    public function aplicar(Request $request, Distribucion $distribucion)
    {
        abort_unless($request->user()->puedeEditarModulo('contabilidad'), 403,
            'No tienes permiso para editar en Contabilidad.');

        // Un plano grande (mantenimiento) arma e inserta miles de líneas: evitar que un timeout o
        // un tope de memoria del PHP tumbe la petición (502). La inserción ya va por lotes.
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');

        $datos = $request->validate([
            'documento'    => ['required', 'integer', 'min:1'],
            'destino_mes'  => ['required', 'integer', 'between:1,12'],
            'destino_anio' => ['required', 'integer', 'min:2000'],
        ], [
            'documento.required' => 'Indica el número de documento del asiento.',
        ]);

        $numeroDoc = (int) $datos['documento'];

        $destinoMes = (int) $datos['destino_mes']; $destinoAnio = (int) $datos['destino_anio'];
        if (\App\Models\CierreConciliacion::estaCerrado($destinoMes, $destinoAnio)) {
            return back()->with('error', "El período destino {$destinoMes}/{$destinoAnio} está cerrado. Reábrelo para aplicar planos ahí.");
        }

        try {
            $movimientos = $this->armarMovimientosDistribucion($distribucion, $numeroDoc);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        $lineas14 = $this->lineasContablesDePlano($movimientos);
        $depto    = (string) $distribucion->departamento;

        $plano = $this->aplicarPlanoEnSistema([
            'tipo'             => 'distribucion',
            'distribucion_id'  => $distribucion->id,
            'corte_mes'        => null,
            'corte_anio'       => null,
            'mes'              => (int) $datos['destino_mes'],
            'anio'             => (int) $datos['destino_anio'],
            'numero_documento' => $numeroDoc,
            'referencia'       => 'Distribución ' . mb_strtoupper($depto) . ' v' . $distribucion->version
                . ' — ' . (self::MESES[(int) $distribucion->mes] ?? '') . ' ' . $distribucion->anio,
            'origen'           => 'distribucion_plano',
            'user_id'          => $request->user()->id,
        ], $lineas14);

        return back()->with('success',
            "Distribución aplicada en el sistema: {$plano->n_lineas} movimientos (partida doble 14/6) en el período {$plano->mes}/{$plano->anio}. "
            . "El saldo ya se reflejó en Operaciones.");
    }

    /**
     * Arma TODAS las líneas del plano de una distribución (14→61, bolsas, reasignaciones y
     * provisiones) y valida el cuadre. Lanza RuntimeException con el motivo si no se puede.
     * Compartido por la descarga (exportarPlano) y la aplicación en el sistema (aplicar).
     */
    private function armarMovimientosDistribucion(Distribucion $distribucion, int $numeroDoc): array
    {
        $mes   = (int) $distribucion->mes;
        $anio  = (int) $distribucion->anio;
        $depto = (string) $distribucion->departamento;

        $centroCostos = self::CENTRO_COSTOS[$depto] ?? null;
        if ($centroCostos === null) {
            throw new \RuntimeException("No se que centro de costos usar para el departamento '{$depto}'.");
        }
        if ($distribucion->reemplazada) {
            throw new \RuntimeException('Esta version fue reemplazada por un reenvio posterior. Usa la version vigente.');
        }

        $aplican    = ObraEstado::whereIn('estado', ['cerrada', 'parcial'])->pluck('codigo_proyecto');
        $aplicanSet = array_flip($aplican->all());

        // Las líneas normales solo se aplican para obras cerradas/parciales. Las de bolsa
        // (origen_bolsa) siempre: obra abierta → reclasifica 14→14; cerrada/parcial → 14→61.
        $lineas = AplicacionCosto::where('distribucion_id', $distribucion->id)
            ->where('monto_aplicar', '>', 0)
            ->where(function ($q) use ($aplican) {
                $q->whereIn('codigo_proyecto', $aplican)
                  ->orWhereNotNull('origen_bolsa');
            })
            ->orderBy('codigo_proyecto')
            ->orderBy('cuenta_14')
            ->get();

        if ($lineas->isEmpty()) {
            throw new \RuntimeException('Esta version no tiene lineas para exportar.');
        }

        $obras   = $lineas->pluck('codigo_proyecto')->unique()->values()->all();
        // Incluir las UN de las bolsas de origen: su crédito de cuenta 14 se reparte por el TERCERO
        // REAL del saldo (no SECAR), para que la reversión 14→61 cruce en el ERP. El cruce de SECAR
        // ya lo hace RepartoFifoTerceros al consumir FIFO lo ya aplicado (estado_er positivo).
        $bolsasUn = $lineas->pluck('origen_bolsa')->filter()->unique()->values()->all();
        $reparto  = new RepartoFifoTerceros(array_values(array_unique(array_merge($obras, $bolsasUn))));

        $movimientos = $this->construirMovimientos($lineas, $reparto, $numeroDoc, $centroCostos, $aplicanSet);

        // Reasignaciones de ítems del período (Fase D): reclasificación 14→14 (cambia codigo_proyecto).
        foreach ($this->movimientosReasignaciones($mes, $anio, $depto, $numeroDoc) as $m) {
            $movimientos[] = $m;
        }
        // Provisiones del período (costo en tránsito): registro (D 61 / C 26) y reversas (D 26 / C 61).
        foreach ($this->movimientosProvisiones($mes, $anio, $depto, $numeroDoc) as $m) {
            $movimientos[] = $m;
        }
        // Reversos de "reversado de más" solicitados a contabilidad en el detalle de la bolsa (14→14).
        foreach ($this->movimientosReversoBolsa($mes, $anio, $depto, $numeroDoc) as $m) {
            $movimientos[] = $m;
        }

        // Control de cuadre: si no cuadra, no se genera/aplica.
        $debito  = round(array_sum(array_column($movimientos, 'debito')), 2);
        $credito = round(array_sum(array_column($movimientos, 'credito')), 2);
        if (abs($debito - $credito) > 0.5) {
            throw new \RuntimeException(
                'El plano NO cuadra: debito ' . number_format($debito, 2, ',', '.') .
                ' vs credito ' . number_format($credito, 2, ',', '.') . '. No se generó el archivo.');
        }

        return $movimientos;
    }

    /**
     * Arma las lineas del movimiento contable.
     *   Costo normal -> CR cuenta 14 / DB cuenta 61, ambas con el tercero del proveedor.
     *   Provision    -> CR 26050604 (sin tercero) / DB cuenta 61 (tercero SECAR).
     * El centro de costos va SOLO en las lineas de cuenta 6.
     */
    /** Público para poder probar el armado del movimiento (14→61 vs 14→14 de bolsa). */
    public function construirMovimientos($lineas, RepartoFifoTerceros $reparto, int $numeroDoc, string $centroCostos, array $cerradasParciales = []): array
    {
        $porObra = $lineas->groupBy('codigo_proyecto');
        $mov = [];

        foreach ($porObra as $obra => $items) {
            $creditos = [];
            $debitos  = [];

            foreach ($items as $l) {
                $monto = round((float) $l->monto_aplicar, 2);
                $c14   = (string) $l->cuenta_14;
                $c61   = (string) $l->cuenta_61;

                // Costo que viene de una bolsa de área. El crédito de la cuenta 14 va en la OT de la
                // bolsa (origen) y se separa por el TERCERO REAL de cada saldo (empleado/proveedor),
                // no SECAR: así la reversión cruza en el ERP. SECAR solo se consume (FIFO), no se lleva.
                //   - Obra cerrada/parcial: 14 → 61 (débito 61 en la OT destino, con centro).
                //   - Obra abierta:         14 → 14 misma cuenta, reclasificando la UN a la OT destino.
                if (!empty($l->origen_bolsa)) {
                    $esCerrada = isset($cerradasParciales[(string) $obra]);
                    if ($esCerrada && ($c61 === 'SIN HOMOLOGAR' || $c61 === '')) {
                        continue; // sin cuenta 61 no se puede aplicar a la 6
                    }
                    foreach ($reparto->repartir((string) $l->origen_bolsa, $c14, $monto) as $p) {
                        $creditos[] = $this->fila($numeroDoc, $c14, $p['tercero'], (string) $l->origen_bolsa, null, 0, $p['monto']);
                        if ($esCerrada) {
                            $debitos[] = $this->fila($numeroDoc, $c61, $p['tercero'], (string) $obra, $centroCostos, $p['monto'], 0);
                        } else {
                            $debitos[] = $this->fila($numeroDoc, $c14, $p['tercero'], (string) $obra, null, $p['monto'], 0);
                        }
                    }
                    continue;
                }

                if ($c61 === 'SIN HOMOLOGAR' || $c61 === '') {
                    continue;   // no se puede mandar a SIESA sin cuenta destino
                }

                if ($l->es_provision) {
                    $creditos[] = $this->fila($numeroDoc, self::CUENTA_PROVISION, null, (string) $obra, null, 0, $monto);
                    $debitos[]  = $this->fila($numeroDoc, $c61, self::NIT_SECAR, (string) $obra, $centroCostos, $monto, 0);
                    continue;
                }

                foreach ($reparto->repartir((string) $obra, $c14, $monto) as $p) {
                    $creditos[] = $this->fila($numeroDoc, $c14, $p['tercero'], (string) $obra, null, 0, $p['monto']);
                    $debitos[]  = $this->fila($numeroDoc, $c61, $p['tercero'], (string) $obra, $centroCostos, $p['monto'], 0);
                }
            }

            // Mismo orden que el plano que hoy usa contabilidad: primero las 14, luego las 61.
            foreach ($creditos as $f) $mov[] = $f;
            foreach ($debitos  as $f) $mov[] = $f;
        }

        return $mov;
    }

    /**
     * Movimientos de PROVISIONES del período (costo en tránsito, persistentes).
     * Una provisión es un COSTO sin factura: se reconoce el costo en la cuenta 61 (igual que
     * lo distribuido) y la contrapartida queda en la cuenta 26 como provisión por pagar.
     *   - Registrada este mes  → Débito cuenta 61 (con centro de costos) / Crédito cuenta 26.
     *   - Reversada este mes    → Débito cuenta 26 / Crédito cuenta 61 (asiento inverso: se revierte el 26).
     * Las provisiones activas de meses anteriores NO generan movimiento (ya se registraron).
     * La cuenta 61 se obtiene homologando la cuenta 14 provisionada (vigente en el período).
     */
    /**
     * Efecto NETO en la cuenta 61 de las provisiones que SÍ entran al plano del mes/departamento
     * (exactamente el mismo criterio que movimientosProvisiones): registradas este mes suman (DB 61),
     * reversadas este mes restan (CR 61); se excluyen las que no homologan a una 61. Es lo que el
     * encabezado debe sumar para cuadrar con el cierre y con el costo del plano real.
     */
    private function totalProvisionPlano(int $mes, int $anio, string $depto): float
    {
        $prefijos = User::prefijosDeDepartamento($depto);
        $mapa61   = Homologacion::mapaEn(Homologacion::periodo($anio, $mes));
        $total = 0.0;
        foreach (\App\Models\Provision::all() as $p) {
            if (! $this->empiezaPor((string) $p->codigo_proyecto, $prefijos)) continue;
            $monto = round((float) $p->monto, 2);
            if ($monto <= 0.005) continue;
            $h   = $mapa61->get((string) $p->cuenta_14);
            $c61 = $h ? (string) $h->cuenta_61 : '';
            if ($c61 === '' || $c61 === 'SIN HOMOLOGAR') continue; // sin homologar: no entra al plano
            if ((int) $p->mes === $mes && (int) $p->anio === $anio) {
                $total += $monto; // registrada este mes → DB 61 (costo)
            }
            if ($p->estado === 'reversada' && (int) $p->reversada_mes === $mes && (int) $p->reversada_anio === $anio) {
                $total -= $monto; // reversada este mes → CR 61 (revierte el costo)
            }
        }
        return round($total, 2);
    }

    public function movimientosProvisiones(int $mes, int $anio, string $depto, int $numeroDoc): array
    {
        $prefijos     = User::prefijosDeDepartamento($depto);
        $centroCostos = self::CENTRO_COSTOS[$depto] ?? null;   // va SOLO en la línea de cuenta 61
        $mapa61       = Homologacion::mapaEn(Homologacion::periodo($anio, $mes)); // cuenta_14 => homologación
        $mov = [];
        foreach (\App\Models\Provision::all() as $p) {
            if (! $this->empiezaPor((string) $p->codigo_proyecto, $prefijos)) continue;
            $monto = round((float) $p->monto, 2);
            if ($monto <= 0.005) continue;
            $obra = (string) $p->codigo_proyecto;
            $c14  = (string) $p->cuenta_14;
            $c26  = (string) $p->cuenta_26;

            // Cuenta 61 destino del costo (homologada de la 14). Sin homologación no se puede
            // llevar a la cuenta 6: se omite la provisión (igual que una línea SIN HOMOLOGAR).
            $h   = $mapa61->get($c14);
            $c61 = $h ? (string) $h->cuenta_61 : '';
            if ($c61 === '' || $c61 === 'SIN HOMOLOGAR') continue;

            // Registrada este mes: Débito 61 (costo, con centro de costos) / Crédito 26 (provisión).
            if ((int) $p->mes === $mes && (int) $p->anio === $anio) {
                $mov[] = $this->fila($numeroDoc, $c61, self::NIT_SECAR, $obra, $centroCostos, $monto, 0);
                $mov[] = $this->fila($numeroDoc, $c26, null, $obra, null, 0, $monto);
            }
            // Reversada este mes: Débito 26 / Crédito 61 (se revierte el costo y la provisión).
            if ($p->estado === 'reversada' && (int) $p->reversada_mes === $mes && (int) $p->reversada_anio === $anio) {
                $mov[] = $this->fila($numeroDoc, $c26, null, $obra, null, $monto, 0);
                $mov[] = $this->fila($numeroDoc, $c61, self::NIT_SECAR, $obra, $centroCostos, 0, $monto);
            }
        }
        return $mov;
    }

    /**
     * Movimientos 14→14 de las reasignaciones de ítems del período cuyo DESTINO pertenece
     * al departamento (así cada reasignación aparece una sola vez): crédito de la cuenta en
     * la OT origen, débito de la misma cuenta en la OT destino. Público para poder probarlo.
     */
    public function movimientosReasignaciones(int $mes, int $anio, string $depto, int $numeroDoc): array
    {
        $prefijos = User::prefijosDeDepartamento($depto);
        $mov = [];
        foreach (ReasignacionItem::where('mes', $mes)->where('anio', $anio)->get() as $r) {
            if (!$this->empiezaPor((string) $r->codigo_obra_destino, $prefijos)) continue;
            $monto = round((float) $r->costo, 2);
            if ($monto <= 0.005 || $r->cuenta === '' || $r->cuenta === null) continue;
            $mov[] = $this->fila($numeroDoc, (string) $r->cuenta, self::NIT_SECAR, (string) $r->codigo_obra_origen, null, 0, $monto);
            $mov[] = $this->fila($numeroDoc, (string) $r->cuenta, self::NIT_SECAR, (string) $r->codigo_obra_destino, null, $monto, 0);
        }
        return $mov;
    }

    /**
     * Reversos de "reversado de más" solicitados por operaciones en el detalle de la bolsa.
     * Cada línea marcada genera una reclasificación 14→14 ESTE mes:
     *   - DÉBITO de la cuenta 14 en la U.N. de la bolsa (origen del saldo negativo), y
     *   - CRÉDITO según el destino que eligió operaciones:
     *       · "cuenta:XXXX" → otra cuenta 1420 CON saldo de la MISMA U.N. (crédito en esa cuenta), o
     *       · "un:YYYY"     → la MISMA cuenta en OTRA U.N. (crédito en la cuenta origen, U.N. destino).
     * El tercero es el del saldo que se reversa; el monto es la magnitud del reversado de más (se
     * recalcula del detalle, no se confía en un valor del cliente). Se omite la línea sin destino
     * indicado: contabilidad debe conocer la contrapartida antes de generar el plano.
     */
    public function movimientosReversoBolsa(int $mes, int $anio, string $depto, int $numeroDoc): array
    {
        $bolsaUns = UnBolsa::where('activo', true)->where('departamento', $depto)->pluck('codigo')->all();
        if (empty($bolsaUns)) {
            return [];
        }

        $solicitudes = BolsaMonto::where('mes', $mes)->where('anio', $anio)
            ->where('reverso_solicitado', true)->whereIn('un_codigo', $bolsaUns)->get();
        if ($solicitudes->isEmpty()) {
            return [];
        }

        // Monto autoritativo del reversado de más por línea (|saldo| de la línea de alerta del detalle).
        $periodo = Homologacion::periodo($anio, $mes);
        $detalle = app(DistribucionService::class)->detalleBolsaTerceros($bolsaUns, $periodo, $anio, $mes, 'todo');
        $montoPorLlave = [];
        foreach ($detalle as $lineas) {
            foreach ($lineas as $l) {
                if (empty($l['alerta'])) continue;
                $llave = $l['un_codigo'].'|'.$l['cuenta_14'].'|'.$l['tercero_dcto'].'|'.$l['documento'];
                $montoPorLlave[$llave] = abs(round((float) $l['saldo'], 2));
            }
        }

        $mov = [];
        foreach ($solicitudes as $s) {
            $destino = trim((string) $s->reverso_destino);
            if ($destino === '') continue; // sin destino no se puede postar el reverso

            // Cuenta y U.N. del CRÉDITO (contrapartida), según el destino elegido.
            if (str_starts_with($destino, 'cuenta:')) {
                $cuentaCr = trim(substr($destino, 7));      // otra cuenta 1420 de la MISMA U.N.
                $unCr     = (string) $s->un_codigo;
            } elseif (str_starts_with($destino, 'un:')) {
                $cuentaCr = (string) $s->cuenta_14;         // misma cuenta, OTRA U.N.
                $unCr     = trim(substr($destino, 3));
            } else {
                continue;
            }
            if ($cuentaCr === '' || $unCr === '') continue;

            $llave = $s->un_codigo.'|'.$s->cuenta_14.'|'.$s->tercero.'|'.$s->documento;
            $monto = $montoPorLlave[$llave] ?? 0.0;
            if ($monto <= 0.005) continue; // ya no hay reversado de más que reversar
            $tercero = ($s->tercero !== '' && $s->tercero !== null) ? (string) $s->tercero : self::NIT_SECAR;

            // DÉBITO cuenta 14 en la U.N. de la bolsa (origen) / CRÉDITO en la cuenta+U.N. destino.
            $mov[] = $this->fila($numeroDoc, (string) $s->cuenta_14, $tercero, (string) $s->un_codigo, null, $monto, 0);
            $mov[] = $this->fila($numeroDoc, $cuentaCr, $tercero, $unCr, null, 0, $monto);
        }
        return $mov;
    }

    private function empiezaPor(string $cod, array $prefijos): bool
    {
        $c = strtoupper($cod);
        foreach ($prefijos as $p) {
            if (str_starts_with($c, strtoupper($p))) return true;
        }
        return false;
    }

    private function fila(int $numeroDoc, string $cuenta, ?string $tercero, string $obra, ?string $centroCostos, float $debito, float $credito): array
    {
        return [
            'tipo_doc'       => self::TIPO_DOC,
            'numero_doc'     => $numeroDoc,
            'cuenta'         => $cuenta,
            'tercero'        => $tercero,
            'unidad'         => $obra,
            'centro_costos'  => $centroCostos,
            'flujo'          => null,
            'debito'         => round($debito, 2),
            'credito'        => round($credito, 2),
            'base_gravable'  => 0,
            'tipo_doc_banco' => null,
            'num_doc_banco'  => null,
        ];
    }

    /** Construye el xlsx de 4 hojas que espera SIESA (formato compartido con la reversión). */
    private function generarExcel(array $movimientos, int $numeroDoc, string $fecha, string $observacion): string
    {
        return $this->generarPlanoSiesa($movimientos, self::TIPO_DOC, self::NIT_SECAR, $numeroDoc, $fecha, $observacion);
    }

    private function ultimoDiaDelMes(int $anio, int $mes): string
    {
        $dias = (int) date('t', mktime(0, 0, 0, $mes, 1, $anio));
        return sprintf('%04d%02d%02d', $anio, $mes, $dias);
    }

    public function habilitar(Distribucion $distribucion)
    {
        abort_unless(auth()->user()->puedeEditarModulo('contabilidad'), 403,
            'No tienes permiso para editar en Contabilidad.');

        $distribucion->edicion_habilitada = !$distribucion->edicion_habilitada;
        $distribucion->save();

        \App\Models\DistribucionVersion::create([
            'distribucion_id' => $distribucion->id,
            'evento'          => $distribucion->edicion_habilitada ? 'reabierto' : 'bloqueado',
            'user_id'         => auth()->id(),
            'user_nombre'     => auth()->user()?->name,
            'snapshot'        => null,
        ]);

        $msg = $distribucion->edicion_habilitada
            ? "Version {$distribucion->version} habilitada: operaciones ya puede editarla."
            : "Version {$distribucion->version} bloqueada de nuevo.";
        return back()->with('success', $msg);
    }
}