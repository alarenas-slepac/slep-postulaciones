<?php

namespace Tests\Feature;

use App\Models\LaborEsencial;
use App\Models\LaborEsencialDiaria;
use App\Models\ReporteLaborEsencial;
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
            '2026_12_17_171500_create_reportes_diarios_labores_esenciales',
            '2026_12_29_120000_add_cupo_labores_esenciales_to_establecimientos',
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

    private function datos(array $filas, int $revision = 0, string $fecha = '2027-01-01'): array
    {
        return ['fecha' => $fecha, 'revision' => $revision, 'asignaciones' => $filas];
    }

    public function test_cierre_por_defecto_permite_consultar_y_bloquea_altas_cambios_y_reemplazos_sin_personal(): void
    {
        $this->assertFalse(app(LaboresEsencialesService::class)->registroHabilitado());
        $autor = $this->ingresar('funcionario_estab', 1);
        $this->contrato(1);
        $this->contrato(2);
        config(['labores_esenciales.registro_habilitado' => true]);
        $this->put(self::URL, $this->datos([['rut' => '99000001K', 'labor' => 'seguridad']]))->assertRedirect();
        $this->put(self::URL, $this->datos([], 0, '2027-01-02') + ['sin_personal' => 1])->assertRedirect();
        config(['labores_esenciales.registro_habilitado' => false]);

        $cambio = [['rut' => '99000002K', 'labor' => 'matricula']];
        foreach (LaboresEsencialesService::ROLES_ESTABLECIMIENTO as $rol) {
            $this->ingresar($rol, 1);
            $this->get(self::URL)->assertOk()->assertSee('Registro cerrado')->assertSee('Solo lectura')
                ->assertSee('Asistente de prueba 1')->assertSee(LaborEsencial::LABORES['seguridad'])
                ->assertDontSee('Asistente de prueba 2')->assertDontSee('nomina-verano')->assertDontSee('Actualizar reporte');
            $this->get(self::URL.'?fecha=2027-01-02')->assertOk()->assertSee('Reporte enviado sin personal');
            $this->get(self::URL.'?fecha=2027-01-03')->assertOk()->assertSee('No se envió un reporte')->assertDontSee('Enviar reporte');
            $this->put(self::URL, $this->datos($cambio, 0, '2027-01-03'))->assertForbidden();
            $this->putJson(self::URL, $this->datos($cambio, 1))->assertForbidden();
            $this->put(self::URL, $this->datos([], 1) + ['sin_personal' => 1])->assertForbidden();
            $this->putJson(self::URL, [])->assertForbidden();
            $this->get(self::URL.'/excel')->assertForbidden();
        }
        $this->ingresar('funcionario_estab', 2);
        $this->get(self::URL.'?establecimiento_id=1')->assertOk()->assertDontSee('Asistente de prueba 1');
        $this->assertDatabaseCount('labores_esenciales_reportes', 2);
        $this->assertDatabaseHas('labores_esenciales_reportes', ['fecha' => '2027-01-01', 'revision' => 1, 'registrado_por' => $autor->id]);
        $this->assertSame('99000001K', LaborEsencialDiaria::sole()->rut);
    }

    public function test_el_servicio_tambien_impide_guardar_con_el_registro_cerrado(): void
    {
        $usuario = $this->ingresar('funcionario_estab', 1);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->expectExceptionMessage('El registro de labores esenciales está cerrado.');
        app(LaboresEsencialesService::class)->guardar($usuario, '2027-01-01', 0, [], true);
    }

    public function test_calendario_permite_enviar_anticipadamente_cada_uno_de_los_quince_dias_incluso_sin_padron(): void
    {
        config(['labores_esenciales.registro_habilitado' => true]);
        $usuario = $this->ingresar('funcionario_estab', 1);
        $pagina = $this->get(self::URL)->assertOk()->assertSee('Vacaciones Verano 2027')
            ->assertSee('0 de 15 días enviados')->assertSee('Este día no habrá personal')->assertSee('Enviar reporte')
            ->assertSee('Viernes 1 de enero de 2027')->assertSee('sábado 2 de enero, Pendiente');
        $fechas = array_map(fn ($dia) => sprintf('2027-01-%02d', $dia), range(1, 15));
        $this->assertSame($fechas, array_keys($pagina->viewData('dias')));
        foreach ($fechas as $fecha) {
            $pagina->assertSee('?fecha='.$fecha.'#reporte', false);
            $this->put(self::URL, ['fecha' => $fecha, 'revision' => 0, 'sin_personal' => '1'])
                ->assertRedirect(self::URL.'?fecha='.$fecha)->assertSessionHasNoErrors();
        }
        $this->assertSame(15, ReporteLaborEsencial::where('registrado_por', $usuario->id)->where('cantidad', 0)->count());
        $this->assertDatabaseCount('labores_esenciales_diarias', 0);
        $this->travelTo(Carbon::parse('2027-01-10 12:00:00'));
        $this->get(self::URL)->assertOk()->assertViewHas('fecha', '2027-01-10')->assertSee('15 de 15 días enviados')
            ->assertSee('0 personas')->assertSee('Actualizar reporte')->assertViewHas('revision', 1);
        $this->ingresar('funcionario_directivo_estab', 2);
        $this->get(self::URL)->assertOk()->assertSee('0 de 15 días enviados')->assertViewHas('revision', 0);
    }

    public function test_rechaza_fechas_fuera_del_proceso_y_envios_vacios_no_confirmados(): void
    {
        config(['labores_esenciales.registro_habilitado' => true]);
        $this->ingresar('funcionario_estab', 1);
        $this->contrato(1);
        foreach ([null, '2026-12-31', '2027-01-16', '2027-02-01', '2027-01-01 00:00:00', ['2027-01-01']] as $fecha) {
            $this->putJson(self::URL, ['fecha' => $fecha, 'revision' => 0, 'sin_personal' => 1])
                ->assertUnprocessable()->assertJsonValidationErrors('fecha');
        }
        $this->putJson(self::URL, ['verano' => 2027, 'revision' => 0, 'asignaciones' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('fecha');
        $this->getJson(self::URL.'?fecha=2027-01-16')->assertUnprocessable()->assertJsonValidationErrors('fecha');
        $this->putJson(self::URL, $this->datos([['rut' => '99000001K', 'labor' => 'matricula']]) + ['sin_personal' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('sin_personal');
        $this->putJson(self::URL, $this->datos([]) + ['sin_personal' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors('asignaciones');
        $this->assertDatabaseCount('labores_esenciales_reportes', 0);
        $this->ingresar('admin');
        $this->getJson(self::URL.'/excel?fecha=2027-01-16')->assertUnprocessable()->assertJsonValidationErrors('fecha');
    }

    public function test_un_mismo_asistente_puede_cambiar_de_labor_entre_dias_y_corregir_a_cero_es_independiente(): void
    {
        config(['labores_esenciales.registro_habilitado' => true]);
        $this->ingresar('funcionario_estab', 1);
        $this->contrato(1);
        $uno = [['rut' => '99000001K', 'labor' => 'seguridad']];
        $otroDia = [['rut' => '99000001K', 'labor' => 'matricula']];
        $this->put(self::URL, $this->datos($uno))->assertSessionHasNoErrors();
        $this->put(self::URL, $this->datos($otroDia, 0, '2027-01-15'))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('labores_esenciales_diarias', 2);
        $this->ingresar('funcionario_directivo_estab', 1);
        $this->put(self::URL, $this->datos(array_fill(0, 4, ['labor' => '']), 1) + ['sin_personal' => '1'])
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Reporte del 01/01/2027 enviado con 0 personas.');
        $this->putJson(self::URL, $this->datos($uno, 1))->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->assertSame('matricula', LaborEsencialDiaria::sole()->labor);
        $this->get(self::URL.'?fecha=2027-01-15')->assertOk()->assertViewHas('revision', 1)
            ->assertSee('value="matricula" selected', false)->assertSee('2 de 15 días enviados');
        $this->get(self::URL)->assertOk()->assertViewHas('revision', 2)->assertDontSee('value="99000001K" selected', false);
        $this->put(self::URL, $this->datos($uno, 2))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('labores_esenciales_reportes', 2);
        $this->assertDatabaseHas('labores_esenciales_reportes', ['fecha' => '2027-01-01', 'revision' => 3, 'cantidad' => 1]);
        $this->assertDatabaseCount('labores_esenciales_diarias', 2);
    }

    public function test_el_excel_y_la_consulta_distinguen_pendientes_ceros_y_personas_por_fecha(): void
    {
        config(['labores_esenciales.registro_habilitado' => true]);
        config(['app.display_timezone' => config('app.timezone')]);
        $this->ingresar('funcionario_estab', 1);
        $this->contrato(1);
        $this->put(self::URL, $this->datos([]) + ['sin_personal' => 1])->assertSessionHasNoErrors();
        $this->put(self::URL, $this->datos([['rut' => '99000001K', 'labor' => 'seguridad']], 0, '2027-01-03'))->assertSessionHasNoErrors();
        $this->travelTo(Carbon::parse('2026-12-18 15:30:25'));
        $editor = $this->ingresar('funcionario_directivo_estab', 1);
        $editor->update(['nombres' => '=Cuenta', 'apellido_paterno' => 'De', 'apellido_materno' => 'Prueba']);
        $this->put(self::URL, $this->datos([['rut' => '99000001K', 'labor' => 'seguridad']], 1, '2027-01-03'))->assertRedirect();
        config(['labores_esenciales.registro_habilitado' => false]);
        $this->ingresar('funcionario_slep');
        DB::table('users')->where('id', $editor->id)->update(['deleted_at' => now()]);
        $this->get(self::URL.'?fecha=2027-01-01')->assertOk()->assertSee('Enviado sin personal')
            ->assertSee('0 personas')->assertDontSee('Asistente de prueba 1');
        $this->get(self::URL.'?fecha=2027-01-02')->assertOk()->assertSee('0 registros')->assertDontSee('Enviado sin personal');
        $this->get(self::URL.'?fecha=2027-01-03')->assertOk()->assertSee('Asistente de prueba 1')->assertSee('1 persona');
        $this->get(self::URL.'?labor=seguridad')->assertOk()->assertSee('1 registro')->assertDontSee('Enviado sin personal');
        $respuesta = $this->get(self::URL.'/excel?establecimiento_id=1')->assertOk();
        Storage::disk('local')->put('diario.xlsx', $respuesta->streamedContent());
        $libro = IOFactory::load(Storage::disk('local')->path('diario.xlsx'));
        try {
            $hoja = $libro->getSheetByName('Resumen diario');
            $this->assertSame(18, $hoja->getHighestDataRow());
            $this->assertSame('01/01/2027', $hoja->getCell('D4')->getFormattedValue());
            $this->assertSame(['Enviado sin personal', 0], $hoja->rangeToArray('E4:F4', formatData: false)[0]);
            $this->assertSame(['Pendiente', null], $hoja->rangeToArray('E5:F5', formatData: false)[0]);
            $this->assertSame(['Enviado', 1], $hoja->rangeToArray('E6:F6', formatData: false)[0]);
            $this->assertSame('15/01/2027', $hoja->getCell('D18')->getFormattedValue());
            $this->assertSame(4, $libro->getSheetByName('Labores esenciales')->getHighestDataRow());
            $this->assertSame('03/01/2027', $libro->getSheetByName('Labores esenciales')->getCell('I4')->getFormattedValue());
            $this->assertSame(['Cuenta de prueba', '17/12/2026 12:00:00', null], $hoja->rangeToArray('I4:K4')[0]);
            $this->assertSame([null, null, null, null], $hoja->rangeToArray('H5:K5')[0]);
            $auditoria = ['=Cuenta De Prueba', '17/12/2026 12:00:00', '18/12/2026 15:30:25'];
            $this->assertSame($auditoria, $hoja->rangeToArray('I6:K6')[0]);
            $detalle = $libro->getSheetByName('Labores esenciales');
            $this->assertSame($auditoria, $detalle->rangeToArray('J4:L4')[0]);
            $this->assertSame(DataType::TYPE_STRING, $detalle->getCell('J4')->getDataType());
            $this->assertSame(DataType::TYPE_NUMERIC, $detalle->getCell('K4')->getDataType());
        } finally {
            $libro->disconnectWorksheets();
        }
    }

    public function test_precarga_solo_asistentes_habilitados_del_ultimo_padron_del_establecimiento(): void
    {
        config(['labores_esenciales.registro_habilitado' => true]);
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
        $this->assertDatabaseCount('labores_esenciales_reportes', 0);
    }

    public function test_profesionales_solo_para_matricula_aunque_tengan_otro_contrato(): void
    {
        config(['labores_esenciales.registro_habilitado' => true]);
        $this->ingresar('funcionario_directivo_estab', 1);
        $this->contrato(1, ['escalafon' => ' Profesional ']);
        $this->contrato(2, ['escalafon' => 'PROFESIONALES', 'estatuto' => 'ASISTENTE DE LA EDUCACIÓN']);
        $this->contrato(2, ['rut' => '99000002K', 'escalafon' => 'TÉCNICO']);
        $this->get(self::URL)->assertOk()->assertSee('2 asistentes disponibles')->assertSee('data-solo-labor="matricula"', false);

        $filas = [['rut' => '99000001K', 'labor' => 'matricula'], ['rut' => '99000002K', 'labor' => 'matricula']];
        $this->put(self::URL, $this->datos($filas))->assertRedirect(self::URL.'?fecha=2027-01-01')->assertSessionHasNoErrors();
        $this->assertSame(2, LaborEsencialDiaria::where('categoria', 'Profesional')->where('labor', 'matricula')->count());
        $this->get(self::URL)->assertOk()->assertSee('value="99000001K" selected', false)->assertSee('value="99000002K" selected', false);
        foreach (['mantencion', 'seguridad', 'administrativas'] as $labor) {
            $filas[1]['labor'] = $labor;
            $this->putJson(self::URL, $this->datos($filas, 1))->assertUnprocessable()->assertJsonValidationErrors('asignaciones.1.rut');
        }
        $this->assertSame(1, ReporteLaborEsencial::sole()->revision);
        $this->assertSame(2, LaborEsencialDiaria::where('labor', 'matricula')->count());
    }

    public function test_cambio_de_escalafon_a_profesional_exige_revisar_la_labor_guardada(): void
    {
        config(['labores_esenciales.registro_habilitado' => true]);
        $this->ingresar('funcionario_estab', 1);
        $this->contrato(1);
        $fila = ['rut' => '99000001K', 'labor' => 'administrativas'];
        $this->put(self::URL, $this->datos([$fila]))->assertSessionHasNoErrors();
        $this->contrato(1, ['escalafon' => 'PROFESIONAL', 'anio' => 2027, 'mes' => 1]);
        $this->get(self::URL)->assertOk()->assertSee('ahora figura como profesional')->assertDontSee('value="99000001K" selected', false);
        $this->putJson(self::URL, $this->datos([$fila], 1))->assertUnprocessable()->assertJsonValidationErrors('asignaciones.0.rut');
        $this->assertSame('administrativas', LaborEsencialDiaria::sole()->labor);
        $fila['labor'] = 'matricula';
        $this->put(self::URL, $this->datos([$fila], 1))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('labores_esenciales_diarias', ['categoria' => 'Profesional', 'labor' => 'matricula']);
        $this->assertSame(2, ReporteLaborEsencial::sole()->revision);
    }

    public function test_ambos_roles_comparten_de_uno_a_cuatro_asistentes_y_pueden_repetir_labor(): void
    {
        config(['labores_esenciales.registro_habilitado' => true]);
        $this->ingresar('funcionario_estab', 1);
        $this->get(self::URL)->assertOk()->assertSee('No hay asistentes disponibles');
        foreach (range(1, 4) as $n) {
            $this->contrato($n);
        }
        $filas = [
            ['rut' => '99000001K', 'labor' => 'seguridad'], ['rut' => '99000002K', 'labor' => 'seguridad'],
            ['rut' => '99000003K', 'labor' => 'matricula'], ['rut' => '99000004K', 'labor' => 'mantencion'],
        ];
        $this->put(self::URL, $this->datos($filas))->assertRedirect(self::URL.'?fecha=2027-01-01')->assertSessionHasNoErrors();
        $this->assertDatabaseCount('labores_esenciales_diarias', 4);
        $this->assertSame(2, LaborEsencialDiaria::where('labor', 'seguridad')->count());
        $director = $this->ingresar('funcionario_directivo_estab', 1);
        $this->get(self::URL)->assertOk()->assertSee('value="99000001K" selected', false)
            ->assertSee('value="seguridad" selected', false)->assertViewHas('revision', 1);
        $una = [['labor' => 'administrativas', 'rut' => '99000002K'], ['labor' => ''], ['labor' => ''], ['labor' => '']];
        $this->put(self::URL, $this->datos($una, 1))->assertRedirect(self::URL.'?fecha=2027-01-01')->assertSessionHasNoErrors();
        $this->assertDatabaseCount('labores_esenciales_diarias', 1);
        $this->assertDatabaseHas('labores_esenciales_reportes', [
            'establecimiento_id' => 1, 'fecha' => '2027-01-01', 'registrado_por' => $director->id,
            'revision' => 2, 'cantidad' => 1,
        ]);
        $this->assertDatabaseHas('labores_esenciales_diarias', [
            'reporte_id' => ReporteLaborEsencial::sole()->id, 'nombre' => 'Asistente de prueba 2', 'categoria' => 'Auxiliar',
            'labor' => 'administrativas', 'periodo_padron' => 202612,
        ]);
        $this->putJson(self::URL, $this->datos($filas, 1))->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->assertDatabaseCount('labores_esenciales_diarias', 1);
        $this->travelTo(Carbon::parse('2027-01-20'));
        $this->get(self::URL)->assertOk()->assertViewHas('revision', 2);
        $this->get(self::URL.'?fecha=2027-01-02')->assertOk()->assertViewHas('revision', 0);
        $this->putJson(self::URL, $this->datos($filas, 2, '2028-01-01'))->assertUnprocessable()->assertJsonValidationErrors('fecha');
        $this->assertDatabaseCount('labores_esenciales_diarias', 1);
    }

    public function test_solo_el_administrador_activo_puede_ampliar_o_restablecer_el_cupo(): void
    {
        $cupo = self::URL.'/cupo';
        $datos = ['establecimiento_cupo' => 1, 'cupo' => 6];
        $this->putJson($cupo, $datos)->assertUnauthorized();
        foreach (['funcionario_slep', 'coordinador_gdp', 'funcionario_estab', 'funcionario_directivo_estab'] as $rol) {
            $usuario = $this->ingresar($rol, 1);
            $this->get(self::URL)->assertOk()->assertDontSee('Gestionar cupos diarios');
            $this->putJson($cupo, $datos)->assertForbidden();
        }
        DB::table('model_has_roles')->insert(['model_id' => $usuario->id, 'model_type' => User::class, 'role_id' => 3]);
        $this->actingAs($usuario->fresh())->withSession(['active_role' => 'funcionario_directivo_estab']);
        $this->putJson($cupo, $datos)->assertForbidden();
        $this->withSession(['active_role' => 'admin']);
        $this->get(self::URL)->assertOk()->assertSee('Gestionar cupos diarios')->assertSee('0 establecimientos con 6 cupos');
        foreach ([0, 5, 7] as $invalido) {
            $this->putJson($cupo, ['cupo' => $invalido] + $datos)->assertUnprocessable()->assertJsonValidationErrors('cupo');
        }
        $this->putJson($cupo, ['establecimiento_cupo' => 999] + $datos)->assertNotFound();
        $this->assertSame(0, DB::table('establecimientos')->where('labores_seis_cupos_2027', true)->count());
        $this->from(self::URL)->put($cupo, $datos)->assertRedirect(self::URL)->assertSessionHasNoErrors();
        $this->get(self::URL)->assertOk()->assertSee('1 establecimiento con 6 cupos')
            ->assertSee('Volver a 4 cupos en Escuela de prueba 1')->assertDontSee('Volver a 4 cupos en Escuela de prueba 2');
        $this->put($cupo, ['establecimiento_cupo' => 2] + $datos)->assertSessionHasNoErrors();
        $this->put($cupo, ['cupo' => 4] + $datos)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('establecimientos', ['id' => 1, 'labores_seis_cupos_2027' => false]);
        $this->assertDatabaseHas('establecimientos', ['id' => 2, 'labores_seis_cupos_2027' => true]);
    }

    public function test_seis_personas_solo_en_el_establecimiento_elegido_y_sin_recortar_reportes_al_reducir_el_cupo(): void
    {
        config(['labores_esenciales.registro_habilitado' => true]);
        $filas = [];
        foreach (range(1, 7) as $n) {
            $this->contrato($n);
            $filas[] = ['rut' => '9900000'.$n.'K', 'labor' => 'seguridad'];
        }
        $seis = array_slice($filas, 0, 6);
        $cinco = array_slice($filas, 0, 5);
        $this->ingresar('admin');
        $this->put(self::URL.'/cupo', ['establecimiento_cupo' => 1, 'cupo' => 6])->assertSessionHasNoErrors();
        $this->ingresar('funcionario_estab', 2);
        $this->get(self::URL.'?establecimiento_id=1')->assertOk()->assertViewHas('maximo', 4);
        $this->putJson(self::URL, $this->datos($cinco) + ['cupo' => 6])->assertUnprocessable()->assertJsonValidationErrors('asignaciones');

        $this->ingresar('funcionario_estab', 1);
        $this->get(self::URL)->assertOk()->assertSee('hasta 6 asistentes')->assertSee('Asistente 6')->assertDontSee('Asistente 7');
        $this->putJson(self::URL, $this->datos($filas))->assertUnprocessable()->assertJsonValidationErrors('asignaciones');
        $this->put(self::URL, $this->datos($seis))->assertSessionHasNoErrors()->assertSessionHas('success', 'Reporte del 01/01/2027 enviado con 6 personas.');
        $this->ingresar('funcionario_directivo_estab', 1);
        $this->get(self::URL)->assertOk()->assertSee('value="99000006K" selected', false);
        $this->put(self::URL, $this->datos($cinco, 0, '2027-01-15'))->assertSessionHasNoErrors();
        $this->ingresar('admin');
        $this->get(self::URL)->assertOk()->assertSee('6 personas')->assertSee('5 personas')->assertSee('Asistente de prueba 6');
        $excel = $this->get(self::URL.'/excel?establecimiento_id=1&fecha=2027-01-01')->assertOk();
        Storage::disk('local')->put('seis.xlsx', $excel->streamedContent());
        $libro = IOFactory::load(Storage::disk('local')->path('seis.xlsx'));
        try {
            $this->assertSame(9, $libro->getSheetByName('Labores esenciales')->getHighestDataRow());
            $this->assertSame(6, $libro->getSheetByName('Resumen diario')->getCell('F4')->getValue());
        } finally {
            $libro->disconnectWorksheets();
        }
        $this->put(self::URL.'/cupo', ['establecimiento_cupo' => 1, 'cupo' => 4])->assertSessionHasNoErrors();
        $this->ingresar('funcionario_estab', 1);
        $this->putJson(self::URL, $this->datos($seis, 1))->assertUnprocessable()->assertJsonValidationErrors('asignaciones');
        $this->assertDatabaseCount('labores_esenciales_diarias', 11);
        $this->get(self::URL)->assertOk()->assertSee('hasta 4 asistentes')->assertSee('El reporte conserva las 6 personas')
            ->assertSee('value="99000006K" selected', false)->assertViewHas('revision', 1);
        $this->get(self::URL.'?fecha=2027-01-02')->assertOk()->assertDontSee('Asistente 5');
        $reducida = array_slice($seis, 2);
        $this->put(self::URL, $this->datos([['labor' => ''], ['labor' => ''], ...$reducida], 1))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('labores_esenciales_reportes', ['fecha' => '2027-01-01', 'cantidad' => 4, 'revision' => 2]);
        $this->assertDatabaseHas('labores_esenciales_reportes', ['fecha' => '2027-01-15', 'cantidad' => 5, 'revision' => 1]);
    }

    public function test_rechaza_filas_incompletas_repetidas_adulteradas_y_mas_de_cuatro(): void
    {
        config(['labores_esenciales.registro_habilitado' => true]);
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
        $this->assertDatabaseCount('labores_esenciales_reportes', 0);
        $this->from(self::URL)->put(self::URL, $this->datos([['labor' => 'seguridad']]))->assertSessionHasErrors('asignaciones.0.rut');
        $this->get(self::URL)->assertOk()->assertSee('Elige un asistente para esta labor.')->assertSee('value="seguridad" selected', false);
    }

    public function test_revalida_el_padron_al_guardar_y_conserva_lo_informado_si_cambia(): void
    {
        config(['labores_esenciales.registro_habilitado' => true]);
        $this->ingresar('funcionario_estab', 1);
        $this->contrato(1);
        $this->contrato(2);
        $fila = ['rut' => '99000001K', 'labor' => 'mantencion'];
        $this->put(self::URL, $this->datos([$fila]))->assertSessionHasNoErrors();
        $this->contrato(2, ['anio' => 2027, 'mes' => 1]);
        $this->putJson(self::URL, $this->datos([['rut' => '99000002K', 'labor' => 'seguridad'], $fila], 1))
            ->assertUnprocessable()->assertJsonValidationErrors('asignaciones.1.rut');
        $this->get(self::URL)->assertOk()->assertSee('La persona registrada ya no está habilitada');
        $this->assertSame('99000001K', LaborEsencialDiaria::sole()->rut);
        $this->ingresar('funcionario_slep');
        $this->get(self::URL)->assertOk()->assertSee('Asistente de prueba 1')->assertDontSee('Asistente de prueba 2');
    }

    public function test_carga_completa_aplicada_revalida_la_nomina_bajo_el_control_del_padron(): void
    {
        config(['labores_esenciales.registro_habilitado' => true]);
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
        $this->assertSame(1, ReporteLaborEsencial::sole()->revision);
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
        config(['labores_esenciales.registro_habilitado' => true]);
        config(['app.display_timezone' => config('app.timezone')]);
        $autor = $this->ingresar('funcionario_estab', 3);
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
        DB::table('labores_esenciales')->where('nombre', 'Asistente 3-1')->update([
            'registrado_por' => $autor->id, 'created_at' => now(), 'updated_at' => now()->addHour(), 'revision' => 2,
        ]);
        $this->get(self::URL)->assertOk()->assertSee('Nómina anterior sin fecha')->assertSee('Asistente 3-1')
            ->assertDontSee('Asistente 4-1')->assertSee('0 de 15 días enviados')->assertViewHas('revision', 0);
        $this->put(self::URL, $this->datos([]) + ['sin_personal' => 1])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('labores_esenciales', 28);
        $this->ingresar('coordinador_gdp');
        $this->travelTo(Carbon::parse('2027-07-01'));
        $this->get(self::URL)->assertOk()->assertSee('Vacaciones Verano 2027')->assertSee('1 registro')
            ->assertSee('Enviado sin personal')->assertDontSee('Asistente 3-1');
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
            $this->assertSame(['Cuenta de prueba', '17/12/2026 12:00:00', '17/12/2026 13:00:00'], $hoja->rangeToArray('I4:K4')[0]);
            $this->assertSame([null, null, null], $hoja->rangeToArray('I31:K31')[0]);
        } finally {
            $libro->disconnectWorksheets();
        }
    }

    public function test_reportes_sin_personal_se_exportan_completos_aunque_ocupen_varias_paginas(): void
    {
        $this->ingresar('admin');
        foreach ([1, 2] as $ee) {
            foreach (array_keys(ReporteLaborEsencial::dias()) as $fecha) {
                DB::table('labores_esenciales_reportes')->insert([
                    'establecimiento_id' => $ee, 'fecha' => $fecha, 'cantidad' => 0, 'revision' => 1,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        $this->get(self::URL.'?page=2')->assertOk()->assertSee('30 registros')->assertSee('15/01/2027');
        $respuesta = $this->get(self::URL.'/excel')->assertOk()->assertDownload('labores_esenciales_vacaciones_verano_2027.xlsx');
        Storage::disk('local')->put('ceros.xlsx', $respuesta->streamedContent());
        $libro = IOFactory::load(Storage::disk('local')->path('ceros.xlsx'));
        try {
            $hoja = $libro->getActiveSheet();
            $this->assertSame('Resumen diario', $hoja->getTitle());
            $this->assertSame(33, $hoja->getHighestDataRow());
            $this->assertSame(0, $hoja->getCell('F4')->getValue());
            $this->assertSame(0, $hoja->getCell('F33')->getValue());
            $this->assertSame(3, $libro->getSheetByName('Labores esenciales')->getHighestDataRow());
        } finally {
            $libro->disconnectWorksheets();
        }
    }

    public function test_consulta_central_y_excel_comparten_filtros_y_protegen_los_textos(): void
    {
        config(['labores_esenciales.registro_habilitado' => true]);
        $this->ingresar('funcionario_estab', 1);
        $this->contrato(1, ['nombre' => '=1+1', 'escalafon' => 'PROFESIONAL']);
        $this->contrato(2);
        $this->put(self::URL, $this->datos([
            ['rut' => '99000001K', 'labor' => 'matricula'], ['rut' => '99000002K', 'labor' => 'seguridad'],
        ]))->assertSessionHasNoErrors();
        $this->ingresar('funcionario_estab', 2);
        $this->contrato(3, ['establecimiento_id' => 2, 'rbd' => 99992]);
        $this->put(self::URL, $this->datos([['rut' => '99000003K', 'labor' => 'matricula']]))->assertSessionHasNoErrors();
        $filtros = ['fecha' => '2027-01-01', 'comuna' => 'Norte', 'establecimiento_id' => 1, 'labor' => 'matricula'];
        $excel = route('labores-esenciales.excel', $filtros);
        foreach (LaboresEsencialesService::ROLES_CENTRALES as $rol) {
            $this->ingresar($rol);
            $this->put(self::URL)->assertForbidden();
            $this->get(self::URL)->assertOk()->assertSee('2 registros');
            $this->get(self::URL.'?comuna=Sur')->assertOk()->assertSee('1 registro')->assertSee('Asistente de prueba 3')->assertDontSee('=1+1');
            $this->get(self::URL.'?establecimiento_id=1')->assertOk()->assertSee('1 registro')->assertSee('2 personas')->assertDontSee('Asistente de prueba 3');
            $this->get(self::URL.'?labor=matricula')->assertOk()->assertSee('2 registros')->assertDontSee('Asistente de prueba 2');
            $this->get(self::URL.'?comuna=Sur&establecimiento_id=1')->assertOk()->assertSee('No hay registros para esta selección');
            $this->get(self::URL.'?'.http_build_query($filtros))->assertOk()->assertSee('=1+1')->assertSee('Profesional')->assertSee(e($excel), false);
            $respuesta = $this->get($excel)->assertOk()->assertDownload('labores_esenciales_2027-01-01.xlsx');
        }
        $this->assertStringContainsString('no-store', $respuesta->headers->get('Cache-Control'));
        Storage::disk('local')->put('nomina.xlsx', $respuesta->streamedContent());
        $libro = IOFactory::load(Storage::disk('local')->path('nomina.xlsx'));
        try {
            $hoja = $libro->getActiveSheet();
            $this->assertSame(4, $hoja->getHighestDataRow());
            $this->assertSame('A3:L4', $hoja->getAutoFilter()->getRange());
            $this->assertSame('01/01/2027', $hoja->getCell('I4')->getFormattedValue());
            $resumen = $libro->getSheetByName('Resumen diario');
            $this->assertSame(4, $resumen->getHighestDataRow());
            $this->assertSame([2, 1], $resumen->rangeToArray('F4:G4', formatData: false)[0]);
            $this->assertSame(DataType::TYPE_STRING, $hoja->getCell('E4')->getDataType());
            $this->assertSame(['Norte', '99991', 'Escuela de prueba 1', '99.000.001-K', '=1+1', 'Profesional',
                'Labores de apoyo a matrícula escolar', '12/2026'], $hoja->rangeToArray('A4:H4')[0]);
        } finally {
            $libro->disconnectWorksheets();
        }
    }
}
