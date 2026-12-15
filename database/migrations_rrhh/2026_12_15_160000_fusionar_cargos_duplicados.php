<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Catálogo de puestos (RRHH 15/12/2026): un solo puesto por nombre.
 *  - Fusiones (todo lo del duplicado pasa al que queda y el duplicado se elimina):
 *      49 -> 13 Jefe de Servicio, 102 -> 11 Bartender, 26 -> 25 Gerente de Sucursal,
 *      533 -> 328 Guardavidas, 100 -> 45 Jefe de Cocina
 *  - Eliminar (inactivos, no existen): 122 y 155 Jefe de Eventos, 101 y 46 Jefe de Mantenimiento.
 *    Solo se eliminan si nada los referencia.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private array $fusiones = [49 => 13, 102 => 11, 26 => 25, 533 => 328, 100 => 45];
    private array $eliminar = [122, 155, 101, 46];
    private array $cols     = ['cargo_id', 'cargo_destino_id', 'cargo_origen_id', 'cargo_responsable_id'];

    private function referencias(string $conn): array
    {
        $rows = DB::connection($conn)->select(
            "SELECT table_name, column_name FROM information_schema.columns
              WHERE table_schema = current_schema() AND column_name IN ('" . implode("','", $this->cols) . "')
                AND table_name <> 'cargos'"
        );
        return array_map(fn($r) => [$r->table_name, $r->column_name], $rows);
    }

    public function up(): void
    {
        $pg = DB::connection('pgsql');
        if (!$pg->table('cargos')->where('id', 13)->exists()) return;

        foreach (['pgsql', 'rrhh'] as $conn) {
            $db = DB::connection($conn);
            try { $refs = $this->referencias($conn); } catch (\Throwable) { continue; }
            foreach ($this->fusiones as $de => $a) {
                // Plazas autorizadas: sumar al puesto que queda
                if ($conn === 'pgsql') {
                    foreach ($db->table('cargo_plazas_autorizadas')->where('cargo_id', $de)->get() as $r) {
                        $dest = $db->table('cargo_plazas_autorizadas')->where('cargo_id', $a)->where('departamento_id', $r->departamento_id)->first();
                        if ($dest) {
                            $db->table('cargo_plazas_autorizadas')->where('id', $dest->id)->update(['cantidad' => $dest->cantidad + $r->cantidad, 'updated_at' => now()]);
                            $db->table('cargo_plazas_autorizadas')->where('id', $r->id)->delete();
                        }
                    }
                }
                foreach ($refs as [$tabla, $col]) {
                    try {
                        $db->table($tabla)->where($col, $de)->update([$col => $a]);
                    } catch (\Throwable) {
                        // Choque con un registro único del puesto que queda (p. ej. configuración por puesto):
                        // se conserva la del puesto que queda.
                        try { $db->table($tabla)->where($col, $de)->delete(); } catch (\Throwable) {}
                    }
                }
            }
        }

        foreach (array_keys($this->fusiones) as $de) {
            try { $pg->table('cargos')->where('id', $de)->delete(); } catch (\Throwable) {}
        }

        foreach ($this->eliminar as $id) {
            $usado = false;
            foreach (['pgsql', 'rrhh'] as $conn) {
                try {
                    foreach ($this->referencias($conn) as [$tabla, $col]) {
                        if (in_array($tabla, ['cargo_plazas_autorizadas', 'kpi_bono_puesto'], true)) continue;
                        if (DB::connection($conn)->table($tabla)->where($col, $id)->exists()) { $usado = true; break 2; }
                    }
                } catch (\Throwable) {}
            }
            if (!$usado) {
                try { $pg->table('cargos')->where('id', $id)->delete(); } catch (\Throwable) {}
            }
        }
    }

    public function down(): void {}
};
