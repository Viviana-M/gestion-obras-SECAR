@extends('layouts.app')

@section('title', 'Obras por corte')

@section('content')
@php
    $meses = ['','Enero','Febrero','Marzo','Abril','Mayo','Junio','Julio','Agosto','Septiembre','Octubre','Noviembre','Diciembre'];
    $fmt = fn($n) => '$'.number_format((float) $n, 0, ',', '.');
    $pct = fn($n) => $n === null ? '—' : number_format((float) $n, 1, ',', '.').'%';
    $depLabel = ['mantenimiento' => 'Mantenimiento (MT)', 'instalaciones' => 'Instalaciones (IN)'];
    $sem = \App\Services\DistribucionService::COLORES_SEMAFORO;
    $colEstado = ['abierta' => ['#F3F4F6','#6B7280'], 'parcial' => ['#FEF3C7','#92400E'], 'cerrada' => ['#E0E7FF','#3730A3']];
@endphp

<x-page-banner title="Obras por corte" icon="📋" :badge="$depLabel[$departamento] ?? $departamento">
    Todas las obras del departamento a la <b>fecha de corte</b> elegida, con los valores <b>acumulados al
    corte</b> (sumados desde el inicio de la obra hasta ese mes): valor distribuido, otros costos, mano de
    obra, provisiones, total, saldo pendiente de distribuir, estado y margen acumulado ($ y %), con semáforo.
    Solo lectura.
</x-page-banner>

<x-filtros-panel>
    <form method="GET" action="{{ route('operativo.consulta-corte') }}" id="form-filtros"
          style="display:flex;gap:14px;align-items:flex-end;flex-wrap:wrap">
        <button type="submit" class="btn-filtrar" style="order:-1">Filtrar</button>
        @if(is_null($depUsuario))
        <div class="filtro-field" style="flex:1 1 150px">
            <label class="filtro-label">Departamento</label>
            <select name="departamento" class="filtro-select" onchange="document.getElementById('form-filtros').submit()">
                <option value="mantenimiento" {{ $departamento == 'mantenimiento' ? 'selected' : '' }}>Mantenimiento</option>
                <option value="instalaciones" {{ $departamento == 'instalaciones' ? 'selected' : '' }}>Instalaciones</option>
            </select>
        </div>
        @endif
        <div class="filtro-field" style="flex:1 1 120px">
            <label class="filtro-label">Mes (corte)</label>
            <select name="mes" class="filtro-select">
                @for($i = 1; $i <= 12; $i++)
                    <option value="{{ $i }}" {{ $i == $mes ? 'selected' : '' }}>{{ $meses[$i] }}</option>
                @endfor
            </select>
        </div>
        <div class="filtro-field" style="flex:1 1 90px">
            <label class="filtro-label">Año</label>
            <input type="number" name="anio" value="{{ $anio }}" class="filtro-input" min="2020" max="2100">
        </div>
        <div class="filtro-field" style="flex:2 1 220px">
            <label class="filtro-label">Buscar</label>
            <input type="text" id="buscador" autocomplete="off" placeholder="🔎 Código, obra o cliente…" class="filtro-input">
        </div>
        <a href="{{ route('operativo.consulta-corte.excel', ['mes'=>$mes,'anio'=>$anio,'departamento'=>$departamento]) }}"
           class="btn-excel" style="order:99;text-decoration:none;display:inline-flex;align-items:center;gap:6px;padding:9px 16px;background:#15803D;color:#fff;border-radius:8px;font-size:13px;font-weight:600">
            ⬇ Excel
        </a>
    </form>
</x-filtros-panel>

@unless($tieneVigente)
<div style="margin:10px 0;background:#FFFBEB;border:1px solid #FDE68A;border-radius:10px;padding:10px 14px;font-size:12.5px;color:#92400E">
    No hay distribuciones hasta este corte: las obras aparecen con su saldo pendiente y estado, pero los valores distribuidos acumulados están en cero.
</div>
@endunless

<div class="card" style="margin-top:.75rem;padding:0;overflow:hidden">
    @if(count($filas) === 0)
        <div style="text-align:center;color:#9CA3AF;padding:2rem">No hay obras para este corte y departamento.</div>
    @else
    <div style="overflow-x:auto">
    <table style="width:100%;border-collapse:collapse;font-size:12.5px;white-space:nowrap">
        <thead>
            <tr style="background:#1B3F6E;color:white">
                <th style="padding:9px 10px;text-align:left">OT</th>
                <th style="padding:9px 10px;text-align:left">Nombre de la OT</th>
                <th style="padding:9px 10px;text-align:left">Cliente</th>
                <th style="padding:9px 10px;text-align:right">Valor distribuido</th>
                <th style="padding:9px 10px;text-align:right">Otros costos</th>
                <th style="padding:9px 10px;text-align:right">Mano de obra</th>
                <th style="padding:9px 10px;text-align:right">Provisiones</th>
                <th style="padding:9px 10px;text-align:right">Total</th>
                <th style="padding:9px 10px;text-align:right">Saldo pendiente</th>
                <th style="padding:9px 10px;text-align:center">Estado</th>
                <th style="padding:9px 10px;text-align:right">Margen ($)</th>
                <th style="padding:9px 10px;text-align:center">Margen (%)</th>
            </tr>
        </thead>
        <tbody>
            @foreach($filas as $f)
            @php $ce = $colEstado[$f['estado']] ?? ['#F3F4F6','#6B7280']; $cs = $sem[$f['nivel']] ?? ['#FFFFFF','#111827']; @endphp
            <tr class="fila-obra" data-buscar="{{ strtolower($f['codigo'].' '.$f['nombre'].' '.$f['cliente']) }}" style="border-bottom:1px solid #E5E7EB">
                <td style="padding:8px 10px;font-weight:600;color:#1B3F6E">{{ $f['codigo'] }}</td>
                <td style="padding:8px 10px;color:#374151" title="{{ $f['nombre'] }}">{{ \Illuminate\Support\Str::limit($f['nombre'], 40) }}</td>
                <td style="padding:8px 10px;color:#6B7280" title="{{ $f['cliente'] }}">{{ \Illuminate\Support\Str::limit($f['cliente'], 28) }}</td>
                <td style="padding:8px 10px;text-align:right">{{ $fmt($f['distribuido']) }}</td>
                <td style="padding:8px 10px;text-align:right">{{ $fmt($f['otros']) }}</td>
                <td style="padding:8px 10px;text-align:right">{{ $fmt($f['mo']) }}</td>
                <td style="padding:8px 10px;text-align:right">{{ $fmt($f['provision']) }}</td>
                <td style="padding:8px 10px;text-align:right;font-weight:600">{{ $fmt($f['total']) }}</td>
                <td style="padding:8px 10px;text-align:right;color:{{ $f['pendiente'] > 0.5 ? '#B45309' : '#9CA3AF' }}">{{ $fmt($f['pendiente']) }}</td>
                <td style="padding:8px 10px;text-align:center">
                    <span style="font-size:10.5px;font-weight:700;padding:2px 9px;border-radius:9px;background:{{ $ce[0] }};color:{{ $ce[1] }}">{{ ucfirst($f['estado']) }}</span>
                    @if($f['reabierta'])<span title="Estaba cerrada y volvió a facturar este mes" style="font-size:9px;color:#B91C1C">⚠</span>@endif
                </td>
                <td style="padding:8px 10px;text-align:right">{{ $fmt($f['margen_pesos']) }}</td>
                <td style="padding:8px 10px;text-align:center">
                    <span style="font-size:11px;font-weight:700;padding:2px 8px;border-radius:8px;background:{{ $cs[0] }};color:{{ $cs[1] }}">{{ $pct($f['margen_pct']) }}</span>
                </td>
            </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr style="background:#EEF2FF;font-weight:700;border-top:2px solid #1B3F6E">
                <td style="padding:9px 10px" colspan="3">TOTALES ({{ count($filas) }} obras)</td>
                <td style="padding:9px 10px;text-align:right">{{ $fmt($totales['distribuido']) }}</td>
                <td style="padding:9px 10px;text-align:right">{{ $fmt($totales['otros']) }}</td>
                <td style="padding:9px 10px;text-align:right">{{ $fmt($totales['mo']) }}</td>
                <td style="padding:9px 10px;text-align:right">{{ $fmt($totales['provision']) }}</td>
                <td style="padding:9px 10px;text-align:right">{{ $fmt($totales['total']) }}</td>
                <td style="padding:9px 10px;text-align:right">{{ $fmt($totales['pendiente']) }}</td>
                <td style="padding:9px 10px;text-align:center">—</td>
                <td style="padding:9px 10px;text-align:right">{{ $fmt($totales['margen_pesos']) }}</td>
                <td style="padding:9px 10px;text-align:center">{{ $pct($totales['margen_pct']) }}</td>
            </tr>
        </tfoot>
    </table>
    </div>
    @endif
</div>

<script>
// Buscador en vivo por código / obra / cliente.
document.getElementById('buscador')?.addEventListener('input', function () {
    const q = this.value.toLowerCase().trim();
    document.querySelectorAll('.fila-obra').forEach(tr => {
        tr.style.display = (!q || tr.dataset.buscar.includes(q)) ? '' : 'none';
    });
});
</script>
@endsection
