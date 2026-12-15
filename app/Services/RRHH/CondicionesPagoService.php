<?php

namespace App\Services\RRHH;

use App\Models\RRHH\PropinaPuntosEmpleado;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Condiciones de pago de cada colaborador: en qué planillas está (Salarios, Honorarios) y si recibe
 * propina, y qué datos le faltan para poder pagarle en cada una.
 *
 * - Salarios / Honorarios: empleado_tipo_planilla (automático al ingreso y al terminar los 30 días
 *   de prueba; RRHH puede ajustar a mano y la marca `manual` lo protege del paso automático).
 * - Propina: por defecto según el cargo (propina_puntos_cargo); RRHH puede ajustar a mano con un
 *   registro en propina_puntos_empleado (sí con puntos, o no recibe).
 */
class CondicionesPagoService
{
    /** Propina vigente de un empleado en una fecha: ['aplica', 'puntos', 'fuente' => cargo|manual, 'override_id']. */
    public function propina(int $empleadoId, ?int $cargoId, ?string $fecha = null): array
    {
        $fecha = $fecha ?: now('America/El_Salvador')->toDateString();
        $ov = PropinaPuntosEmpleado::where('empleado_id', $empleadoId)
            ->where('fecha_desde', '<=', $fecha)
            ->where(fn ($q) => $q->whereNull('fecha_hasta')->orWhere('fecha_hasta', '>=', $fecha))
            ->orderByDesc('fecha_desde')->first();
        $cargo = $cargoId ? DB::connection('rrhh')->table('propina_puntos_cargo')->where('cargo_id', $cargoId)->first() : null;
        $porCargo = [
            'aplica' => (bool) ($cargo->aplica_propina ?? false),
            'puntos' => $cargo ? (float) $cargo->puntos_propina : null,
        ];
        if ($ov) {
            $aplica = $ov->aplica_propina_override === null ? true : (bool) $ov->aplica_propina_override;
            return [
                'aplica' => $aplica, 'puntos' => $aplica ? (float) $ov->puntos_propina : null,
                'fuente' => 'manual', 'override_id' => $ov->id, 'desde' => $ov->fecha_desde?->toDateString(),
                'motivo' => $ov->motivo, 'por_cargo' => $porCargo,
            ];
        }
        return [
            'aplica' => $porCargo['aplica'], 'puntos' => $porCargo['aplica'] ? $porCargo['puntos'] : null,
            'fuente' => 'cargo', 'override_id' => null, 'desde' => null, 'motivo' => null, 'por_cargo' => $porCargo,
        ];
    }

    /**
     * Condiciones y datos faltantes de los empleados activos (o de los ids dados).
     * Devuelve [empleado_id => ['salarios','honorarios','propina','faltantes' => [['planilla','dato']], ...datos]].
     */
    public function revisar(?array $empleadoIds = null): array
    {
        $hoy = now('America/El_Salvador')->toDateString();

        $emps = DB::connection('pgsql')->table('empleados as e')
            ->leftJoin('cargos as c', 'c.id', '=', 'e.cargo_id')
            ->leftJoin('sucursales as s', 's.id', '=', 'e.sucursal_id')
            ->when($empleadoIds !== null, fn ($q) => $q->whereIn('e.id', $empleadoIds), fn ($q) => $q->where('e.activo', true))
            ->select('e.id', 'e.codigo', 'e.nombres', 'e.apellidos', 'e.cargo_id', 'e.sucursal_id', 'e.salario_base',
                'e.es_pensionado', 'c.nombre as cargo', 's.nombre as sucursal')
            ->get();
        if ($emps->isEmpty()) return [];
        $ids = $emps->pluck('id')->all();

        $tipos = DB::connection('pgsql')->table('empleado_tipo_planilla as etp')
            ->join('tipo_planilla as tp', 'tp.id', '=', 'etp.tipo_planilla_id')
            ->whereIn('etp.empleado_id', $ids)
            ->where(fn ($q) => $q->whereNull('etp.fecha_inicio')->orWhere('etp.fecha_inicio', '<=', $hoy))
            ->where(fn ($q) => $q->whereNull('etp.fecha_fin')->orWhere('etp.fecha_fin', '>=', $hoy))
            ->get(['etp.empleado_id', 'tp.slug'])->groupBy('empleado_id')
            ->map(fn ($g) => $g->pluck('slug')->all());

        $docs = DB::connection('rrhh')->table('expediente_documentos')->whereIn('empleado_id', $ids)
            ->whereIn('tipo', ['dui', 'nit', 'isss', 'afp'])->whereNotNull('numero')->where('numero', '!=', '')
            ->get(['empleado_id', 'tipo'])->groupBy('empleado_id')->map(fn ($g) => $g->pluck('tipo')->all());
        $cuentas = DB::connection('rrhh')->table('expediente_cuentas_banco')->whereIn('empleado_id', $ids)
            ->whereNotNull('numero_cuenta')->where('numero_cuenta', '!=', '')->pluck('empleado_id')->flip();
        $cheque = DB::connection('rrhh')->table('empleado_pago_cheque')->where('activo', true)
            ->whereIn('empleado_id', $ids)->pluck('empleado_id')->flip();

        $overrides = PropinaPuntosEmpleado::whereIn('empleado_id', $ids)
            ->where('fecha_desde', '<=', $hoy)
            ->where(fn ($q) => $q->whereNull('fecha_hasta')->orWhere('fecha_hasta', '>=', $hoy))
            ->orderByDesc('fecha_desde')->get()->unique('empleado_id')->keyBy('empleado_id');
        $cargos = DB::connection('rrhh')->table('propina_puntos_cargo')->get()->keyBy('cargo_id');
        $sucConfig = DB::connection('rrhh')->table('propina_config_sucursal')->pluck('sucursal_id')->flip();

        $out = [];
        foreach ($emps as $e) {
            $t   = $tipos[$e->id] ?? [];
            $d   = $docs[$e->id] ?? [];
            $sal = in_array('salarios', $t, true);
            $hon = in_array('honorarios', $t, true) || in_array('honorarios_contabilidad', $t, true);

            $ov = $overrides[$e->id] ?? null;
            if ($ov) {
                $prop   = $ov->aplica_propina_override === null ? true : (bool) $ov->aplica_propina_override;
                $puntos = (float) $ov->puntos_propina;
                $fuente = 'manual';
            } else {
                $cg     = $cargos[$e->cargo_id] ?? null;
                $prop   = (bool) ($cg->aplica_propina ?? false);
                $puntos = $cg ? (float) $cg->puntos_propina : 0.0;
                $fuente = 'cargo';
            }

            $f = [];
            $add = function (string $planilla, string $dato) use (&$f) { $f[] = ['planilla' => $planilla, 'dato' => $dato]; };
            $tieneCuenta = isset($cuentas[$e->id]) || isset($cheque[$e->id]);

            if (!$sal && !$hon) $add('General', 'No tiene planilla asignada (Salarios u Honorarios)');
            if ($sal) {
                if ((float) $e->salario_base <= 0) $add('Salarios', 'Salario base');
                if (!in_array('dui', $d, true)) $add('Salarios', 'DUI');
                if (!in_array('isss', $d, true)) $add('Salarios', 'Número de ISSS');
                if (!in_array('afp', $d, true) && !$e->es_pensionado) $add('Salarios', 'NUP de AFP');
            }
            if ($hon) {
                if ((float) $e->salario_base <= 0) $add('Honorarios', 'Tarifa (salario base)');
                if (!in_array('dui', $d, true) && !in_array('nit', $d, true)) $add('Honorarios', 'DUI o NIT');
            }
            if ($prop) {
                if (!$e->sucursal_id || !isset($sucConfig[$e->sucursal_id])) $add('Propina', 'Su sucursal no tiene configuración de propina');
                if ($puntos <= 0) $add('Propina', 'Puntos de propina');
            }
            if (($sal || $hon || $prop) && !$tieneCuenta) $add('Pago', 'Cuenta bancaria (o marcar pago con cheque)');

            $out[$e->id] = [
                'empleado_id' => $e->id, 'codigo' => $e->codigo, 'nombres' => $e->nombres, 'apellidos' => $e->apellidos,
                'cargo' => $e->cargo, 'sucursal' => $e->sucursal,
                'salarios' => $sal, 'honorarios' => $hon, 'propina' => $prop, 'propina_fuente' => $fuente,
                'faltantes' => $f,
            ];
        }
        return $out;
    }
}
