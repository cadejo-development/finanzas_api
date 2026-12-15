<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** RRHH 15/12/2026: un solo puesto Host. El puesto "Hostess" del catálogo se fusiona en Host. */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $pg   = DB::connection('pgsql');
        $host = $pg->table('cargos')->whereRaw("lower(trim(nombre)) = 'host'")->orderByDesc('activo')->orderBy('id')->value('id');
        $de   = $pg->table('cargos')->whereRaw("lower(trim(nombre)) = 'hostess'")->pluck('id')->all();
        if (!$host || !$de) return;
        $cols = ['cargo_id', 'cargo_destino_id', 'cargo_origen_id', 'cargo_responsable_id'];

        foreach ($de as $id) {
            foreach ($pg->table('cargo_plazas_autorizadas')->where('cargo_id', $id)->get() as $r) {
                $dest = $pg->table('cargo_plazas_autorizadas')->where('cargo_id', $host)->where('departamento_id', $r->departamento_id)->first();
                if ($dest) {
                    $pg->table('cargo_plazas_autorizadas')->where('id', $dest->id)->update(['cantidad' => $dest->cantidad + $r->cantidad, 'updated_at' => now()]);
                    $pg->table('cargo_plazas_autorizadas')->where('id', $r->id)->delete();
                }
            }
            foreach (['pgsql', 'rrhh'] as $conn) {
                $db = DB::connection($conn);
                try {
                    $refs = $db->select("SELECT table_name, column_name FROM information_schema.columns
                        WHERE table_schema = current_schema() AND column_name IN ('" . implode("','", $cols) . "') AND table_name <> 'cargos'");
                } catch (\Throwable) { continue; }
                foreach ($refs as $r) {
                    try { $db->table($r->table_name)->where($r->column_name, $id)->update([$r->column_name => $host]); }
                    catch (\Throwable) { try { $db->table($r->table_name)->where($r->column_name, $id)->delete(); } catch (\Throwable) {} }
                }
            }
            try { $pg->table('cargos')->where('id', $id)->delete(); } catch (\Throwable) {}
        }
    }

    public function down(): void {}
};
