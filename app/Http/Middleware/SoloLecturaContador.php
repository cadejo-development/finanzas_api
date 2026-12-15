<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rol Contador: solo lectura en planillas y Centro de Reportes.
 * Si el usuario no tiene además un rol de nómina (rrhh_admin, tecnico_planillas), solo puede consultar (GET)
 * y no puede descargar el archivo .PRN del banco (asigna el correlativo de la remesa).
 */
class SoloLecturaContador
{
    public function handle(Request $request, Closure $next): Response
    {
        $u = $request->user();
        if ($u && $u->hasRole('contador') && !$u->hasRole('rrhh_admin') && !$u->hasRole('tecnico_planillas')) {
            $lectura = in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true);
            if (!$lectura || str_contains($request->path(), 'remesa-banco/prn')) {
                return response()->json([
                    'success' => false,
                    'message' => 'El rol Contador es de solo consulta: no puede generar, modificar ni cerrar planillas.',
                ], 403);
            }
        }
        return $next($request);
    }
}
