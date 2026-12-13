<?php

namespace App\Services\RRHH;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BeneficiariosService
{
    /** Siguiente código del correlativo compartido (empleados + beneficiarios). */
    public function siguienteCodigo(): int
    {
        $maxEmp = (int) DB::connection('pgsql')->table('empleados')
            ->whereRaw("codigo ~ '^[0-9]+$'")
            ->max(DB::raw('CAST(codigo AS INTEGER)'));

        $maxBen = 0;
        if (Schema::connection('rrhh')->hasTable('beneficiarios')) {
            $maxBen = (int) DB::connection('rrhh')->table('beneficiarios')
                ->whereRaw("codigo ~ '^[0-9]+$'")
                ->max(DB::raw('CAST(codigo AS INTEGER)'));
        }

        return max($maxEmp, $maxBen) + 1;
    }

    /** ¿El código ya está usado por un empleado o un beneficiario? */
    public function codigoEnUso(string $codigo, ?int $ignorarBeneficiarioId = null): bool
    {
        if (DB::connection('pgsql')->table('empleados')->where('codigo', $codigo)
            ->where(fn ($q) => $q->whereNull('es_beneficiario')->orWhere('es_beneficiario', false))->exists()) {
            return true;
        }
        if (!Schema::connection('rrhh')->hasTable('beneficiarios')) return false;
        return DB::connection('rrhh')->table('beneficiarios')->where('codigo', $codigo)
            ->when($ignorarBeneficiarioId, fn ($q) => $q->where('id', '!=', $ignorarBeneficiarioId))
            ->exists();
    }

    /**
     * Da de baja a los beneficiarios activos cuyo titular ya no está activo.
     * Devuelve la cantidad dada de baja.
     */
    public function bajaPorTitularesInactivos(string $usuario = 'sistema'): int
    {
        if (!Schema::connection('rrhh')->hasTable('beneficiarios')) return 0;

        $titulares = DB::connection('rrhh')->table('beneficiarios')
            ->where('estado', 'activo')->distinct()->pluck('empleado_titular_id')->all();
        if (empty($titulares)) return 0;

        $inactivos = DB::connection('pgsql')->table('empleados')
            ->whereIn('id', $titulares)->where('activo', false)->pluck('id')->all();
        // Titulares que ya no existen también cuentan como inactivos
        $existentes = DB::connection('pgsql')->table('empleados')->whereIn('id', $titulares)->pluck('id')->all();
        $inactivos = array_values(array_unique(array_merge($inactivos, array_diff($titulares, $existentes))));
        if (empty($inactivos)) return 0;

        return DB::connection('rrhh')->table('beneficiarios')
            ->where('estado', 'activo')
            ->whereIn('empleado_titular_id', $inactivos)
            ->update([
                'estado'      => 'inactivo',
                'fecha_baja'  => now()->toDateString(),
                'motivo_baja' => 'Baja del titular',
                'baja_por'    => $usuario,
                'updated_at'  => now(),
            ]);
    }
}
