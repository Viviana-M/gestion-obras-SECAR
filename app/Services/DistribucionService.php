<?php

namespace App\Services;

use App\Models\BolsaMonto;
use App\Models\Homologacion;
use App\Models\ManoObraAsignacion;
use App\Models\RegistroFinanciero;
use App\Models\UnBolsa;

/**
 * Lógica de cálculo de la Distribución de costos, extraída del controlador para
 * que este no siga engordando y para poder reutilizarla (obras y bolsas de área).
 *
 * No toca base de datos de escritura: solo consulta saldos y hace aritmética de
 * márgenes / reparto FIFO. La persistencia queda en el controlador.
 */
class DistribucionService
{
    /** Estructuras de costo (cuenta 14) que maneja la distribución. */
    public const CATEGORIAS = [
        'EQU-MAT-SUM' => 'Equipos y materiales',
        'MOI'         => 'M.O. interna',
        'MOE'         => 'M.O. externa',
        'OTROS COSTO' => 'Otros costos',
        'MOFIJAOPER'  => 'M.O. fija (supervisores)',
    ];

    /**
     * Componentes con que se resume una bolsa de área en el panel superior.
     * Se agrupan las estructuras de cuenta 14 en tres cubetas legibles:
     *  - MO directa: mano de obra interna y fija (nómina propia).
     *  - Terceros:   mano de obra externa (proveedores, la que se cruza con SIESA).
     *  - Otros costos: equipos/materiales y demás.
     */
    public const COMPONENTES = [
        'mo_directa' => ['label' => 'MO directa',   'estructuras' => ['MOI', 'MOFIJAOPER'], 'color' => '#1D9E75'],
        'terceros'   => ['label' => 'Terceros',     'estructuras' => ['MOE'],               'color' => '#7F77DD'],
        'otros'      => ['label' => 'Otros costos', 'estructuras' => ['EQU-MAT-SUM', 'OTROS COSTO'], 'color' => '#EF9F27'],
    ];

    /** Estructuras de cuenta 14 que son mano de obra (interna, externa, fija). */
    public const ESTRUCTURAS_MO = ['MOI', 'MOE', 'MOFIJAOPER'];

    /**
     * Caché POR REQUEST (el servicio se instancia por request): memoiza derivaciones caras de MO/bolsas
     * que se recalculan varias veces con los mismos argumentos durante una carga de "Distribución de costos".
     */
    private array $memo = [];

    /** Memoiza manoObraDirectaPorPersona por (codigos, anio, mes, departamento) durante el request. */
    public function manoObraDirectaPorPersona(array $codigos, int $anio, int $mes, ?string $departamento = null): array
    {
        $k = 'modp|'.md5(json_encode([array_values($codigos), $anio, $mes, $departamento]));
        return $this->memo[$k] ??= $this->manoObraDirectaPorPersonaRaw($codigos, $anio, $mes, $departamento);
    }

    /**
     * Memoiza detalleBolsaTerceros por (codigos, periodo, anio, mes, vista). El parámetro de salida
     * $extraido se cachea junto al resultado y se restituye en cada llamada.
     */
    public function detalleBolsaTerceros(array $codigos, int $periodo, int $anio, int $mes, string $vista = 'todo', ?array &$extraido = null): array
    {
        $k = 'dbt|'.md5(json_encode([array_values($codigos), $periodo, $anio, $mes, $vista]));
        if (! array_key_exists($k, $this->memo)) {
            $ext = [];
            $res = $this->detalleBolsaTercerosRaw($codigos, $periodo, $anio, $mes, $vista, $ext);
            $this->memo[$k] = ['res' => $res, 'ext' => $ext];
        }
        if ($extraido !== null) {
            $extraido = $this->memo[$k]['ext'];
        }
        return $this->memo[$k]['res'];
    }

    /**
     * MANO DE OBRA DIRECTA a distribuir, por PERSONA (solo el maestro "Mano de obra directa",
     * TerceroManoObra). Reutiliza el MISMO cruce por cédula del plano de MO de apoyo
     * (RedistribucionMoEspecialService::costoPorPersona) para armar el costo completo del período de
     * cada persona: salario (líneas de la cuenta 14 de las bolsas cuyo tercero cruza por cédula o
     * nombre) + seguridad social (autoliquidación por cédula). Se conservan los "buckets" (UN,
     * cuenta 14, tercero del ERP) para generar el plano 14→61 preservando persona + obra destino.
     *
     * Solo se consideran los buckets de las UN indicadas ($codigos). Devuelve una entrada por
     * persona con costo > 0, indexada por cédula. Las demás personas/costos de la bolsa (que ya
     * traen su obra en el ERP) no entran aquí.
     *
     * @return array<string, array{cedula:string,doc:string,nombre:string,total:float,buckets:array<int,array{un:string,cuenta:string,monto:float,tipo:string,tercero:string}>}>
     */
    private function manoObraDirectaPorPersonaRaw(array $codigos, int $anio, int $mes, ?string $departamento = null): array
    {
        if (empty($codigos)) {
            return [];
        }
        // El personal de MO directa es POR DEPARTAMENTO (p. ej. Instalaciones no tiene). Si se pide un
        // departamento, el maestro se acota a él; así una bolsa sin personal queda en $0.
        $maestro = \App\Models\TerceroManoObra::where('activo', true)
            ->when($departamento, fn ($q) => $q->where('departamento', $departamento))
            ->get();
        if ($maestro->isEmpty()) {
            return [];
        }

        // Depto de cada U.N. de bolsa y de cada persona del maestro: la MO de una persona solo cuenta en
        // bolsas de SU departamento. Evita que, por coincidencia de NOMBRE (el cruce también cruza por
        // nombre), el costo de una persona de un depto se refleje como MO de otro.
        $deptoDeUn    = \App\Models\UnBolsa::pluck('departamento', 'codigo');
        $deptoPersona = $maestro->mapWithKeys(fn ($m) => [trim((string) $m->cedula) => (string) $m->departamento])->all();

        // Mismo cruce por cédula/nombre + seguridad social que el plano de MO de apoyo, pero con el
        // maestro de mano de obra DIRECTA. No se toca la lógica del servicio, solo se le pasa el maestro.
        $svcMo = app(RedistribucionMoEspecialService::class);
        $costo = $svcMo->costoPorPersona($mes, $anio, $maestro);

        // Para el desglose por concepto de cada persona (vista expandible "Mano de obra del personal"):
        //  · salario/prestaciones → nombre contable de la cuenta MO (Sueldo, Aux. transporte, Cesantías…).
        //  · parafiscales/SS      → concepto PILA de la autoliquidación (Pensión, Caja, ARL, Salud…).
        $homol = \App\Models\Homologacion::mapaEn(\App\Models\Homologacion::periodo($anio, $mes));
        $paraf = $svcMo->parafiscalesPorPersonaConcepto($mes, $anio, $maestro);

        $out = [];
        foreach ($costo as $ced => $p) {
            $buckets = [];
            $total   = 0.0;
            $salario = [];   // [etiqueta cuenta => monto]  (en las UN pedidas)
            $ssCod   = 0.0;  // seguridad social en las UN pedidas
            foreach ($p['buckets'] as $b) {
                if (! in_array((string) $b['un'], $codigos, true)) continue; // solo las UN pedidas
                // La MO de la persona solo cuenta en bolsas de SU departamento (el maestro lo define).
                $depPer = $deptoPersona[(string) $ced] ?? null;
                $depUn  = $deptoDeUn[(string) $b['un']] ?? null;
                if ($depPer !== null && $depPer !== '' && $depUn !== null && $depPer !== $depUn) continue;
                $monto = (float) $b['monto'];
                if ($monto <= 0.005) continue;
                $tipo = (string) ($b['tipo'] ?? '');
                $buckets[] = [
                    'un'     => (string) $b['un'],   'cuenta'  => (string) $b['cuenta'],
                    'monto'  => round($monto, 2),    'tipo'    => $tipo,
                    'tercero'=> (string) ($b['tercero'] ?? $ced),
                ];
                $total += $monto;
                if ($tipo === 'ss') {
                    $ssCod += $monto;
                } else {
                    $lbl = (string) ($homol[(string) $b['cuenta']]->nombre ?? $b['cuenta']);
                    $salario[$lbl] = ($salario[$lbl] ?? 0) + $monto;
                }
            }
            if ($total <= 0.005 || empty($buckets)) continue;

            // Desglose: salario/prestaciones por cuenta + parafiscales por concepto PILA, escalados a la
            // SS que cae en estas UN (así la suma de conceptos = total de la persona, sin descuadres).
            $conceptos = [];
            foreach ($salario as $lbl => $m) {
                $conceptos[] = ['concepto' => $lbl, 'monto' => round($m, 2)];
            }
            $pf = $paraf[(string) $ced] ?? [];
            $pfTotal = array_sum($pf);
            $escala  = $pfTotal > 0.005 ? $ssCod / $pfTotal : 0.0;
            foreach ($pf as $concepto => $m) {
                $v = round($m * $escala, 2);
                if ($v > 0.005) $conceptos[] = ['concepto' => $concepto, 'monto' => $v];
            }

            $out[(string) $ced] = [
                'cedula'   => (string) $p['cedula'],
                'doc'      => (string) ($p['doc'] ?: $p['cedula']),
                'nombre'   => (string) $p['nombre'],
                'total'    => round($total, 2),
                'buckets'  => $buckets,
                'conceptos'=> $conceptos,
            ];
        }
        return $out;
    }

    /**
     * Explota asignaciones (persona → obra → monto) en filas de mano_obra_asignacion, repartiendo el
     * monto proporcionalmente entre los buckets del costo de la persona (salario y seguridad social),
     * para preservar la cuenta 14 y el tercero del ERP de cada componente en el plano 14→61.
     *
     * @param  array  $personas  [cédula => {cedula,doc,nombre,total,buckets}] (de manoObraDirectaPorPersona)
     * @param  array  $mapa      [cédula => [obra => {monto, obs}]]
     * @return array<int, array<string,mixed>>
     */
    public function filasAsignacionMo(array $personas, array $mapa, int $mes, int $anio, string $origen, ?int $userId): array
    {
        $ahora = now();
        $filas = [];
        foreach ($mapa as $ced => $obras) {
            $p = $personas[(string) $ced] ?? null;
            if (! $p || $p['total'] <= 0.005 || empty($p['buckets'])) continue;
            $total = (float) $p['total'];

            foreach ($obras as $obra => $info) {
                $montoObra = round((float) $info['monto'], 2);
                if ($montoObra <= 0.005) continue;
                $obs = $info['obs'] ?? null;

                $acum = 0.0; $ult = count($p['buckets']) - 1;
                foreach ($p['buckets'] as $idx => $b) {
                    $monto = $idx === $ult ? round($montoObra - $acum, 2) : round($montoObra * ((float) $b['monto'] / $total), 2);
                    $acum += $monto;
                    if ($monto <= 0.005) continue;
                    $filas[] = [
                        'bolsa_un' => (string) $b['un'], 'cuenta_14' => (string) $b['cuenta'],
                        'persona' => (string) $p['cedula'], 'tercero' => (string) $b['tercero'],
                        'tercero_doc' => (string) $p['doc'], 'tercero_nombre' => (string) $p['nombre'],
                        'obra_destino' => (string) $obra, 'monto' => $monto,
                        'mes' => $mes, 'anio' => $anio, 'observacion' => $obs,
                        'origen' => $origen, 'user_id' => $userId,
                        'created_at' => $ahora, 'updated_at' => $ahora,
                    ];
                }
            }
        }
        return $filas;
    }

    // ───────────────────────── Bolsas de área ─────────────────────────

    /**
     * Bolsas activas de un departamento (o todas si no se especifica), cada una con
     * su saldo por cuenta 14, el total y el desglose por componente. Solo se
     * devuelven las bolsas que tienen algo por repartir (total > 0).
     *
     * @return array<int, array{codigo:string,nombre:string,departamento:string,total:float,componentes:array,lineas:array}>
     */
    public function bolsasDelDepartamento(?string $departamento, int $periodo, int $anio, int $mes): array
    {
        $query = UnBolsa::where('activo', true);
        if ($departamento) {
            $query->where('departamento', $departamento);
        }
        $bolsas = $query->orderBy('codigo')->get();
        if ($bolsas->isEmpty()) {
            return [];
        }

        $saldos = $this->saldosBolsasPorCuenta($bolsas->pluck('codigo')->all(), $periodo, $anio, $mes);

        $resultado = [];
        foreach ($bolsas as $b) {
            $lineas = $saldos[$b->codigo] ?? [];
            $total  = array_sum(array_column($lineas, 'pendiente'));
            if ($total <= 0.5) {
                continue; // sin nada por repartir: no ensucia el panel
            }
            $resultado[] = [
                'codigo'       => $b->codigo,
                'nombre'       => (string) $b->nombre,
                'departamento' => (string) $b->departamento,
                'total'        => round($total, 2),
                'componentes'  => $this->componentesDe($lineas),
                'lineas'       => $lineas,
            ];
        }
        return $resultado;
    }

    /** Nombre visible de cada bolsa grande (departamento). */
    public const DEPARTAMENTOS = ['mantenimiento' => 'Mantenimiento', 'instalaciones' => 'Instalaciones'];

    /**
     * Umbrales de rentabilidad (semáforo) del margen %, por departamento. El color se
     * decide de mejor a peor: verde ≥ verde, amarillo ≥ amarillo, rojo ≥ rojo, gris por
     * debajo. (Mantenimiento y reparaciones vs. Instalaciones tienen metas distintas.)
     */
    public const UMBRALES_MARGEN = [
        'mantenimiento' => ['verde' => 30, 'amarillo' => 27, 'rojo' => 25],
        'instalaciones' => ['verde' => 23, 'amarillo' => 20, 'rojo' => 18],
    ];

    /** Colores del semáforo: [fondo, texto]. El nivel más bajo se muestra en negro. */
    public const COLORES_SEMAFORO = [
        'verde'    => ['#16A34A', '#FFFFFF'],
        'amarillo' => ['#FDE047', '#854D0E'],
        'rojo'     => ['#DC2626', '#FFFFFF'],
        'gris'     => ['#111827', '#FFFFFF'],
    ];

    /** Fondo suave (tinte) del semáforo, para pintar tarjetas completas y dejar legible el texto. */
    public const FONDOS_SEMAFORO = [
        'verde'    => '#F0FDF4',
        'amarillo' => '#FEFCE8',
        'rojo'     => '#FEF2F2',
        'gris'     => '#F3F4F6',
    ];

    /** Nivel del semáforo (verde|amarillo|rojo|gris) para un margen % y un departamento. */
    public static function nivelMargen(?float $pct, ?string $depto): string
    {
        if ($pct === null || $depto === null || ! isset(self::UMBRALES_MARGEN[$depto])) {
            return 'gris';
        }
        $u = self::UMBRALES_MARGEN[$depto];
        if ($pct >= $u['verde'])    return 'verde';
        if ($pct >= $u['amarillo']) return 'amarillo';
        if ($pct >= $u['rojo'])     return 'rojo';
        return 'gris';
    }

    /**
     * Nivel para el MAPA DE CALOR: TODO margen calculable se pinta verde/ámbar/rojo (sin gris para los
     * bajos). Verde ≥ umbral sano; ámbar entre el umbral medio y el sano; rojo por debajo del medio,
     * incluidos los negativos. El gris neutro queda SOLO para las celdas sin margen ("—": proyectos sin
     * ingreso/sin dato) o sin departamento conocido.
     */
    public static function nivelMargenCalor(?float $pct, ?string $depto): string
    {
        if ($pct === null || $depto === null || ! isset(self::UMBRALES_MARGEN[$depto])) {
            return 'gris';
        }
        $u = self::UMBRALES_MARGEN[$depto];
        if ($pct >= $u['verde'])    return 'verde';     // sano
        if ($pct >= $u['amarillo']) return 'amarillo';  // entre medio y sano
        return 'rojo';                                  // por debajo del medio (incluidos negativos)
    }

    /**
     * DOS bolsas grandes (Mantenimiento, Instalaciones), cada una consolidando TODAS sus
     * UN. Cada línea del detalle es una cuenta 14 de una UN, con su tercero, saldo y el
     * "monto a distribuir" editable (sin registro = saldo completo por defecto). El
     * disponible de la bolsa (`a_distribuir`) = suma de los montos a distribuir (no el total).
     *
     * @return array<int, array{codigo:string,nombre:string,departamento:string,total:float,a_distribuir:float,componentes:array,lineas:array}>
     */
    public function bolsasGrandes(?string $departamento, int $periodo, int $anio, int $mes, string $vista = 'todo'): array
    {
        $q = UnBolsa::where('activo', true);
        if ($departamento) {
            $q->where('departamento', $departamento);
        }
        $uns = $q->orderBy('codigo')->get();
        if ($uns->isEmpty()) {
            return [];
        }
        $codigos   = $uns->pluck('codigo')->all();
        $nombreUn  = $uns->pluck('nombre', 'codigo');
        $deptoDeUn = $uns->pluck('departamento', 'codigo');

        $saldos   = $this->saldosBolsasPorCuenta($codigos, $periodo, $anio, $mes, $vista); // [un => líneas con su desglose por tercero]
        $moPers   = $this->manoObraDirectaPorPersona($codigos, $anio, $mes, $departamento); // [cédula => costo + buckets]
        // Montos "a distribuir" AGREGADOS por (UN, cuenta): aunque ahora se guardan por tercero, el
        // disponible de la bolsa y el plano siguen siendo por cuenta → se suman las líneas de tercero.
        $montosSum = []; $montoGuardado = []; $obsPorCuenta = [];
        foreach (BolsaMonto::where('mes', $mes)->where('anio', $anio)->whereIn('un_codigo', $codigos)->get() as $m) {
            if ($m->reverso_solicitado) continue; // las líneas de reverso no son "a distribuir"
            $k = $m->un_codigo.'|'.$m->cuenta_14;
            $montosSum[$k] = ($montosSum[$k] ?? 0.0) + (float) $m->monto_distribuir;
            $montoGuardado[$k] = true;
            $o = trim((string) $m->observaciones);
            if ($o !== '' && empty($obsPorCuenta[$k])) $obsPorCuenta[$k] = $o; // primera observación de la cuenta
        }

        // Mano de obra directa por PERSONA, repartida por departamento según la UN de sus buckets.
        $personasPorDepto = [];
        foreach ($moPers as $ced => $p) {
            foreach ($p['buckets'] as $b) {
                $d = $deptoDeUn[$b['un']] ?? 'otros';
                if (! isset($personasPorDepto[$d][$ced])) {
                    $personasPorDepto[$d][$ced] = [
                        'cedula' => $p['cedula'], 'doc' => $p['doc'], 'nombre' => $p['nombre'],
                        'total' => 0.0, 'buckets' => [],
                    ];
                }
                $personasPorDepto[$d][$ced]['total']    += (float) $b['monto'];
                $personasPorDepto[$d][$ced]['buckets'][] = $b;
            }
        }

        // El "a distribuir" (disponible, pool de asignación) sale del MISMO cálculo que el detalle por
        // tercero: así "Asignar desde bolsa de área" coincide con el total del detalle — excluye solo el
        // maestro de personal, deja la MO directa/apoyo, cruza parafiscales y respeta los montos editados.
        $distPorKey = [];
        $moExtraida = [];          // [cédula => MO realmente descontada del detalle]
        $detallePosPorDepto = [];  // [depto => saldo positivo del detalle = "Otros costos" real]
        foreach ($this->detalleBolsaTerceros($codigos, $periodo, $anio, $mes, $vista, $moExtraida) as $un => $lnsUn) {
            $dep = $deptoDeUn[$un] ?? 'otros';
            foreach ($lnsUn as $ld) {
                $kk = (string) $ld['un_codigo'].'|'.(string) $ld['cuenta_14'];
                $distPorKey[$kk] = ($distPorKey[$kk] ?? 0.0) + (float) $ld['monto_distribuir'];
                $s = (float) $ld['saldo'];
                if ($s > 0) { $detallePosPorDepto[$dep] = ($detallePosPorDepto[$dep] ?? 0.0) + $s; }
            }
        }

        $porDepto = [];
        foreach ($saldos as $un => $lineas) {
            $depto = $deptoDeUn[$un] ?? 'otros';
            foreach ($lineas as $l) {
                $saldo = (float) $l['pendiente'];           // neto de la (U.N., cuenta), ambos signos
                $key   = $un.'|'.$l['cuenta_14'];
                // Una (U.N., cuenta) con neto NEGATIVO es "reversado de más": no es distribuible, se
                // reporta aparte (solo lectura) y NO se resta del disponible.
                $reversado = $saldo < -0.005;
                $esMo  = in_array((string) $l['estructura'], self::ESTRUCTURAS_MO, true);
                // "A distribuir" = lo que dice el detalle para esta (U.N., cuenta) (0 si es reversado).
                $aDist = $reversado ? 0.0 : (float) ($distPorKey[$key] ?? 0.0);
                $terceros = $l['terceros'] ?? [];
                $porDepto[$depto][] = [
                    'un_codigo'        => (string) $un,
                    'un_nombre'        => (string) ($nombreUn[$un] ?? ''),
                    'cuenta_14'        => $l['cuenta_14'],
                    'cuenta_61'        => $l['cuenta_61'],
                    'nombre'           => $l['nombre'],
                    // Etiqueta representativa (mayor saldo) + el desglose completo por tercero.
                    'tercero'          => (string) ($terceros[0]['tercero'] ?? ''),
                    'terceros'         => $terceros,
                    'estructura'       => $l['estructura'],
                    'es_mo'            => $esMo,
                    'periodo'          => $l['periodo'],
                    'saldo'            => round($saldo, 2),
                    'reversado'        => $reversado,       // neto negativo: por revisar, no distribuible
                    'monto_distribuir' => round($aDist, 2),
                    'pendiente'        => round($aDist, 2), // tope consumible = lo a distribuir
                    'observaciones'    => $obsPorCuenta[$key] ?? null, // obs por tercero, agregada por cuenta
                ];
            }
        }

        $result = [];
        foreach (self::DEPARTAMENTOS as $d => $nombre) {
            if ($departamento && $departamento !== $d) {
                continue;
            }
            $lineas = $porDepto[$d] ?? [];
            if (empty($lineas)) {
                continue;
            }
            usort($lineas, fn ($a, $b) => [$a['un_codigo'], $a['cuenta_14']] <=> [$b['un_codigo'], $b['cuenta_14']]);
            // "Disponible por distribuir" = suma de las (U.N., cuenta) con neto POSITIVO (lo realmente
            // distribuible); coincide con el total del detalle. Las de neto negativo se reportan aparte
            // como "reversado de más / por revisar" y NO se restan del disponible.
            $total          = round(array_sum(array_map(fn ($l) => $l['reversado'] ? 0.0 : $l['saldo'], $lineas)), 2);
            $totalReversado = round(array_sum(array_map(fn ($l) => $l['reversado'] ? -$l['saldo'] : 0.0, $lineas)), 2);
            // Saldo NETO de la bolsa = positivos − negativos: es el que reconcilia con contabilidad.
            // Invariante: neto = disponible (positivos) − reversado de más (negativos).
            $neto           = round($total - $totalReversado, 2);

            // DOS POOLS DISTINTOS (no sumados), para no inflar "otros costos" con la mano de obra:
            //  · "Mano de obra del personal" = costo completo (sueldos + parafiscales vía PILA) de las
            //    personas del maestro Mano de obra directa; se distribuye por persona a los proyectos.
            //  · "Otros costos" = la bolsa MENOS esa mano de obra (materiales, servicios…).
            // La MO de apoyo (otro maestro) NO entra aquí: se reclasifica por su propio plano 14→61.
            // La mano de obra que se EXTRAE de la bolsa es la que el detalle realmente pudo descontar:
            // si un reverso de SECAR ya consumió parte del sueldo/SS en la bolsa, esa parte ya no está y
            // no se puede volver a sacar. Así "Otros costos" = total − MO extraída = suma del detalle,
            // y la tarjeta por persona muestra lo efectivamente descontado (no el bruto de nómina).
            $personas = array_values($personasPorDepto[$d] ?? []);
            foreach ($personas as &$per) {
                $per['total_bruto'] = round($per['total'], 2);                       // costo completo de nómina (referencia)
                $per['total']       = round((float) ($moExtraida[(string) $per['cedula']] ?? 0.0), 2); // lo extraído de la bolsa
            }
            unset($per);
            $personas = array_values(array_filter($personas, fn ($p) => $p['total'] > 0.005));
            usort($personas, fn ($a, $b) => $b['total'] <=> $a['total']);
            // "Otros costos" disponible = saldo positivo del detalle; MO = el resto del total de la bolsa.
            $otrosCostos = round($detallePosPorDepto[$d] ?? 0.0, 2);
            $mo          = round($total - $otrosCostos, 2);            // MO realmente extraída de la bolsa
            $otrosNeto   = round($otrosCostos - $totalReversado, 2);    // otros costos neto = disponible − reversado

            $result[] = [
                'codigo'       => $d,
                'nombre'       => $nombre,
                'departamento' => $d,
                'total'        => $total,                    // distribuible = suma de netos positivos (cuadra con el detalle)
                'neto'         => $neto,                      // saldo de la bolsa (positivos − negativos): reconcilia con contabilidad
                'total_reversado' => $totalReversado,        // netos negativos (reversado de más / por revisar), solo lectura
                'otros_costos' => $otrosCostos,              // "Otros costos" disponible (bruto) = la bolsa menos la MO
                'otros_neto'   => $otrosNeto,                // "Otros costos" neto = disponible − reversado de más
                'mano_obra'    => $mo,                        // pool "Mano de obra del personal" (maestro directa)
                'total_mo'     => $mo,                        // alias retrocompat: MO directa a distribuir (costo por persona)
                'total_sinmo'  => $otrosCostos,              // alias retrocompat: otros costos (ya sin MO)
                'mo_personas'  => $personas,                 // una fila por persona del maestro (con buckets)
                'a_distribuir' => round(array_sum(array_column($lineas, 'monto_distribuir')), 2),
                'componentes'  => $this->componentesDe($lineas),
                'lineas'       => $lineas,
            ];
        }
        return $result;
    }

    /**
     * Tercero (razón social) REPRESENTATIVO por (UN, cuenta 14), del período acumulado. Sirve solo
     * como etiqueta en el panel de bolsas para cuentas NO laborales (materiales/otros), donde un
     * tercero representativo basta.
     *
     * OJO — mano de obra: NO uses este método para MO. Colapsa todos los terceros de una cuenta en
     * uno solo (MAX(razon_social)). La MO directa a distribuir se calcula por PERSONA (costo
     * completo del maestro Mano de obra directa) en manoObraDirectaPorPersona(), que es lo que abre
     * el grid de bolsas de la pantalla de Distribución.
     */
    public function tercerosPorCuenta(array $codigos, int $anio, int $mes): array
    {
        if (empty($codigos)) {
            return [];
        }
        $filas = RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
            ->whereIn('codigo_proyecto', $codigos)
            ->where(function ($q) use ($anio, $mes) {
                $q->where('anio', '<', $anio)->orWhere(function ($q2) use ($anio, $mes) {
                    $q2->where('anio', $anio)->where('mes', '<=', $mes);
                });
            })
            ->selectRaw('codigo_proyecto, cuenta_contable, MAX(razon_social) as tercero')
            ->groupBy('codigo_proyecto', 'cuenta_contable')
            ->get();
        $out = [];
        foreach ($filas as $f) {
            $out[$f->codigo_proyecto.'|'.$f->cuenta_contable] = (string) ($f->tercero ?? '');
        }
        return $out;
    }

    /**
     * Drena $monto de una bolsa grande: pool de líneas (UN + cuenta) en FIFO por período
     * (la última parcial), MUTANDO el pool. Devuelve las porciones por (UN, cuenta) para
     * que el plano acredite la cuenta 14 de la UN real de origen.
     *
     * @param array $pool  [ ['un_codigo','cuenta_14','periodo','monto'], ... ]
     * @return array<int, array{un_codigo:string,cuenta_14:string,monto:float}>
     */
    public function drenarBolsaGrande(array &$pool, float $monto): array
    {
        usort($pool, fn ($a, $b) => $a['periodo'] <=> $b['periodo']);
        $restante = max(0.0, $monto);
        $out = [];
        foreach ($pool as $i => $l) {
            if ($restante <= 0.005) {
                break;
            }
            $disp = (float) $l['monto'];
            if ($disp <= 0.005) {
                continue;
            }
            $usar = min($disp, $restante);
            $out[] = ['un_codigo' => $l['un_codigo'], 'cuenta_14' => $l['cuenta_14'], 'monto' => round($usar, 2)];
            $pool[$i]['monto'] = $disp - $usar;
            $restante -= $usar;
        }
        return $out;
    }

    /**
     * Saldo de varias bolsas desglosado por cuenta 14 (con su cuenta 61 destino y
     * estructura), en un solo barrido. El costo por aplicar se guarda con estado_er
     * NEGATIVO (el importador pone signo -1 a las cuentas 1420). Se incluye CUALQUIER saldo
     * distinto de cero (ambos signos): `pendiente = -saldo`, de modo que el costo por
     * repartir queda POSITIVO y un saldo contrario (a favor) queda NEGATIVO con su signo
     * real. Así la suma de las líneas de una bolsa cuadra con su saldo real de cuenta 14.
     *
     * El saldo es el ACUMULADO AL MES FILTRADO (mismo corte que sumaAcum): se suman
     * los movimientos hasta (anio, mes), no todos los períodos. Así un movimiento de la
     * bolsa posterior al mes seleccionado no infla el disponible de ese mes.
     *
     * @return array<string, array<int, array>>  [codigo_bolsa => [ líneas ]]
     */
    public function saldosBolsasPorCuenta(array $codigos, int $periodo, int $anio, int $mes, string $vista = 'todo'): array
    {
        if (empty($codigos)) {
            return [];
        }
        $homol = Homologacion::mapaEn($periodo);

        // Ventana según la vista:
        //  - 'mes'  → SOLO el movimiento del mes/año elegido (neto del mes: SUM(débito − crédito)).
        //  - 'todo' → acumulado al mes (inventario en tránsito pendiente). Incluye biable + ajuste_plano.
        $ventana = $vista === 'mes'
            ? function ($q) use ($anio, $mes) {
                $q->where('anio', $anio)->where('mes', $mes);
            }
            : function ($q) use ($anio, $mes) {
                $q->where('anio', '<', $anio)
                  ->orWhere(function ($q2) use ($anio, $mes) {
                      $q2->where('anio', $anio)->where('mes', '<=', $mes);
                  });
            };

        // Desglose por (UN, cuenta, TERCERO): una fila por cada tercero con su saldo. El saldo es
        // deb − cré = −SUM(estado_er) (costo por repartir positivo; saldo a favor negativo).
        $filas = RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
            ->where('cuenta_contable', 'like', self::PREFIJO_BOLSA.'%') // solo 1420xx (otras 14xx son inventario en tránsito)
            ->whereIn('codigo_proyecto', $codigos)
            ->where($ventana)
            ->selectRaw('codigo_proyecto, cuenta_contable, tercero_dcto, razon_social, MAX(descripcion) as descripcion, SUM(estado_er) as saldo')
            ->groupBy('codigo_proyecto', 'cuenta_contable', 'tercero_dcto', 'razon_social')
            ->havingRaw('ABS(SUM(estado_er)) > 0.5') // cualquier saldo distinto de cero (ambos signos)
            ->get();

        // Agrega por (UN, cuenta): el saldo de la cuenta es la SUMA de todos sus terceros, y se guarda
        // la lista de terceros para mostrar una fila por cada uno en el grid.
        $porCuenta = [];
        foreach ($filas as $f) {
            $pend = round(-1 * (float) $f->saldo, 2);
            if (abs($pend) <= 0.5) continue; // tercero sin saldo material
            $un = (string) $f->codigo_proyecto; $cuenta = (string) $f->cuenta_contable;
            $key = $un.'|'.$cuenta;
            if (! isset($porCuenta[$key])) {
                $porCuenta[$key] = ['un' => $un, 'cuenta' => $cuenta, 'descripcion' => (string) $f->descripcion, 'total' => 0.0, 'terceros' => []];
            }
            $doc = trim((string) $f->tercero_dcto);
            $nom = trim((string) $f->razon_social);
            $porCuenta[$key]['total'] += $pend;
            $porCuenta[$key]['terceros'][] = ['tercero' => ($nom ?: $doc ?: '—'), 'doc' => $doc, 'saldo' => $pend];
        }

        $out = [];
        foreach ($porCuenta as $c) {
            $h = $homol[$c['cuenta']] ?? null;
            $estructura = $h->estructura ?? 'OTROS COSTO';
            if (!isset(self::CATEGORIAS[$estructura])) {
                $estructura = 'OTROS COSTO';
            }
            $terceros = $c['terceros'];
            usort($terceros, fn ($a, $b) => $b['saldo'] <=> $a['saldo']);
            $out[$c['un']][] = [
                'cuenta_14'  => $c['cuenta'],
                'cuenta_61'  => (string) ($h->cuenta_61 ?? 'SIN HOMOLOGAR'),
                'nombre'     => $h->nombre ?? $c['descripcion'],
                'estructura' => $estructura,
                'periodo'    => 0,
                // Saldo de la cuenta = SUM(débito − crédito) de TODOS sus terceros.
                'pendiente'  => round($c['total'], 2),
                'terceros'   => $terceros, // una entrada por tercero con su saldo
            ];
        }

        // Antigüedad (período más viejo) de cada cuenta, para repartir FIFO al guardar.
        // Misma ventana que el saldo (acumulado, o solo el mes si la vista es 'mes').
        $per = RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
            ->whereIn('codigo_proyecto', $codigos)
            ->where($ventana)
            ->selectRaw('codigo_proyecto, cuenta_contable, MIN(anio*100+mes) as periodo')
            ->groupBy('codigo_proyecto', 'cuenta_contable')
            ->get();
        $mapaPer = [];
        foreach ($per as $p) {
            $mapaPer[$p->codigo_proyecto.'|'.$p->cuenta_contable] = (int) $p->periodo;
        }
        foreach ($out as $cod => &$lineas) {
            foreach ($lineas as &$l) {
                $l['periodo'] = $mapaPer[$cod.'|'.$l['cuenta_14']] ?? 0;
            }
            unset($l);
        }
        unset($lineas);

        // La MO del personal de apoyo YA NO se descuenta aquí: el total de la bolsa refleja el saldo
        // real de la cuenta 14 (SUM(débito − crédito)). Esa MO se reclasifica cuando Contabilidad
        // aplica su plano de apoyo (origen='ajuste_plano'), que acredita la 14 y baja el saldo real.

        return $out;
    }

    /** NIT de SECAR: su saldo (reverso) se cruza FIFO contra los terceros más antiguos. */
    public const NIT_SECAR = '890319324';

    /**
     * Prefijo de cuenta de la BOLSA DE OTROS COSTOS: solo 1420xx. Las demás 14xx (p. ej. 1455xx,
     * inventario/cruce como 14552599 "Materiales y repuestos AA" o 14552505) pertenecen al flujo de
     * inventario en tránsito, NO a la bolsa de otros costos, así que se excluyen del disponible, del
     * detalle por cuenta, del cruce (U.N., cuenta) y del plano que se genera de ahí. Siguen cargándose
     * en el importador (para inventario en tránsito); solo se excluyen del cálculo de la bolsa.
     */
    public const PREFIJO_BOLSA = '1420';

    /**
     * Detalle por DOCUMENTO de las bolsas, para la tabla plana de "Detalle por cuenta". Una fila por
     * (UN, cuenta, tercero, DOCUMENTO) con: fecha del movimiento (fecha_docto), nombre del proyecto,
     * auxiliar (cuenta) y su descripción, NIT, razón social, documento y el remanente de ESE documento
     * tras el CRUCE FIFO por (U.N., cuenta).
     *
     * IMPORTANTE: el cruce consume los documentos más ANTIGUOS primero (quedan en $0 y se ocultan); los
     * que sobreviven son los más RECIENTES y cada fila muestra la fecha/documento/saldo de ese documento
     * real, nunca la fecha del más antiguo con el saldo agregado. El saldo de la fila = el remanente del
     * documento después del cruce. También trae el "a distribuir"/observaciones guardados por documento
     * (default = saldo). NO cambia los totales por cuenta: el cruce solo reatribuye el mismo neto.
     *
     * @return array<string, array<int, array<string,mixed>>>  [un_codigo => líneas]
     */
    private function detalleBolsaTercerosRaw(array $codigos, int $periodo, int $anio, int $mes, string $vista = 'todo', ?array &$extraido = null): array
    {
        if (empty($codigos)) {
            if ($extraido !== null) { $extraido = []; }
            return [];
        }
        $homol = Homologacion::mapaEn($periodo);
        $ventana = $vista === 'mes'
            ? function ($q) use ($anio, $mes) { $q->where('anio', $anio)->where('mes', $mes); }
            : function ($q) use ($anio, $mes) {
                $q->where('anio', '<', $anio)
                  ->orWhere(fn ($q2) => $q2->where('anio', $anio)->where('mes', '<=', $mes));
            };

        // Grano por DOCUMENTO real: se agrupa también por tipo/numero de documento y fecha, para que cada
        // fila sea un movimiento concreto (y su remanente tras el cruce), no un agregado por tercero.
        $filas = RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
            ->where('cuenta_contable', 'like', self::PREFIJO_BOLSA.'%') // solo 1420xx (otras 14xx son inventario en tránsito)
            ->whereIn('codigo_proyecto', $codigos)
            ->where($ventana)
            ->selectRaw('codigo_proyecto, cuenta_contable, tercero_dcto, razon_social, tipo_documento, documento, fecha_docto, '
                . 'MAX(nombre_proyecto) as nombre_proyecto, MAX(descripcion) as descripcion, '
                . 'MIN(anio*100+mes) as periodo, MIN(id) as min_id, SUM(estado_er) as saldo_er')
            ->groupBy('codigo_proyecto', 'cuenta_contable', 'tercero_dcto', 'razon_social', 'tipo_documento', 'documento', 'fecha_docto')
            ->havingRaw('ABS(SUM(estado_er)) > 0.5')
            ->get();

        $nombreUn = UnBolsa::whereIn('codigo', $codigos)->pluck('nombre', 'codigo');
        // Departamento de cada U.N. de bolsa. La MO (sueldo + SS) de una persona solo puede extraerse de
        // líneas de bolsas de SU MISMO departamento: así la SS de personal de mantenimiento no se descuenta
        // de fondos (Colpensiones, EPS…) que aparecen en obras de instalaciones (y viceversa).
        $deptoDeUn = UnBolsa::pluck('departamento', 'codigo');

        $terceroMo = \App\Models\TerceroManoObra::where('activo', true)->pluck('cedula')
            ->merge(\App\Models\ManoObraDirecta::where('activo', true)->pluck('cedula'))
            ->map(fn ($c) => trim((string) $c))->filter()->flip(); // solo para el orden del cruce FIFO (flag 'mo')
        $cuentasMo = array_flip(\App\Services\RedistribucionMoEspecialService::CUENTAS_MO);
        // Personal de APOYO (maestro ManoObraDirecta). Su MO viene reversada en el cierre (neto 0 por
        // tercero), así que en el cruce FIFO debe consumirse PRIMERO para que su reverso limpie SU
        // propio cargo (y no el de un operativo más antiguo) y así NO aparezca en otros costos.
        $apoyoCed = \App\Models\ManoObraDirecta::where('activo', true)->pluck('cedula')
            ->map(fn ($c) => trim((string) $c))->filter()->flip();

        // Lo que la bolsa EXTRAE como "Mano de obra del personal" es EXACTAMENTE lo que la tarjeta reparte
        // por persona (manoObraDirectaPorPersona). Usamos su MISMO desglose (un, cuenta, tercero) para
        // descontarlo del detalle → el total del detalle = "Otros costos" de la tarjeta. Cubre el sueldo
        // (tercero = persona) y la seguridad social / parafiscales (tercero = fondo/entidad), ya cruzados.
        // El SUELDO va en su línea exacta (un, cuenta, tercero). El tercero se identifica igual que en
        // la tarjeta: cédula/NIT si el financiero la trae, si no el NOMBRE (en producción suele venir el
        // nombre en la razón social, sin cédula). La SEGURIDAD SOCIAL va por FONDO/entidad (COLPENSIONES,
        // EPS…): la tarjeta la ubica en la UN del salario, pero en la bolsa esa entidad puede estar en otra
        // UN/cuenta, así que se descuenta de CUALQUIER línea de ese fondo. Como la SS sale de la
        // autoliquidación (otra tabla), el fondo puede venir por NIT o por NOMBRE según cada fuente: se
        // indexa por ambos alias hacia una misma bolsa restante para poder cruzarlo con la línea.
        $extraerSalario = [];   // [un|cuenta|tercero => sueldo por descontar] (se drena entre líneas)
        $salKeyCed = [];        // [un|cuenta|tercero => cédula] para atribuir lo extraído a cada persona
        $ssPool  = [];          // [depto => [idFondo => SS restante del maestro para ese fondo]]
        $ssAlias = [];          // [depto => [NIT|NOMBRE => idFondo]]
        $ssContrib = [];        // [depto => [idFondo => [cédula => SS aportada]]] para repartir lo extraído
        $ssSeq   = 0;
        $extraidoPorCed = [];   // [cédula => mano de obra REALMENTE descontada del detalle]
        foreach ($this->manoObraDirectaPorPersona($codigos, $anio, $mes) as $ced => $per) {
            $ced = (string) $ced;
            foreach (($per['buckets'] ?? []) as $b) {
                if (($b['tipo'] ?? '') === 'ss') {
                    // Depto de la persona = el de la U.N. de su salario (ahí ubica la SS la tarjeta). La SS
                    // solo se drenará de líneas de ese mismo departamento.
                    $dep = (string) ($deptoDeUn[(string) $b['un']] ?? '');
                    $nit = trim((string) ($b['tercero_nit'] ?? ''));
                    $nom = trim((string) ($b['tercero_nom'] ?? ''));
                    if ($nit === '' && $nom === '') { $nom = trim((string) $b['tercero']); }
                    $cid = $ssAlias[$dep][$nit] ?? ($ssAlias[$dep][$nom] ?? null);
                    if ($cid === null) { $cid = 'f'.(++$ssSeq); }
                    if ($nit !== '') { $ssAlias[$dep][$nit] = $cid; }
                    if ($nom !== '') { $ssAlias[$dep][$nom] = $cid; }
                    $ssPool[$dep][$cid] = ($ssPool[$dep][$cid] ?? 0.0) + (float) $b['monto'];
                    $ssContrib[$dep][$cid][$ced] = ($ssContrib[$dep][$cid][$ced] ?? 0.0) + (float) $b['monto'];
                } else {
                    $k = trim((string) $b['un']).'|'.trim((string) $b['cuenta']).'|'.trim((string) $b['tercero']);
                    $extraerSalario[$k] = ($extraerSalario[$k] ?? 0.0) + (float) $b['monto'];
                    $salKeyCed[$k] = $ced;
                }
            }
        }

        // Agrupar por la llave del cruce (U.N., cuenta) = (codigo_proyecto, cuenta_contable). TODO el
        // cruce se hace dentro de esta llave: NUNCA se cruza entre distintas U.N. aunque compartan la
        // misma cuenta contable.
        $porCuenta = [];
        foreach ($filas as $f) {
            $un = (string) $f->codigo_proyecto; $cuenta = (string) $f->cuenta_contable;
            $key = $un.'|'.$cuenta;
            $fecha = $f->fecha_docto ? substr((string) $f->fecha_docto, 0, 10) : null;
            $ord = $fecha ? (int) str_replace('-', '', $fecha) : ((int) $f->periodo) * 100; // FIFO: lo más antiguo primero
            // Documento completo TIPO-NÚMERO con el número a 8 dígitos (ej. CCC-00002462). Si BIABLE ya
            // trae el documento completo en un solo campo (con prefijo de letras), se deja tal cual.
            $docCompleto = $this->documentoCompleto((string) $f->tipo_documento, (string) $f->documento);
            $porCuenta[$key][] = [
                'un'             => $un,
                'cuenta'         => $cuenta,
                'tercero_dcto'   => trim((string) $f->tercero_dcto),
                'razon_social'   => trim((string) $f->razon_social),
                'nombre_proyecto'=> (string) $f->nombre_proyecto,
                'descripcion'    => (string) $f->descripcion,
                'documento'      => $docCompleto,
                'fecha'          => $fecha,
                'ord'            => $ord,
                'min_id'         => (int) $f->min_id, // desempate estable del FIFO
                'mo'             => isset($cuentasMo[$cuenta]) || isset($terceroMo[trim((string) $f->tercero_dcto)]), // entra al cruce FIFO
                'apoyo'          => isset($apoyoCed[trim((string) $f->tercero_dcto)]), // apoyo: se cruza primero
                'saldo'          => round(-1 * (float) $f->saldo_er, 2), // Libro 1 = débito − crédito
            ];
        }

        // "A distribuir"/observaciones guardados (BolsaMonto): se cargan TODOS de una vez y se agrupan por
        // (UN, cuenta), en vez de una consulta por cada (UN, cuenta) dentro del loop (antes era N+1).
        $bolsaMontos = BolsaMonto::where('mes', $mes)->where('anio', $anio)
            ->whereIn('un_codigo', $codigos)->get()
            ->groupBy(fn ($m) => (string) $m->un_codigo.'|'.(string) $m->cuenta_14);

        $out = [];
        foreach ($porCuenta as $terceros) {
            $this->cruzarFifo($terceros); // reatribuye el neto: los negativos consumen FIFO los positivos más antiguos
            $cuenta = $terceros[0]['cuenta'];
            $un     = $terceros[0]['un'];
            $h      = $homol[$cuenta] ?? null;
            $nombreCuenta = $h->nombre ?? $terceros[0]['descripcion'];

            // "A distribuir"/observaciones guardados por (UN, cuenta, tercero, DOCUMENTO). Default: el saldo.
            $guardados = ($bolsaMontos[$un.'|'.$cuenta] ?? collect())
                ->keyBy(fn ($m) => (string) $m->tercero.'∷'.(string) $m->documento);

            foreach ($terceros as $t) {
                $saldo  = round((float) $t['saldo'], 2);
                $alerta = (bool) ($t['alerta'] ?? false); // neto negativo: reversado de más (solo lectura)
                // Descuenta lo que la tarjeta extrae como "Mano de obra del personal":
                //  · Sueldo de la persona del maestro: llave exacta (U.N., cuenta, persona).
                //  · Seguridad social / parafiscales del maestro: por FONDO (COLPENSIONES, EPS…), en
                //    cualquier línea de ese fondo (va donde BIABLE la posteó). Lo demás queda distribuible.
                if (! $alerta && $saldo > 0) {
                    // Mismo criterio de tercero que la tarjeta: cédula/NIT si viene, si no el NOMBRE.
                    $terc = trim((string) $t['tercero_dcto']) ?: trim((string) $t['razon_social']);
                    // 1) SUELDO del personal del maestro: llave exacta (U.N., cuenta, tercero). Se DRENA
                    //    entre las líneas de esa llave (puede haber varios documentos del mismo tercero).
                    $kSal = $un.'|'.$cuenta.'|'.$terc;
                    if (! empty($extraerSalario[$kSal])) {
                        $quita = min($saldo, (float) $extraerSalario[$kSal]);
                        $saldo = round($saldo - $quita, 2);
                        $extraerSalario[$kSal] -= $quita;
                        if ($quita > 0 && isset($salKeyCed[$kSal])) {
                            $c = $salKeyCed[$kSal];
                            $extraidoPorCed[$c] = ($extraidoPorCed[$c] ?? 0.0) + $quita;
                        }
                    }
                    // 2) SEGURIDAD SOCIAL / parafiscales del maestro: por FONDO (COLPENSIONES, EPS…),
                    //    ubicado por NIT o por NOMBRE. Se descuenta su parte de cualquier línea del fondo.
                    if ($saldo > 0) {
                        // Solo se drena del pool del departamento de ESTA U.N.: la SS de otro depto no toca.
                        $depL     = (string) ($deptoDeUn[(string) $un] ?? '');
                        $aliasDep = $ssAlias[$depL] ?? [];
                        $cid = $aliasDep[trim((string) $t['tercero_dcto'])] ?? ($aliasDep[trim((string) $t['razon_social'])] ?? null);
                        if ($cid !== null && ! empty($ssPool[$depL][$cid])) {
                            $q2    = min($saldo, (float) $ssPool[$depL][$cid]);
                            $saldo = round($saldo - $q2, 2);
                            $ssPool[$depL][$cid] -= $q2;
                            // Repartir lo descontado del fondo entre las personas que aportaron a él.
                            $contrib = $ssContrib[$depL][$cid] ?? [];
                            $sumC = array_sum($contrib);
                            if ($sumC > 0.005) {
                                foreach ($contrib as $c => $ap) {
                                    $extraidoPorCed[$c] = ($extraidoPorCed[$c] ?? 0.0) + $q2 * ($ap / $sumC);
                                }
                            }
                        }
                    }
                }
                $g      = $guardados[$t['tercero_dcto'].'∷'.$t['documento']] ?? null;
                // La alerta no se distribuye; en lo demás, por defecto se distribuye el saldo completo.
                $aDist  = $alerta ? 0.0 : ($g ? max(0.0, min($saldo, (float) $g->monto_distribuir)) : $saldo);
                $out[$un][] = [
                    'un_codigo'        => $un,
                    'un_nombre'        => (string) ($nombreUn[$un] ?? ''),
                    'fecha'            => $t['fecha'],
                    'nombre_proyecto'  => $t['nombre_proyecto'],
                    'cuenta_14'        => $cuenta,
                    // La cuenta es de MANO DE OBRA (nómina): se distribuye por la bolsa de mano de obra,
                    // NO como "otros costos". Se marca para poder ocultarla del detalle/Excel de otros costos.
                    'es_mo'            => isset($cuentasMo[$cuenta]),
                    'nombre'           => (string) $nombreCuenta,
                    'tercero_dcto'     => $t['tercero_dcto'],
                    'razon_social'     => $t['razon_social'] ?: $t['tercero_dcto'],
                    'documento'        => $t['documento'],
                    'saldo'            => $saldo,
                    'monto_distribuir' => round($aDist, 2),
                    'observaciones'    => (string) ($g->observaciones ?? ''),
                    'cero'             => ! $alerta && round($saldo) == 0,
                    'alerta'           => $alerta,
                    // Solicitud de reverso a contabilidad (solo aplica a líneas de reversado de más).
                    'reverso_solicitado' => $alerta && (bool) ($g->reverso_solicitado ?? false),
                    'reverso_destino'    => $alerta ? (string) ($g->reverso_destino ?? '') : '',
                    'ord'              => $t['ord'],
                    'min_id'           => $t['min_id'],
                ];
            }
        }

        // Orden dentro de cada UN: por cuenta y, dentro de la cuenta, del más antiguo al más reciente.
        foreach ($out as &$lineas) {
            usort($lineas, fn ($a, $b) => [$a['cuenta_14'], $a['ord'], $a['min_id']] <=> [$b['cuenta_14'], $b['ord'], $b['min_id']]);
        }
        unset($lineas);

        if ($extraido !== null) {
            $extraido = array_map(fn ($v) => round($v, 2), $extraidoPorCed);
        }

        return $out;
    }

    /**
     * CÓDIGOS DE OBRA CON SALDO POR DISTRIBUIR (el mismo criterio del listado de Distribución de
     * costos): obras con saldo NETO real en la cuenta 1420 (|SUM(débito − crédito)| redondeado ≥ $1)
     * al corte (acumulado por defecto, o solo el mes con vista='mes'), excluyendo las U.N. de bolsa.
     * Es la lista de proyectos "abiertos/parciales con saldo por distribuir" que ve Operaciones.
     *
     * @return array<int,string>
     */
    public function codigosConSaldoPorDistribuir(int $anio, int $mes, string $vista = 'todo'): array
    {
        $q = RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
            ->where('cuenta_contable', 'like', self::PREFIJO_BOLSA.'%') // solo 1420 (lo que se distribuye)
            ->selectRaw('codigo_proyecto, SUM(estado_er) as neto')
            ->groupBy('codigo_proyecto')
            ->havingRaw('ROUND(ABS(SUM(estado_er)), 0) >= 1');          // |neto| ≥ $1 (sin $0 ni centavos)
        if ($vista === 'mes') {
            $q->where('anio', $anio)->where('mes', $mes);
        } else {
            $q->where(fn ($x) => $x->where('anio', '<', $anio)
                ->orWhere(fn ($s) => $s->where('anio', $anio)->where('mes', '<=', $mes)));
        }

        $bolsas = array_flip(UnBolsa::codigos()); // las bolsas de área no son obras
        return array_values(array_filter(
            $q->pluck('codigo_proyecto')->all(),
            fn ($c) => ! isset($bolsas[(string) $c])
        ));
    }

    /**
     * ESQUEMA DE COSTOS POR OBRA (P&L para gerencia), ACUMULADO al corte (mes/año). Por cada obra con
     * ingreso o costo reconocido devuelve: ingreso (cuenta 41), el costo reconocido (cuenta 61) abierto
     * por categoría/estructura (MOI, EQU-MAT-SUM, MOE, MOFIJAOPER, OTROS COSTO), el total costo, el
     * margen de contribución y el MC%. Clasifica cada línea de la 61 triangulando su cuenta 14 (en la
     * descripción) con la homologación vigente al corte — el mismo criterio del resumen por tipo.
     *
     * @return array<string, array{ingreso:float,cat:array<string,float>,total_costo:float,mc:float,mc_pct:?float}>
     */
    /**
     * @param bool $soloMes  false (por defecto) = ACUMULADO al corte (todo lo ≤ mes/año); true = solo
     *                       el movimiento de ESE mes/año (para ver cómo va el mes aparte del acumulado).
     */
    public function esquemaPorObra(int $anio, int $mes, bool $soloMes = false): array
    {
        $periodoContable = Homologacion::periodo($anio, $mes);
        $mapa14 = Homologacion::vigentesEn($periodoContable)
            ->get(['cuenta_14', 'cuenta_61', 'estructura'])
            ->keyBy(fn ($h) => (string) $h->cuenta_14);

        $extraer14 = function ($desc) {
            if (! $desc) return null;
            return preg_match('/(\d{6,})\s*$/', trim((string) $desc), $m) ? $m[1] : null;
        };

        $corte = $soloMes
            ? function ($q) use ($anio, $mes) {
                $q->where('anio', $anio)->where('mes', $mes);
            }
            : function ($q) use ($anio, $mes) {
                $q->where('anio', '<', $anio)
                  ->orWhere(fn ($s) => $s->where('anio', $anio)->where('mes', '<=', $mes));
            };

        // Ingreso acumulado (cuenta 41) por obra.
        $ingreso = RegistroFinanciero::where('cuenta_mayor', 'Ingreso')->where($corte)
            ->selectRaw('codigo_proyecto, SUM(estado_er) as t')
            ->groupBy('codigo_proyecto')->pluck('t', 'codigo_proyecto');

        // Costo reconocido acumulado (cuenta 61) por obra + cuenta + descripción (para triangular la 14).
        $costo = RegistroFinanciero::where('cuenta_mayor', 'Costos aplicados')->where($corte)
            ->selectRaw('codigo_proyecto, descripcion, SUM(estado_er) as t')
            ->groupBy('codigo_proyecto', 'descripcion')->get();

        $out = [];
        $nueva = function () {
            $cat = [];
            foreach (self::CATEGORIAS as $ck => $cl) $cat[$ck] = 0.0;
            return ['ingreso' => 0.0, 'cat' => $cat, 'total_costo' => 0.0, 'mc' => 0.0, 'mc_pct' => null];
        };

        foreach ($ingreso as $cod => $val) {
            $cod = (string) $cod;
            $out[$cod] ??= $nueva();
            $out[$cod]['ingreso'] += (float) $val;
        }

        foreach ($costo as $r) {
            $cod = (string) $r->codigo_proyecto;
            $out[$cod] ??= $nueva();
            $c14 = $extraer14($r->descripcion);
            $ck  = ($c14 && isset($mapa14[$c14])) ? (string) $mapa14[$c14]->estructura : 'OTROS COSTO';
            if (! isset(self::CATEGORIAS[$ck])) $ck = 'OTROS COSTO';
            $out[$cod]['cat'][$ck] += abs((float) $r->t);
        }

        foreach ($out as $cod => &$o) {
            $o['total_costo'] = array_sum($o['cat']);
            $o['mc']          = $o['ingreso'] - $o['total_costo'];
            $o['mc_pct']      = abs($o['ingreso']) > 0.5 ? round($o['mc'] / $o['ingreso'] * 100, 1) : null;
        }
        unset($o);

        return $out;
    }

    /**
     * MANO DE OBRA FIJA (SUPERVISORES) distribuida por Operaciones, acumulada al corte (mes/año): suma de
     * ManoObraAsignacion de las bolsas de MO (otros costos de mano de obra) por obra de destino. Es el
     * valor que Operaciones envió para registrar en el plano (el que el plano postea en la cuenta 61).
     *
     * @param array<int,string>|null $codigos Obras a incluir; null = todas.
     * @return array<string,float> obra_destino => monto distribuido
     */
    public function moSupervisoresPorObra(int $anio, int $mes, ?array $codigos = null, bool $soloMes = false): array
    {
        $moUns = UnBolsa::where('activo', true)->pluck('codigo')->all();
        if (empty($moUns)) {
            return [];
        }

        $q = ManoObraAsignacion::whereIn('bolsa_un', $moUns)
            ->when($soloMes,
                fn ($x) => $x->where('anio', $anio)->where('mes', $mes),
                fn ($x) => $x->where(function ($s) use ($anio, $mes) {
                    $s->where('anio', '<', $anio)
                      ->orWhere(fn ($t) => $t->where('anio', $anio)->where('mes', '<=', $mes));
                }));
        if ($codigos !== null) {
            $q->whereIn('obra_destino', $codigos);
        }

        return $q->selectRaw('obra_destino, SUM(monto) as t')
            ->groupBy('obra_destino')
            ->pluck('t', 'obra_destino')
            ->map(fn ($v) => (float) $v)
            ->all();
    }

    /**
     * PROVISIONES (cuenta 26) tras el MISMO cruce FIFO que la cuenta 14. Dentro de cada llave
     * (U.N., cuenta) el crédito de SECAR y todos los negativos forman un pool que consume los débitos
     * de cada tercero y de la mano de obra (directa + apoyo) en FIFO: primero fecha_docto NULL (más
     * antiguos), luego fecha_docto ASC, desempate período ASC e id ASC; la MO se consume primero. Lo
     * que sobrevive es el saldo REAL de provisión. NUNCA se cruza entre distintas U.N.
     *
     * Devuelve una fila por (U.N., cuenta, tercero) con saldo superviviente (≠ 0); el llamador agrega
     * por obra (U.N.) o por tercero y arma el desglose por cuenta/tercero.
     *
     * @param array<int,string> $codigos U.N. a incluir (ya filtradas por departamento si aplica).
     * @return array<int, array{un:string,nombre_proyecto:string,cuenta:string,tercero_dcto:string,razon_social:string,saldo:float}>
     */
    public function provisionesCruzadas(array $codigos, int $anio, int $mes): array
    {
        if (empty($codigos)) {
            return [];
        }

        // Acumulado al corte (mismo criterio de ventana que los saldos de la 14).
        $filas = RegistroFinanciero::where('cuenta_mayor', 'Provisiones')
            ->whereIn('codigo_proyecto', $codigos)
            ->where(function ($q) use ($anio, $mes) {
                $q->where('anio', '<', $anio)
                  ->orWhere(fn ($s) => $s->where('anio', $anio)->where('mes', '<=', $mes));
            })
            ->selectRaw('codigo_proyecto, cuenta_contable, tercero_dcto, razon_social, tipo_documento, documento, fecha_docto, '
                . 'MAX(nombre_proyecto) as nombre_proyecto, MIN(anio*100+mes) as periodo, MIN(id) as min_id, '
                . 'SUM(valor_debito) as deb, SUM(valor_credito) as cred')
            ->groupBy('codigo_proyecto', 'cuenta_contable', 'tercero_dcto', 'razon_social', 'tipo_documento', 'documento', 'fecha_docto')
            ->havingRaw('ABS(SUM(valor_debito) - SUM(valor_credito)) > 0.5')
            ->get();

        // Mano de obra (directa + apoyo) por tercero: sus débitos entran al cruce y se consumen primero.
        $terceroMo = \App\Models\TerceroManoObra::where('activo', true)->pluck('cedula')
            ->merge(\App\Models\ManoObraDirecta::where('activo', true)->pluck('cedula'))
            ->map(fn ($c) => trim((string) $c))->filter()->flip();
        $cuentasMo = array_flip(\App\Services\RedistribucionMoEspecialService::CUENTAS_MO);

        // Agrupar por la llave del cruce (U.N., cuenta) = (codigo_proyecto, cuenta_contable).
        $porCuenta = [];
        foreach ($filas as $f) {
            $un = (string) $f->codigo_proyecto; $cuenta = (string) $f->cuenta_contable;
            $key = $un.'|'.$cuenta;
            $fecha = $f->fecha_docto ? substr((string) $f->fecha_docto, 0, 10) : null;
            $ord = $fecha ? (int) str_replace('-', '', $fecha) : ((int) $f->periodo) * 100; // FIFO: NULL (período) primero
            $tercero = trim((string) $f->tercero_dcto);
            $porCuenta[$key][] = [
                'un'              => $un,
                'cuenta'          => $cuenta,
                'tercero_dcto'    => $tercero,
                'razon_social'    => trim((string) $f->razon_social),
                'nombre_proyecto' => (string) $f->nombre_proyecto,
                'ord'             => $ord,
                'min_id'          => (int) $f->min_id,
                'mo'              => isset($cuentasMo[$cuenta]) || isset($terceroMo[$tercero]),
                'saldo'           => round((float) $f->deb - (float) $f->cred, 2), // Libro 1 = débito − crédito
            ];
        }

        $out = [];
        foreach ($porCuenta as $terceros) {
            $this->cruzarFifo($terceros); // mismo cruce que la 14: los negativos/SECAR consumen FIFO los débitos
            foreach ($terceros as $t) {
                if (round((float) $t['saldo'], 2) == 0.0 && empty($t['alerta'])) {
                    continue; // consumido por el cruce
                }
                $out[] = [
                    'un'              => $t['un'],
                    'nombre_proyecto' => $t['nombre_proyecto'],
                    'cuenta'          => $t['cuenta'],
                    'tercero_dcto'    => $t['tercero_dcto'],
                    'razon_social'    => $t['razon_social'],
                    'saldo'           => round((float) $t['saldo'], 2),
                ];
            }
        }

        return $out;
    }

    /**
     * Cruce FIFO GENERAL dentro de una (U.N., cuenta) (modifica $terceros por referencia). El llamador
     * ya agrupa por esa llave, así que aquí nunca se mezclan terceros de distintas U.N.
     *
     * TODOS los saldos negativos de la (U.N., cuenta) (de cualquier tercero, no solo SECAR) forman un "pool"
     * que consume los saldos positivos dejándolos en $0 a medida que los absorbe. El orden de consumo es:
     * PRIMERO la mano de obra (líneas con 'mo', que no se listan) y luego el resto; dentro de cada grupo,
     * del más ANTIGUO al más reciente (por 'ord', desempate 'min_id'). Así el reverso de SECAR se respalda
     * primero contra la mano de obra. Lo que queda en los positivos NO-MO es el saldo real por tercero:
     * esas son las líneas que ve operaciones. El neto de la cuenta NO cambia: solo se reatribuye.
     *
     * Si los positivos no alcanzan a cubrir el pool (la cuenta neta negativo), el sobrante se marca en
     * UNA línea como ALERTA de solo lectura ("reversado de más — revisar con contabilidad"), nunca como
     * saldo a distribuir.
     */
    private function cruzarFifo(array &$terceros): void
    {
        // 1) Pool con TODOS los negativos (cualquier tercero); se consumen (quedan en $0).
        $pool   = 0.0;
        $idxNeg = [];
        foreach ($terceros as $i => $t) {
            $terceros[$i]['alerta'] = false;
            if ($t['saldo'] < -0.005) {
                $pool += -$t['saldo'];
                $terceros[$i]['saldo'] = 0.0;
                $idxNeg[] = $i;
            }
        }
        if ($pool <= 0.5) return;

        // 2) Positivos: PRIMERO la mano de obra (para que el reverso de SECAR la consuma antes que a los
        //    otros costos y la MO quede en $0), y luego el resto; dentro de cada grupo, del más antiguo al
        //    más reciente. Como el neto de la (U.N., cuenta) no cambia con el orden, Instalaciones no se
        //    mueve: solo cambia qué positivo sobrevive (otros costos) y cuál se consume (MO).
        $orden = [];
        foreach ($terceros as $i => $t) {
            if ($t['saldo'] > 0.005) $orden[] = $i;
        }
        // APOYO primero (su reverso limpia su propio cargo → no aparece), luego el resto de MO, y dentro
        // de cada grupo del más antiguo al más reciente.
        usort($orden, fn ($a, $b) =>
            [empty($terceros[$a]['apoyo']) ? 1 : 0, empty($terceros[$a]['mo']) ? 1 : 0, $terceros[$a]['ord'], $terceros[$a]['min_id']]
            <=> [empty($terceros[$b]['apoyo']) ? 1 : 0, empty($terceros[$b]['mo']) ? 1 : 0, $terceros[$b]['ord'], $terceros[$b]['min_id']]);

        // 3) El pool absorbe los positivos; la mano de obra primero, luego el resto por antigüedad.
        foreach ($orden as $i) {
            if ($pool <= 0.5) break;
            $consumir = min($terceros[$i]['saldo'], $pool);
            $terceros[$i]['saldo'] = round($terceros[$i]['saldo'] - $consumir, 2);
            $pool = round($pool - $consumir, 2);
        }

        // 5) Sobrante del pool (positivos insuficientes) = cuenta neta negativo → ALERTA de solo lectura.
        if ($pool > 0.5) {
            // Lo lleva una línea negativa VISIBLE (no de MO, que no se lista) y la MÁS RECIENTE, para que
            // el reversado real quede sobre un tercero que operaciones sí ve (p. ej. SECAR).
            $candidatos = array_values(array_filter($idxNeg, fn ($i) => empty($terceros[$i]['mo'])));
            if (empty($candidatos)) $candidatos = $idxNeg;
            $destino = null;
            foreach ($candidatos as $i) {
                if ($destino === null
                    || [$terceros[$i]['ord'], $terceros[$i]['min_id']] > [$terceros[$destino]['ord'], $terceros[$destino]['min_id']]) {
                    $destino = $i;
                }
            }
            if ($destino !== null) {
                $terceros[$destino]['saldo']  = round(-$pool, 2);
                $terceros[$destino]['alerta'] = true;
            }
        }
    }

    /**
     * Documento completo para mostrar: TIPO-NÚMERO con el número a 8 dígitos (ej. CCC-00002462).
     * Si BIABLE ya trae el documento completo en un solo campo (número con prefijo de letras, p. ej.
     * "FSP-26352"), se deja tal cual. Sin tipo, solo el número; sin número, solo el tipo.
     */
    private function documentoCompleto(string $tipo, string $numero): string
    {
        $tipo = trim($tipo); $numero = trim($numero);
        if ($numero === '') return $tipo;
        if (preg_match('/[A-Za-z]/', $numero)) return $numero; // ya viene completo en un solo campo
        if ($tipo === '') return $numero;
        return $tipo.'-'.str_pad($numero, 8, '0', STR_PAD_LEFT);
    }

    /** Desglose de un conjunto de líneas de bolsa en los tres componentes. */
    public function componentesDe(array $lineas): array
    {
        $comp = [];
        foreach (self::COMPONENTES as $key => $def) {
            $comp[$key] = ['label' => $def['label'], 'color' => $def['color'], 'monto' => 0.0];
        }
        foreach ($lineas as $l) {
            $est = $l['estructura'] ?? 'OTROS COSTO';
            $bucket = 'otros';
            foreach (self::COMPONENTES as $key => $def) {
                if (in_array($est, $def['estructuras'], true)) {
                    $bucket = $key;
                    break;
                }
            }
            $comp[$bucket]['monto'] += (float) $l['pendiente'];
        }
        foreach ($comp as &$c) {
            $c['monto'] = round($c['monto'], 2);
        }
        unset($c);
        return $comp;
    }

    // ───────────────────────── Reparto FIFO ─────────────────────────

    /**
     * Reparte un tope entre cuentas 14 dando prioridad a las MÁS ANTIGUAS (FIFO),
     * aplicando el SALDO COMPLETO de cada cuenta (nunca una fracción) y sin exceder
     * el saldo abierto. Una cuenta que no cabe entera en el tope restante se SALTA y
     * se sigue distribuyendo con las siguientes que sí caben.
     *
     * @param array $lineas  [ ['cuenta_14'=>string,'periodo'=>int,'monto'=>float], ... ]
     * @return array [cuenta_14 => monto_asignado]
     */
    public function repartoFifo(array $lineas, float $tope): array
    {
        usort($lineas, fn ($a, $b) => $a['periodo'] <=> $b['periodo']);
        $restante = max(0.0, $tope);
        $asignado = [];
        foreach ($lineas as $l) {
            if ($restante <= 0.5) {
                break;
            }
            $monto = (float) $l['monto'];
            if ($monto <= 0.5) {
                continue;
            }
            if ($monto > $restante + 0.5) {
                continue; // no cabe entera: se salta y se sigue distribuyendo
            }
            $asignado[$l['cuenta_14']] = ($asignado[$l['cuenta_14']] ?? 0) + $monto;
            $restante -= $monto;
        }
        return $asignado;
    }

    /**
     * Reparte un monto entre cuentas 14 en FIFO, permitiendo consumir la ÚLTIMA
     * cuenta de forma PARCIAL (para no perder pesos cuando el monto no calza justo
     * con ningún saldo). Se usa al bajar una asignación de bolsa a cuentas reales.
     *
     * @return array [cuenta_14 => monto_asignado]
     */
    public function repartoFifoParcial(array $lineas, float $monto): array
    {
        usort($lineas, fn ($a, $b) => $a['periodo'] <=> $b['periodo']);
        $restante = max(0.0, $monto);
        $asignado = [];
        foreach ($lineas as $l) {
            if ($restante <= 0.005) {
                break;
            }
            $disp = (float) $l['monto'];
            if ($disp <= 0.005) {
                continue;
            }
            $usar = min($disp, $restante);
            $asignado[$l['cuenta_14']] = ($asignado[$l['cuenta_14']] ?? 0) + $usar;
            $restante -= $usar;
        }
        return $asignado;
    }

    /**
     * Drena $monto de un pool de saldos por cuenta (FIFO, la última parcial),
     * MUTANDO el pool (se pasa por referencia) para consumir el saldo de forma
     * acumulada entre varias llamadas. Devuelve [cuenta_14 => monto_drenado].
     */
    public function drenarFifo(array &$pool, float $monto): array
    {
        usort($pool, fn ($a, $b) => $a['periodo'] <=> $b['periodo']);
        $restante = max(0.0, $monto);
        $out = [];
        foreach ($pool as $i => $l) {
            if ($restante <= 0.005) {
                break;
            }
            $disp = (float) $l['monto'];
            if ($disp <= 0.005) {
                continue;
            }
            $usar = min($disp, $restante);
            $out[$l['cuenta_14']] = ($out[$l['cuenta_14']] ?? 0) + $usar;
            $pool[$i]['monto'] = $disp - $usar;
            $restante -= $usar;
        }
        return $out;
    }

    // ───────────────────────── Sumas de saldos ─────────────────────────

    public function sumaMes(string $cuentaMayor, int $anio, int $mes, ?array $codigos = null)
    {
        $q = RegistroFinanciero::where('cuenta_mayor', $cuentaMayor)
            ->where('anio', $anio)->where('mes', $mes);
        if ($codigos !== null) {
            $q->whereIn('codigo_proyecto', $codigos);
        }
        return $q->selectRaw('codigo_proyecto, SUM(estado_er) as total')
            ->groupBy('codigo_proyecto')->pluck('total', 'codigo_proyecto');
    }

    public function sumaAcum(string $cuentaMayor, int $anio, int $mes, ?array $codigos = null)
    {
        $q = RegistroFinanciero::where('cuenta_mayor', $cuentaMayor);
        if ($codigos !== null) {
            $q->whereIn('codigo_proyecto', $codigos);
        }
        return $q->where(function ($q) use ($anio, $mes) {
                $q->where('anio', '<', $anio)
                  ->orWhere(function ($q2) use ($anio, $mes) {
                      $q2->where('anio', $anio)->where('mes', '<=', $mes);
                  });
            })
            ->selectRaw('codigo_proyecto, SUM(estado_er) as total')
            ->groupBy('codigo_proyecto')->pluck('total', 'codigo_proyecto');
    }

    // ───────────────────────── Márgenes y semáforo ─────────────────────────

    /**
     * Calcula todos los indicadores de margen y el semáforo de una obra. Recibe el
     * arreglo por referencia (mismo contrato que tenían los controladores).
     */
    public function calcularMargenes(array &$o): void
    {
        $ingMes  = $o['ingreso_mes'];
        $ingAcum = $o['ingreso_acum'];
        // Costo que se está moviendo 14→6 este mes: aplicaciones propias + provisiones
        // + lo asignado desde bolsas de área a esta obra.
        $sumBolsa = (float) ($o['sum_bolsa'] ?? 0);

        $o['margen_mes'] = $ingMes != 0
            ? round(($ingMes - $o['costo_apl_mes']) / $ingMes * 100, 1) : null;
        $o['margen_acum'] = $ingAcum != 0
            ? round(($ingAcum - $o['costo_apl_acum']) / $ingAcum * 100, 1) : null;
        $o['margen_proy'] = $ingAcum != 0
            ? round(($ingAcum - ($o['costo_apl_acum'] + $o['sum_aplicar'] + $o['sum_prov'] + $sumBolsa)) / $ingAcum * 100, 1) : null;

        // Estado de avance (acumulado al mes anterior)
        $o['fact_acum_rec']     = $ingAcum - $ingMes;
        $o['costo_acum_rec']    = $o['costo_apl_acum'] - $o['costo_apl_mes'];
        $o['margen_acum_pesos'] = $o['fact_acum_rec'] - $o['costo_acum_rec'];
        $o['mc_pct_acum']       = $o['fact_acum_rec'] != 0
            ? round((1 - $o['costo_acum_rec'] / $o['fact_acum_rec']) * 100, 1) : null;

        // Rentabilidad del mes (el JS recalcula MC al aplicar 14→6 y al asignar bolsas).
        // La provisión NO reclasifica la 14: reconoce el costo directo en la 61 contra la
        // provisión de la 26 (61→26), pero igual cuenta como costo del mes y afecta el margen.
        $o['costo_mes_c6']      = $o['costo_apl_mes'];
        $o['aplicado_mes']      = $o['sum_aplicar'] + $sumBolsa;   // 14→6 real
        $o['costo_sin_aplicar'] = $o['sum_prov'];                   // provisiones (61→26)
        $costoMesTotal          = $o['costo_apl_mes'] + $o['aplicado_mes'] + $o['costo_sin_aplicar'];
        $o['mc_mes_pesos']      = $ingMes - $costoMesTotal;
        $o['mc_mes_pct']        = $ingMes != 0 ? round($o['mc_mes_pesos'] / $ingMes * 100, 1) : null;

        // Acumulado de CIERRE: llega hasta el mes que se está distribuyendo INCLUYENDO esta
        // distribución (lo aplicado 14→6 y la provisión), para ver cómo cierra el acumulado.
        // El JS lo recalcula en vivo cuando cambian los montos a aplicar.
        $o['costo_acum_cierre']        = $o['costo_apl_acum'] + $o['aplicado_mes'] + $o['costo_sin_aplicar'];
        $o['margen_acum_cierre_pesos'] = $ingAcum - $o['costo_acum_cierre'];
        $o['mc_acum_cierre_pct']       = $ingAcum != 0
            ? round($o['margen_acum_cierre_pesos'] / $ingAcum * 100, 1) : null;

        // Proyección (oferta comercial vs realidad)
        $valorOferta  = $o['valor_oferta'];
        $costoPresup  = $o['costo_presup'];
        $factTotal    = $ingAcum;
        $costoAcumTot = $o['costo_apl_acum'];
        // Costo total proyectado = costo acumulado reconocido (cuenta 6) + lo que sigue pendiente en
        // la cuenta 14 (inventario en tránsito propio y de almacén) + los OTROS COSTOS distribuidos
        // al proyecto desde las bolsas de área (sum_bolsa, otra UN: no está en inventario_obra) + las
        // PROVISIONES incluidas (viven en el modelo Provision, tampoco están en la 14). sum_aplicar NO
        // se suma: reclasifica la 14 propia del proyecto y ya está contado en inventario_obra.
        $costoTotal   = $costoAcumTot + $o['inventario_obra'] + $o['inventario_almacen']
                      + $sumBolsa + (float) ($o['sum_prov'] ?? 0);

        $o['pr_valor_oferta'] = $valorOferta;
        $o['pr_dif_facturar'] = $valorOferta - $factTotal;
        $o['pr_avance_fact']  = $valorOferta != 0 ? round($factTotal / $valorOferta * 100, 1) : null;
        $o['pr_inv_obra']     = $o['inventario_obra'];
        $o['pr_inv_almacen']  = $o['inventario_almacen'];
        $o['pr_costo_total']  = $costoTotal;
        $o['pr_mc_ofertado']  = $o['ofertado'];
        $o['pr_mc_proy']      = $valorOferta != 0 ? round(($valorOferta - $costoTotal) / $valorOferta * 100, 1) : null;
        $o['pr_costo_presup'] = $costoPresup;
        $o['pr_avance_ejec']  = $costoPresup != 0 ? round($costoTotal / $costoPresup * 100, 1) : null;

        $of = $o['ofertado'];
        if ($of === null || $o['margen_acum'] === null) {
            $o['semaforo'] = 'gris';  $o['orden_sem'] = 3;
        } elseif ($o['margen_acum'] < $of) {
            $o['semaforo'] = 'rojo';  $o['orden_sem'] = 0;
        } elseif ($o['margen_proy'] !== null && $o['margen_proy'] < $of) {
            $o['semaforo'] = 'ambar'; $o['orden_sem'] = 1;
        } else {
            $o['semaforo'] = 'verde'; $o['orden_sem'] = 2;
        }
    }

    public function normalizarMargen($v): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        $v = (float) $v;
        if (abs($v) <= 1.5) {
            $v = $v * 100;
        }
        return round($v, 1);
    }

    public function tipoObra(string $cod): string
    {
        $c = strtoupper($cod);
        // Mantenimiento
        if (str_starts_with($c, 'GM')) return 'garantia';
        if (str_starts_with($c, 'MO')) return 'obras';
        if (str_starts_with($c, 'R'))  return 'reparacion';
        if (str_starts_with($c, 'C'))  return 'contrato';
        // Instalaciones
        if (str_starts_with($c, 'GI')) return 'garantia';
        if (str_starts_with($c, 'O'))  return 'obras';
        return 'otro';
    }
}
