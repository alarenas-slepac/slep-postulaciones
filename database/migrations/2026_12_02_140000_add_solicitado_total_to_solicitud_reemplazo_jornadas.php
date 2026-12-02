<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('solicitud_reemplazo_jornadas', 'solicitado_total')) {
            Schema::table('solicitud_reemplazo_jornadas', function (Blueprint $table): void {
                $table->decimal('solicitado_total', 8, 2)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('solicitud_reemplazo_jornadas', 'solicitado_total')) {
            Schema::table('solicitud_reemplazo_jornadas', function (Blueprint $table): void {
                $table->dropColumn('solicitado_total');
            });
        }
    }
};
