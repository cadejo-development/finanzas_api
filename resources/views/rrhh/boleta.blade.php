<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
@php
  /* ── Datos calculados para la boleta ───────────────────────────────── */
  $fmt   = fn($v) => '$' . number_format((float) $v, 2);
  $fecha = fn($d) => $d ? \Carbon\Carbon::parse($d)->format('d/m/Y') : '—';
  $mesNombre = ucfirst(\Carbon\Carbon::create($planilla->anio, $planilla->mes)->locale('es')->monthName);

  $salProp   = (float) $linea->salario_proporcional;
  $asueto    = (float) ($linea->salario_asueto ?? 0);
  $hExtras   = (float) ($linea->monto_horas_extras ?? 0);
  $nocturno  = (float) ($linea->monto_nocturnidades ?? 0);
  $vacacion  = (float) ($linea->vacaciones ?? 0);
  $comision  = (float) ($linea->comisiones ?? 0);
  $bonif     = (float) ($linea->bonificaciones ?? 0);
  $variables = $asueto + $hExtras + $nocturno + $vacacion + $comision + $bonif;
  $brutos    = $salProp + $variables;

  $isss  = (float) $linea->isss_empleado;
  $afp   = (float) $linea->afp_empleado;
  $renta = (float) $linea->renta;
  $otros = (float) ($linea->otros_descuentos ?? 0);
  $legal = $isss + $afp + $renta;
  $totalDesc = (float) $linea->total_descuentos_empleado;

  $esIpsfa  = str_contains(strtoupper($afpNombre ?? ''), 'IPSFA');
  $ubicacion = ($empleado->departamento?->nombre && str_contains(strtoupper($empleado->sucursal?->nombre ?? ''), 'CASA MATRIZ'))
      ? $empleado->departamento->nombre
      : ($empleado->sucursal?->nombre ?? $empleado->departamento?->nombre ?? '—');
  $cuentaTxt = null;
  if (!empty($cuentaBanco?->numero_cuenta)) {
      $num = preg_replace('/\s+/', '', $cuentaBanco->numero_cuenta);
      $cuentaTxt = trim(($cuentaBanco->banco ?? '') . ' · ****' . substr($num, -4));
  }
@endphp
<style>
* { margin: 0; padding: 0; box-sizing: border-box; }
body { font-family: 'DejaVu Sans', Arial, sans-serif; font-size: 8.6px; color: #1C1B19; background: #fff; }
.page { padding: 22px 26px; }
table { border-collapse: collapse; width: 100%; }
td, th { vertical-align: top; }

/* ── Encabezado oscuro ── */
.hero { background: #121312; color: #F5F2EC; border-bottom: 4px solid #BF3F20; }
.hero td { vertical-align: middle; }
.hero .logo { width: 74px; padding: 12px 0 12px 14px; }
.hero .logo img { width: 62px; height: 62px; }
.hero .empresa { padding: 12px 10px; }
.kicker { font-size: 7px; letter-spacing: 1.6px; color: #EB7439; font-weight: bold; text-transform: uppercase; }
.hero .nombre { font-size: 15px; font-weight: bold; margin-top: 2px; }
.hero .meta { font-size: 8px; color: #BFB5A9; margin-top: 3px; }
.chip { display: inline-block; font-size: 6.8px; font-weight: bold; letter-spacing: .8px; text-transform: uppercase;
  padding: 2px 8px; border-radius: 8px; margin-top: 5px; }
.chip-vino { background: #63181D; color: #F5F2EC; }
.chip-gris { background: #3E3935; color: #D9D2C8; }
.hero .neto { width: 190px; padding: 12px 14px 12px 0; }
.neto-box { background: #1C1B19; border: 1px solid #3E3935; border-left: 4px solid #EB7439; padding: 8px 12px; text-align: right; }
.neto-box .lbl { font-size: 7px; letter-spacing: 1.4px; color: #BFB5A9; text-transform: uppercase; }
.neto-box .val { font-size: 19px; font-weight: bold; color: #EB7439; margin-top: 2px; }
.neto-box .sub { font-size: 7px; color: #BFB5A9; margin-top: 2px; }

/* ── Tarjetas ── */
.gap { height: 10px; }
.card { border: 1px solid #E4DDD4; background: #fff; }
.card-h { padding: 6px 10px 4px 10px; border-bottom: 1px solid #EFE9E2; }
.card-h .t { font-size: 6.8px; letter-spacing: 1.2px; color: #8A7F74; text-transform: uppercase; font-weight: bold; }
.card-h .s { font-size: 10.5px; font-weight: bold; color: #121312; margin-top: 1px; }
.card-b { padding: 4px 10px 7px 10px; }
.kv td { padding: 2.6px 0; border-bottom: 1px solid #F3EEE8; }
.kv tr:last-child td { border-bottom: none; }
.kv .k { width: 92px; font-size: 6.8px; letter-spacing: .6px; color: #8A7F74; text-transform: uppercase; font-weight: bold; padding-top: 3.4px; }
.kv .v { font-weight: bold; color: #1C1B19; }
.kv .v .muted { font-weight: normal; color: #8A7F74; }

/* ── Resumen en 3 cifras ── */
.stat { border: 1px solid #E4DDD4; border-top: 3px solid #5B5652; padding: 6px 10px; }
.stat.ing { border-top-color: #EB7439; }
.stat.des { border-top-color: #BF3F20; }
.stat .t { font-size: 6.8px; letter-spacing: 1px; color: #8A7F74; text-transform: uppercase; font-weight: bold; }
.stat .v { font-size: 13px; font-weight: bold; color: #121312; margin-top: 2px; }
.stat .s { font-size: 7px; color: #8A7F74; margin-top: 1px; }

/* ── Detalle ── */
.det th { font-size: 6.8px; letter-spacing: .8px; text-transform: uppercase; color: #F5F2EC; background: #121312;
  padding: 4px 8px; text-align: left; }
.det th.r, .det td.r { text-align: right; }
.det td { padding: 4px 8px; border-bottom: 1px solid #F0EAE3; }
.det .concepto { font-weight: bold; color: #1C1B19; }
.det .nota { font-size: 7px; color: #8A7F74; margin-top: 1px; }
.det .monto { font-family: 'DejaVu Sans Mono', monospace; white-space: nowrap; }
.det tr.total td { background: #FBEDE6; border-top: 1.5px solid #EB7439; border-bottom: none; font-weight: bold; color: #63181D; }
.det .vacio { color: #8A7F74; text-align: center; font-style: italic; }
.tag { display: inline-block; font-size: 6px; font-weight: bold; letter-spacing: .6px; text-transform: uppercase;
  padding: 1px 5px; border-radius: 6px; margin-top: 2px; }
.tag-oblig { background: #FBE3DA; color: #BF3F20; }
.tag-ret   { background: #F3E6E7; color: #63181D; }
.tag-orden { background: #EFEAE4; color: #5B5652; }
.tag-per   { background: #F7F3EE; color: #8A7F74; }

/* ── Cierre ── */
.cierre td { padding: 3px 10px; border-bottom: 1px solid #F3EEE8; }
.cierre td.r { text-align: right; font-family: 'DejaVu Sans Mono', monospace; }
.cierre .menos td { color: #BF3F20; }
.cierre .sub td { font-weight: bold; color: #121312; }
.cierre .neto td { background: #121312; color: #F5F2EC; font-weight: bold; font-size: 11px; padding: 7px 10px; border-bottom: none; }
.cierre .neto td.r { color: #EB7439; font-size: 13px; }

/* ── Firma y pie ── */
.firma { width: 44%; margin: 20px auto 0 auto; text-align: center; }
.firma .linea { border-top: 1px solid #5B5652; padding-top: 4px; }
.firma .n { font-size: 8.6px; font-weight: bold; color: #121312; }
.firma .c { font-size: 7.4px; color: #63181D; margin-top: 1px; }
.firma .e { font-size: 7.4px; color: #5B5652; margin-top: 1px; }
.pie { margin-top: 14px; border-top: 3px solid #BF3F20; padding-top: 5px; }
.pie td { font-size: 6.8px; color: #8A7F74; vertical-align: top; }
.pie .marca { font-weight: bold; color: #121312; font-size: 7.4px; letter-spacing: .6px; }
</style>
</head>
<body>
<div class="page">

{{-- ══ ENCABEZADO ══ --}}
<table class="hero">
  <tr>
    @if($logoB64)
    <td class="logo"><img src="{{ $logoB64 }}" alt="Cadejo" /></td>
    @endif
    <td class="empresa">
      <div class="kicker">Comprobante oficial de pago de salario</div>
      <div class="nombre">Cadejo Brewing Company, S.A. de C.V.</div>
      <div class="meta">
        Quincena {{ $planilla->quincena }} · {{ $mesNombre }} {{ $planilla->anio }}
        &nbsp;·&nbsp; Período {{ $fecha($planilla->fecha_inicio) }} al {{ $fecha($planilla->fecha_fin) }}
      </div>
      <span class="chip chip-vino">{{ $planilla->estado === 'borrador' ? 'Borrador' : ucfirst($planilla->estado) }}</span>
      <span class="chip chip-gris">Boleta individual · {{ $empleado->codigo }}</span>
    </td>
    <td class="neto">
      <div class="neto-box">
        <div class="lbl">Neto a pagar</div>
        <div class="val">{{ $fmt($linea->salario_neto) }}</div>
        <div class="sub">{{ $cuentaTxt ? 'Depósito: ' . $cuentaTxt : 'Quincena ' . $planilla->quincena . ' · ' . $mesNombre }}</div>
      </div>
    </td>
  </tr>
</table>

<div class="gap"></div>

{{-- ══ FICHA DEL EMPLEADO / LIQUIDACIÓN ══ --}}
<table>
  <tr>
    <td style="width:56%; padding-right:6px;">
      <div class="card">
        <div class="card-h">
          <div class="t">Ficha del empleado</div>
          <div class="s">{{ strtoupper(trim($empleado->apellidos . ' ' . $empleado->nombres)) }}</div>
        </div>
        <div class="card-b">
          <table class="kv">
            <tr><td class="k">Código</td><td class="v">{{ $empleado->codigo }}</td></tr>
            <tr><td class="k">Documento</td><td class="v">{{ $duiNumero ? 'DUI ' . $duiNumero : '—' }}</td></tr>
            <tr><td class="k">Cargo</td><td class="v">{{ $empleado->cargo?->nombre ?? '—' }}</td></tr>
            <tr><td class="k">Ubicación</td><td class="v">{{ $ubicacion }}</td></tr>
            <tr><td class="k">Ingreso</td><td class="v">{{ $fecha($empleado->fecha_ingreso ?? null) }}</td></tr>
            <tr><td class="k">ISSS / Pensión</td>
              <td class="v">{{ $isssNumero ?: '—' }}
                <span class="muted">· {{ $afpNombre ?? 'Sin AFP' }}@if($afpNumero) · NUP {{ $afpNumero }}@endif</span></td></tr>
          </table>
        </div>
      </div>
    </td>
    <td style="width:44%; padding-left:6px;">
      <div class="card">
        <div class="card-h">
          <div class="t">Liquidación del período</div>
          <div class="s">Quincena {{ $planilla->quincena }} · {{ $mesNombre }} {{ $planilla->anio }}</div>
        </div>
        <div class="card-b">
          <table class="kv">
            <tr><td class="k">Salario base</td><td class="v">{{ $fmt($linea->salario_base) }} <span class="muted">mensual</span></td></tr>
            <tr><td class="k">Días laborados</td><td class="v">{{ rtrim(rtrim(number_format((float) $linea->dias_laborados, 2), '0'), '.') }} <span class="muted">de {{ $linea->dias_quincena ?? 15 }}</span></td></tr>
            <tr><td class="k">Horas diurnas</td><td class="v">{{ number_format((float) $linea->dias_laborados * 8, 1) }}</td></tr>
            <tr><td class="k">Desde</td><td class="v">{{ $fecha($planilla->fecha_inicio) }}</td></tr>
            <tr><td class="k">Hasta</td><td class="v">{{ $fecha($planilla->fecha_fin) }}</td></tr>
            <tr><td class="k">Forma de pago</td><td class="v">{{ $cuentaTxt ? 'Depósito ' . $cuentaTxt : '—' }}</td></tr>
          </table>
        </div>
      </div>
    </td>
  </tr>
</table>

<div class="gap"></div>

{{-- ══ TRES CIFRAS ══ --}}
<table>
  <tr>
    <td style="width:33.3%; padding-right:5px;">
      <div class="stat"><div class="t">Salario del período</div><div class="v">{{ $fmt($salProp) }}</div><div class="s">Salario ordinario de la quincena</div></div>
    </td>
    <td style="width:33.3%; padding:0 2.5px;">
      <div class="stat ing"><div class="t">Ingresos brutos</div><div class="v">{{ $fmt($brutos) }}</div><div class="s">Salario + ingresos variables</div></div>
    </td>
    <td style="width:33.3%; padding-left:5px;">
      <div class="stat des"><div class="t">Deducciones</div><div class="v">{{ $fmt($totalDesc) }}</div><div class="s">ISSS, pensión, renta y otros</div></div>
    </td>
  </tr>
</table>

<div class="gap"></div>

{{-- ══ DETALLE DE INGRESOS Y DESCUENTOS ══ --}}
<table>
  <tr>
    <td style="width:50%; padding-right:6px;">
      <table class="det card">
        <tr><th>Ingresos</th><th class="r">Monto</th></tr>
        <tr>
          <td><div class="concepto">Salario ordinario</div>
            <div class="nota">{{ rtrim(rtrim(number_format((float) $linea->dias_laborados, 2), '0'), '.') }} días · base {{ $fmt($linea->salario_base) }} mensual</div></td>
          <td class="r monto">{{ $fmt($salProp) }}</td>
        </tr>
        @if($asueto > 0)
        <tr><td><div class="concepto">Pago de asueto</div><div class="nota">{{ number_format((float) ($linea->dias_asueto ?? 0), 0) }} día(s) · recargo de ley</div></td><td class="r monto">{{ $fmt($asueto) }}</td></tr>
        @endif
        @if($hExtras > 0)
        <tr><td><div class="concepto">Horas extras</div><div class="nota">{{ number_format((float) ($linea->horas_extras ?? 0), 1) }} h · pago doble</div></td><td class="r monto">{{ $fmt($hExtras) }}</td></tr>
        @endif
        @if($nocturno > 0)
        <tr><td><div class="concepto">Recargo nocturno</div><div class="nota">{{ number_format((float) ($linea->horas_nocturnas ?? 0), 1) }} h · 25% sobre hora ordinaria</div></td><td class="r monto">{{ $fmt($nocturno) }}</td></tr>
        @endif
        @if($vacacion > 0)
        <tr><td><div class="concepto">Vacaciones</div><div class="nota">Pago de vacaciones</div></td><td class="r monto">{{ $fmt($vacacion) }}</td></tr>
        @endif
        @if($comision > 0)
        <tr><td><div class="concepto">Comisiones</div></td><td class="r monto">{{ $fmt($comision) }}</td></tr>
        @endif
        @if($bonif > 0)
        <tr><td><div class="concepto">Bonificaciones</div></td><td class="r monto">{{ $fmt($bonif) }}</td></tr>
        @endif
        @if($variables <= 0)
        <tr><td colspan="2" class="vacio">Sin ingresos adicionales en este período.</td></tr>
        @endif
        <tr class="total"><td>Total ingresos</td><td class="r monto">{{ $fmt($brutos) }}</td></tr>
      </table>
    </td>
    <td style="width:50%; padding-left:6px;">
      <table class="det card">
        <tr><th>Descuentos</th><th class="r">Monto</th></tr>
        <tr>
          <td><div class="concepto">Seguro social (ISSS)</div>
            <span class="tag tag-oblig">Cotización obligatoria</span> <span class="nota">3% · tope cotizable $1,000 mensual</span></td>
          <td class="r monto">{{ $fmt($isss) }}</td>
        </tr>
        <tr>
          <td><div class="concepto">{{ $esIpsfa ? 'Pensión (IPSFA)' : 'Fondo de pensión (AFP)' }}</div>
            <span class="tag tag-oblig">Cotización obligatoria</span> <span class="nota">{{ $afpNombre ?? '' }}</span></td>
          <td class="r monto">{{ $fmt($afp) }}</td>
        </tr>
        <tr>
          <td><div class="concepto">Impuesto sobre la renta</div>
            <span class="tag tag-ret">Retención legal</span> <span class="nota">Ministerio de Hacienda</span></td>
          <td class="r monto">{{ $fmt($renta) }}</td>
        </tr>
        @if($otros > 0)
          @foreach(($linea->detalle_descuentos ?? []) as $desc)
          <tr>
            <td><div class="concepto">{{ $desc['acreedor'] ?? ($desc['concepto'] ?? 'Otro descuento') }}</div>
              <span class="tag tag-orden">Orden de descuento</span>
              @if(!empty($desc['acreedor']) && !empty($desc['concepto']) && $desc['concepto'] !== $desc['acreedor'])
                <span class="nota">{{ $desc['concepto'] }}</span>
              @endif</td>
            <td class="r monto">{{ $fmt($desc['monto_quincenal'] ?? 0) }}</td>
          </tr>
          @endforeach
        @endif
        <tr class="total"><td>Total descuentos</td><td class="r monto">{{ $fmt($totalDesc) }}</td></tr>
      </table>
    </td>
  </tr>
</table>

<div class="gap"></div>

{{-- ══ CIERRE ══ --}}
<div class="card">
  <div class="card-h"><div class="t">Cierre del comprobante</div><div class="s">Resumen de la liquidación</div></div>
  <table class="cierre">
    <tr><td>Salario ordinario del período</td><td class="r">{{ $fmt($salProp) }}</td></tr>
    <tr><td>(+) Ingresos variables (asueto, extras, nocturnidad, vacaciones, comisiones, bonos)</td><td class="r">{{ $fmt($variables) }}</td></tr>
    <tr class="sub"><td>(=) Total ingresos brutos</td><td class="r">{{ $fmt($brutos) }}</td></tr>
    <tr class="menos"><td>(−) Deducciones de ley (ISSS, pensión y renta)</td><td class="r">{{ $fmt($legal) }}</td></tr>
    <tr class="menos"><td>(−) Otros descuentos (órdenes de descuento)</td><td class="r">{{ $fmt($otros) }}</td></tr>
    <tr class="neto"><td>(=) NETO A PAGAR</td><td class="r">{{ $fmt($linea->salario_neto) }}</td></tr>
  </table>
</div>

{{-- ══ FIRMA ══ --}}
<div class="firma">
  <div class="linea">
    <div class="n">{{ strtoupper($firmante['nombre']) }}</div>
    <div class="c">{{ $firmante['cargo'] }}</div>
    <div class="e">Cadejo Brewing Company</div>
  </div>
</div>

{{-- ══ PIE ══ --}}
<table class="pie">
  <tr>
    <td>
      <div class="marca">GESTIÓN DE TALENTO HUMANO · CADEJO</div>
      Si encuentra alguna inconsistencia en su comprobante, comuníquese con Recursos Humanos.
    </td>
    <td style="text-align:right; white-space:nowrap;">
      Generado el {{ now()->setTimezone('America/El_Salvador')->format('d/m/Y H:i') }}<br>
      Código {{ $empleado->codigo }} · Q{{ $planilla->quincena }}-{{ str_pad($planilla->mes, 2, '0', STR_PAD_LEFT) }}-{{ $planilla->anio }}
    </td>
  </tr>
</table>

</div>
</body>
</html>
