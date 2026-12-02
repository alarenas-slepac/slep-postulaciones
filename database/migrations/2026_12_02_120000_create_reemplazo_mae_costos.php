<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('reemplazo_mae_cargas')) {
            Schema::create('reemplazo_mae_cargas', function (Blueprint $table) {
                $table->id();
                $table->char('periodo', 7);
                $table->string('archivo');
                $table->string('estado', 20)->default('pendiente');
                $table->unsignedInteger('filas')->default(0);
                $table->string('error')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('reemplazo_mae_hojas')) {
            Schema::create('reemplazo_mae_hojas', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('carga_id');
                $table->char('periodo', 7);
                $table->string('hoja', 60);
                $table->json('registros');
            });
        }
        if (! Schema::hasIndex('reemplazo_mae_hojas', 'rmh_periodo_hoja_carga')) {
            Schema::table('reemplazo_mae_hojas', fn (Blueprint $table) => $table->unique(['periodo', 'hoja', 'carga_id'], 'rmh_periodo_hoja_carga'));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('reemplazo_mae_hojas');
        Schema::dropIfExists('reemplazo_mae_cargas');
    }
};
