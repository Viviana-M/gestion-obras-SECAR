<?php

namespace App\Services;

use App\Models\ManoObraDirecta;
use App\Models\RegistroFinanciero;
use Illuminate\Support\Facades\DB;

/**
 * Reconciliación del tercero SECAR en las bolsas de mano de obra (cuenta 1420 de apoyo).
 *
 * PROBLEMA: durante meses el reverso de la mano de obra se cargó con tercero SECAR (NIT de la
 * empresa) en lugar del tercero real de cada persona/fondo. Como el cruce FIFO de la bolsa es por
 * (U.N., cuenta, TERCERO), el crédito de SECAR nunca cruza el cargo de la persona: el cargo queda
 * pendiente (y se distribuye como "otros costos") mientras el crédito de SECAR flota aparte.
 *
 * SOLUCIÓN: re-atribuir el crédito de SECAR al tercero real, cruzando de la más ANTIGUA a la más
 * nueva (FIFO por fecha del documento), DEJANDO PENDIENTE el mes en curso (corte), y RESPETANDO
 * los terceros que ya quedaron cruzados con su propio tercero (neto ya en cero). Cada ajuste es una
 * partida net-cero en la misma (U.N., cuenta): DÉBITO a SECAR (baja su crédito) y CRÉDITO al tercero
 * real (cruza su cargo). Así el neto de la bolsa NO cambia (conservación), pero la atribución por
 * tercero queda correcta y la distribución deja de arrastrar esa mano de obra.
 *
 * Es de una sola corrida (histórico). De aquí en adelante el cierre ya trae el reverso con el
 * tercero real, así que no se vuelve a acumular.
 */
class ReconciliacionSecarService
{
    public const SECAR_NIT = '890319324';

    /** Marca en la descripción para identificar/limpiar los asientos de reconciliación (idempotencia). */
    public const MARCA = 'RECONCILIACION SECAR';

    /** Normaliza cédula/NIT: solo alfanuméricos en minúscula. */
    private function normNit(?string $s): string
    {
        return preg_replace('/[^a-z0-9]/', '', mb_strtolower(trim((string) $s)));
    }

    /** Normaliza nombre: sin acentos ni puntuación, palabras ordenadas (el orden no importa). */
    private function normNombre(?string $s): string
    {
        $s = mb_strtolower(trim((string) $s));
        $s = strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n', 'ü' => 'u']);
        $s = preg_replace('/[^a-z0-9 ]+/', ' ', $s);
        $t = array_values(array_filter(explode(' ', $s), fn ($x) => $x !== ''));
        sort($t);
        return implode(' ', $t);
    }

    /**
     * Personas de MO de APOYO (maestro ManoObraDirecta activo). Se cruzan PRIMERO (prioridad) para
     * que siempre queden en cero y NO aparezcan en otros costos, aunque el crédito de SECAR de esa
     * (U.N., cuenta) no alcance para todos: el faltante cae en los demás (que igual se distribuyen).
     *
     * @return array{0: array<string,bool>, 1: array<string,bool>} [porCedula, porNombre]
     */
    private function setApoyo(): array
    {
        $porCed = []; $porNom = [];
        foreach (ManoObraDirecta::where('activo', true)->get(['cedula', 'nombre']) as $p) {
            $c = $this->normNit($p->cedula); if ($c !== '') $porCed[$c] = true;
            $n = $this->normNombre($p->nombre); if ($n !== '') $porNom[$n] = true;
        }
        return [$porCed, $porNom];
    }

    /**
     * Calcula el PLAN de reconciliación (sin escribir nada).
     *
     * @param  array<int,string>  $bolsas   U.N. de bolsa a reconciliar (p. ej. MTO00099, INS00099)
     * @param  array<int,string>  $cuentas  cuentas 1420 de MO a reconciliar
     * @return array{ajustes: array<int,array>, resumen: array<string,mixed>, porCuenta: array<int,array>}
     *   ajustes: cada entrada {un, cuenta, tercero, razon_social, monto, fecha_docto_cargo} = cuánto
     *            crédito de SECAR se re-atribuye a ese tercero (crea 2 patas net-cero al aplicar).
     */
    public function planificar(int $corteAnio, int $corteMes, array $bolsas, array $cuentas): array
    {
        $secarN = $this->normNit(self::SECAR_NIT);
        $cortePeriodo = $corteAnio * 100 + $corteMes;
        [$apoyoCed, $apoyoNom] = $this->setApoyo();
        $esApoyo = fn ($doc, $nom) => isset($apoyoCed[$this->normNit($doc)]) || isset($apoyoNom[$this->normNombre($nom)]);

        // Todas las líneas de MO en las bolsas, hasta el corte (acumulado). Se ordenan por fecha del
        // documento para el FIFO (más antiguo primero).
        $filas = RegistroFinanciero::query()
            ->where('cuenta_mayor', 'Costos por aplicar')
            ->whereIn('cuenta_contable', $cuentas)
            ->whereIn('codigo_proyecto', $bolsas)
            ->where(function ($q) use ($corteAnio, $corteMes) {
                $q->where('anio', '<', $corteAnio)
                  ->orWhere(fn ($s) => $s->where('anio', $corteAnio)->where('mes', '<=', $corteMes));
            })
            ->get(['codigo_proyecto', 'cuenta_contable', 'tercero_dcto', 'razon_social',
                   'fecha_docto', 'anio', 'mes', 'estado_er']);

        // Agrupar por (UN, cuenta). Dentro, separar SECAR de los terceros reales y, por tercero,
        // el neto PRE-corte (cruzable) del neto del mes en curso (que queda pendiente).
        $grupos = []; // [un|cuenta] => ['un','cuenta','secar'=>float, 'terceros'=>[tKey=>{...}]]
        foreach ($filas as $r) {
            $k = $r->codigo_proyecto.'|'.$r->cuenta_contable;
            if (! isset($grupos[$k])) {
                $grupos[$k] = ['un' => (string) $r->codigo_proyecto, 'cuenta' => (string) $r->cuenta_contable,
                               'secar' => 0.0, 'terceros' => []];
            }
            $er = (float) $r->estado_er;
            $periodo = ((int) $r->anio) * 100 + (int) $r->mes;
            $esCurso = $periodo >= $cortePeriodo;

            if ($this->normNit($r->tercero_dcto) === $secarN) {
                $grupos[$k]['secar'] += $er; // crédito de SECAR (positivo) a redistribuir
                continue;
            }
            $tKey = $this->normNit($r->tercero_dcto).'|'.mb_strtolower(trim((string) $r->razon_social));
            if (! isset($grupos[$k]['terceros'][$tKey])) {
                $grupos[$k]['terceros'][$tKey] = [
                    'tercero' => trim((string) $r->tercero_dcto), 'razon' => trim((string) $r->razon_social),
                    'netoPre' => 0.0, 'netoCurso' => 0.0, 'fechaMin' => null, 'tienePre' => false,
                ];
            }
            if ($esCurso) {
                $grupos[$k]['terceros'][$tKey]['netoCurso'] += $er;
            } else {
                $grupos[$k]['terceros'][$tKey]['netoPre'] += $er;
                $grupos[$k]['terceros'][$tKey]['tienePre'] = true;
            }
            // fecha del cargo más antiguo (estado_er < 0 = cargo) para el FIFO
            if ($er < 0) {
                $fx = (string) ($r->fecha_docto ?? '');
                if ($fx !== '' && ($grupos[$k]['terceros'][$tKey]['fechaMin'] === null
                                   || $fx < $grupos[$k]['terceros'][$tKey]['fechaMin'])) {
                    $grupos[$k]['terceros'][$tKey]['fechaMin'] = $fx;
                }
            }
        }

        $ajustes = [];
        $porCuenta = [];
        $tSecar = 0; $tCruza = 0; $tSobra = 0; $tPendPre = 0; $tCurso = 0; $tYaCruz = 0;
        $tApoyoTot = 0; $tApoyoCruza = 0;
        foreach ($grupos as $g) {
            $secar = round($g['secar'], 2);
            // Pendientes pre-corte: terceros con netoPre < 0 (cargo no cruzado por su propio reverso).
            // Rule 3: netoPre ~ 0 => ya cruzado con su tercero, se respeta (no entra).
            $pendientes = [];
            $cursoPend = 0.0;
            foreach ($g['terceros'] as $t) {
                if ($t['netoCurso'] < -0.005) $cursoPend += -$t['netoCurso']; // mes en curso: queda pendiente
                if ($t['netoPre'] < -0.005) {
                    $pendientes[] = ['tercero' => $t['tercero'], 'razon' => $t['razon'],
                                     'monto' => round(-$t['netoPre'], 2), 'fecha' => $t['fechaMin'] ?? '99999999',
                                     'apoyo' => $esApoyo($t['tercero'], $t['razon'])];
                } elseif ($t['tienePre'] && abs($t['netoPre']) <= 0.005) {
                    $tYaCruz++; // tuvo cargos pre-corte ya cruzados con su propio tercero (rule 3)
                }
            }
            // PRIORIDAD: los de apoyo primero (para que siempre queden en cero); dentro de cada grupo,
            // FIFO más antiguo primero (por fecha del cargo).
            usort($pendientes, function ($a, $b) {
                if ($a['apoyo'] !== $b['apoyo']) return $a['apoyo'] ? -1 : 1; // apoyo antes que no-apoyo
                return strcmp((string) $a['fecha'], (string) $b['fecha']);
            });

            // SECAR solo tiene crédito para redistribuir si su neto es positivo.
            $rem = max(0.0, $secar);
            $cruza = 0.0; $apoyoTot = 0.0; $apoyoCruza = 0.0;
            foreach ($pendientes as $p) {
                if ($p['apoyo']) $apoyoTot = round($apoyoTot + $p['monto'], 2);
                if ($rem <= 0.005) continue;
                $use = round(min($rem, $p['monto']), 2);
                if ($use <= 0.005) continue;
                $ajustes[] = ['un' => $g['un'], 'cuenta' => $g['cuenta'], 'tercero' => $p['tercero'],
                              'razon' => $p['razon'], 'monto' => $use, 'fecha' => $p['fecha']];
                $rem = round($rem - $use, 2);
                $cruza = round($cruza + $use, 2);
                if ($p['apoyo']) $apoyoCruza = round($apoyoCruza + $use, 2);
            }
            $tApoyoTot += $apoyoTot; $tApoyoCruza += $apoyoCruza;
            $pendPre = round(array_sum(array_column($pendientes, 'monto')) - $cruza, 2);
            $porCuenta[] = ['un' => $g['un'], 'cuenta' => $g['cuenta'], 'secar' => $secar,
                            'cruza' => $cruza, 'sobra' => round(max(0.0, $secar) - $cruza, 2),
                            'pend_pre' => $pendPre, 'curso' => round($cursoPend, 2)];
            $tSecar += $secar; $tCruza += $cruza; $tSobra += round(max(0.0, $secar) - $cruza, 2);
            $tPendPre += $pendPre; $tCurso += round($cursoPend, 2);
        }

        return [
            'ajustes'   => $ajustes,
            'porCuenta' => $porCuenta,
            'resumen'   => [
                'secar_credito'   => round($tSecar, 2),
                'cruza'           => round($tCruza, 2),
                'secar_sobra'     => round($tSobra, 2),
                'backlog_pre_queda' => round($tPendPre, 2),
                'mes_curso_pend'  => round($tCurso, 2),
                'ya_cruzados'     => $tYaCruz,
                'apoyo_cruza'     => round($tApoyoCruza, 2),
                'apoyo_queda'     => round($tApoyoTot - $tApoyoCruza, 2), // debe ser ~0 (apoyo cruza primero)
                'n_ajustes'       => count($ajustes),
            ],
        ];
    }

    /**
     * APLICA el plan: por cada ajuste crea la partida net-cero en la MISMA (U.N., cuenta):
     *   · DÉBITO a la 1420 con tercero SECAR  → estado_er = −monto (baja el crédito flotante de SECAR)
     *   · CRÉDITO a la 1420 con el tercero real → estado_er = +monto (cruza el cargo de la persona)
     * El neto de cada (U.N., cuenta) NO cambia (cada ajuste suma 0). Idempotente: borra primero sus
     * propios asientos del período (marca MARCA). Devuelve el número de filas insertadas.
     *
     * @param  array<int,array>  $ajustes  salida de planificar()['ajustes']
     */
    public function aplicar(array $ajustes, int $corteAnio, int $corteMes): int
    {
        $periodo = sprintf('%04d%02d', $corteAnio, $corteMes);
        return DB::transaction(function () use ($ajustes, $corteAnio, $corteMes, $periodo) {
            // Idempotencia: limpiar una corrida previa de reconciliación del mismo período.
            RegistroFinanciero::where('origen', 'manual')
                ->where('descripcion', 'like', self::MARCA.'%')
                ->where('anio', $corteAnio)->where('mes', $corteMes)->delete();

            $n = 0;
            foreach ($ajustes as $a) {
                $monto = round((float) $a['monto'], 2);
                if ($monto <= 0.005) continue;
                // Pata 1: DÉBITO a SECAR (baja su crédito). estado_er de una 1420 = crédito − débito.
                RegistroFinanciero::create($this->fila1420($a['un'], $a['cuenta'], self::SECAR_NIT, 'SECAR',
                    $monto, 0.0, $corteAnio, $corteMes, $periodo, 'DB SECAR'));
                // Pata 2: CRÉDITO al tercero real (cruza su cargo).
                RegistroFinanciero::create($this->fila1420($a['un'], $a['cuenta'], (string) $a['tercero'], (string) $a['razon'],
                    0.0, $monto, $corteAnio, $corteMes, $periodo, 'CR tercero'));
                $n += 2;
            }
            return $n;
        });
    }

    /** Construye una fila de registro_financieros para la 1420 (signo_contable = −1). */
    private function fila1420(string $un, string $cuenta, string $tercero, string $razon,
                             float $debito, float $credito, int $anio, int $mes, string $periodo, string $pata): array
    {
        $movto = round($debito - $credito, 2);
        return [
            'codigo_proyecto' => $un,
            'cuenta_contable' => $cuenta,
            'descripcion'     => self::MARCA.' '.$pata,
            'tercero_dcto'    => $tercero,
            'razon_social'    => $razon,
            'valor_debito'    => round($debito, 2),
            'valor_credito'   => round($credito, 2),
            'movto_libro1'    => $movto,
            'cuenta_mayor'    => 'Costos por aplicar',
            'signo_contable'  => -1,                     // las 1420 entran con signo −1 (igual que BIABLE)
            'estado_er'       => round(-1 * $movto, 2),  // crédito − débito
            'mes'             => $mes,
            'anio'            => $anio,
            'periodo'         => $periodo,
            'origen'          => 'manual',
        ];
    }
}
