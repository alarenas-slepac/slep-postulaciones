<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tabla = 'dotacion_sobredotacion_justificaciones';

        if (! Schema::hasColumn($tabla, 'destino_id')) {
            Schema::table($tabla, fn (Blueprint $table) => $table->foreignId('destino_id')->nullable());
        }

        if (! Schema::hasIndex($tabla, 'dsj_destino_idx')) {
            Schema::table($tabla, fn (Blueprint $table) => $table->index('destino_id', 'dsj_destino_idx'));
        }

        $tieneDestino = collect(Schema::getForeignKeys($tabla))
            ->contains(fn (array $clave) => $clave['columns'] === ['destino_id']);
        if (! $tieneDestino) {
            Schema::table($tabla, fn (Blueprint $table) => $table->foreign('destino_id', 'dsj_destino_fk')
                ->references('id')->on('establecimientos')->nullOnDelete());
        }
    }

    public function down(): void
    {
        // Conserva los destinos de las justificaciones al revertir el código.
    }
};
