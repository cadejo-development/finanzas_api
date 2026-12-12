<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
@php
  $m   = $d['montos'] ?? null;
  $sinSalario = !empty($d['ocultar_salario']) || empty($m);
  $emp = $d['empleado'];
  $f   = $d['firmante'];
  $fmt = fn($v) => '$' . number_format((float) $v, 2);
  $emitida = \Carbon\Carbon::parse($d['emitida']);
  $vence   = \Carbon\Carbon::parse($d['vence']);
  $folio   = 'CS-' . $emp['codigo'] . '-' . $emitida->format('Ymd') . '-' . strtoupper(substr($d['token'], 0, 6));
@endphp
<style>
@page { margin: 0; }
* { margin: 0; padding: 0; box-sizing: border-box; }
body { font-family: 'DejaVu Sans', Arial, sans-serif; font-size: 10px; color: #1C1B19; }
table { border-collapse: collapse; width: 100%; }
td { vertical-align: top; }

/* Membrete */
.membrete { background: #121312; border-bottom: 5px solid #BF3F20; }
.membrete td { vertical-align: middle; }
.membrete .logo { width: 140px; padding: 12px 0 12px 40px; }
.membrete .logo img { width: 100px; height: 100px; }
.membrete .emp { padding: 16px 12px; color: #F5F2EC; }
.membrete .emp .n { font-size: 15px; font-weight: bold; letter-spacing: .3px; }
.membrete .emp .s { font-size: 8px; color: #BFB5A9; letter-spacing: 1.6px; text-transform: uppercase; margin-top: 3px; }
.membrete .folio { width: 190px; padding: 16px 46px 16px 0; text-align: right; color: #BFB5A9; font-size: 7.5px; }
.membrete .folio b { display: block; color: #EB7439; font-size: 8.5px; letter-spacing: .5px; margin-top: 2px; }

.cuerpo { padding: 26px 56px 0 56px; }
.titulo { text-align: center; font-size: 17px; font-weight: bold; color: #121312; letter-spacing: 2px; }
.titulo-linea { width: 70px; height: 3px; background: #EB7439; margin: 7px auto 0 auto; }
.dirigido { margin-top: 22px; font-weight: bold; font-size: 10.5px; color: #63181D; letter-spacing: .6px; }
.texto { margin-top: 10px; font-size: 10.5px; line-height: 1.65; text-align: justify; }
.texto b { color: #121312; }

/* Detalle */
.detalle { margin-top: 16px; border: 1px solid #E4DDD4; }
.detalle td { padding: 5px 12px; border-bottom: 1px solid #F1ECE6; font-size: 10px; }
.detalle td.r { text-align: right; font-family: 'DejaVu Sans Mono', monospace; white-space: nowrap; width: 130px; }
.detalle .sec td { background: #F7F3EE; color: #63181D; font-weight: bold; font-size: 8px; letter-spacing: 1.2px; text-transform: uppercase; padding: 4px 12px; }
.detalle .tot td { font-weight: bold; color: #121312; border-top: 1.5px solid #EB7439; background: #FBEDE6; }
.detalle .liq td { background: #121312; color: #F5F2EC; font-weight: bold; font-size: 11.5px; padding: 8px 12px; border-bottom: none; }
.detalle .liq td.r { color: #EB7439; font-size: 13px; }

.cierre { margin-top: 16px; font-size: 10.5px; line-height: 1.65; text-align: justify; }

/* Firma + QR */
.pie-doc { margin-top: 26px; }
.firma .at { font-size: 10px; }
.firma .linea { width: 230px; border-top: 1px solid #5B5652; margin-top: 46px; padding-top: 5px; }
.firma .n { font-weight: bold; font-size: 10.5px; color: #121312; }
.firma .c { color: #63181D; font-size: 9px; margin-top: 1px; }
.firma .x { color: #5B5652; font-size: 8.5px; margin-top: 1px; }
.qr { width: 190px; }
.qr-box { border: 1px solid #E4DDD4; border-top: 3px solid #BF3F20; padding: 10px; text-align: center; }
.qr-box img { width: 120px; height: 120px; }
.qr-box .t { font-size: 7.5px; font-weight: bold; letter-spacing: 1.2px; text-transform: uppercase; color: #121312; margin-bottom: 6px; }
.qr-box .v { font-size: 8px; color: #63181D; font-weight: bold; margin-top: 6px; }
.qr-box .s { font-size: 6.8px; color: #8A7F74; margin-top: 2px; line-height: 1.35; }

/* Pie de página */
.footer { position: fixed; bottom: 0; left: 0; right: 0; background: #121312; border-top: 4px solid #BF3F20; color: #BFB5A9;
  font-size: 7.2px; padding: 9px 46px; }
.footer b { color: #F5F2EC; }
</style>
</head>
<body>

<div class="footer">
  <table><tr>
    <td><b>CADEJO BREWING COMPANY, S.A. DE C.V.</b> · {{ $f['direccion'] }}</td>
    <td style="text-align:right">Documento verificable · Folio {{ $folio }}</td>
  </tr></table>
</div>

<table class="membrete">
  <tr>
    @if($logoB64)<td class="logo"><img src="{{ $logoB64 }}" alt="Cadejo"></td>@endif
    <td class="emp">
      <div class="n">CADEJO BREWING COMPANY, S.A. DE C.V.</div>
      <div class="s">Recursos Humanos · Gestión de Talento</div>
    </td>
    <td class="folio">
      Folio<b>{{ $folio }}</b>
      <div style="margin-top:5px">Emitida el {{ $emitida->format('d/m/Y') }}</div>
    </td>
  </tr>
</table>

<div class="cuerpo">
  <div class="titulo">{{ $sinSalario ? 'CONSTANCIA LABORAL' : 'CONSTANCIA DE SALARIO' }}</div>
  <div class="titulo-linea"></div>

  <div class="dirigido">{{ mb_strtoupper($d['dirigido_a'], 'UTF-8') }}</div>

  <div class="texto">
    Por medio de la presente hacemos constar que <b>{{ $emp['nombre'] }}</b> labora de forma
    <b>{{ $emp['modalidad'] }}</b>@if($emp['cargo']) como <b>{{ $emp['cargo'] }}</b>@endif
    para <b>CADEJO BREWING COMPANY, S.A. DE C.V.</b>, desde el
    <b>{{ $emp['fecha_ingreso'] ? \Carbon\Carbon::parse($emp['fecha_ingreso'])->format('d/m/Y') : '—' }}</b>@if($sinSalario).@else,
    devengando un ingreso mensual de <b>{{ $fmt($m['ingresos']) }}</b> dólares de los Estados Unidos de América,
    según el detalle siguiente:@endif
  </div>

  @unless($sinSalario)
  <table class="detalle">
    <tr class="sec"><td colspan="2">Ingresos mensuales</td></tr>
    <tr><td>Salario</td><td class="r">{{ $fmt($m['salario']) }}</td></tr>
    @if($m['honorarios'] > 0)
    <tr><td>Honorarios</td><td class="r">{{ $fmt($m['honorarios']) }}</td></tr>
    @endif
    <tr class="tot"><td>Total ingresos</td><td class="r">{{ $fmt($m['ingresos']) }}</td></tr>

    <tr class="sec"><td colspan="2">Deducciones mensuales</td></tr>
    <tr><td>ISSS</td><td class="r">{{ $fmt($m['isss']) }}</td></tr>
    <tr><td>{{ $m['afp_nombre'] === 'IPSFA' ? 'IPSFA' : 'AFP' }}</td><td class="r">{{ $fmt($m['afp']) }}</td></tr>
    @if($m['renta'] > 0)
    <tr><td>Impuesto sobre la renta (salario)</td><td class="r">{{ $fmt($m['renta']) }}</td></tr>
    @endif
    @if($m['isr_honorarios'] > 0)
    <tr><td>ISR 10% (honorarios)</td><td class="r">{{ $fmt($m['isr_honorarios']) }}</td></tr>
    @endif
    <tr><td>Préstamos y órdenes de descuento</td><td class="r">{{ $fmt($m['prestamos']) }}</td></tr>
    <tr class="tot"><td>Total deducciones</td><td class="r">{{ $fmt($m['deducciones']) }}</td></tr>

    <tr class="liq"><td>SALARIO LÍQUIDO A RECIBIR</td><td class="r">{{ $fmt($m['liquido']) }}</td></tr>
  </table>
  @endunless

  <div class="cierre">
    Y para los usos que el interesado estime convenientes, se extiende la presente constancia en San Salvador,
    {{ $fechaLetras }}.
  </div>

  <table class="pie-doc">
    <tr>
      <td class="firma">
        <div class="at">Atentamente,<br>Por CADEJO BREWING COMPANY, S.A. DE C.V.</div>
        <div class="linea">
          <div class="n">{{ $f['nombre'] }}</div>
          <div class="c">{{ $f['cargo'] }}</div>
          <div class="x">{{ $f['direccion'] }}</div>
          @if(!empty($f['correo']))<div class="x">Correo: {{ $f['correo'] }}</div>@endif
        </div>
      </td>
      <td class="qr">
        <div class="qr-box">
          <div class="t">Verifique esta constancia</div>
          <img src="{{ $qr }}" alt="QR de verificación">
          <div class="v">Válida hasta el {{ $vence->format('d/m/Y') }}</div>
          <div class="s">Escanee el código para confirmar su autenticidad.<br>Después de esa fecha la consulta ya no estará disponible.</div>
        </div>
      </td>
    </tr>
  </table>
</div>

</body>
</html>
