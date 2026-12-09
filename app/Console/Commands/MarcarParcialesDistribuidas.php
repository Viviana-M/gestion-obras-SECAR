<?php

namespace App\Console\Commands;

use App\Models\AplicacionCosto;
use App\Models\ObraEstado;
use App\Models\ProyectoCerrado;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Corrección puntual: las obras que YA se distribuyeron en un período (tienen reparto en
 * AplicacionCosto) pero quedaron ABIERTAS deben pasar a PARCIAL, porque lo distribuido se
 * contabiliza (14→61) y solo cuentan las cerradas/parciales. Marca "solo esas": obras con reparto
 * del período, del departamento indicado, que no estén ya parciales ni cerradas.
 *
 * NO toca las abiertas sin reparto (esas, por decisión del proceso, no cuentan).
 *
 * Uso:   php artisan distribucion:marcar-parciales {mes} {anio} {departamento} [--apply]
 * Por defecto hace DRY-RUN (solo muestra). Con --apply persiste el cambio.
 */
class MarcarParcialesDistribuidas extends Command
{
    protected $signature = 'distribucion:marcar-parciales {mes} {anio} {departamento : mantenimiento|instalaciones} {--apply : Aplica los cambios (por defecto solo muestra)}';

    protected $description = 'Pasa a PARCIAL las obras ya distribuidas (con reparto) que quedaron abiertas, para que cuenten en el plano/resumen. Dry-run por defecto; --apply para persistir.';

    public function handle(): int
    {
        $mes  = (int) $this->argument('mes');
        $anio = (int) $this->argument('anio');
        $dep  = strtolower(trim((string) $this->argument('departamento')));
        $apply = (bool) $this->option('apply');

        if (! in_array($dep, ['mantenimiento', 'instalaciones'], true)) {
            $this->error("Departamento inválido: '{$dep}'. Usa 'mantenimiento' o 'instalaciones'.");
            return self::FAILURE;
        }

        // Obras con reparto (distribución real) en el período, excluyendo provisiones.
        $distribuidas = AplicacionCosto::where('mes', $mes)->where('anio', $anio)
            ->where('es_provision', false)
            ->where('monto_aplicar', '>', 0)
            ->selectRaw('codigo_proyecto, SUM(monto_aplicar) as total')
            ->groupBy('codigo_proyecto')
            ->get();

        $cerradas     = ProyectoCerrado::pluck('codigo_proyecto')->flip();
        $estadoManual = ObraEstado::pluck('estado', 'codigo_proyecto');
        $yaCerradoParcial = ['parcial', 'cerrada', 'cerrada_total', 'cerrada_parcial'];

        $candidatos = [];
        $sumTotal = 0.0;
        foreach ($distribuidas as $d) {
            $cod = (string) $d->codigo_proyecto;
            if (User::departamentoDeCodigo($cod) !== $dep) continue;      // solo el departamento indicado
            if (isset($cerradas[$cod])) continue;                        // cierre contable: ya cuenta
            $est = (string) ($estadoManual[$cod] ?? 'abierta');
            if (in_array($est, $yaCerradoParcial, true)) continue;       // ya parcial/cerrada: no se toca
            $candidatos[] = ['cod' => $cod, 'total' => (float) $d->total];
            $sumTotal += (float) $d->total;
        }

        $fmt = fn ($n) => '$'.number_format((float) $n, 0, ',', '.');
        $this->info("Período {$mes}/{$anio} · departamento: {$dep}");
        if (empty($candidatos)) {
            $this->info('No hay obras abiertas con reparto por corregir. Nada que hacer.');
            return self::SUCCESS;
        }

        $this->line('Obras ABIERTAS con reparto que pasarían a PARCIAL ('.count($candidatos).'):');
        foreach ($candidatos as $c) {
            $this->line("  - {$c['cod']} · distribuido {$fmt($c['total'])}");
        }
        $this->line('  ─────────────────────────────');
        $this->line('  Total distribuido de esas obras: '.$fmt($sumTotal));

        if (! $apply) {
            $this->warn('DRY-RUN: no se cambió nada. Agrega --apply para marcarlas como PARCIAL.');
            return self::SUCCESS;
        }

        foreach ($candidatos as $c) {
            ObraEstado::updateOrCreate(
                ['codigo_proyecto' => $c['cod']],
                ['estado' => 'parcial']
            );
        }
        $this->info('APLICADO: '.count($candidatos).' obra(s) marcadas como PARCIAL.');

        return self::SUCCESS;
    }
}
