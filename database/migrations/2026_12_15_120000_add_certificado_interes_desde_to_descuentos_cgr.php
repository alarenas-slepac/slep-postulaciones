<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('descuentos_cgr', 'certificado_interes_desde')) {
            Schema::table('descuentos_cgr', function (Blueprint $table): void {
                $table->string('certificado_interes_desde', 7)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('descuentos_cgr', 'certificado_interes_desde')) {
            Schema::table('descuentos_cgr', function (Blueprint $table): void {
                $table->dropColumn('certificado_interes_desde');
            });
        }
    }
};
