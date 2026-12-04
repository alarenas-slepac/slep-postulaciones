<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('carpetas_funcionarias')) {
            Schema::create('carpetas_funcionarias', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('rut_normalizado', 9);
                $table->timestamps();
            });
        }
        if (!Schema::hasIndex('carpetas_funcionarias', 'cf_rut_uk', 'unique')) {
            Schema::table('carpetas_funcionarias', fn (Blueprint $table) => $table->unique('rut_normalizado', 'cf_rut_uk'));
        }

        if (!Schema::hasTable('carpeta_funcionaria_vinculos')) {
            Schema::create('carpeta_funcionaria_vinculos', function (Blueprint $table): void {
                $table->id();
                $table->uuid('carpeta_id');
                $table->foreignId('establecimiento_id');
                $table->unsignedInteger('rbd');
                $table->unsignedSmallInteger('anio');
                $table->unsignedTinyInteger('mes');
            });
        }
        if (!Schema::hasIndex('carpeta_funcionaria_vinculos', 'cfv_periodo_uk', 'unique')) {
            Schema::table('carpeta_funcionaria_vinculos', fn (Blueprint $table) => $table
                ->unique(['carpeta_id', 'establecimiento_id', 'anio', 'mes'], 'cfv_periodo_uk'));
        }
        if (!Schema::hasIndex('carpeta_funcionaria_vinculos', 'cfv_est_idx')) {
            Schema::table('carpeta_funcionaria_vinculos', fn (Blueprint $table) => $table
                ->index('establecimiento_id', 'cfv_est_idx'));
        }

        foreach ([
            'carpeta_id' => ['carpetas_funcionarias', 'cfv_carpeta_fk'],
            'establecimiento_id' => ['establecimientos', 'cfv_est_fk'],
        ] as $column => [$parent, $name]) {
            $exists = collect(Schema::getForeignKeys('carpeta_funcionaria_vinculos'))->contains(
                fn ($key) => $key['columns'] === [$column]
                    && $key['foreign_table'] === Schema::getConnection()->getTablePrefix().$parent
                    && $key['foreign_columns'] === ['id'],
            );
            if (!$exists) {
                Schema::table('carpeta_funcionaria_vinculos', fn (Blueprint $table) => $table
                    ->foreign($column, $name)->references('id')->on($parent)->restrictOnDelete());
            }
        }
    }

    public function down(): void
    {
        // Conservar las carpetas y su evidencia histórica durante un rollback de código.
    }
};
