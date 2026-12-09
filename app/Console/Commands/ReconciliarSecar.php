<?php

namespace App\Console\Commands;

use App\Models\RegistroFinanciero;
use App\Models\UnBolsa;
use App\Services\ReconciliacionSecarService;
use App\Services\RedistribucionMoEspecialService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Reconciliación del tercero SECAR en las bolsas de mano de obra.
 *
 *   php artisan secar:reconciliar 2026 10            # DRY-RUN (no escribe)
 *   php artisan secar:reconciliar 2026 10 --apply    # aplica (con backup del sqlite)
 *
 * Re-atribuye el crédito flotante de SECAR al tercero real, cruzando FIFO (más antiguo primero),
 * dejando pendiente el mes en curso y respetando los que ya cruzaron con su tercero. Net-cero:
 * no cambia el neto de la bolsa, solo la atribución por tercero.
 */
class ReconciliarSecar extends Command
{
    protected $signature = 'secar:reconciliar {anio} {mes} {--apply : Escribir los asientos (por defecto solo simula)}
        {--bolsas= : U.N. separadas por coma (default: todas las bolsas activas)}';

    protected $description = 'Reconcilia el tercero SECAR en las bolsas de MO (cruce FIFO por tercero real).';

    public function handle(ReconciliacionSecarService $svc): int
    {
        $anio = (int) $this->argument('anio');
        $mes  = (int) $this->argument('mes');
        $cuentas = RedistribucionMoEspecialService::CUENTAS_MO;
        $bolsas = $this->option('bolsas')
            ? array_values(array_filter(array_map('trim', explode(',', (string) $this->option('bolsas')))))
            : UnBolsa::codigos();

        if (empty($bolsas)) {
            $this->error('No hay U.N. de bolsa.');
            return self::FAILURE;
        }

        $this->info("=== Reconciliación SECAR · corte {$mes}/{$anio} ===");
        $this->line('Bolsas: '.implode(', ', $bolsas));
        $this->line('Cuentas MO: '.implode(', ', $cuentas));

        $netoAntes = $this->netoBolsas($bolsas, $cuentas);
        $plan = $svc->planificar($anio, $mes, $bolsas, $cuentas);
        $r = $plan['resumen'];

        $f = fn ($n) => number_format((float) $n, 2);
        $this->newLine();
        $this->table(['U.N.', 'cuenta', 'SECAR créd', 'cruza FIFO', 'SECAR sobra', 'pend<curso queda', 'curso pend'],
            collect($plan['porCuenta'])->filter(fn ($c) => abs($c['secar']) > 0.5 || $c['cruza'] > 0.5)
                ->map(fn ($c) => [$c['un'], $c['cuenta'], $f($c['secar']), $f($c['cruza']), $f($c['sobra']), $f($c['pend_pre']), $f($c['curso'])])
                ->values()->all());

        $this->newLine();
        $this->line('Crédito SECAR total:              '.$f($r['secar_credito']));
        $this->line('Cruza (limpia backlog antiguo):   '.$f($r['cruza']).'  ('.$r['n_ajustes'].' ajustes)');
        $this->line('SECAR que sobra:                  '.$f($r['secar_sobra']));
        $this->line('Backlog pre-curso que queda:      '.$f($r['backlog_pre_queda']));
        $this->line('Mes en curso que queda pendiente: '.$f($r['mes_curso_pend']));
        $this->line('Terceros ya cruzados (respetados):'.$r['ya_cruzados']);
        $this->line('APOYO cruzado (prioridad):        '.$f($r['apoyo_cruza']));
        $this->line('APOYO que queda (debe ser ~0):    '.$f($r['apoyo_queda']));
        $this->line('Neto de la bolsa (NO debe cambiar): '.$f($netoAntes));
        if ($r['apoyo_queda'] > 0.5) {
            $this->warn('⚠ Quedó backlog de apoyo sin cruzar: '.$f($r['apoyo_queda']).' (revisar; esas personas seguirían apareciendo).');
        }

        if (! $this->option('apply')) {
            $this->newLine();
            $this->warn('DRY-RUN: no se escribió nada. Corre con --apply para aplicar.');
            return self::SUCCESS;
        }

        // Backup del sqlite antes de escribir (si aplica).
        $this->backupSqlite();

        $filas = $svc->aplicar($plan['ajustes'], $anio, $mes);
        $netoDespues = $this->netoBolsas($bolsas, $cuentas);
        $this->newLine();
        $this->info("APLICADO: {$filas} filas insertadas (partida doble net-cero).");
        $this->line('Neto antes:   '.$f($netoAntes));
        $this->line('Neto después: '.$f($netoDespues));
        if (abs($netoAntes - $netoDespues) > 0.5) {
            $this->error('¡ALERTA! El neto cambió. Revisar / restaurar backup.');
            return self::FAILURE;
        }
        $this->info('✔ Conservación OK: el neto de la bolsa no cambió.');
        return self::SUCCESS;
    }

    private function netoBolsas(array $bolsas, array $cuentas): float
    {
        return (float) RegistroFinanciero::where('cuenta_mayor', 'Costos por aplicar')
            ->whereIn('codigo_proyecto', $bolsas)->whereIn('cuenta_contable', $cuentas)->sum('estado_er');
    }

    private function backupSqlite(): void
    {
        $db = config('database.connections.'.config('database.default').'.database');
        if (is_string($db) && is_file($db)) {
            $bak = $db.'.bak-secar-'.date('Ymd-His');
            if (@copy($db, $bak)) {
                $this->line('Backup: '.$bak);
            } else {
                $this->warn('No se pudo crear backup del sqlite. Hacelo manualmente antes de continuar.');
            }
        }
    }
}
