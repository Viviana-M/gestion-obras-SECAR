@extends('layouts.app')

@section('title', 'Período enviado')

@php
    $nombresMes = [1=>'Enero',2=>'Febrero',3=>'Marzo',4=>'Abril',5=>'Mayo',6=>'Junio',7=>'Julio',8=>'Agosto',9=>'Septiembre',10=>'Octubre',11=>'Noviembre',12=>'Diciembre'];
    $periodo = ($nombresMes[$mes] ?? '').' '.$anio;
    $depLabel = ['mantenimiento' => 'Mantenimiento', 'instalaciones' => 'Instalaciones'][$departamento] ?? ucfirst((string) $departamento);
@endphp

@section('content')

<x-page-banner title="Período enviado a contabilidad · {{ $periodo }}" icon="🔒" :badge="$depLabel">
    Este período ya fue enviado. Las cifras tal como se enviaron se ven en el <b>Informe de costos (congelado)</b>, en una ventana aparte. Esta pantalla de Distribución es solo para trabajar.
</x-page-banner>

<div class="card" style="max-width:640px;margin:0 auto;text-align:center;padding:28px 24px">
    <div style="font-size:40px;line-height:1;margin-bottom:10px">📄</div>
    <h2 style="font-size:17px;font-weight:700;color:#1B3F6E;margin:0 0 6px">Informe de costos de {{ $periodo }} — {{ $depLabel }}</h2>
    <p style="font-size:13px;color:#6B7280;line-height:1.6;margin:0 0 20px">
        Enviado{{ $envio && $envio->enviado_at ? ' el '.$envio->enviado_at->format('d/m/Y H:i') : '' }}
        (v{{ $envio->version ?? '?' }}). El informe muestra las cifras <b>congeladas</b> al enviar: no cambian aunque
        contabilidad aplique el plano.
    </p>

    @if($informeVersionId)
    <a href="{{ route('operativo.distribucion.version', $informeVersionId) }}" target="_blank" rel="noopener"
       style="display:inline-block;padding:11px 22px;background:#1B3F6E;color:#fff;border-radius:10px;font-size:14px;font-weight:700;text-decoration:none">
        📄 Ver informe de costos (congelado)
    </a>
    @else
    <div style="font-size:12.5px;color:#92400E;background:#FFFBEB;border:1px solid #FDE68A;border-radius:8px;padding:10px 14px;display:inline-block">
        Este período se envió antes de que existiera el informe congelado; no hay snapshot para mostrar.
    </div>
    @endif

    <div style="margin-top:18px;padding-top:16px;border-top:1px solid #F3F4F6;display:flex;gap:10px;justify-content:center;flex-wrap:wrap">
        @if($puedeEditar)
        <a href="{{ route('operativo.distribucion', ['nuevo' => 1, 'mes' => $mes, 'anio' => $anio, 'departamento' => $departamento]) }}"
           style="padding:9px 18px;background:#fff;border:1px solid #1B3F6E;color:#1B3F6E;border-radius:9px;font-size:13px;font-weight:600;text-decoration:none">
            + Empezar un borrador nuevo
        </a>
        @else
        <span style="font-size:12px;color:#9CA3AF">Para modificarlo, contabilidad debe reabrir el cierre de este período.</span>
        @endif
        <a href="{{ route('operativo.distribucion.consultas') }}"
           style="padding:9px 18px;background:#fff;border:1px solid #E5E7EB;color:#6B7280;border-radius:9px;font-size:13px;text-decoration:none">
            Ver historial de distribuciones
        </a>
    </div>
</div>

@endsection
