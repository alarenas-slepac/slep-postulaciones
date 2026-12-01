<?php

namespace Tests\Feature;

use App\Support\SlepSidebarNavigation;
use App\Support\SlepUiRegistry;
use Illuminate\Support\Facades\DB;
use Tests\Support\IsolatedSecurityTestCase;

class FuncionarioSlepRemuneracionesAccessTest extends IsolatedSecurityTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        DB::table('roles')->insert([
            ['id' => 4, 'name' => 'funcionario_slep', 'guard_name' => 'web'],
            ['id' => 5, 'name' => 'coordinador_gdp', 'guard_name' => 'web'],
        ]);

        foreach ([
            '2026_01_30_173934_create_areas_desempeno_tables.php',
            '2026_02_03_144224_create_modules_table.php',
            '2026_02_03_144309_create_module_role_table.php',
            '2026_02_26_150100_create_valores_hora_tables.php',
            '2026_03_21_180000_create_mae_endeudamiento_tables.php',
            '2026_03_21_180100_add_endeudamiento_module.php',
            '2026_03_21_200000_add_normativa_fields_to_mae_homologacion_columnas.php',
            '2026_07_13_080000_add_cuotas_to_mae_descuentos.php',
            '2026_08_21_090000_move_endeudamiento_module_to_remuneraciones.php',
        ] as $archivo) {
            (require database_path('migrations/'.$archivo))->up();
        }

        $migracion = require database_path('migrations/2026_12_01_120000_enable_remuneraciones_for_funcionario_slep.php');
        $migracion->up();
        $migracion->up();
    }

    public function test_funcionario_slep_ve_los_accesos_y_controles_desde_remuneraciones(): void
    {
        $funcionario = $this->testUser(role: 4);
        $this->assertDatabaseCount('module_role', 4);
        $menu = SlepUiRegistry::menuGroups($funcionario, 'funcionario_slep');
        $navegacion = SlepSidebarNavigation::forRole($menu, 'funcionario_slep', 'endeudamiento.topes.index');
        $seccion = collect($navegacion['sections'])->firstWhere('key', 'remuneraciones');
        $this->assertTrue($seccion['active']);
        $this->assertContains('admin.aaee-valores-hora.index', array_column($seccion['links'], 'route'));
        $this->assertSame('endeudamiento.cargas.index', collect($seccion['links'])->firstWhere('active', true)['route']);

        DB::table('mae_homologacion_columnas')->insert([
            'columna_origen' => 'Descuento de prueba',
            'columna_normalizada' => 'DESCUENTO DE PRUEBA',
            'normativa_activa' => true,
            'normativa_bucket' => 'obligatorio',
        ]);
        $this->actingAs($funcionario)->get(route('endeudamiento.cargas.index'))
            ->assertOk()->assertSee('Nueva carga MAE');
        $this->get(route('endeudamiento.cuotas.index'))->assertOk()->assertSee('Complementar descuento');
        $this->get(route('endeudamiento.registros.index'))->assertOk();
        $this->get(route('endeudamiento.topes.index'))->assertOk();
        $this->get(route('endeudamiento.normativa.index'))
            ->assertOk()->assertSee('Descuento de prueba')->assertSee('Obligatorio')->assertSee('Guardar regla');
        $this->get(route('admin.aaee-valores-hora.index'))->assertOk()->assertSee('Nuevo valor');
    }

    public function test_funcionario_slep_puede_administrar_endeudamiento(): void
    {
        $carga = DB::table('mae_cargas')->insertGetId([
            'anio' => 2026,
            'mes' => 9,
            'dominio' => 'Dominio de prueba',
            'nombre_archivo' => 'prueba.xlsx',
            'ruta_archivo' => 'pruebas/prueba.xlsx',
            'hash_archivo' => str_repeat('a', 64),
            'estado' => 'procesado',
        ]);
        $homologacion = DB::table('mae_homologacion_columnas')->insertGetId([
            'columna_origen' => 'Descuento de prueba',
            'columna_normalizada' => 'DESCUENTO DE PRUEBA',
        ]);

        $this->actingAs($this->testUser(role: 4))->get(route('endeudamiento.cargas.create'))->assertOk();
        $this->post(route('endeudamiento.cargas.store'))->assertSessionHasErrors('excel');
        $this->get(route('endeudamiento.cuotas.create'))->assertOk();
        $this->post(route('endeudamiento.cuotas.store'))->assertSessionHasErrors('excel');
        $detalle = route('endeudamiento.cargas.show', $carga);
        $this->get($detalle)->assertOk()->assertSee('Activar esta versión');
        $this->post(route('endeudamiento.cargas.activar', $carga))->assertRedirect($detalle);
        $this->assertDatabaseHas('mae_cargas', ['id' => $carga, 'es_vigente' => true]);
        $this->put(route('endeudamiento.normativa.update', $homologacion), [
            'normativa_bucket' => 'obligatorio',
            'normativa_activa' => 1,
        ])->assertSessionHasNoErrors()->assertRedirect(route('endeudamiento.normativa.index'));
        $this->assertDatabaseHas('mae_homologacion_columnas', [
            'id' => $homologacion,
            'normativa_bucket' => 'obligatorio',
            'normativa_activa' => true,
        ]);
    }

    public function test_funcionario_slep_puede_crear_editar_y_eliminar_valores_hora_aaee(): void
    {
        $area = DB::table('areas_desempeno')->insertGetId([
            'estamento' => 'asistente',
            'nombre' => 'Área de prueba',
        ]);
        $datos = ['area_desempeno_id' => $area, 'categoria' => 'tecnico', 'valor_hora' => 16100, 'activo' => 1];
        $listado = route('admin.aaee-valores-hora.index');

        $this->actingAs($this->testUser(role: 4))->get(route('admin.aaee-valores-hora.create'))->assertOk();
        $this->post(route('admin.aaee-valores-hora.store'), $datos)->assertSessionHasNoErrors()->assertRedirect($listado);
        $valor = DB::table('aaee_valores_hora')->where('area_desempeno_id', $area)->value('id');
        $this->get($listado)->assertOk()->assertSee('16.100')->assertSee('Editar')->assertSee('Eliminar');
        $this->get(route('admin.aaee-valores-hora.edit', $valor))->assertOk();
        $datos['valor_hora'] = 18000;
        $this->put(route('admin.aaee-valores-hora.update', $valor), $datos)->assertSessionHasNoErrors()->assertRedirect($listado);
        $this->assertDatabaseHas('aaee_valores_hora', ['id' => $valor, 'valor_hora' => 18000]);
        $this->delete(route('admin.aaee-valores-hora.destroy', $valor))->assertRedirect($listado);
        $this->assertDatabaseMissing('aaee_valores_hora', ['id' => $valor]);
    }

    public function test_se_conservan_los_permisos_de_los_demas_roles(): void
    {
        $this->actingAs($this->testUser(2, 5))->get(route('admin.aaee-valores-hora.create'))->assertOk();
        $this->actingAs($this->testUser(3, 3))->get(route('endeudamiento.cargas.create'))->assertOk();
        $this->actingAs($this->testUser(4, 2))->post(route('endeudamiento.cargas.store'))->assertForbidden();
        $this->post(route('admin.aaee-valores-hora.store'))->assertForbidden();
    }
}
