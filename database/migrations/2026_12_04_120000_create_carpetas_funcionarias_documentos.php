<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        $tabla = 'carpetas_funcionarias_documentos';
        if (!Schema::hasTable($tabla)) {
            Schema::create($tabla, function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('carpeta_id');
                $table->string('ruta_relativa', 512);
                $table->unsignedInteger('rbd')->nullable();
                $table->char('origen_hash', 64);
                $table->char('sha256', 64);
                $table->unsignedBigInteger('bytes');
                $table->timestamps();
            });
        }

        if (!Schema::hasIndex($tabla, 'cfdocs_version_uq', 'unique')) {
            Schema::table($tabla, fn (Blueprint $table) => $table->unique(['carpeta_id', 'origen_hash', 'sha256'], 'cfdocs_version_uq'));
        }

        $vinculo = collect(Schema::getForeignKeys($tabla))->contains(
            fn ($key) => $key['columns'] === ['carpeta_id']
                && $key['foreign_table'] === Schema::getConnection()->getTablePrefix().'carpetas_funcionarias'
                && $key['foreign_columns'] === ['id'],
        );
        if (!$vinculo) {
            Schema::table($tabla, fn (Blueprint $table) => $table->foreign('carpeta_id', 'cfdocs_carpeta_fk')
                ->references('id')->on('carpetas_funcionarias')->restrictOnDelete());
        }
    }

    public function down(): void
    {
        // El rollback conserva el índice y los metadatos de los documentos importados.
    }
};
