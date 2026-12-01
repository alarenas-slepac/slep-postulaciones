<?php

use App\Support\ModuleRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $roles = DB::table('roles')
            ->where('guard_name', 'web')
            ->whereIn('name', ['funcionario_slep', 'coordinador_gdp'])
            ->pluck('id', 'name');

        $funcionario = $roles->get('funcionario_slep');
        if (! $funcionario) {
            return;
        }

        DB::transaction(function () use ($funcionario, $roles): void {
            foreach (['endeudamiento', 'admin.aaee-valores-hora'] as $clave) {
                $modulo = DB::table('modules')->where('key', $clave)->value('id');
                if (! $modulo) {
                    $meta = ModuleRegistry::defaultMeta($clave);
                    $modulo = DB::table('modules')->insertGetId($meta + [
                        'key' => $clave,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    // Si el catálogo aún no estaba registrado, Coordinación GDP ya tenía acceso por su rol.
                    if ($clave === 'admin.aaee-valores-hora' && $roles->has('coordinador_gdp')) {
                        DB::table('module_role')->insert(['module_id' => $modulo, 'role_id' => $roles->get('coordinador_gdp')]);
                    }
                }

                DB::table('module_role')->updateOrInsert(['module_id' => $modulo, 'role_id' => $funcionario]);
            }
        });
    }

    public function down(): void
    {
        // Se conservan los permisos, que pueden haber sido asignados previamente desde Administración.
    }
};
