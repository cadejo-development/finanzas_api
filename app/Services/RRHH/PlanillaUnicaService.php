<?php

namespace App\Services\RRHH;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Planilla Única (SPU) de la SSF — archivo mensual de cotizaciones ISSS / AFP.
 *
 * Fuente de reglas: "Estructura del archivo de carga" y "Creación del archivo en formato CSV"
 * (SSF), y el archivo SPU de agosto 2026 que Cadejo presentó (formato real aceptado).
 *
 * Formato: 21 columnas, sin encabezados, separador coma, punto decimal, UTF-8 sin BOM,
 * fin de línea LF, nombres en mayúsculas (con tildes y Ñ). Una fila por empleado; los
 * empleados con incapacidad ISSS subsidiada llevan una segunda fila con código 12.
 *
 * Origen de los datos: planillas de SALARIOS del mes (1Q + 2Q, líneas activas) y sus
 * movimientos (incapacidades, permisos sin goce, vacaciones); empleados (ingreso,
 * pensionado); desvinculaciones (retiro); expediente_documentos (DUI, ISSS, AFP).
 */
class PlanillaUnicaService
{
    /** Partículas que forman parte del apellido o nombre siguiente (DE LEON, DEL CID, DE LA O…) */
    private const PARTICULAS = ['DE', 'DEL', 'LA', 'LAS', 'LOS', 'SAN', 'SANTA', 'Y', 'VAN', 'VON', 'MC'];

    /**
     * @param array{nit: string, patronal: string, centro: string} $empresa
     * @return array{filas: array, advertencias: array, resumen: array}
     */
    public function generar(int $anio, int $mes, array $empresa): array
    {
        $ini     = Carbon::create($anio, $mes, 1)->startOfDay();
        $fin     = $ini->copy()->endOfMonth();
        $diasMes = $ini->daysInMonth;
        $periodo = str_pad((string) $mes, 2, '0', STR_PAD_LEFT) . $anio;

        $planillaIds = DB::connection('rrhh')->table('planillas')
            ->where('anio', $anio)->where('mes', $mes)->where('tipo_planilla', 'salarios')
            ->pluck('id')->all();

        if (empty($planillaIds)) {
            return ['filas' => [], 'advertencias' => ['No hay planillas de salarios para ese mes.'], 'resumen' => []];
        }

        // ── Montos del mes por empleado ────────────────────────────────────────
        $lineas = DB::connection('rrhh')->table('planilla_lineas')
            ->whereIn('planilla_id', $planillaIds)->where('estado', 'activo')
            ->groupBy('empleado_id')
            ->selectRaw('empleado_id,
                SUM(salario_proporcional)                       AS salario,
                SUM(COALESCE(monto_horas_extras,0) + COALESCE(monto_nocturnidades,0) + COALESCE(salario_asueto,0)
                    + COALESCE(comisiones,0) + COALESCE(bonificaciones,0)) AS adicional,
                SUM(COALESCE(vacaciones,0))                     AS vacacion,
                SUM(dias_laborados)                             AS dias,
                MAX(salario_base)                               AS salario_base,
                COUNT(*)                                        AS quincenas')
            ->get()->keyBy('empleado_id');

        $empIds = $lineas->keys()->map(fn($i) => (int) $i)->all();

        // ── Eventos del mes (movimientos de planilla) ─────────────────────────
        $movs = DB::connection('rrhh')->table('planilla_movimientos')
            ->whereIn('planilla_id', $planillaIds)->where('estado', 'activo')
            ->whereIn('tipo', ['incapacidad_isss', 'incapacidad_privada', 'permiso_sin_goce', 'vacacion'])
            ->get(['empleado_id', 'tipo', 'dias'])
            ->groupBy('empleado_id');

        // Maternidad: el ISSS subsidia el 100%; el resto (enfermedad común, accidente) el 75%
        $maternidad = DB::connection('rrhh')->table('incapacidades as i')
            ->join('tipos_incapacidad as t', 't.id', '=', 'i.tipo_incapacidad_id')
            ->whereIn('i.empleado_id', $empIds)
            ->where('i.fecha_inicio', '<=', $fin->toDateString())->where('i.fecha_fin', '>=', $ini->toDateString())
            ->whereRaw("LOWER(t.nombre) LIKE '%maternidad%'")
            ->pluck('i.empleado_id')->map(fn($i) => (int) $i)->flip()->all();

        // ── Empleados, documentos, bajas ──────────────────────────────────────
        $emps = DB::connection('pgsql')->table('empleados')
            ->whereIn('id', $empIds)
            ->get(['id', 'codigo', 'nombres', 'apellidos', 'fecha_ingreso', 'es_pensionado'])
            ->keyBy('id');

        $docs = DB::connection('rrhh')->table('expediente_documentos')
            ->whereIn('empleado_id', $empIds)
            ->whereIn('tipo', ['dui', 'pasaporte', 'carnet_residente', 'isss', 'afp'])
            ->get(['empleado_id', 'tipo', 'numero', 'entidad_emisora'])
            ->groupBy('empleado_id');

        $bajas = DB::connection('rrhh')->table('desvinculaciones')
            ->whereIn('empleado_id', $empIds)
            ->whereBetween('fecha_efectiva', [$ini->toDateString(), $fin->toDateString()])
            ->where(fn($q) => $q->whereNull('estado')->orWhereNotIn('estado', ['rechazada', 'rechazado', 'cancelada', 'pendiente']))
            ->get(\Illuminate\Support\Facades\Schema::connection('rrhh')->hasColumn('desvinculaciones', 'liq_total')
                ? ['empleado_id', 'fecha_efectiva', 'liq_total'] : ['empleado_id', 'fecha_efectiva'])
            ->keyBy('empleado_id');

        $filas = [];
        $adv   = [];

        foreach ($lineas as $eid => $l) {
            $eid = (int) $eid;
            $e   = $emps[$eid] ?? null;
            if (!$e) { $adv[] = "Empleado id {$eid}: no existe en la ficha de empleados."; continue; }
            $cod = $e->codigo;
            $d   = collect($docs[$eid] ?? [])->keyBy('tipo');
            $m   = collect($movs[$eid] ?? []);

            // Documento
            [$tipoDoc, $numDoc] = match (true) {
                (bool) $d->get('dui')?->numero              => ['01', $d->get('dui')->numero],
                (bool) $d->get('pasaporte')?->numero        => ['02', $d->get('pasaporte')->numero],
                (bool) $d->get('carnet_residente')?->numero => ['04', $d->get('carnet_residente')->numero],
                default                                     => ['01', ''],
            };
            $numDoc = $tipoDoc === '01' ? preg_replace('/\D/', '', $numDoc) : strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $numDoc));
            if ($tipoDoc === '01' && $numDoc !== '' && strlen($numDoc) !== 9) {
                $adv[] = "{$cod}: DUI con " . strlen($numDoc) . " dígitos (debe tener 9); revisar en el expediente.";
                if (strlen($numDoc) === 8) $numDoc = '0' . $numDoc;
            }
            if ($numDoc === '') $adv[] = "{$cod}: sin DUI ni otro documento en el expediente.";

            $isss = preg_replace('/\D/', '', (string) ($d->get('isss')?->numero ?? ''));
            if ($isss !== '' && strlen($isss) !== 9) $adv[] = "{$cod}: afiliación ISSS con " . strlen($isss) . " dígitos (debe tener 9); revisar en el expediente.";
            if ($isss === '' && !$e->es_pensionado) $adv[] = "{$cod}: sin número de afiliación ISSS en el expediente.";

            // Institución previsional
            $afp   = strtoupper((string) ($d->get('afp')?->entidad_emisora ?? ''));
            $ipsfa = str_contains($afp, 'IPSFA');
            $inst  = match (true) {
                $ipsfa                                                  => '',
                str_contains($afp, 'CONFIA') || str_contains($afp, 'CONFÍA') => 'COF',
                str_contains($afp, 'CRECER')                            => 'MAX',
                str_contains($afp, 'INPEP') || str_contains($afp, 'ISP') => 'ISP',
                default                                                 => '',
            };
            if (!$ipsfa && $inst === '') $adv[] = "{$cod}: AFP no registrada o no reconocida en el expediente.";

            // Nombres
            [$n1, $n2]      = $this->partirNombres((string) $e->nombres);
            // Como Planillas: primer apellido + el resto como segundo apellido; casada vacío
            [$a1, $a2, $ac] = $this->partirApellidos((string) $e->apellidos);

            // Montos
            $salario   = round((float) $l->salario, 2);
            // Retiro: la liquidación registrada en la desvinculación (indemnización, vacación y aguinaldo
            // proporcionales y otros) se reporta como pago adicional
            $liquidacion = round((float) ($bajas[$eid]->liq_total ?? 0), 2);
            $adicional = round((float) $l->adicional + $liquidacion, 2);
            $vacacion  = round((float) $l->vacacion, 2);

            // Eventos
            $diasIsss     = (int) abs($m->where('tipo', 'incapacidad_isss')->sum('dias'));
            // Solo cuenta si redujo días: las incapacidades ISSS de hasta 3 días las paga Cadejo completas
            $incapacidad  = abs($m->whereIn('tipo', ['incapacidad_isss', 'incapacidad_privada'])->sum('dias')) > 0;
            $licencia     = abs($m->where('tipo', 'permiso_sin_goce')->sum('dias')) > 0;
            $diasVac      = 15; // Planillas reporta siempre 15 días cuando hay vacación
            $ingreso      = $e->fecha_ingreso && Carbon::parse($e->fecha_ingreso)->between($ini, $fin);
            $retiro       = isset($bajas[$eid]);

            // Días: mes completo (30 días de planilla) = días calendario del mes
            $diasPl = (float) $l->dias;
            $dias   = $diasPl >= 30 ? $diasMes : (int) round($diasPl);
            if ($dias <= 0) $dias = 1;

            // Códigos de observación, en orden de importancia (máximo 2)
            $codigos = [];
            if ($retiro)      $codigos[] = '07';
            if ($ingreso)     $codigos[] = '08';
            if ($incapacidad) $codigos[] = '06';
            if ($licencia)    $codigos[] = '05';
            if ($vacacion > 0) $codigos[] = $adicional > 0 ? '10' : '09';
            if ($adicional > 0 && $vacacion <= 0) $codigos[] = '02'; // 10 ya incluye el pago adicional
            if ($ipsfa)       $codigos[] = '13';
            if ($e->es_pensionado) $codigos[] = '04';
            $codigos = array_values(array_unique($codigos));
            if (count($codigos) > 2) $adv[] = "{$cod}: tiene " . count($codigos) . ' códigos (' . implode(', ', $codigos) . '); se reportan los 2 primeros.';
            $c1 = $codigos[0] ?? '00';
            $c2 = $codigos[1] ?? '00';

            $base = [
                'empleado_id' => $eid,
                'codigo'      => $cod,
                'campos'      => [
                    $empresa['nit'], $empresa['patronal'], $periodo, $empresa['centro'],
                    $numDoc, $tipoDoc, $isss, $inst,
                    $n1, $n2, $a1, $a2, $ac,
                    $salario, $adicional, $vacacion,
                    $dias, 8, $vacacion > 0 ? $diasVac : 0,
                    $c1, $c2,
                ],
            ];
            // Si todo el mes estuvo incapacitado (salario 0) solo va la fila 12
            if (!($diasIsss > 0 && $salario <= 0 && $adicional <= 0 && $vacacion <= 0)) $filas[] = $base;

            // Segunda fila: cotización patronal por subsidio ISSS (código 12)
            if ($diasIsss > 0) {
                $f12 = $base;
                $pct = isset($maternidad[$eid]) ? 1.0 : 0.75;
                $f12['campos'][13] = round((float) $l->salario_base / 30 * $diasIsss * $pct, 2);
                $f12['campos'][14] = 0.0;
                $f12['campos'][15] = 0.0;
                $f12['campos'][16] = $diasIsss;
                $f12['campos'][17] = 8;
                $f12['campos'][18] = 0;
                $f12['campos'][19] = '12';
                $f12['campos'][20] = '00';
                $f12['subsidio']   = true;
                $filas[] = $f12;
            }
        }

        // Orden: por primer apellido, segundo apellido y nombre (la fila 12 queda tras su fila 06)
        usort($filas, fn($x, $y) => [$x['campos'][10], $x['campos'][11], $x['campos'][8], !empty($x['subsidio'])]
                                 <=> [$y['campos'][10], $y['campos'][11], $y['campos'][8], !empty($y['subsidio'])]);

        $resumen = [
            'periodo'        => $periodo,
            'filas'          => count($filas),
            'empleados'      => count($lineas),
            'salario'        => round(array_sum(array_map(fn($f) => empty($f['subsidio']) ? $f['campos'][13] : 0, $filas)), 2),
            'pago_adicional' => round(array_sum(array_map(fn($f) => $f['campos'][14], $filas)), 2),
            'vacacion'       => round(array_sum(array_map(fn($f) => $f['campos'][15], $filas)), 2),
            'codigos'        => collect($filas)->flatMap(fn($f) => [$f['campos'][19], $f['campos'][20]])
                                    ->reject(fn($c) => $c === '00')->countBy()->sortKeys()->all(),
        ];

        return ['filas' => $filas, 'advertencias' => $adv, 'resumen' => $resumen];
    }

    /** Texto del CSV listo para la SSF (LF, sin comillas ni encabezados). */
    public function aCsv(array $filas): string
    {
        $out = '';
        foreach ($filas as $f) {
            $c = $f['campos'];
            foreach ([13, 14, 15] as $i) $c[$i] = number_format((float) $c[$i], 2, '.', '');
            $c = array_map(fn($v) => trim(str_replace([',', '"', "\r", "\n"], ' ', (string) $v)), $c);
            $out .= implode(',', $c) . "\n";
        }
        return $out;
    }

    /** "MARIA DE LOS ANGELES" → ["MARIA", "DE LOS ANGELES"] */
    private function partirNombres(string $nombres): array
    {
        $t = $this->tokens($nombres);
        return [$t[0] ?? '', implode(' ', array_slice($t, 1))];
    }

    /**
     * Apellidos → [primer, segundo, casada].
     * "PEREZ LOPEZ" → [PEREZ, LOPEZ, ''];  "PEREZ DE LOPEZ" / "PEREZ GOMEZ DE LOPEZ" → casada LOPEZ;
     * "DE LEON MARTINEZ" → [DE LEON, MARTINEZ, ''].
     */
    private function partirApellidos(string $apellidos): array
    {
        $t = $this->tokens($apellidos);
        $casada = '';

        // Como Planillas: "DE X" queda en el segundo apellido; casada siempre vacío
        // Agrupar partículas con la palabra siguiente
        $grupos = [];
        $buf = [];
        foreach ($t as $w) {
            $buf[] = $w;
            if (!in_array($w, self::PARTICULAS, true)) { $grupos[] = implode(' ', $buf); $buf = []; }
        }
        if ($buf) $grupos[] = implode(' ', $buf);

        return [$grupos[0] ?? '', implode(' ', array_slice($grupos, 1)), $casada];
    }

    private function tokens(string $s): array
    {
        $s = mb_strtoupper(trim(preg_replace('/\s+/', ' ', $s)), 'UTF-8');
        return $s === '' ? [] : explode(' ', $s);
    }
}
