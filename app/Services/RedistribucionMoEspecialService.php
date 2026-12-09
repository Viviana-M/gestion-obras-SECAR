<?php

namespace App\Services;

use App\Models\AutoliquidacionAporte;
use App\Models\Homologacion;
use App\Models\ManoObraDirecta;

use App\Models\MontoDistribuirMoEspecial;
use App\Models\RedistribucionMoEspecial;
use App\Models\RegistroFinanciero;
use App\Models\UnBolsa;
use Illuminate\Support\Facades\Schema;

/**
 * Grupo B: mano de obra de personal especial que se REDISTRIBUYE por porcentaje entre las
 * bolsas de área (no por proyecto). Calcula el costo total por persona (MO directa de las
 * bolsas por tercero + seguridad social cruzada de la autoliquidación por cédula), lo retira
 * de las bolsas y lo reparte por los porcentajes del período. Todo por período (mes/año).
 */
class RedistribucionMoEspecialService
{
    /**
     * Cuentas 14 que son mano de obra. Es una lista fija y taxativa: SOLO estas cuentas
     * cuentan como mano de obra del personal de apoyo administrativo y operativo.
     */
    public const CUENTAS_MO = [
        '14200506', '14200527', '14200545', '14200570', '14200572', '14200568',
        '14200569', '14200530', '14200533', '14200536', '14200539',
    ];

    /** Cuentas 14 que son mano de obra (lista fija). */
    public function cuentasMO(int $mes, int $anio): array
    {
        return self::CUENTAS_MO;
    }

    /**
     * Costo por persona del Grupo B en el período, con sus "fuentes" (buckets) por UN y cuenta:
     *   - directo: líneas de MO (cuenta 14) de las bolsas cuyo tercero = la cédula.
     *   - ss:      aportes (aporte_empresa) de la autoliquidación cruzados por cédula del empleado.
     *
     * @return array<string, array{cedula:string,nombre:string,directo:float,ss:float,total:float,buckets:array}>
     */
    public function costoPorPersona(int $mes, int $anio, $maestro = null, bool $porFecha = false): array
    {
        // Por defecto, el personal de apoyo (ManoObraDirecta). Se puede pasar otro maestro con
        // el mismo contrato (cédula + nombre), p. ej. Terceros de mano de obra (mano de obra directa).
        $maestro = $maestro ?? ManoObraDirecta::where('activo', true)->get();
        if ($maestro->isEmpty()) {
            return [];
        }
        $nombreMae = $maestro->pluck('nombre', 'cedula');

        // Índices para cruzar el tercero. Se cruza por CÉDULA (tercero_dcto/empleado); si el
        // financiero no trae la cédula (viene el NOMBRE en la razón social, como en producción),
        // se cae al cruce por NOMBRE normalizado (sin acentos ni orden de palabras, para que
        // "VALENCIA VILLABONA ARLEY" == "Arley Valencia Villabona").
        [$porCed, $porNom] = $this->indicesMaestro($maestro);
        if (empty($porCed) && empty($porNom)) {
            return [];
        }

        $cuentasMO = $this->cuentasMO($mes, $anio);
        $bolsas    = UnBolsa::codigos(); // UN de las bolsas de apoyo (p. ej. MTO00099, INS00099)

        $out = [];
        foreach ($nombreMae as $ced => $nom) {
            $out[$ced] = ['cedula' => (string) $ced, 'nombre' => $nom, 'doc' => '',
                'directo' => 0.0, 'ss' => 0.0, 'total' => 0.0, 'buckets' => []];
        }
        $salarioUn = []; // [$ced][$un] => salario, para repartir la SS a las mismas UN del salario

        // 1) MO DIRECTA (SALARIO): líneas de MO (cuenta 14) del cierre, SOLO en las UN de las bolsas
        //    de apoyo, cuyo tercero (el empleado) esté en Mano de Obra Directa. Se reclasifica 14→61
        //    conservando la UN de cada línea.
        $directo = collect();
        if (! empty($cuentasMO) && ! empty($bolsas)) {
            $directo = RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
                ->whereIn('cuenta_contable', $cuentasMO)
                ->whereIn('codigo_proyecto', $bolsas)
                // Por FECHA del documento (lo que ve el usuario en la bolsa) o por período grabado (mes/año).
                // En modo FECHA: la fecha del documento cae en el mes; y si la línea no trae fecha, se cae al
                // período grabado (así no se pierde nada por falta de fecha).
                ->when($porFecha,
                    fn ($q) => $q->where(function ($w) use ($anio, $mes) {
                        $w->where(function ($x) use ($anio, $mes) {
                            $x->whereYear('fecha_docto', $anio)->whereMonth('fecha_docto', $mes);
                        })->orWhere(function ($x) use ($anio, $mes) {
                            $x->whereNull('fecha_docto')->where('mes', $mes)->where('anio', $anio);
                        });
                    }),
                    fn ($q) => $q->where('mes', $mes)->where('anio', $anio))
                ->selectRaw('codigo_proyecto as un, cuenta_contable as cuenta, tercero_dcto, razon_social, SUM(estado_er) as saldo')
                ->groupBy('codigo_proyecto', 'cuenta_contable', 'tercero_dcto', 'razon_social')
                ->get();
        }

        foreach ($directo as $r) {
            $m = (float) $r->saldo < 0 ? abs((float) $r->saldo) : 0.0; // el costo por repartir va negativo
            if ($m <= 0.005) continue;

            $ced = $this->cruzar($r->tercero_dcto, $r->razon_social, $porCed, $porNom);
            if ($ced === null || ! isset($out[$ced])) continue; // solo el salario de nuestras personas

            $terceroErp = trim((string) $r->tercero_dcto) ?: trim((string) $r->razon_social);
            $out[$ced]['directo'] += $m;
            $out[$ced]['total']   += $m;
            if ($out[$ced]['doc'] === '' && trim((string) $r->tercero_dcto) !== '') {
                $out[$ced]['doc'] = trim((string) $r->tercero_dcto);
            }
            $out[$ced]['buckets'][] = ['un' => (string) $r->un, 'cuenta' => (string) $r->cuenta, 'monto' => $m, 'tipo' => 'directo', 'tercero' => $terceroErp];
            $salarioUn[$ced][(string) $r->un] = ($salarioUn[$ced][(string) $r->un] ?? 0) + $m;
        }

        // 2) SEGURIDAD SOCIAL: el valor se toma DIRECTO de la autoliquidación (aporte empresa por
        //    empleado, fondo y cuenta 14), con el fondo/EPS como tercero. Se reparte a la(s) UN
        //    donde la persona tiene salario (proporcional si tiene en varias). Si la persona no
        //    tiene salario en las bolsas, no se puede ubicar la UN y se omite.
        $aportes = AutoliquidacionAporte::where('mes', $mes)->where('anio', $anio)
            ->selectRaw('empleado, empleado_nombre, cedula as fondo_nit, razon_social as fondo_nom, id_cuenta, SUM(aporte_empresa) as monto')
            ->groupBy('empleado', 'empleado_nombre', 'cedula', 'razon_social', 'id_cuenta')
            ->havingRaw('SUM(aporte_empresa) > 0.005')
            ->get();

        foreach ($aportes as $a) {
            $ced = $this->cruzar($a->empleado, $a->empleado_nombre, $porCed, $porNom);
            if ($ced === null || ! isset($out[$ced])) continue;

            $salUn = $salarioUn[$ced] ?? [];
            $totalSal = array_sum($salUn);
            if ($totalSal <= 0.005) continue; // sin salario en las bolsas: no hay UN donde ubicar la SS

            $aporte = (float) $a->monto;
            $fondoTercero = trim((string) $a->fondo_nit) ?: trim((string) $a->fondo_nom);
            $cuenta = trim((string) $a->id_cuenta) ?: '14';

            foreach ($salUn as $un => $sal) {
                $porcion = $aporte * ($sal / $totalSal);
                if ($porcion <= 0.005) continue;
                $out[$ced]['ss']    += $porcion;
                $out[$ced]['total'] += $porcion;
                $out[$ced]['buckets'][] = ['un' => (string) $un, 'cuenta' => $cuenta, 'monto' => $porcion, 'tipo' => 'ss', 'tercero' => $fondoTercero,
                    'tercero_nit' => trim((string) $a->fondo_nit), 'tercero_nom' => trim((string) $a->fondo_nom)];
            }
        }

        return $out;
    }

    /**
     * Fondos de la autoliquidación del período (mes exacto): total de aporte_empresa por fondo,
     * aporte por persona registrada dentro del fondo, e índices para cruzar el fondo con las
     * líneas de la cuenta 14 (por NIT o por nombre).
     *
     * @return array{total:array<string,float>,persons:array<string,array<string,float>>,byNit:array<string,string>,byNom:array<string,string>,nombre:array<string,string>}
     */
    private function fondosAutoliquidacion(int $mes, int $anio, array $porCed, array $porNom): array
    {
        $rows = AutoliquidacionAporte::where('mes', $mes)->where('anio', $anio)
            ->selectRaw('cedula as fondo_nit, razon_social as fondo_nom, empleado, empleado_nombre, SUM(aporte_empresa) as monto')
            ->groupBy('cedula', 'razon_social', 'empleado', 'empleado_nombre')
            ->havingRaw('SUM(aporte_empresa) > 0.005')
            ->get();

        $total = []; $persons = []; $byNit = []; $byNom = []; $nombre = [];
        foreach ($rows as $r) {
            $nit = $this->normCedula($r->fondo_nit);
            $nom = $this->normNombre($r->fondo_nom);
            $fk = $nit !== '' ? $nit : $nom; // clave canónica del fondo
            if ($fk === '') continue;
            $ap = (float) $r->monto;
            $total[$fk] = ($total[$fk] ?? 0) + $ap;
            $nombre[$fk] = $nombre[$fk] ?? (trim((string) $r->fondo_nom) ?: (string) $r->fondo_nit);
            if ($nit !== '') $byNit[$nit] = $fk;
            if ($nom !== '') $byNom[$nom] = $fk;
            $ced = $this->cruzar($r->empleado, $r->empleado_nombre, $porCed, $porNom);
            if ($ced !== null) {
                $persons[$fk][$ced] = ($persons[$fk][$ced] ?? 0) + $ap;
            }
        }
        return compact('total', 'persons', 'byNit', 'byNom', 'nombre');
    }

    /**
     * Validación: por fondo, compara la suma de la autoliquidación (aporte_empresa) contra el
     * monto de la cuenta 14 de ese fondo. Devuelve solo los que NO cuadran, para revisar.
     *
     * @return array<int, array{fondo:string,autoliq:float,cuenta14:float,diferencia:float}>
     */
    public function descuadresFondos(int $mes, int $anio): array
    {
        $maestro = ManoObraDirecta::where('activo', true)->get();
        [$porCed, $porNom] = $this->indicesMaestro($maestro);
        $fondos = $this->fondosAutoliquidacion($mes, $anio, $porCed, $porNom);
        if (empty($fondos['total'])) {
            return [];
        }

        $unBolsa   = UnBolsa::codigos();
        $cuentasMO = $this->cuentasMO($mes, $anio);
        $cuenta14 = [];
        if (! empty($cuentasMO) && ! empty($unBolsa)) {
            $rows = RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
                ->whereIn('codigo_proyecto', $unBolsa)->whereIn('cuenta_contable', $cuentasMO)
                ->where('mes', $mes)->where('anio', $anio)
                ->selectRaw('tercero_dcto, razon_social, SUM(estado_er) as saldo')
                ->groupBy('tercero_dcto', 'razon_social')->get();
            foreach ($rows as $r) {
                $fk = $fondos['byNit'][$this->normCedula($r->tercero_dcto)]
                    ?? $fondos['byNom'][$this->normNombre($r->razon_social)] ?? null;
                if ($fk === null) continue;
                $m = (float) $r->saldo < 0 ? abs((float) $r->saldo) : 0.0;
                $cuenta14[$fk] = ($cuenta14[$fk] ?? 0) + $m;
            }
        }

        $out = [];
        foreach ($fondos['total'] as $fk => $ap) {
            $c14 = (float) ($cuenta14[$fk] ?? 0);
            $dif = round($c14 - $ap, 2);
            if (abs($dif) < 0.5) continue;
            $out[] = ['fondo' => $fondos['nombre'][$fk] ?? $fk, 'autoliq' => round($ap, 2), 'cuenta14' => round($c14, 2), 'diferencia' => $dif];
        }
        usort($out, fn ($a, $b) => abs($b['diferencia']) <=> abs($a['diferencia']));
        return $out;
    }

    /** Índices del maestro: [normCedula => cedula] y [normNombre => cedula] para cruzar terceros. */
    private function indicesMaestro($maestro): array
    {
        $porCed = [];
        $porNom = [];
        foreach ($maestro as $p) {
            $c = $this->normCedula($p->cedula);
            if ($c !== '') $porCed[$c] = (string) $p->cedula;
            $n = $this->normNombre($p->nombre);
            if ($n !== '') $porNom[$n] = (string) $p->cedula;
        }
        return [$porCed, $porNom];
    }

    /**
     * Cruza un tercero (documento + nombre) contra el maestro: primero por cédula y, si no
     * cruza, por nombre normalizado (sin acentos ni orden de palabras). En este financiero el
     * tercero suele venir solo con el NOMBRE en la razón social, por eso el nombre debe cruzar
     * aunque la línea traiga algún documento distinto (p. ej. un auxiliar de cuenta).
     */
    private function cruzar(?string $doc, ?string $nombre, array $porCed, array $porNom): ?string
    {
        $c = $this->normCedula($doc);
        if ($c !== '' && isset($porCed[$c])) return $porCed[$c];
        $n = $this->normNombre($nombre);
        if ($n !== '' && isset($porNom[$n])) return $porNom[$n];
        return null;
    }

    /**
     * Valida el cruce de la PILA (autoliquidación) del período contra el maestro «Mano de obra de apoyo»:
     * de los empleados que trae la planilla, cuántos cruzan (por cédula o nombre) y cuántos no, con su
     * aporte de empresa. Sirve para confirmar que la seguridad social de la PILA se va a atribuir bien.
     *
     * @return array{maestro:int,total:int,cruzan:int,cruzan_monto:float,no_cruzan:int,no_cruzan_monto:float,ejemplos_no:array,ejemplos_si:array}
     */
    public function validarCrucePila(int $mes, int $anio): array
    {
        $maestro = ManoObraDirecta::where('activo', true)->get();
        [$porCed, $porNom] = $this->indicesMaestro($maestro);

        $rows = AutoliquidacionAporte::where('mes', $mes)->where('anio', $anio)
            ->selectRaw('empleado, empleado_nombre, SUM(aporte_empresa) as monto')
            ->groupBy('empleado', 'empleado_nombre')
            ->havingRaw('SUM(aporte_empresa) > 0.005')
            ->get();

        $d = [
            'maestro' => $maestro->count(), 'total' => $rows->count(),
            'cruzan' => 0, 'cruzan_monto' => 0.0, 'no_cruzan' => 0, 'no_cruzan_monto' => 0.0,
            'ejemplos_no' => [], 'ejemplos_si' => [],
        ];
        foreach ($rows as $r) {
            $monto = (float) $r->monto;
            $nom = trim((string) $r->empleado_nombre) ?: trim((string) $r->empleado);
            if ($this->cruzar($r->empleado, $r->empleado_nombre, $porCed, $porNom) !== null) {
                $d['cruzan']++; $d['cruzan_monto'] += $monto;
                if (count($d['ejemplos_si']) < 6) $d['ejemplos_si'][] = $nom;
            } else {
                $d['no_cruzan']++; $d['no_cruzan_monto'] += $monto;
                if (count($d['ejemplos_no']) < 10) $d['ejemplos_no'][] = $nom;
            }
        }
        return $d;
    }

    /**
     * Parafiscales / seguridad social por persona y CONCEPTO PILA (aporte_empresa de la
     * autoliquidación), para desglosar la mano de obra del personal (Pensión, Caja, ARL, Salud…).
     * El empleado se cruza contra el maestro por cédula o nombre.
     *
     * @return array<string, array<string, float>>  [cédula => [concepto_pila => aporte_empresa]]
     */
    public function parafiscalesPorPersonaConcepto(int $mes, int $anio, $maestro = null): array
    {
        $maestro = $maestro ?? ManoObraDirecta::where('activo', true)->get();
        if ($maestro->isEmpty()) {
            return [];
        }
        [$porCed, $porNom] = $this->indicesMaestro($maestro);
        if (empty($porCed) && empty($porNom)) {
            return [];
        }

        $rows = AutoliquidacionAporte::where('mes', $mes)->where('anio', $anio)
            ->selectRaw('empleado, empleado_nombre, concepto_pila, SUM(aporte_empresa) as monto')
            ->groupBy('empleado', 'empleado_nombre', 'concepto_pila')
            ->havingRaw('SUM(aporte_empresa) > 0.005')
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $ced = $this->cruzar($r->empleado, $r->empleado_nombre, $porCed, $porNom);
            if ($ced === null) {
                continue;
            }
            $concepto = trim((string) $r->concepto_pila) ?: 'Otros aportes';
            $out[$ced][$concepto] = ($out[$ced][$concepto] ?? 0) + (float) $r->monto;
        }
        return $out;
    }

    /**
     * Terceros con MO en bolsas (para elegirlos al registrar y evitar diferencias de digitación):
     * documento, nombre y monto total. Excluye los que ya están cruzando con el maestro.
     *
     * @return array<int, array{doc:string,nombre:string,monto:float}>
     */
    public function tercerosDisponibles(int $mes, int $anio): array
    {
        return $this->tercerosSinCruzar($mes, $anio);
    }

    /** Normaliza una cédula/NIT: solo alfanuméricos, en minúsculas (quita puntos, espacios y guiones). */
    private function normCedula(?string $s): string
    {
        return preg_replace('/[^a-z0-9]/', '', mb_strtolower(trim((string) $s)));
    }

    /** Normaliza un nombre: sin acentos, sin puntuación y con las palabras ordenadas (el orden no importa). */
    private function normNombre(?string $s): string
    {
        $s = mb_strtolower(trim((string) $s));
        $s = strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n', 'ü' => 'u']);
        $s = preg_replace('/[^a-z0-9 ]+/', ' ', $s);
        $toks = array_values(array_filter(explode(' ', $s), fn ($t) => $t !== ''));
        sort($toks);
        return implode(' ', $toks);
    }

    /** Porcentajes GUARDADOS del período (sin herencia): [cedula => [un_codigo => porcentaje]]. */
    public function porcentajesGuardados(int $mes, int $anio): array
    {
        $out = [];
        foreach (RedistribucionMoEspecial::where('mes', $mes)->where('anio', $anio)->get() as $r) {
            $out[$r->cedula][$r->un_codigo] = (float) $r->porcentaje;
        }
        return $out;
    }

    /**
     * Porcentajes EFECTIVOS del período: los guardados y, para las personas que aún no tienen
     * % en el período, los HEREDADOS del período anterior más reciente que sí los tenga. No se
     * persisten: quedan heredados hasta que Contabilidad los guarde. Una persona nueva (sin
     * historial) queda sin %.
     *
     * @return array{pct: array<string,array<string,float>>, heredados: array<string,bool>}
     */
    public function porcentajesEfectivos(int $mes, int $anio): array
    {
        $pct = $this->porcentajesGuardados($mes, $anio);
        $heredados = [];

        $maestro = ManoObraDirecta::where('activo', true)->pluck('cedula')->all();
        $faltan = array_values(array_diff($maestro, array_keys($pct)));
        if (! empty($faltan)) {
            $periodoActual = $anio * 100 + $mes;
            $prev = RedistribucionMoEspecial::whereIn('cedula', $faltan)
                ->whereRaw('(anio * 100 + mes) < ?', [$periodoActual])
                ->orderByRaw('(anio * 100 + mes) desc')
                ->get();
            $masReciente = []; // cedula => período heredado (el primero visto = el más reciente)
            foreach ($prev as $r) {
                $per = $r->anio * 100 + $r->mes;
                if (! isset($masReciente[$r->cedula])) $masReciente[$r->cedula] = $per;
                if ($per === $masReciente[$r->cedula]) {
                    $pct[$r->cedula][$r->un_codigo] = (float) $r->porcentaje;
                    $heredados[$r->cedula] = true;
                }
            }
        }

        return ['pct' => $pct, 'heredados' => $heredados];
    }

    /** Porcentajes efectivos (guardados o heredados del mes anterior): [cedula => [un_codigo => porcentaje]]. */
    public function porcentajes(int $mes, int $anio): array
    {
        return $this->porcentajesEfectivos($mes, $anio)['pct'];
    }

    /** Monto a distribuir por persona del período (lo que Contabilidad decidió repartir): [cedula => monto]. */
    public function montosDistribuir(int $mes, int $anio): array
    {
        // Salvaguarda: si la migración aún no se ha corrido, no revienta (se distribuye el total).
        if (! Schema::hasTable('monto_distribuir_mo_especial')) {
            return [];
        }
        $out = [];
        foreach (MontoDistribuirMoEspecial::where('mes', $mes)->where('anio', $anio)->get() as $r) {
            $out[$r->cedula] = (float) $r->monto_distribuir;
        }
        return $out;
    }

    /**
     * Monto efectivo a distribuir de una persona: lo registrado para el período, topado a su
     * total; si no hay registro, se distribuye el total completo (comportamiento por defecto).
     */
    private function montoEfectivo(float $total, string $cedula, array $montos): float
    {
        $m = array_key_exists($cedula, $montos) ? (float) $montos[$cedula] : $total;
        return max(0.0, min($m, $total));
    }

    /**
     * Resumen por bolsa (UN): MO cruda del período y cuánto de esa MO corresponde a las personas
     * registradas (que se reclasifica de la 14 a la 61 en esa MISMA UN). No hay redistribución
     * por %: la distribución por UN la trae el archivo del cierre.
     *
     * @return array{filas: array, total_crudo: float, total_reclasificado: float}
     */
    public function resumenBolsas(int $mes, int $anio): array
    {
        $unBolsa   = UnBolsa::codigos();
        $cuentasMO = $this->cuentasMO($mes, $anio);
        $nombresUn = UnBolsa::pluck('nombre', 'codigo');

        // MO cruda por UN (todas las líneas MO de las bolsas del período, acumulado al mes).
        $crudo = [];
        if (! empty($cuentasMO)) {
            $rows = RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
                ->whereIn('codigo_proyecto', $unBolsa)
                ->whereIn('cuenta_contable', $cuentasMO)
                ->where('mes', $mes)->where('anio', $anio)
                ->selectRaw('codigo_proyecto as un, SUM(estado_er) as saldo')
                ->groupBy('codigo_proyecto')->get();
            foreach ($rows as $r) {
                $m = (float) $r->saldo < 0 ? abs((float) $r->saldo) : 0.0;
                if ($m > 0.005) $crudo[$r->un] = $m;
            }
        }

        // MO de las personas registradas por UN (lo que se reclasifica 14→61 en esa misma UN).
        $reclas = [];
        foreach ($this->costoPorPersona($mes, $anio) as $p) {
            foreach ($p['buckets'] as $b) {
                $reclas[$b['un']] = ($reclas[$b['un']] ?? 0) + (float) $b['monto'];
            }
        }

        $unes = array_unique(array_merge(array_keys($crudo), array_keys($reclas)));
        $filas = [];
        foreach ($unes as $un) {
            $c = (float) ($crudo[$un] ?? 0);
            $r = (float) ($reclas[$un] ?? 0);
            $filas[] = [
                'un' => (string) $un, 'nombre' => $nombresUn[$un] ?? '',
                'crudo' => $c, 'reclasificado' => $r, 'queda' => $c - $r,
            ];
        }
        usort($filas, fn ($a, $b) => $b['crudo'] <=> $a['crudo']);

        return [
            'filas'               => $filas,
            'total_crudo'         => array_sum(array_column($filas, 'crudo')),
            'total_reclasificado' => array_sum(array_column($filas, 'reclasificado')),
        ];
    }

    /**
     * Tuplas de movimiento para el plano contable de reclasificación 14→61, usando la distribución
     * por UN que YA trae el archivo del cierre (sin %). Por cada línea de MO de la persona:
     *   - CR la cuenta 14, conservando el tercero del ERP (la persona en el salario; el fondo/EPS
     *     en la seguridad social) y la UN de la línea.
     *   - DB la cuenta 61 correspondiente (homologada), con el MISMO tercero del cierre (persona
     *     en el salario, fondo/EPS en la seguridad social), en la misma UN.
     * Ambas patas van con el mismo tercero: así la 14 de ese tercero queda en cero y la 61 queda
     * "espejo". Cada tupla es un asiento balanceado en su propia UN. Se reclasifica la MO completa.
     *
     * @return array<int, array{un:string,cuenta_credito:string,tercero_credito:string,cuenta_debito:string,tercero_debito:string,monto:float,cedula:string}>
     */
    public function movimientosRedistribucion(int $mes, int $anio): array
    {
        // El reverso agrupa la MO de apoyo por la FECHA del documento (lo que el usuario ve en la bolsa),
        // no por el período grabado: así, lo que tiene fecha del mes se reversa en ese mes aunque haya
        // quedado con otro período al cargar (p. ej. junto con una carga de saldos).
        $costo = $this->costoPorPersona($mes, $anio, null, true);
        $homol = Homologacion::mapaEn(Homologacion::periodo($anio, $mes));

        $mov = [];
        foreach ($costo as $ced => $p) {
            if ($p['total'] <= 0.005) continue;
            foreach ($p['buckets'] as $b) {
                $cuenta14 = $b['cuenta'] !== '' ? $b['cuenta'] : '14';
                $cuenta61 = (string) ($homol[$cuenta14]->cuenta_61 ?? $cuenta14); // su 6 correspondiente
                $tercero  = (string) ($b['tercero'] ?? (string) $ced); // el tercero del cierre (persona o fondo)
                $monto = round((float) $b['monto'], 2);
                if ($monto <= 0.005) continue;
                $mov[] = [
                    'un'              => (string) $b['un'],
                    'cuenta_credito'  => $cuenta14, 'tercero_credito' => $tercero,
                    'cuenta_debito'   => $cuenta61, 'tercero_debito'  => $tercero,
                    'monto'           => $monto,    'cedula' => (string) $ced,
                ];
            }
        }
        return $mov;
    }

    /**
     * Retiro de MO por (UN|cuenta 14) de los terceros registrados, para descontarlo del saldo
     * de las bolsas de Operaciones. Incluye la MO directa (salario) Y la seguridad social
     * atribuida (la porción de la cuenta 14 del fondo que corresponde a las personas), pues
     * ambas salen de la cuenta 14 y las gestiona Contabilidad. Se calcula desde costoPorPersona
     * (movimiento del MES, no acumulado).
     *
     * @param array|null $codigos  bolsas a considerar (por defecto todas las UnBolsa)
     * @return array<string, float>  [ "un|cuenta" => monto ]
     */
    public function retiroAcumuladoPorUnCuenta(int $anio, int $mes, ?array $codigos = null): array
    {
        $out = [];
        foreach ($this->costoPorPersona($mes, $anio) as $p) {
            foreach ($p['buckets'] as $b) {
                $un = (string) ($b['un'] ?? '');
                if ($un === '' || $un === '—') continue;
                if ($codigos !== null && ! in_array($un, $codigos, true)) continue;
                $k = $un.'|'.$b['cuenta'];
                $out[$k] = ($out[$k] ?? 0) + (float) $b['monto'];
            }
        }
        return $out;
    }

    /**
     * Terceros con MO en bolsas del período que NO cruzaron con ninguna persona del maestro
     * (para diagnóstico: qué falta agregar/corregir en el maestro). Devuelve [{doc,nombre,monto}].
     *
     * @return array<int, array{doc:string,nombre:string,monto:float}>
     */
    public function tercerosSinCruzar(int $mes, int $anio): array
    {
        $maestro = ManoObraDirecta::where('activo', true)->get();
        [$porCed, $porNom] = $this->indicesMaestro($maestro);
        // Fondos de la autoliquidación: sus líneas de cuenta 14 son seguridad social (no personas
        // por registrar), así que no deben aparecer como "terceros sin cruzar".
        $fondos = $this->fondosAutoliquidacion($mes, $anio, $porCed, $porNom);

        // Solo bolsas de APOYO (…00099): la MO de las demás bolsas es «Mano de obra directa» (operación)
        // y no la reversa este módulo, así que no debe listarse aquí como "tercero sin cruzar".
        $unBolsa   = UnBolsa::where('codigo', 'like', '%00099')->pluck('codigo')->all();
        $cuentasMO = $this->cuentasMO($mes, $anio);
        if (empty($cuentasMO) || empty($unBolsa)) {
            return [];
        }

        $filas = RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
            ->whereIn('codigo_proyecto', $unBolsa)
            ->whereIn('cuenta_contable', $cuentasMO)
            ->where('mes', $mes)->where('anio', $anio)
            ->selectRaw('tercero_dcto, razon_social, SUM(estado_er) as saldo')
            ->groupBy('tercero_dcto', 'razon_social')
            ->get();

        $sin = [];
        foreach ($filas as $r) {
            $m = (float) $r->saldo < 0 ? abs((float) $r->saldo) : 0.0;
            if ($m <= 0.005) continue;
            if ($this->cruzar($r->tercero_dcto, $r->razon_social, $porCed, $porNom) !== null) continue;
            // Excluir fondos/EPS (seguridad social): no son personas a registrar.
            $esFondo = isset($fondos['byNit'][$this->normCedula($r->tercero_dcto)])
                || isset($fondos['byNom'][$this->normNombre($r->razon_social)]);
            if ($esFondo) continue;
            $doc = trim((string) $r->tercero_dcto);
            $nom = trim((string) $r->razon_social);
            $key = $doc.'|'.$nom;
            if (! isset($sin[$key])) $sin[$key] = ['doc' => $doc, 'nombre' => $nom, 'monto' => 0.0];
            $sin[$key]['monto'] += $m;
        }
        usort($sin, fn ($a, $b) => $b['monto'] <=> $a['monto']);
        return array_values($sin);
    }

    /**
     * Diagnóstico de por qué el reverso de MO de apoyo puede salir vacío en un período. Mira las
     * líneas de MO (cuentas de la lista) del personal de apoyo en las bolsas y las clasifica:
     *   - pendientes (saldo < 0): las que el reverso SÍ procesa; se separa cuántas cruzan con el maestro.
     *   - a favor (saldo > 0): saldos contrarios que el reverso NO toma (necesitan revisión, no reverso).
     * Además cuenta los aportes de la PILA del mes. Sirve para dar un mensaje de error que explique la causa.
     *
     * @return array{maestro:int,aportes:int,aportes_monto:float,pend_cruza:int,pend_cruza_monto:float,
     *               pend_nocruza:int,pend_nocruza_monto:float,ejemplos_nocruza:array,a_favor:int,
     *               a_favor_monto:float,ejemplos_favor:array}
     */
    public function diagnostico(int $mes, int $anio): array
    {
        $maestro = ManoObraDirecta::where('activo', true)->get();
        [$porCed, $porNom] = $this->indicesMaestro($maestro);
        // Solo las bolsas de APOYO (administración, código …00099). La MO de las demás bolsas es de
        // «Mano de obra directa» (operación), que NO reversa este módulo: incluirla haría ver cientos de
        // terceros "sin cruzar" que no son de apoyo y despistan sobre la causa real.
        $bolsas    = UnBolsa::where('codigo', 'like', '%00099')->pluck('codigo')->all();
        $cuentasMO = $this->cuentasMO($mes, $anio);

        $d = [
            'maestro' => $maestro->count(),
            'aportes' => (int) AutoliquidacionAporte::where('mes', $mes)->where('anio', $anio)->count(),
            'aportes_monto' => (float) AutoliquidacionAporte::where('mes', $mes)->where('anio', $anio)->sum('aporte_empresa'),
            // Lo que importa para el reverso: SOLO las personas de apoyo (las que CRUZAN con el maestro).
            'pend_cruza' => 0, 'pend_cruza_monto' => 0.0,                 // apoyo con costo pendiente este mes
            'favor_cruza' => 0, 'favor_cruza_monto' => 0.0, 'ejemplos_favor_cruza' => [], // apoyo con saldo a favor
            'cruza_acum' => 0, 'cruza_acum_monto' => 0.0, 'meses_acum' => [], // apoyo con pendiente ACUMULADO al corte (desglosado por mes)
            // Apoyo pendiente cuya FECHA de documento cae en el mes (aunque su período grabado sea otro):
            // si esto trae algo y pend_cruza (por período) no, las líneas quedaron con un período distinto a su fecha.
            'pend_fecha' => 0, 'pend_fecha_monto' => 0.0,
            // Informativo: terceros que NO cruzan = mano de obra DIRECTA (operación), no de apoyo. NO se agregan.
            'pend_nocruza' => 0, 'pend_nocruza_monto' => 0.0, 'ejemplos_nocruza' => [],
            'a_favor' => 0, 'a_favor_monto' => 0.0, 'ejemplos_favor' => [],
        ];

        if (empty($bolsas) || empty($cuentasMO)) {
            return $d;
        }

        $filas = RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
            ->whereIn('cuenta_contable', $cuentasMO)
            ->whereIn('codigo_proyecto', $bolsas)
            ->where('mes', $mes)->where('anio', $anio)
            ->selectRaw('tercero_dcto, razon_social, SUM(estado_er) as saldo')
            ->groupBy('tercero_dcto', 'razon_social')
            ->get();

        foreach ($filas as $r) {
            $saldo = (float) $r->saldo;
            $nom = trim((string) $r->razon_social) ?: trim((string) $r->tercero_dcto);
            $esApoyo = $this->cruzar($r->tercero_dcto, $r->razon_social, $porCed, $porNom) !== null;
            if ($saldo > 0.005) {
                // Saldo a favor (positivo): el reverso NO lo procesa (solo toma costo pendiente, negativo).
                if ($esApoyo) {
                    $d['favor_cruza']++; $d['favor_cruza_monto'] += $saldo;
                    if (count($d['ejemplos_favor_cruza']) < 4) $d['ejemplos_favor_cruza'][] = $nom;
                } else {
                    $d['a_favor']++; $d['a_favor_monto'] += $saldo;
                    if (count($d['ejemplos_favor']) < 4) $d['ejemplos_favor'][] = $nom;
                }
            } elseif ($saldo < -0.005) {
                $m = abs($saldo);
                if ($esApoyo) {
                    $d['pend_cruza']++; $d['pend_cruza_monto'] += $m;
                } else {
                    $d['pend_nocruza']++; $d['pend_nocruza_monto'] += $m;
                    if (count($d['ejemplos_nocruza']) < 4) $d['ejemplos_nocruza'][] = $nom;
                }
            }
        }

        // Apoyo pendiente por FECHA del documento en el mes (sin importar el período grabado). Si esto trae
        // algo y pend_cruza (por período) no, las líneas tienen fecha del mes pero quedaron con otro período.
        $filasFecha = RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
            ->whereIn('cuenta_contable', $cuentasMO)
            ->whereIn('codigo_proyecto', $bolsas)
            ->whereYear('fecha_docto', $anio)->whereMonth('fecha_docto', $mes)
            ->selectRaw('tercero_dcto, razon_social, SUM(estado_er) as saldo')
            ->groupBy('tercero_dcto', 'razon_social')
            ->get();
        foreach ($filasFecha as $r) {
            $saldo = (float) $r->saldo;
            if ($saldo < -0.005 && $this->cruzar($r->tercero_dcto, $r->razon_social, $porCed, $porNom) !== null) {
                $d['pend_fecha']++; $d['pend_fecha_monto'] += abs($saldo);
            }
        }

        // Pendiente que CRUZA, pero acumulado al corte (≤ mes/anio) y DESGLOSADO POR MES: si esto trae algo
        // y el mes exacto no, el salario de apoyo está en otros meses (no se corrió el reverso en su momento)
        // o la nómina del mes entró con otro período. El desglose por mes dice exactamente dónde está.
        $filasAcum = RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
            ->whereIn('cuenta_contable', $cuentasMO)
            ->whereIn('codigo_proyecto', $bolsas)
            ->where(function ($q) use ($anio, $mes) {
                $q->where('anio', '<', $anio)
                  ->orWhere(fn ($q2) => $q2->where('anio', $anio)->where('mes', '<=', $mes));
            })
            ->selectRaw('anio, mes, tercero_dcto, razon_social, SUM(estado_er) as saldo')
            ->groupBy('anio', 'mes', 'tercero_dcto', 'razon_social')
            ->get();
        $porMes = []; // [anio*100+mes => monto pendiente de apoyo]
        foreach ($filasAcum as $r) {
            $saldo = (float) $r->saldo;
            if ($saldo < -0.005 && $this->cruzar($r->tercero_dcto, $r->razon_social, $porCed, $porNom) !== null) {
                $d['cruza_acum_monto'] += abs($saldo);
                $per = (int) $r->anio * 100 + (int) $r->mes;
                $porMes[$per] = ($porMes[$per] ?? 0) + abs($saldo);
            }
        }
        $d['cruza_acum'] = count($porMes) > 0 ? 1 : 0;
        krsort($porMes); // más reciente primero
        $d['meses_acum'] = $porMes;
        return $d;
    }

    /**
     * Mensaje que explica POR QUÉ el reverso salió vacío en el período, a partir del diagnóstico.
     * Pensado para mostrarlo al usuario en lugar del genérico "No hay mano de obra…".
     */
    public function razonReversoVacio(int $mes, int $anio): string
    {
        $d   = $this->diagnostico($mes, $anio);
        $per = sprintf('%02d/%d', $mes, $anio);
        $fmt = fn ($n) => '$'.number_format((float) $n, 0, ',', '.');

        if ($d['maestro'] === 0) {
            return "No hay personal de apoyo activo en el maestro «Mano de obra de apoyo». Agrégalo para poder reclasificar ($per).";
        }

        // Nota (informativa, nunca "agréguelos"): los terceros que NO cruzan son mano de obra DIRECTA
        // (operación) cuyo sueldo cae en estas bolsas pero se distribuye por Operaciones; no son de apoyo.
        $nota = $d['pend_nocruza'] > 0
            ? " (Nota: hay {$d['pend_nocruza']} tercero(s) más con salario en estas bolsas por {$fmt($d['pend_nocruza_monto'])} que son de MANO DE OBRA DIRECTA, no de apoyo —los distribuye Operaciones—, así que NO hay que agregarlos aquí.)"
            : "";

        // Caso MÁS probable aquí: el salario de apoyo tiene FECHA del mes pero quedó grabado con OTRO período
        // (p. ej. entró en una carga de saldos histórica). El reverso va por período, por eso no lo ve.
        if ($d['pend_cruza'] === 0 && $d['pend_fecha'] > 0) {
            return "El personal de apoyo SÍ tiene salario pendiente con FECHA de $per por {$fmt($d['pend_fecha_monto'])}, pero esas líneas quedaron grabadas con un PERÍODO (mes/año) distinto a su fecha, y el reverso busca por período. Por eso no las toma. Hay que corregir el período de esas líneas (o recargarlas en $per), o cambiar el reverso para que agrupe por la fecha del documento.".$nota;
        }

        // A partir de aquí el reverso salió vacío por lo que pasa con las PERSONAS DE APOYO (las que cruzan):
        if ($d['favor_cruza'] > 0) {
            $ej = $d['ejemplos_favor_cruza'] ? ' (ej.: '.implode('; ', $d['ejemplos_favor_cruza']).')' : '';
            return "El personal de apoyo tiene SALDO A FAVOR (positivo) por {$fmt($d['favor_cruza_monto'])}$ej en $per, no costo pendiente. El reverso solo reclasifica costo pendiente (saldo negativo), así que no hay nada que reversar. Revisa cómo entró ese saldo al cierre o si ya se reversó.".$nota;
        }
        if ($d['cruza_acum'] > 0) {
            // Desglose por mes: dónde está realmente el pendiente de apoyo (los más recientes).
            $det = [];
            foreach (array_slice($d['meses_acum'], 0, 6, true) as $perNum => $monto) {
                $det[] = sprintf('%02d/%d: %s', $perNum % 100, intdiv($perNum, 100), $fmt($monto));
            }
            $lista = $det ? ' Está en: '.implode(' · ', $det).'.' : '';
            return "El personal de apoyo tiene salario pendiente por {$fmt($d['cruza_acum_monto'])} ACUMULADO al corte, pero NADA en el mes $per exacto (el reverso solo toma el mes).$lista Para reclasificarlo, corre el reverso en cada uno de esos meses (uno por uno). Si esperabas MO de apoyo en $per y no aparece, revisa con qué período se cargó la nómina de ese mes.".$nota;
        }
        if ($d['aportes'] > 0) {
            return "La PILA de $per está cargada ({$d['aportes']} aportes, {$fmt($d['aportes_monto'])}), pero las personas de apoyo del maestro no tienen salario pendiente este mes. Revisa que el cierre de $per haya cargado su mano de obra, o que no se haya reclasificado ya.".$nota;
        }
        return "Las personas de apoyo del maestro no tienen salario pendiente por reversar en $per (puede que ya se haya aplicado: revísalo en «Planos aplicados»).".$nota;
    }
}
