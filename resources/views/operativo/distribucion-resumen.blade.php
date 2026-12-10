@extends('layouts.app')

@section('title', 'Resumen de distribución')

@php
    $nombresMes = [1=>'Enero',2=>'Febrero',3=>'Marzo',4=>'Abril',5=>'Mayo',6=>'Junio',7=>'Julio',8=>'Agosto',9=>'Septiembre',10=>'Octubre',11=>'Noviembre',12=>'Diciembre'];
    $periodo = ($nombresMes[$mes] ?? '').' '.$anio;
    $fmt = fn($n) => '$'.number_format($n, 0, ',', '.');
@endphp

@section('content')

@php
    $esGeneral = $general ?? false;
    $tituloBanner = $esGeneral ? 'Resumen general' : (($informe ?? false) ? 'Informe de costos (congelado)' : 'Resumen de distribución');
@endphp
<x-page-banner title="{{ $tituloBanner }} · {{ $periodo }}" icon="📊" :badge="$esGeneral ? 'Todos' : (!empty($departamento) ? ucfirst($departamento) : null)">
    @if($esGeneral)
        Consolidado de ambos departamentos · incluye <b>VTD</b> (informativo) para conciliar el ingreso con el sistema · solo lectura.
    @elseif($informe ?? false)
        Cifras <b>congeladas</b> al enviar: no cambian aunque contabilidad aplique el plano.
    @else
        Ingreso, costos distribuidos y rentabilidad por tipo de proyecto.
    @endif
    <x-slot:actions>
        <a href="{{ route('operativo.distribucion') }}" style="padding:8px 16px;background:white;border:1px solid #E5E7EB;border-radius:8px;font-size:13px;color:#6B7280;text-decoration:none">← Volver</a>
        @if($esGeneral)
            <a href="{{ route('operativo.distribucion.resumen-general', ['mes' => $mes, 'anio' => $anio, 'descargar' => 1]) }}"
               style="padding:8px 16px;background:white;border:1px solid #15803D;border-radius:8px;font-size:13px;color:#15803D;text-decoration:none">⬇ Descargar Excel</a>
        @elseif(!empty($version))
            {{-- Informe CONGELADO: baja el libro completo (Resumen + Otros costos y MO + Detalle por obra)
                 desde el snapshot de la versión, no un recálculo en vivo. --}}
            <a href="{{ route('operativo.distribucion.version', ['version' => $version->id, 'formato' => 'excel']) }}"
               style="padding:8px 16px;background:white;border:1px solid #15803D;border-radius:8px;font-size:13px;color:#15803D;text-decoration:none">⬇ Descargar Excel</a>
        @else
        <form method="POST" action="{{ route('operativo.distribucion.resumen') }}" style="display:inline">
            @csrf
            <input type="hidden" name="mes" value="{{ $mes }}">
            <input type="hidden" name="anio" value="{{ $anio }}">
            <input type="hidden" name="departamento" value="{{ $departamento ?? '' }}">
            <input type="hidden" name="descargar" value="1">
            {{-- Mismo payload que produjo esta pantalla: aplicar + asignaciones de bolsa.
                 Garantiza que el Excel traiga EXACTAMENTE los mismos totales. --}}
            @foreach(($aplicar ?? []) as $cod => $cuentas)
                @foreach((array) $cuentas as $c14 => $m)
                    <input type="hidden" name="aplicar[{{ $cod }}][{{ $c14 }}]" value="{{ $m }}">
                @endforeach
            @endforeach
            @foreach(($asignBolsa ?? []) as $cod => $porBolsa)
                @foreach((array) $porBolsa as $bolsa => $m)
                    <input type="hidden" name="asignacion_bolsa[{{ $cod }}][{{ $loop->parent->index }}_{{ $loop->index }}][bolsa]" value="{{ $bolsa }}">
                    <input type="hidden" name="asignacion_bolsa[{{ $cod }}][{{ $loop->parent->index }}_{{ $loop->index }}][monto]" value="{{ $m }}">
                @endforeach
            @endforeach
            <button type="submit" style="padding:8px 16px;background:white;border:1px solid #15803D;border-radius:8px;font-size:13px;color:#15803D;cursor:pointer">⬇ Descargar Excel</button>
        </form>
        @endif
        @unless($esGeneral)
            <a href="{{ route('operativo.distribucion.resumen-general', ['mes' => $mes, 'anio' => $anio]) }}"
               style="padding:8px 16px;background:white;border:1px solid #1B3F6E;border-radius:8px;font-size:13px;color:#1B3F6E;text-decoration:none" title="Consolidado de ambos departamentos, con VTD, para conciliar el ingreso con el sistema">📊 Resumen general</a>
        @endunless
    </x-slot:actions>
</x-page-banner>

<p style="font-size:12px;color:#6B7280;margin-bottom:1rem">
    Por tipo de proyecto: <b>Ingreso</b> = facturación del mes · <b>Costos</b> = todo lo distribuido al costo
    (inventario + Otros costos + mano de obra + provisión) · <b>Rentabilidad %</b> = margen de contribución.
</p>

<div class="card" style="overflow-x:auto">
    <table style="width:100%;border-collapse:collapse;font-size:13px;min-width:520px">
        <thead>
            <tr style="background:#1B3F6E;color:white">
                <th style="text-align:left;padding:10px 12px;font-size:11px">TIPO</th>
                <th style="text-align:right;padding:10px 12px;font-size:11px">INGRESO</th>
                <th style="text-align:right;padding:10px 12px;font-size:11px">COSTOS</th>
                <th style="text-align:right;padding:10px 12px;font-size:11px">RENTABILIDAD %</th>
            </tr>
        </thead>
        <tbody>
            @foreach($tabla as $tk => $t)
            <tr style="border-bottom:1px solid #F3F4F6">
                <td style="padding:9px 12px;font-weight:500">{{ $tipos[$tk] ?? $tk }}</td>
                <td style="padding:9px 12px;text-align:right">{{ $fmt($t['ingreso']) }}</td>
                <td style="padding:9px 12px;text-align:right">{{ $fmt($t['costo_total']) }}</td>
                <td style="padding:9px 12px;text-align:right;font-weight:600;color:{{ ($t['mc_pct'] ?? 0) >= 0 ? '#15803D' : '#DC2626' }}">{{ $t['mc_pct'] === null ? '—' : $t['mc_pct'].'%' }}</td>
            </tr>
            @endforeach
            {{-- TOTAL --}}
            <tr style="background:#BBF7D0;font-weight:700;border-top:2px solid #86EFAC">
                <td style="padding:10px 12px">Total</td>
                <td style="padding:10px 12px;text-align:right">{{ $fmt($todo['ingreso']) }}</td>
                <td style="padding:10px 12px;text-align:right">{{ $fmt($todo['costo_total']) }}</td>
                <td style="padding:10px 12px;text-align:right;color:{{ ($todo['mc_pct'] ?? 0) >= 0 ? '#15803D' : '#DC2626' }}">{{ $todo['mc_pct'] === null ? '—' : $todo['mc_pct'].'%' }}</td>
            </tr>
            {{-- VTD informativo (solo resumen general): ventas, no pertenece a ningún departamento ni se
                 distribuye; su ingreso suma para conciliar el total con el sistema. --}}
            @if(($general ?? false) && ($vtd_ingreso ?? 0) > 0.5)
            <tr style="background:#FEFCE8;color:#854D0E;border-bottom:1px solid #FDE68A">
                <td style="padding:9px 12px;font-weight:600">VTD <span style="font-size:10px;font-weight:400">· informativo (ventas, no se distribuye)</span></td>
                <td style="padding:9px 12px;text-align:right;font-weight:600">{{ $fmt($vtd_ingreso) }}</td>
                <td style="padding:9px 12px;text-align:right">—</td>
                <td style="padding:9px 12px;text-align:right">—</td>
            </tr>
            <tr style="background:#1B3F6E;color:#fff;font-weight:800">
                <td style="padding:10px 12px">Ingreso total + VTD</td>
                <td style="padding:10px 12px;text-align:right">{{ $fmt($todo['ingreso'] + $vtd_ingreso) }}</td>
                <td style="padding:10px 12px;text-align:right">—</td>
                <td style="padding:10px 12px;text-align:right">—</td>
            </tr>
            @endif
        </tbody>
    </table>
</div>

@if(!empty($bolsas))
{{-- Bolsas CONGELADAS al enviar (Otros costos / Mano de obra). Del snapshot, no en vivo: estable aunque
     contabilidad aplique el plano (que mueve el saldo de la cuenta 14). --}}
<div class="card" style="margin-top:1rem;overflow-x:auto">
    <div style="font-size:12px;font-weight:700;color:#1B3F6E;margin-bottom:10px">Otros costos y mano de obra (congelado al enviar)</div>
    <div style="display:flex;gap:12px;flex-wrap:wrap">
        @foreach($bolsas as $b)
        <div style="flex:1 1 300px;min-width:260px;background:#fff;border:1px solid #E5E9F0;border-radius:12px;padding:13px 15px">
            <div style="font-weight:700;font-size:13.5px;color:#1B4C7A;margin-bottom:8px">{{ $b['nombre'] ?? ($b['codigo'] ?? '') }}</div>
            <div class="ec-row" style="display:flex;justify-content:space-between;font-size:12px;color:#6B7686;margin:3px 0">
                <span>Otros costos (neto)</span><b style="color:#1B4C7A">{{ $fmt($b['otros_neto'] ?? (($b['otros_costos'] ?? $b['total'] ?? 0) - ($b['total_reversado'] ?? 0))) }}</b>
            </div>
            <div style="display:flex;justify-content:space-between;font-size:10.5px;color:#95A0AF;margin:2px 0">
                <span>Disponible</span><span>{{ $fmt($b['otros_costos'] ?? $b['total'] ?? 0) }}</span>
            </div>
            @if(($b['total_reversado'] ?? 0) > 0.5)
            <div style="display:flex;justify-content:space-between;font-size:10.5px;color:#A52020;margin:2px 0">
                <span>Reversado de más</span><span>{{ $fmt($b['total_reversado']) }}</span>
            </div>
            @endif
            <div style="display:flex;justify-content:space-between;font-size:12px;color:#5B3FA8;margin:3px 0;font-weight:600">
                <span>Mano de obra</span><b>{{ $fmt($b['mano_obra'] ?? 0) }}</b>
            </div>
            <div style="display:flex;justify-content:space-between;margin-top:8px;padding-top:7px;border-top:1px solid #E5E9F0;font-size:12.5px;font-weight:800;color:#15803D">
                <span>Total del área</span><b>{{ $fmt($b['neto'] ?? $b['total'] ?? 0) }}</b>
            </div>
        </div>
        @endforeach
    </div>
</div>
@endif

@if(!empty($detalleObras['obras']))
{{-- Detalle POR OBRA congelado: las cifras tal como se enviaron a contabilidad. Se reconstruye desde
     AplicacionCosto de la distribución enviada + provisión / MO / notas del período. No cambia cuando
     contabilidad aplica el plano. Solo lectura. --}}
@php
    $pct = fn ($v) => $v === null ? '—' : number_format($v, 1, ',', '.').'%';
    $semaforo = \App\Services\DistribucionService::COLORES_SEMAFORO;
    $tot = $detalleObras['totales'];
@endphp
<div class="card" style="margin-top:1rem;overflow-x:auto">
    <div style="display:flex;justify-content:space-between;align-items:baseline;margin-bottom:10px;gap:10px;flex-wrap:wrap">
        <div style="font-size:12px;font-weight:700;color:#1B3F6E">Detalle por obra (congelado al enviar) · {{ count($detalleObras['obras']) }} obras</div>
        <div style="font-size:10.5px;color:#95A0AF">Las cifras no cambian aunque contabilidad aplique el plano.</div>
    </div>
    @unless($notasCongeladas ?? false)
    <div style="font-size:11px;color:#92400E;background:#FFFBEB;border:1px solid #FDE68A;border-radius:8px;padding:7px 11px;margin-bottom:10px">
        ⚠️ Notas no congeladas (envío previo al cambio): se muestran las observaciones actuales del período, que pueden haber cambiado desde el envío.
    </div>
    @endunless
    <table style="width:100%;border-collapse:collapse;font-size:11.5px">
        <thead>
            <tr style="text-align:right;color:#6B7686;border-bottom:2px solid #E5E9F0">
                <th style="text-align:left;padding:6px 8px;position:sticky;left:0;background:#fff">Código</th>
                <th style="text-align:left;padding:6px 8px">Proyecto</th>
                <th style="text-align:left;padding:6px 8px">Estado</th>
                <th style="padding:6px 8px">Ingreso del mes</th>
                <th style="padding:6px 8px">Inventario en tránsito</th>
                <th style="padding:6px 8px">Otros costos</th>
                <th style="padding:6px 8px">Mano de obra</th>
                <th style="padding:6px 8px">Provisión</th>
                <th style="padding:6px 8px">TOTAL distribuido</th>
                <th style="padding:6px 8px">Costo total del mes</th>
                <th style="padding:6px 8px">Margen del mes ($)</th>
                <th style="padding:6px 8px">Margen (%)</th>
                <th style="padding:6px 8px">Inv. por aplicar</th>
                <th style="padding:6px 8px">Saldo en tránsito</th>
                <th style="text-align:left;padding:6px 8px">Notas del coordinador</th>
            </tr>
        </thead>
        <tbody>
            @foreach($detalleObras['obras'] as $o)
            @php([$bg, $fg] = $semaforo[$o['nivel']] ?? ['#F3F4F6', '#6B7280'])
            <tr style="text-align:right;border-bottom:1px solid #F1F3F7">
                <td style="text-align:left;padding:5px 8px;font-weight:700;color:#1B4C7A;position:sticky;left:0;background:#fff">{{ $o['codigo'] }}</td>
                <td style="text-align:left;padding:5px 8px;color:#374151;max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">{{ $o['nombre'] }}</td>
                <td style="text-align:left;padding:5px 8px;color:#6B7686">{{ ucfirst($o['estado']) }}</td>
                <td style="padding:5px 8px;color:#1B4C7A">{{ $fmt($o['ingreso']) }}</td>
                <td style="padding:5px 8px;color:#374151">{{ $fmt($o['inventario']) }}</td>
                <td style="padding:5px 8px;color:#374151">{{ $fmt($o['otros']) }}</td>
                <td style="padding:5px 8px;color:#5B3FA8">{{ $fmt($o['mo']) }}</td>
                <td style="padding:5px 8px;color:#374151">{{ $fmt($o['provision']) }}</td>
                <td style="padding:5px 8px;font-weight:700;color:#1B4C7A">{{ $fmt($o['dist_total']) }}</td>
                <td style="padding:5px 8px;color:#374151">{{ $fmt($o['costo_total']) }}</td>
                <td style="padding:5px 8px;font-weight:600;color:{{ $o['mc'] < 0 ? '#A52020' : '#15803D' }}">{{ $fmt($o['mc']) }}</td>
                <td style="padding:5px 8px"><span style="display:inline-block;padding:2px 7px;border-radius:6px;font-weight:700;background:{{ $bg }};color:{{ $fg }}">{{ $pct($o['mc_pct']) }}</span></td>
                <td style="padding:5px 8px;color:#95A0AF">{{ $fmt($o['pend']) }}</td>
                <td style="padding:5px 8px;color:#95A0AF">{{ $fmt($o['rest']) }}</td>
                <td style="text-align:left;padding:5px 8px;color:#6B7686;max-width:260px;white-space:normal">{{ $o['nota'] ?: '—' }}</td>
            </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr style="text-align:right;font-weight:800;color:#1B3F6E;border-top:2px solid #E5E9F0;background:#F8FAFC">
                <td style="text-align:left;padding:7px 8px;position:sticky;left:0;background:#F8FAFC">TOTAL</td>
                <td colspan="2"></td>
                <td style="padding:7px 8px">{{ $fmt($tot['ing']) }}</td>
                <td style="padding:7px 8px">{{ $fmt($tot['propio']) }}</td>
                <td style="padding:7px 8px">{{ $fmt($tot['bolsa']) }}</td>
                <td style="padding:7px 8px">{{ $fmt($tot['mo']) }}</td>
                <td style="padding:7px 8px">{{ $fmt($tot['prov']) }}</td>
                <td style="padding:7px 8px">{{ $fmt($tot['distTot']) }}</td>
                <td style="padding:7px 8px">{{ $fmt($tot['costoTot']) }}</td>
                <td style="padding:7px 8px;color:{{ $tot['mc'] < 0 ? '#A52020' : '#15803D' }}">{{ $fmt($tot['mc']) }}</td>
                <td style="padding:7px 8px">{{ $pct($tot['mc_pct']) }}</td>
                <td style="padding:7px 8px">{{ $fmt($tot['pend']) }}</td>
                <td style="padding:7px 8px">{{ $fmt($tot['rest']) }}</td>
                <td></td>
            </tr>
        </tfoot>
    </table>
</div>
@endif

@endsection