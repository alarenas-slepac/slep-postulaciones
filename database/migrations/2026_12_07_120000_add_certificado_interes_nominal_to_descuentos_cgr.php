<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('descuentos_cgr', 'certificado_interes_nominal')) {
            Schema::table('descuentos_cgr', function (Blueprint $table): void {
                $table->boolean('certificado_interes_nominal')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('descuentos_cgr', 'certificado_interes_nominal')) {
            Schema::table('descuentos_cgr', function (Blueprint $table): void {
                $table->dropColumn('certificado_interes_nominal');
            });
        }
    }
};
