<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'compras';

    public function up(): void
    {
        Schema::connection('compras')->table('merma_entradas', function (Blueprint $table) {
            $table->unsignedBigInteger('usuario_id')->nullable()->after('hora_ingreso');
            $table->string('usuario_nombre', 150)->nullable()->after('usuario_id');
            $table->timestamp('created_at')->nullable()->after('usuario_nombre');
        });
    }

    public function down(): void
    {
        Schema::connection('compras')->table('merma_entradas', function (Blueprint $table) {
            $table->dropColumn(['usuario_id', 'usuario_nombre', 'created_at']);
        });
    }
};
