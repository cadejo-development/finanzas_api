<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
@php $fmt = fn($v) => '$' . number_format((float) $v, 2); @endphp
<style>
@page { margin: 0; }
* { margin: 0; padding: 0; box-sizing: border-box; }
body { font-family: 'DejaVu Sans', Arial, sans-serif; font-size: 10px; color: #1C1B19; }
table { border-collapse: collapse; width: 100%; }
td { vertical-align: top; }
.pagina { page-break-after: always; position: relative; height: 1056px; }
.pagina:last-child { page-break-after: auto; }

.membrete { background: #121312; border-bottom: 5px solid #BF3F20; }
.membrete td { vertical-align: middle; }
.membrete .logo { width: 120px; padding: 10px 0 10px 40px; }
.membrete .logo img { width: 80px; height: 80px; }
.membrete .emp { padding: 14px 40px 14px 12px; color: #F5F2EC; }
.membrete .emp .n { font-size: 15px; font-weight: bold; letter-spacing: .3px; }
.membrete .emp .s { font-size: 8.5px; color: #BFB5A9; margin-top: 3px; }

.cuerpo { padding: 22px 60px 0 60px; }
.lugar { font-size: 10px; }
.titulo { margin-top: 18px; text-align: center; font-size: 12.5px; font-weight: bold; color: #121312; letter-spacing: .8px; line-height: 1.45; }
.titulo-linea { width: 70px; height: 3px; background: #EB7439; margin: 7px auto 0 auto; }
.prelim { margin-top: 10px; border: 1px solid #EB7439; background: #FBEDE6; color: #BF3F20; font-weight: bold; text-align: center; padding: 5px; font-size: 8.5px; }
.texto { margin-top: 14px; font-size: 10.5px; line-height: 1.6; text-align: justify; }
.texto b { color: #121312; }

.det { margin-top: 12px; border: 1px solid #E4DDD4; }
.det td { padding: 4px 14px; border-bottom: 1px solid #F1ECE6; }
.det td.r { text-align: right; font-family: 'DejaVu Sans Mono', monospace; white-space: nowrap; width: 130px; }
.det td.i { padding-left: 26px; }
.det .sec td { background: #121312; color: #F5F2EC; font-weight: bold; font-size: 8.5px; letter-spacing: 1.2px; text-transform: uppercase; padding: 5px 14px; }
.det .st td { font-weight: bold; color: #121312; border-top: 1px solid #BFB5A9; background: #F7F3EE; }
.det .tot td { font-weight: bold; color: #121312; border-top: 1.5px solid #EB7439; background: #FBEDE6; }
.det .grand td { background: #121312; color: #F5F2EC; font-weight: bold; font-size: 11px; padding: 8px 14px; border-bottom: none; }
.det .grand td.r { color: #EB7439; }

.declara { margin-top: 18px; font-size: 10px; line-height: 1.6; text-align: justify; font-weight: bold; color: #121312; }
.firma { margin-top: 60px; width: 260px; border-top: 1px solid #5B5652; padding-top: 5px; }
.firma .n { font-weight: bold; font-size: 10px; color: #121312; }
.firma .c { color: #63181D; font-size: 9px; margin-top: 1px; }
.pie { position: absolute; bottom: 0; left: 0; right: 0; background: #121312; color: #BFB5A9; font-size: 7px; padding: 7px 60px; }
</style>
</head>
<body>
@foreach($constancias as $c)
<div class="pagina">
  <table class="membrete"><tr>
    <td class="logo">@if($logoB64)<img src="{{ $logoB64 }}">@endif</td>
    <td class="emp">
      <div class="n">{{ $empresa }}</div>
      <div class="s">NIT {{ $nitEmpresa }} · {{ $direccion }}</div>
    </td>
  </tr></table>

  <div class="cuerpo">
    <div class="lugar">{{ $fechaTexto }}</div>

    <div class="titulo">DETALLE DE INGRESOS, DEDUCCIONES Y RETENCIONES<br>CORRESPONDIENTES AL AÑO {{ $anio }}</div>
    <div class="titulo-linea"></div>

    @if($c['preliminar'])
      <div class="prelim">PRELIMINAR · el año o alguna planilla aún no está cerrada; los montos pueden cambiar</div>
    @endif

    <div class="texto">
      A quien interese y para efectos de declaración del Impuesto sobre la Renta, el infrascrito agente de retención
      hace constar que los ingresos devengados por <b>{{ $c['nombre'] }}</b>, con N.I.T. <b>{{ $c['nit'] ?: '—' }}</b>,
      durante el período comprendido de enero a diciembre del año {{ $anio }}, son los siguientes:
    </div>

    <table class="det">
      <tr class="sec"><td colspan="2">Ingresos gravados</td></tr>
      <tr><td class="i">Sueldos y otros ingresos</td><td class="r">{{ $fmt($c['sueldos']) }}</td></tr>
      <tr><td class="i">Vacaciones</td><td class="r">{{ $fmt($c['vacaciones']) }}</td></tr>
      <tr><td class="i">Bonificaciones</td><td class="r">{{ $fmt($c['bonificaciones']) }}</td></tr>
      <tr><td class="i">Aguinaldo (excedente de la exención)</td><td class="r">{{ $fmt($c['aguinaldo_gravado']) }}</td></tr>
      <tr><td class="i">Comisiones</td><td class="r">{{ $fmt($c['comisiones']) }}</td></tr>
      <tr class="st"><td>Subtotal ingresos con rentas gravadas en el año</td><td class="r">{{ $fmt($c['subtotal_gravado']) }}</td></tr>
      <tr><td class="i">(−) A.F.P.</td><td class="r">{{ $fmt($c['afp']) }}</td></tr>
      <tr><td class="i">(−) I.S.S.S.</td><td class="r">{{ $fmt($c['isss']) }}</td></tr>
      <tr class="tot"><td>Total ingresos sujetos a retención</td><td class="r">{{ $fmt($c['sujeto']) }}</td></tr>

      <tr class="sec"><td colspan="2">Rentas no gravadas</td></tr>
      <tr><td class="i">Aguinaldo</td><td class="r">{{ $fmt($c['aguinaldo_exento']) }}</td></tr>
      <tr><td class="i">Indemnización</td><td class="r">{{ $fmt($c['otros_no_gravados']) }}</td></tr>
      <tr class="tot"><td>Total rentas no gravadas en el año</td><td class="r">{{ $fmt($c['no_gravados']) }}</td></tr>

      @if($c['honorarios'] > 0)
      <tr class="sec"><td colspan="2">Servicios sin dependencia laboral</td></tr>
      <tr><td class="i">Honorarios</td><td class="r">{{ $fmt($c['honorarios']) }}</td></tr>
      <tr><td class="i">Retención 10 %</td><td class="r">{{ $fmt($c['renta_sin_dependencia']) }}</td></tr>
      @endif

      <tr class="grand"><td>Impuesto sobre la Renta retenido en el año</td><td class="r">{{ $fmt($c['total_retenciones']) }}</td></tr>
    </table>

    <div class="declara">
      EL SUSCRITO HACE CONSTAR QUE HA EFECTUADO LA RETENCIÓN DEL IMPUESTO SOBRE LA RENTA CORRESPONDIENTE A LAS
      REMUNERACIONES PAGADAS A LA PERSONA CUYOS DATOS SE EXPRESAN ARRIBA.
    </div>

    <div class="firma">
      <div class="n">Agente de Retención</div>
      <div class="c">(Representante Legal o Apoderado)</div>
    </div>
  </div>

  <div class="pie">{{ $empresa }} · Constancia emitida con base en las planillas registradas en el portal de Talento Humano para el ejercicio {{ $anio }}.</div>
</div>
@endforeach
</body>
</html>
