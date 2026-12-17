<?php

namespace Tests\Feature;

use App\Models\LaborEsencial;
use App\Models\User;
use App\Services\Funcionarios\LaboresEsencialesService;
use App\Support\SlepUiRegistry;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\IsolatedSecurityTestCase;

class LaboresEsencialesTest extends IsolatedSecurityTestCase
{
    private const URL = '/labores-esenciales';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-17 12:00:00'));
        Schema::table('users', fn (Blueprint $t) => $t->unsignedBigInteger('establecimiento_id')->nullable());
        Schema::table('permissions', fn (Blueprint $t) => $t->timestamps());
        Schema::create('model_has_permissions', function (Blueprint $t): void {
            $t->unsignedBigInteger('permission_id');
            $t->string('model_type');
            $t->unsignedBigInteger('model_id');
        });
        Schema::create('role_has_permissions', function (Blueprint $t): void {
            $t->unsignedBigInteger('permission_id');
            $t->unsignedBigInteger('role_id');
        });
        foreach ([
            '2026_01_23_000001_create_establecimientos_table',
            '2026_01_29_000001_create_reemplazos_personal_table',
            '2026_03_25_210000_add_vigencia_and_bienios_to_reemplazos_personal_table',
            '2026_12_17_160000_create_labores_esenciales',
        ] as $archivo) {
            (require database_path('migrations/'.$archivo.'.php'))->up();
        }
        foreach ([1 => 'Norte', 2 => 'Sur'] as $id => $comuna) {
            DB::table('establecimientos')->insert([
                'id' => $id, 'cod_estab' => $id, 'rbd' => 99990 + $id,
                'nombre_establecimiento' => 'Escuela de prueba '.$id, 'comuna' => $comuna,
            ]);
        }
        foreach ([...LaboresEsencialesService::ROLES_ESTABLECIMIENTO, 'funcionario_slep', 'coordinador_gdp'] as $i => $rol) {
            DB::table('roles')->insert(['id' => $i + 4, 'name' => $rol, 'guard_name' => 'web']);
        }
    }

    private function ingresar(string $rol, ?int $ee = null): User
    {
        $rolId = DB::table('roles')->where('name', $rol)->value('id');
        $usuario = $this->testUser(User::count() + 1, $rolId);
        $usuario->update(['establecimiento_id' => $ee]);
        $this->actingAs($usuario)->withSession(['active_role' => $rol]);

        return $usuario;
    }

    private function contrato(int $n, array $datos = []): void
    {
        DB::table('reemplazos_personal')->insert($datos + [
            'establecimiento_id' => 1, 'rbd' => 99991, 'nombre' => 'Asistente de prueba '.$n,
            'rut' => '99.000.00'.$n.'-k', 'estatuto' => 'AAEE', 'escalafon' => 'AUXILIAR',
            'anio' => 2026, 'mes' => 12, 'vigente' => true, 'row_hash' => hash('sha256', random_bytes(16)),
        ]);
    }

    private function datos(array $filas, int $revision = 0): array
    {
        return ['verano' => 2027, 'revision' => $revision, 'asignaciones' => $filas];
    }

    public function test_precarga_solo_asistentes_habilitados_del_ultimo_padron_del_establecimiento(): void
    {
        $this->ingresar('funcionario_establecimiento', 1);
        $this->contrato(1, ['escalafon' => ' Técnico ', 'estatuto' => 'ASISTENTE DE LA EDUCACIÓN']);
        $this->contrato(1, ['rut' => '99000001K', 'escalafon' => 'TÉCNICO']);
        $this->contrato(2, ['estatuto' => 'A.A.E.E.', 'escalafon' => 'administrativo']);
        $this->contrato(3);
        $this->contrato(4, ['escalafon' => 'Profesional']);
        $this->contrato(4, ['rut' => '99000004K']);
        $this->contrato(5, ['estatuto' => 'Docente', 'escalafon' => 'PROFESIONAL']);
        $this->contrato(6, ['mes' => 11, 'escalafon' => 'PROFESIONAL']);
        $this->contrato(7, ['vigente' => false]);
        $this->contrato(8, ['establecimiento_id' => 2, 'rbd' => 99992, 'escalafon' => 'PROFESIONAL']);
        $this->contrato(9, ['fecha_termino' => '2026-12-16']);

        $pagina = $this->get(self::URL.'?establecimiento_id=2')->assertOk()->assertViewIs('labores-esenciales.registro')
            ->assertSee('Escuela de prueba 1')->assertSee('Verano 2027')->assertDontSee('Escuela de prueba 2')
            ->assertSee('4 asistentes disponibles')->assertDontSee('Descargar Excel');
        $this->assertSame(['Técnico', 'Administrativo', 'Auxiliar', 'Profesional'], $pagina->viewData('elegibles')->pluck('categoria')->all());
        $this->assertSame('matricula', $pagina->viewData('elegibles')->get('99000004K')['solo_labor']);
        foreach (LaborEsencial::LABORES as $texto) {
            $pagina->assertSee($texto);
        }
        foreach (range(5, 9) as $n) {
            $pagina->assertDontSee('Asistente de prueba '.$n);
            $this->putJson(self::URL, $this->datos([['rut' => '9900000'.$n.'K', 'labor' => 'matricula']]))
                ->assertUnprocessable()->assertJsonValidationErrors('asignaciones.0.rut');
        }
        $this->get(self::URL.'/excel')->assertForbidden();
        $this->assertDatabaseCount('labores_esenciales', 0);
    }

    public function test_profesionales_solo_para_matricula_aunque_tengan_otro_contrato(): void
    {
        $this->ingresar('funcionario_directivo_estab', 1);
        $this->contrato(1, ['escalafon' => ' Profesional ']);
        $this->contrato(2, ['escalafon' => 'PROFESIONALES', 'estatuto' => 'ASISTENTE DE LA EDUCACIÓN']);
        $this->contrato(2, ['rut' => '99000002K', 'escalafon' => 'TÉCNICO']);
        $this->get(self::URL)->assertOk()->assertSee('2 asistentes disponibles')->assertSee('data-solo-labor="matricula"', false);

        $filas = [['rut' => '99000001K', 'labor' => 'matricula'], ['rut' => '99000002K', 'labor' => 'matricula']];
        $this->put(self::URL, $this->datos($filas))->assertRedirect(self::URL)->assertSessionHasNoErrors();
        $this->assertSame(2, LaborEsencial::where('categoria', 'Profesional')->where('labor', 'matricula')->count());
        $this->get(self::URL)->assertOk()->assertSee('value="99000001K" selected', false)->assertSee('value="99000002K" selected', false);
        foreach (['mantencion', 'seguridad', 'administrativas'] as $labor) {
            $filas[1]['labor'] = $labor;
            $this->putJson(self::URL, $this->datos($filas, 1))->assertUnprocessable()->assertJsonValidationErrors('asignaciones.1.rut');
        }
        $this->assertSame(2, LaborEsencial::where('revision', 1)->where('labor', 'matricula')->count());
    }

    public function test_cambio_de_escalafon_a_profesional_exige_revisar_la_labor_guardada(): void
    {
        $this->ingresar('funcionario_estab', 1);
        $this->contrato(1);
        $fila = ['rut' => '99000001K', 'labor' => 'administrativas'];
        $this->put(self::URL, $this->datos([$fila]))->assertSessionHasNoErrors();
        $this->contrato(1, ['escalafon' => 'PROFESIONAL', 'anio' => 2027, 'mes' => 1]);
        $this->get(self::URL)->assertOk()->assertSee('ahora figura como profesional')->assertDontSee('value="99000001K" selected', false);
        $this->putJson(self::URL, $this->datos([$fila], 1))->assertUnprocessable()->assertJsonValidationErrors('asignaciones.0.rut');
        $this->assertSame('administrativas', LaborEsencial::sole()->labor);
        $fila['labor'] = 'matricula';
        $this->put(self::URL, $this->datos([$fila], 1))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('labores_esenciales', ['categoria' => 'Profesional', 'labor' => 'matricula', 'revision' => 2]);
    }

    public function test_ambos_roles_comparten_de_uno_a_cuatro_asistentes_y_pueden_repetir_labor(): void
    {
        $this->ingresar('funcionario_estab', 1);
        $this->get(self::URL)->assertOk()->assertSee('No hay asistentes disponibles');
        foreach (range(1, 4) as $n) {
            $this->contrato($n);
        }
        $filas = [
            ['rut' => '99000001K', 'labor' => 'seguridad'], ['rut' => '99000002K', 'labor' => 'seguridad'],
            ['rut' => '99000003K', 'labor' => 'matricula'], ['rut' => '99000004K', 'labor' => 'mantencion'],
        ];
        $this->put(self::URL, $this->datos($filas))->assertRedirect(self::URL)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('labores_esenciales', 4);
        $this->assertSame(2, LaborEsencial::where('labor', 'seguridad')->count());
        $director = $this->ingresar('funcionario_directivo_estab', 1);
        $this->get(self::URL)->assertOk()->assertSee('value="99000001K" selected', false)
            ->assertSee('value="seguridad" selected', false)->assertViewHas('revision', 1);
        $una = [['labor' => 'administrativas', 'rut' => '99000002K'], ['labor' => ''], ['labor' => ''], ['labor' => '']];
        $this->put(self::URL, $this->datos($una, 1))->assertRedirect(self::URL)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('labores_esenciales', 1);
        $this->assertDatabaseHas('labores_esenciales', [
            'establecimiento_id' => 1, 'nombre' => 'Asistente de prueba 2', 'categoria' => 'Auxiliar',
            'labor' => 'administrativas', 'verano' => 2027, 'registrado_por' => $director->id,
            'revision' => 2, 'periodo_padron' => 202612,
        ]);
        $this->putJson(self::URL, $this->datos($filas, 1))->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->assertDatabaseCount('labores_esenciales', 1);
        $this->travelTo(Carbon::parse('2027-01-20'));
        $this->get(self::URL)->assertOk()->assertViewHas('revision', 2);
        $this->travelTo(Carbon::parse('2027-12-01'));
        $this->get(self::URL)->assertOk()->assertViewHas('revision', 0)->assertSee('Verano 2028');
        $this->putJson(self::URL, $this->datos($filas, 2))->assertUnprocessable()->assertJsonValidationErrors('verano');
        $this->assertDatabaseCount('labores_esenciales', 1);
    }

    public function test_rechaza_filas_incompletas_repetidas_adulteradas_y_mas_de_cuatro(): void
    {
        $this->ingresar('funcionario_directivo_establecimiento', 1);
        $fila = ['rut' => '99000001K', 'labor' => 'mantencion'];
        foreach (range(1, 5) as $n) {
            $this->contrato($n);
        }
        foreach ([
            [[], 'asignaciones'],
            [[['labor' => null, 'rut' => null]], 'asignaciones'],
            [[['rut' => '99000001K']], 'asignaciones.0.labor'],
            [[['labor' => 'matricula']], 'asignaciones.0.rut'],
            [[$fila, $fila], 'asignaciones.1.rut'],
            [[$fila, ['rut' => '0', 'labor' => 'seguridad']], 'asignaciones.1.rut'],
            [[['labor' => 'otra'] + $fila], 'asignaciones.0.labor'],
            [[$fila + ['nombre' => 'Alterado']], 'asignaciones.0'],
            [array_map(fn ($n) => ['rut' => '9900000'.$n.'K'] + $fila, range(1, 5)), 'asignaciones'],
        ] as [$filas, $campo]) {
            $this->putJson(self::URL, $this->datos($filas))->assertUnprocessable()->assertJsonValidationErrors($campo);
        }
        $this->putJson(self::URL, $this->datos([$fila]) + ['establecimiento_id' => 2])
            ->assertUnprocessable()->assertJsonValidationErrors('establecimiento_id');
        $this->assertDatabaseCount('labores_esenciales', 0);
        $this->from(self::URL)->put(self::URL, $this->datos([['labor' => 'seguridad']]))->assertSessionHasErrors('asignaciones.0.rut');
        $this->get(self::URL)->assertOk()->assertSee('Elige un asistente para esta labor.')->assertSee('value="seguridad" selected', false);
    }

    public function test_revalida_el_padron_al_guardar_y_conserva_lo_informado_si_cambia(): void
    {
        $this->ingresar('funcionario_estab', 1);
        $this->contrato(1);
        $this->contrato(2);
        $fila = ['rut' => '99000001K', 'labor' => 'mantencion'];
        $this->put(self::URL, $this->datos([$fila]))->assertSessionHasNoErrors();
        $this->contrato(2, ['anio' => 2027, 'mes' => 1]);
        $this->putJson(self::URL, $this->datos([['rut' => '99000002K', 'labor' => 'seguridad'], $fila], 1))
            ->assertUnprocessable()->assertJsonValidationErrors('asignaciones.1.rut');
        $this->get(self::URL)->assertOk()->assertSee('La persona registrada ya no está habilitada');
        $this->assertSame('99000001K', LaborEsencial::sole()->rut);
        $this->ingresar('funcionario_slep');
        $this->get(self::URL)->assertOk()->assertSee('Asistente de prueba 1')->assertDontSee('Asistente de prueba 2');
    }

    public function test_carga_completa_aplicada_revalida_la_nomina_bajo_el_control_del_padron(): void
    {
        Schema::create('padron_aplicacion_control', fn (Blueprint $t) => $t->id());
        Schema::create('padron_revisiones', function (Blueprint $t): void {
            $t->integer('anio');
            $t->integer('mes');
            $t->timestamp('aplicada_at')->nullable();
        });
        DB::table('padron_aplicacion_control')->insert(['id' => 1]);
        DB::table('padron_revisiones')->insert(['anio' => 2027, 'mes' => 1]);
        $this->ingresar('funcionario_estab', 1);
        $this->contrato(1, ['rut' => '099.000.001-8']);
        $this->contrato(2, ['rut' => '99.000.001-8']);
        $this->get(self::URL)->assertOk()->assertSee('1 asistente disponible');
        $fila = ['rut' => '990000018', 'labor' => 'administrativas'];
        $this->put(self::URL, $this->datos([$fila]))->assertSessionHasNoErrors();
        $this->get(self::URL)->assertOk()->assertSee('value="990000018" selected', false);
        DB::table('padron_revisiones')->update(['aplicada_at' => now()]);
        $this->get(self::URL)->assertOk()->assertSee('No hay asistentes disponibles')->assertSee('Se conserva la nómina anterior');
        $this->putJson(self::URL, $this->datos([$fila], 1))->assertUnprocessable()->assertJsonValidationErrors('asignaciones.0.rut');
        $this->assertSame(1, LaborEsencial::sole()->revision);
    }

    public function test_acceso_y_menu_respetan_el_rol_activo_aunque_se_tengan_varios_roles(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->ingresar('funcionario_ac');
        $this->get(self::URL)->assertForbidden();
        $this->get(self::URL.'/excel')->assertForbidden();
        $this->put(self::URL)->assertForbidden();
        $this->assertNotContains('labores-esenciales.index', collect(SlepUiRegistry::menuGroups(null, 'funcionario_ac'))->flatten(1)->pluck('route'));
        $this->ingresar('funcionario_estab');
        $this->get(self::URL)->assertForbidden();
        $usuario = $this->ingresar('funcionario_estab', 1);
        DB::table('model_has_roles')->insert(['model_id' => $usuario->id, 'model_type' => User::class, 'role_id' => 3]);
        $this->actingAs($usuario->fresh())->withSession(['active_role' => 'funcionario_estab']);
        $this->get(self::URL.'/excel')->assertForbidden();
        $this->withSession(['active_role' => 'admin'])->get(self::URL)->assertOk()->assertViewIs('labores-esenciales.consulta');
        $this->put(self::URL)->assertForbidden();
        foreach (LaboresEsencialesService::ROLES as $rol) {
            $this->assertContains('labores-esenciales.index', collect(SlepUiRegistry::menuGroups(null, $rol))->flatten(1)->pluck('route'));
        }
    }

    public function test_excel_abarca_todas_las_paginas_del_verano_consultado(): void
    {
        $this->ingresar('coordinador_gdp');
        foreach (range(3, 9) as $id) {
            DB::table('establecimientos')->insert([
                'id' => $id, 'cod_estab' => $id, 'rbd' => 99990 + $id,
                'nombre_establecimiento' => 'Escuela de prueba '.$id, 'comuna' => 'Norte',
            ]);
            foreach (range(1, 4) as $numero) {
                DB::table('labores_esenciales')->insert([
                    'establecimiento_id' => $id, 'verano' => 2027, 'rut' => '990000'.$id.$numero.'K',
                    'nombre' => "Asistente $id-$numero", 'categoria' => 'Técnico', 'labor' => 'seguridad',
                    'periodo_padron' => 202612, 'revision' => 1,
                ]);
            }
        }
        $this->travelTo(Carbon::parse('2027-07-01'));
        $this->get(self::URL)->assertOk()->assertSee('Verano 2028')->assertSee('0 registros');
        $this->getJson(self::URL.'/excel?verano=2030')->assertUnprocessable()->assertJsonValidationErrors('verano');
        $excel = route('labores-esenciales.excel', ['verano' => 2027, 'labor' => 'seguridad']);
        $this->get(self::URL.'?verano=2027&labor=seguridad&page=2')->assertOk()->assertSee('28 registros')
            ->assertDontSee('Asistente 3-1')->assertSee('Asistente 9-4')->assertSee(e($excel), false);
        $respuesta = $this->get($excel)->assertOk()->assertDownload('labores_esenciales_verano_2027.xlsx');
        Storage::disk('local')->put('todas.xlsx', $respuesta->streamedContent());
        $libro = IOFactory::load(Storage::disk('local')->path('todas.xlsx'));
        try {
            $hoja = $libro->getActiveSheet();
            $this->assertSame(31, $hoja->getHighestDataRow());
            $this->assertSame('Asistente 3-1', $hoja->getCell('E4')->getValue());
            $this->assertSame('Asistente 9-4', $hoja->getCell('E31')->getValue());
        } finally {
            $libro->disconnectWorksheets();
        }
    }

    public function test_consulta_central_y_excel_comparten_filtros_y_protegen_los_textos(): void
    {
        $this->ingresar('funcionario_estab', 1);
        $this->contrato(1, ['nombre' => '=1+1', 'escalafon' => 'PROFESIONAL']);
        $this->contrato(2);
        $this->put(self::URL, $this->datos([
            ['rut' => '99000001K', 'labor' => 'matricula'], ['rut' => '99000002K', 'labor' => 'seguridad'],
        ]))->assertSessionHasNoErrors();
        $this->ingresar('funcionario_estab', 2);
        $this->contrato(3, ['establecimiento_id' => 2, 'rbd' => 99992]);
        $this->put(self::URL, $this->datos([['rut' => '99000003K', 'labor' => 'matricula']]))->assertSessionHasNoErrors();
        $filtros = ['verano' => 2027, 'comuna' => 'Norte', 'establecimiento_id' => 1, 'labor' => 'matricula'];
        $excel = route('labores-esenciales.excel', $filtros);
        foreach (LaboresEsencialesService::ROLES_CENTRALES as $rol) {
            $this->ingresar($rol);
            $this->put(self::URL)->assertForbidden();
            $this->get(self::URL)->assertOk()->assertSee('3 registros');
            $this->get(self::URL.'?comuna=Sur')->assertOk()->assertSee('1 registro')->assertSee('Asistente de prueba 3')->assertDontSee('=1+1');
            $this->get(self::URL.'?establecimiento_id=1')->assertOk()->assertSee('2 registros')->assertDontSee('Asistente de prueba 3');
            $this->get(self::URL.'?labor=matricula')->assertOk()->assertSee('2 registros')->assertDontSee('Asistente de prueba 2');
            $this->get(self::URL.'?comuna=Sur&establecimiento_id=1')->assertOk()->assertSee('No hay registros para esta selección');
            $this->get(self::URL.'?'.http_build_query($filtros))->assertOk()->assertSee('=1+1')->assertSee('Profesional')->assertSee(e($excel), false);
            $respuesta = $this->get($excel)->assertOk()->assertDownload('labores_esenciales_verano_2027.xlsx');
        }
        $this->assertStringContainsString('no-store', $respuesta->headers->get('Cache-Control'));
        Storage::disk('local')->put('nomina.xlsx', $respuesta->streamedContent());
        $libro = IOFactory::load(Storage::disk('local')->path('nomina.xlsx'));
        try {
            $hoja = $libro->getActiveSheet();
            $this->assertSame(4, $hoja->getHighestDataRow());
            $this->assertSame('A3:H4', $hoja->getAutoFilter()->getRange());
            $this->assertSame(DataType::TYPE_STRING, $hoja->getCell('E4')->getDataType());
            $this->assertSame(['Norte', '99991', 'Escuela de prueba 1', '99.000.001-K', '=1+1', 'Profesional',
                'Labores de apoyo a matrícula escolar', '12/2026'], $hoja->rangeToArray('A4:H4')[0]);
        } finally {
            $libro->disconnectWorksheets();
        }
    }
}
