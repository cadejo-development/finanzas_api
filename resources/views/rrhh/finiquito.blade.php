<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
@php
  $fmt   = fn($v) => '$' . number_format((float) $v, 2);
  $fecha = fn($x) => $x ? \Carbon\Carbon::parse($x)->format('d/m/Y') : '—';
  $nombre = mb_strtoupper(trim(($e->nombres ?? '') . ' ' . ($e->apellidos ?? '')), 'UTF-8');
  $esRenuncia = $d->tipo === 'renuncia';
@endphp
<style>
@page { margin: 0; }
* { margin: 0; padding: 0; box-sizing: border-box; }
body { font-family: 'DejaVu Sans', Arial, sans-serif; font-size: 9.6px; color: #1C1B19; }
table { border-collapse: collapse; width: 100%; }
td { vertical-align: top; }
.membrete { background: #121312; border-bottom: 5px solid #BF3F20; }
.membrete td { vertical-align: middle; }
.membrete .logo { width: 130px; padding: 12px 0 12px 40px; }
.membrete .logo img { width: 90px; height: 90px; }
.membrete .emp { color: #F5F2EC; padding: 12px; }
.membrete .emp .n { font-size: 14px; font-weight: bold; }
.membrete .emp .s { font-size: 7.6px; color: #BFB5A9; letter-spacing: 1.5px; text-transform: uppercase; margin-top: 3px; }
.cuerpo { padding: 22px 50px 0 50px; }
.titulo { text-align: center; font-size: 17px; font-weight: bold; letter-spacing: 3px; color: #121312; }
.raya { width: 70px; height: 3px; background: #EB7439; margin: 6px auto 0 auto; }
.ficha { margin-top: 16px; border: 1px solid #E4DDD4; }
.ficha td { padding: 4px 10px; border-bottom: 1px solid #F1ECE6; }
.ficha .k { width: 110px; font-size: 7px; letter-spacing: .8px; color: #8A7F74; text-transform: uppercase; font-weight: bold; padding-top: 5px; }
.ficha .v { font-weight: bold; }
.det { margin-top: 12px; border: 1px solid #E4DDD4; }
.det td { padding: 4px 12px; border-bottom: 1px solid #F1ECE6; }
.det td.r { text-align: right; font-family: 'DejaVu Sans Mono', monospace; width: 120px; }
.det .sec td { background: #F7F3EE; color: #63181D; font-weight: bold; font-size: 7.4px; letter-spacing: 1.2px; text-transform: uppercase; }
.det .menos td { color: #BF3F20; }
.det .tot td { background: #121312; color: #F5F2EC; font-weight: bold; font-size: 11px; padding: 7px 12px; border-bottom: none; }
.det .tot td.r { color: #EB7439; font-size: 12.5px; }
.letras { margin-top: 6px; font-size: 8.6px; color: #5B5652; text-align: right; }
.texto { margin-top: 14px; font-size: 10px; line-height: 1.6; text-align: justify; }
.cheque { margin-top: 12px; border: 1px dashed #BF3F20; padding: 8px 12px; font-size: 9.4px; }
.cheque td { padding: 2px 0; }
.firmas { margin-top: 40px; }
.firmas td { width: 50%; text-align: center; padding: 0 18px; }
.firmas .l { border-top: 1px solid #5B5652; padding-top: 4px; font-weight: bold; font-size: 9.4px; }
.firmas .c { font-size: 8px; color: #63181D; margin-top: 1px; }
.huella { margin-top: 10px; width: 70px; height: 80px; border: 1px solid #D9D2C8; margin-left: auto; margin-right: auto; font-size: 6.5px; color: #8A7F74; text-align: center; padding-top: 66px; }
.footer { position: fixed; bottom: 0; left: 0; right: 0; background: #121312; border-top: 4px solid #BF3F20; color: #BFB5A9; font-size: 7px; padding: 8px 40px; }
</style>
</head>
<body>
<div class="footer">CADEJO BREWING COMPANY, S.A. DE C.V. · Recursos Humanos · Finiquito código {{ $e->codigo ?? '' }} · Desvinculación #{{ $d->id }}</div>

<table class="membrete"><tr>
  @if($logoB64)<td class="logo"><img src="{{ $logoB64 }}" alt="Cadejo"></td>@endif
  <td class="emp"><div class="n">CADEJO BREWING COMPANY, S.A. DE C.V.</div><div class="s">Recursos Humanos · Gestión de Talento</div></td>
</tr></table>

<div class="cuerpo">
  <div class="titulo">FINIQUITO LABORAL</div>
  <div class="raya"></div>

  <table class="ficha">
    <tr><td class="k">Colaborador</td><td class="v">{{ $nombre }}</td><td class="k">Código</td><td class="v">{{ $e->codigo ?? '' }}</td></tr>
    <tr><td class="k">DUI</td><td class="v">{{ $dui ?: '—' }}</td><td class="k">Cargo</td><td class="v">{{ $e->cargo ?? $d->cargo_nombre ?? '—' }}</td></tr>
    <tr><td class="k">Fecha de ingreso</td><td class="v">{{ $fecha($e->fecha_ingreso ?? null) }}</td><td class="k">Fecha de retiro</td><td class="v">{{ $fecha($d->fecha_efectiva) }}</td></tr>
    <tr><td class="k">Causa</td><td class="v" colspan="3">{{ $esRenuncia ? 'Renuncia voluntaria' : 'Despido' }}</td></tr>
  </table>

  <table class="det">
    <tr class="sec"><td colspan="2">Liquidación</td></tr>
    @if($liq['indemnizacion'] > 0)
    <tr><td>{{ $esRenuncia ? 'Prestación económica por renuncia voluntaria' : 'Indemnización' }}</td><td class="r">{{ $fmt($liq['indemnizacion']) }}</td></tr>
    @endif
    <tr><td>Vacación proporcional</td><td class="r">{{ $fmt($liq['vacacion']) }}</td></tr>
    @if($liq['descuentos_vacacion'] > 0)
    <tr class="menos"><td>(−) ISSS, AFP y renta sobre la vacación proporcional</td><td class="r">{{ $fmt($liq['descuentos_vacacion']) }}</td></tr>
    @endif
    <tr><td>Aguinaldo proporcional</td><td class="r">{{ $fmt($liq['aguinaldo']) }}</td></tr>
    @if($liq['propinas'] > 0)
    <tr><td>Propinas pendientes</td><td class="r">{{ $fmt($liq['propinas']) }}</td></tr>
    @endif
    @if($liq['otros'] > 0)
    <tr><td>Otros</td><td class="r">{{ $fmt($liq['otros']) }}</td></tr>
    @endif
    <tr class="tot"><td>TOTAL A RECIBIR (CHEQUE)</td><td class="r">{{ $fmt($totalCheque) }}</td></tr>
  </table>
  <div class="letras">{{ $totalLetras }}</div>
  @if($planilla)
  <div class="letras">El salario de la quincena Q{{ $planilla->quincena }} {{ str_pad($planilla->mes, 2, '0', STR_PAD_LEFT) }}/{{ $planilla->anio }} se paga por depósito bancario y no forma parte de este cheque.</div>
  @endif

  <div class="texto">
    Yo, <b>{{ $nombre }}</b>, con Documento Único de Identidad número <b>{{ $dui ?: '__________' }}</b>, hago constar que he recibido
    de <b>CADEJO BREWING COMPANY, S.A. DE C.V.</b> la cantidad de <b>{{ $fmt($totalCheque) }}</b> ({{ $totalLetras }}), mediante cheque,
    en concepto de liquidación de prestaciones laborales derivadas de la terminación de mi relación laboral
    por {{ $esRenuncia ? 'renuncia voluntaria' : 'despido' }} con fecha {{ $fecha($d->fecha_efectiva) }}. Con dicho pago me doy por
    completamente pagado(a), junto con el salario depositado en mi cuenta, y otorgo a la sociedad el más amplio y total finiquito,
    declarando que no tengo reclamo alguno pendiente por salarios, propinas, horas extras, vacaciones, aguinaldo, indemnización ni ningún otro concepto.
  </div>

  <table class="cheque"><tr>
    <td>Cheque N.º ______________________</td><td>Banco ______________________</td><td>Fecha ____ / ____ / ______</td>
  </tr></table>

  <div class="texto">San Salvador, ____ de ________________ de ______.</div>

  <table class="firmas"><tr>
    <td><div class="l">{{ $nombre }}</div><div class="c">Colaborador(a) · DUI {{ $dui ?: '' }}</div><div class="huella">Huella</div></td>
    <td><div class="l">Recursos Humanos</div><div class="c">Cadejo Brewing Company, S.A. de C.V.</div></td>
  </tr></table>
</div>
</body>
</html>
