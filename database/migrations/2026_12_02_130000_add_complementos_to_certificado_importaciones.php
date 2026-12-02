<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('certificado_importaciones', 'base_destino_id')) {
            Schema::table('certificado_importaciones', function (Blueprint $table): void {
                $table->unsignedBigInteger('base_destino_id')->nullable();
            });
        }
        if (! Schema::hasColumn('certificado_importaciones', 'filas_incorporadas')) {
            Schema::table('certificado_importaciones', function (Blueprint $table): void {
                $table->unsignedInteger('filas_incorporadas')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('certificado_importaciones', function (Blueprint $table): void {
            $table->dropColumn(['base_destino_id', 'filas_incorporadas']);
        });
    }
};
