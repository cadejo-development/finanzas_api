<?php

namespace App\Services\RRHH;

use Illuminate\Support\Facades\DB;

/**
 * Resolves the supervisor chain for HR actions based on the organigrama.
 *
 * Given an employee (subject) and an actor (who performs the action),
 * walks up the department tree to find the right supervisor to notify.
 *
 * Rules:
 * - Find the employee's department's jefe_empleado_id.
 * - If that jefe IS the actor, climb to the parent department (recursive).
 * - Return first supervisor who is NOT the actor.
 * - Returns null when at the root with no suitable supervisor.
 */
class SupervisorChainService
{
    /** Empleado sobre el que trata la acción: nunca se le notifica a sí mismo. */
    private int $empleadoObjetivo = 0;
    /** Solo avisos informativos: si el jefe no tiene correo, sube al siguiente nivel. */
    private bool $subirSiSinCorreo = false;

    /**
     * Find the supervisor to notify for a given action.
     *
     * @param  int  $empleadoId       The employee the action concerns
     * @param  int  $actorEmpleadoId  The employee performing the action
     * @return object|null            stdClass with { id, nombres, apellidos, email }
     */
    public function resolverSupervisorANotificar(int $empleadoId, int $actorEmpleadoId, bool $subirSiSinCorreo = false): ?object
    {
        // Intento 1: empleado regular — tiene departamento_id en su fila
        $dept = DB::connection('pgsql')
            ->table('departamentos as d')
            ->join('empleados as e', 'e.departamento_id', '=', 'd.id')
            ->where('e.id', $empleadoId)
            ->where('d.activo', true)
            ->select('d.id', 'd.nombre', 'd.parent_id', 'd.jefe_empleado_id')
            ->first();

        // Intento 2: jefe de departamento — su departamento_id es NULL porque la relación
        // es inversa (departamentos.jefe_empleado_id apunta a él).
        // Ocurre cuando un gerente de sucursal crea una solicitud para sí mismo.
        if (! $dept) {
            $dept = DB::connection('pgsql')
                ->table('departamentos')
                ->where('jefe_empleado_id', $empleadoId)
                ->where('activo', true)
                ->select('id', 'nombre', 'parent_id', 'jefe_empleado_id')
                ->first();
        }

        if (! $dept) {
            return null;
        }

        $this->empleadoObjetivo = $empleadoId;
        $this->subirSiSinCorreo = $subirSiSinCorreo;
        return $this->subirCadena($dept, $actorEmpleadoId, 0);
    }

    /**
     * Recursively climb the department tree until a non-actor supervisor is found.
     */
    private function subirCadena(object $dept, int $actorEmpleadoId, int $depth): ?object
    {
        // Guard against infinite recursion
        if ($depth > 15) {
            return null;
        }

        $jefeId = $dept->jefe_empleado_id ? (int) $dept->jefe_empleado_id : null;

        // No jefe in this dept → go to parent
        if (! $jefeId) {
            return $this->escalarPadre($dept, $actorEmpleadoId, $depth);
        }

        // The jefe IS the actor → go higher (actor is already aware)
        // (o es el propio empleado: p. ej. RRHH registra algo de un jefe → va a su superior)
        if ($jefeId === $actorEmpleadoId || $jefeId === $this->empleadoObjetivo) {
            return $this->escalarPadre($dept, $actorEmpleadoId, $depth);
        }

        // Found the supervisor → return their data with email
        $supervisor = DB::connection('pgsql')
            ->table('empleados as e')
            ->join('users as u', 'u.id', '=', 'e.user_id')
            ->where('e.id', $jefeId)
            ->where('e.activo', true)
            ->whereNotNull('u.email')
            ->select('e.id', 'e.nombres', 'e.apellidos', 'u.email')
            ->first();

        // Jefe sin usuario/correo en el portal: el aviso informativo sube al siguiente nivel en vez de perderse
        // (las solicitudes de aprobación no suben: las aprueba el jefe inmediato)
        if (! $supervisor && $this->subirSiSinCorreo) {
            return $this->escalarPadre($dept, $actorEmpleadoId, $depth);
        }
        return $supervisor;
    }

    /**
     * Climb to the parent department and continue the search.
     */
    private function escalarPadre(object $dept, int $actorEmpleadoId, int $depth): ?object
    {
        if (! $dept->parent_id) {
            return null;
        }

        $parentDept = DB::connection('pgsql')
            ->table('departamentos')
            ->where('id', $dept->parent_id)
            ->where('activo', true)
            ->select('id', 'nombre', 'parent_id', 'jefe_empleado_id')
            ->first();

        if (! $parentDept) {
            return null;
        }

        return $this->subirCadena($parentDept, $actorEmpleadoId, $depth + 1);
    }

    /**
     * Return the full display name of a supervisor object.
     */
    public static function nombreCompleto(object $supervisor): string
    {
        return trim(($supervisor->nombres ?? '') . ' ' . ($supervisor->apellidos ?? ''));
    }
}
