<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
@php $fmt = fn($v) => '$' . number_format((float) $v, 2); @endphp
<style>
@page { margin: 0; }
* { margin: 0; padding: 0; box-sizing: border-box; }
body { font-family: 'DejaVu Sans', Arial, sans-serif; font-size: 9.5px; color: #1C1B19; }
table { border-collapse: collapse; width: 100%; }
td { vertical-align: top; }
.pagina { page-break-after: always; position: relative; }
.pagina:last-child { page-break-after: auto; }

.membrete { background: #121312; border-bottom: 5px solid #BF3F20; }
.membrete td { vertical-align: middle; }
.membrete .logo { width: 120px; padding: 10px 0 10px 40px; }
.membrete .logo img { width: 80px; height: 80px; }
.membrete .emp { padding: 14px 12px; color: #F5F2EC; }
.membrete .emp .n { font-size: 14px; font-weight: bold; letter-spacing: .3px; }
.membrete .emp .s { font-size: 8px; color: #BFB5A9; margin-top: 3px; }
.membrete .per { width: 200px; padding: 14px 46px 14px 0; text-align: right; color: #BFB5A9; font-size: 7.5px; }
.membrete .per b { display: block; color: #EB7439; font-size: 9px; margin-top: 2px; }

.cuerpo { padding: 20px 52px 0 52px; }
.titulo { text-align: center; font-size: 14px; font-weight: bold; color: #121312; letter-spacing: 1.5px; }
.sub { text-align: center; font-size: 9.5px; color: #63181D; margin-top: 3px; }
.titulo-linea { width: 70px; height: 3px; background: #EB7439; margin: 7px auto 0 auto; }
.prelim { margin-top: 10px; border: 1px solid #EB7439; background: #FBEDE6; color: #BF3F20; font-weight: bold; text-align: center; padding: 5px; font-size: 8.5px; letter-spacing: .5px; }

.ficha { margin-top: 14px; border: 1px solid #E4DDD4; }
.ficha td { padding: 5px 12px; font-size: 9.5px; }
.ficha .k { width: 90px; color: #5B5652; font-size: 8px; text-transform: uppercase; letter-spacing: .8px; padding-top: 6px; }
.ficha .v { font-weight: bold; color: #121312; }

.det { margin-top: 12px; border: 1px solid #E4DDD4; }
.det td { padding: 3.5px 12px; border-bottom: 1px solid #F1ECE6; }
.det td.r { text-align: right; font-family: 'DejaVu Sans Mono', monospace; white-space: nowrap; width: 120px; }
.det td.i { padding-left: 28px; }
.det .sec td { background: #121312; color: #F5F2EC; font-weight: bold; font-size: 8px; letter-spacing: 1.2px; text-transform: uppercase; padding: 5px 12px; }
.det .sub2 td { background: #F7F3EE; color: #63181D; font-weight: bold; font-size: 8px; letter-spacing: .8px; text-transform: uppercase; }
.det .st td { font-weight: bold; color: #121312; border-top: 1px solid #BFB5A9; }
.det .tot td { font-weight: bold; color: #121312; border-top: 1.5px solid #EB7439; background: #FBEDE6; }
.det .grand td { background: #121312; color: #F5F2EC; font-weight: bold; font-size: 10.5px; padding: 7px 12px; border-bottom: none; }
.det .grand td.r { color: #EB7439; }

.lugar { margin-top: 16px; font-size: 9.5px; }
.firma { margin-top: 40px; width: 240px; border-top: 1px solid #5B5652; padding-top: 5px; }
.firma .n { font-weight: bold; font-size: 10px; color: #121312; }
.firma .c { color: #63181D; font-size: 8.5px; margin-top: 1px; }
.pie { position: absolute; bottom: -1px; left: 0; right: 0; background: #121312; color: #BFB5A9; font-size: 7px; padding: 7px 52px; }
</style>
</head>
<body>
@foreach($constancias as $c)
<div class="pagina" style="height: 1056px;">
  <table class="membrete"><tr>
    <td class="logo">@if($logoB64)<img src="{{ $logoB64 }}">@endif</td>
    <td class="emp">
      <div class="n">{{ $empresa }}</div>
      <div class="s">NIT {{ $nitEmpresa }} · {{ $direccion }}</div>
    </td>
    <td class="per">PERÍODO<b>1 de enero al 31 de diciembre de {{ $anio }}</b></td>
  </tr></table>

  <div class="cuerpo">
    <div class="titulo">CONSTANCIA DE RETENCIONES</div>
    <div class="sub">de Impuesto sobre la Renta · Art. 145 del Código Tributario</div>
    <div class="titulo-linea"></div>

    @if($c['preliminar'])
      <div class="prelim">PRELIMINAR · el año o alguna planilla aún no está cerrada; los montos pueden cambiar</div>
    @endif

    <table class="ficha">
      <tr><td class="k">Empleado</td><td class="v">{{ $c['nombre'] }}</td><td class="k">Código</td><td class="v">{{ $c['codigo'] }}</td></tr>
      <tr><td class="k">NIT / DUI</td><td class="v" colspan="3">{{ $c['nit'] ?: '—' }}</td></tr>
    </table>

    <table class="det">
      <tr class="sec"><td colspan="2">1. Ingresos</td></tr>
      <tr class="sub2"><td colspan="2">1.1 Sueldo con subordinación o dependencia laboral</td></tr>
      <tr><td class="i">Sueldos (servicios de carácter permanente) más bonificaciones y comisiones</td><td class="r">{{ $fmt($c['sueldos'] + $c['bonificaciones'] + $c['comisiones']) }}</td></tr>
      <tr><td class="i">Vacaciones</td><td class="r">{{ $fmt($c['vacaciones']) }}</td></tr>
      <tr class="st"><td>Sub-total: monto devengado más bonificaciones</td><td class="r">{{ $fmt($c['devengado']) }}</td></tr>
      <tr><td class="i">Más: aguinaldo gravado (excedente de la exención)</td><td class="r">{{ $fmt($c['aguinaldo_gravado']) }}</td></tr>
      <tr><td class="i">Menos: cotización AFP (ingreso no gravado)</td><td class="r">{{ $fmt($c['afp']) }}</td></tr>
      <tr class="st"><td>Sub-total: monto gravado</td><td class="r">{{ $fmt($c['gravado']) }}</td></tr>
      <tr><td class="i">Menos: cotización ISSS</td><td class="r">{{ $fmt($c['isss']) }}</td></tr>
      <tr class="tot"><td>Total de ingresos sujetos a retención del ISR (Código 01)</td><td class="r">{{ $fmt($c['sujeto']) }}</td></tr>

      <tr class="sub2"><td colspan="2">1.2 Servicios sin dependencia laboral</td></tr>
      <tr class="tot"><td>Total de ingresos sin dependencia laboral (Código 11)</td><td class="r">{{ $fmt($c['honorarios']) }}</td></tr>

      <tr class="sub2"><td colspan="2">1.3 Ingresos no gravados</td></tr>
      <tr><td class="i">Cotización AFP</td><td class="r">{{ $fmt($c['afp']) }}</td></tr>
      <tr><td class="i">Aguinaldo exento</td><td class="r">{{ $fmt($c['aguinaldo_exento']) }}</td></tr>
      <tr><td class="i">Indemnización y otros ingresos no gravados (Código 70)</td><td class="r">{{ $fmt($c['otros_no_gravados']) }}</td></tr>
      <tr class="tot"><td>Total de ingresos no gravados</td><td class="r">{{ $fmt($c['no_gravados'] + $c['afp']) }}</td></tr>

      <tr class="sec"><td colspan="2">2. Retenciones</td></tr>
      <tr><td class="i">Impuesto sobre la renta por servicios con dependencia laboral</td><td class="r">{{ $fmt($c['renta_dependencia']) }}</td></tr>
      <tr><td class="i">Impuesto sobre la renta por servicios sin dependencia laboral</td><td class="r">{{ $fmt($c['renta_sin_dependencia']) }}</td></tr>
      <tr><td class="i">Instituto Salvadoreño del Seguro Social</td><td class="r">{{ $fmt($c['isss']) }}</td></tr>
      <tr><td class="i">AFP</td><td class="r">{{ $fmt($c['afp']) }}</td></tr>
      <tr class="grand"><td>Total de retenciones</td><td class="r">{{ $fmt($c['total_retenciones'] + $c['isss'] + $c['afp']) }}</td></tr>
    </table>

    <div class="lugar">{{ $fechaTexto }}</div>
    <div class="firma">
      <div class="n">{{ $firmante['nombre'] }}</div>
      <div class="c">{{ $firmante['cargo'] }} · {{ $empresa }}</div>
    </div>
  </div>

  <div class="pie">Constancia emitida con base en las planillas registradas en el portal de Talento Humano de {{ $empresa }} para el ejercicio {{ $anio }}.</div>
</div>
@endforeach
</body>
</html>
