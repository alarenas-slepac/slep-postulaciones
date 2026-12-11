<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\DotacionAsignacionController;
use App\Http\Controllers\Admin\DotacionSobredotacionJustificacionController;
use App\Models\Curso;
use App\Models\DotacionDocenteAsignacion;
use App\Models\DotacionFuncionEstablecimiento;
use App\Models\DotacionProceso2027Configuracion;
use App\Models\DotacionSobredotacionJustificacion;
use App\Models\Establecimiento;
use App\Models\EstablecimientoCurso;
use App\Models\PlanEstudio;
use App\Support\DocenteHorasNoLectivasCalculator;
use App\Support\DotacionAsignacionCalculator;
use App\Support\DotacionAsignacionElegibilidad2027;
use App\Support\DotacionCursoCombinadoCalculator;
use App\Support\DotacionDocentesSubsector;
use App\Support\DotacionEstablecimientoCalculator;
use App\Support\DotacionFuncionesNormativas2027;
use App\Support\DotacionPlanTitularPrimero;
use App\Support\DotacionProceso2027Calculator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Tests\Support\IsolatedSecurityTestCase;

class DotacionLibreDisposicionParvulariaTest extends IsolatedSecurityTestCase
{
    private Establecimiento $ee;
    private EstablecimientoCurso $course;

    protected function setUp(): void
    {
        // Aislamiento previo al bootstrap, SQLite :memory: y discos simulados.
        parent::setUp();
        $this->resetCalculators();
        foreach ([
            '2026_01_23_000001_create_establecimientos_table.php',
            '2026_01_29_000001_create_reemplazos_personal_table.php',
            '2026_05_18_130000_create_cursos_table.php',
            '2026_05_18_140000_create_planes_estudio_tables.php',
            '2026_05_18_160000_create_planes_estudio_bloques_table.php',
            '2026_05_18_190000_create_establecimiento_cursos_table.php',
            '2026_05_25_160000_create_establecimiento_curso_pie_table.php',
            '2026_05_25_183000_create_docente_horas_proporciones_table.php',
            '2026_05_26_190000_create_dotacion_funciones_tables.php',
            '2026_05_28_210000_create_dotacion_docente_asignaciones_table.php',
            '2026_07_23_160000_create_dotacion_cursos_combinados_tables.php',
            '2026_09_22_180000_create_dotacion_proceso_2027_configuraciones_table.php',
            '2026_09_29_130000_create_dotacion_docente_subsectores_table.php',
        ] as $file) {
            (require database_path('migrations/'.$file))->up();
        }
        Schema::table('dotacion_docente_asignaciones', function (Blueprint $t): void {
            $t->string('estamento_cobertura')->default('docente');
        });
        Schema::table('establecimiento_curso_pie', function (Blueprint $t): void {
            $t->unsignedInteger('prof_educ_dif_minutos')->nullable();
        });
        Schema::table('dotacion_proceso_2027_configuraciones', function (Blueprint $t): void {
            $t->json('funciones_normativas')->nullable();
        });
        Schema::create('declaracion_sostenedores', function (Blueprint $t): void {
            $t->id(); $t->string('rbd'); $t->string('rut'); $t->integer('horas_contratadas');
            foreach (['nombres', 'apellido_paterno', 'apellido_materno', 'nombre_titulo', 'nombre_funcion', 'estamento'] as $field) {
                $t->string($field)->nullable();
            }
        });
        $this->ee = Establecimiento::create([
            'rbd' => 99999, 'cod_estab' => 'SYNTHETIC', 'nombre_establecimiento' => 'Establecimiento sintético',
        ]);
        $this->course = $this->createCourse('NT1');
        $this->personal('99000001-K', 'Educadora sintética', 'PLANTA', 'Pedagogía en Educación de Párvulos');
        $this->personal('99000002-K', 'Especialista sintético B', 'CONTRATA', 'Pedagogía en Educación Física');
        $this->personal('99000003-K', 'Especialista sintético A', 'CONTRATA', 'Pedagogía en Música');
        DotacionProceso2027Configuracion::create([
            'establecimiento_id' => $this->ee->id, 'anio' => 2027, 'decision_combinacion' => 'sin_combinacion',
            'max_horas_bloque_1' => 500, 'max_horas_bloque_2' => 500, 'max_horas_bloque_3' => 500,
        ]);
        $this->configureStages();
        $this->associate('99000002K');
        $this->actingAs($this->testUser(1, 3));
        $this->withSession(['active_role' => 'admin']);
    }

    protected function tearDown(): void
    {
        $this->resetCalculators();
        parent::tearDown();
    }

    public function test_especialista_asociado_puede_asignarse_sin_prelar_ni_justificar(): void
    {
        $process = DotacionProceso2027Calculator::resumen($this->ee, 2027);
        $this->assertTrue($process['asignacion_habilitada']);
        $this->assertGreaterThanOrEqual(1, collect($process['docentes'])->firstWhere('rut_normalizado', '99000001K')['horas_titulares_disponibles']);
        $this->assertTrue(DB::table('dotacion_docente_subsectores')->where('docente_rut_normalizado', '99000002K')->exists());

        $response = $this->store();
        $assignment = DotacionDocenteAsignacion::sole();

        $this->assertNotNull($response->getSession()->get('success'));
        $this->assertSame('99000002K', $assignment->docente_rut_normalizado);
        $this->assertSame('General', $assignment->subvencion);
        $this->assertNull($assignment->excepcion_prelacion);
        $this->assertEquals(2, $assignment->horas_plan_pedagogicas);
        $this->assertGreaterThan(0, $assignment->horas_contrato);
        $this->assertStringContainsString('65/35', $assignment->proporcion_aplicada);
        $after = DotacionProceso2027Calculator::resumen($this->ee, 2027);
        $this->assertGreaterThan(0, $after['bloques']['bloque_1']['asignadas']);
        $this->assertEquals(0, $after['bloques']['bloque_2']['asignadas']);
    }

    public function test_religion_permite_contrata_asociada_sin_prelar_al_crear_y_reasignar(): void
    {
        $need = $this->basicSubject('Religión Católica');
        $this->store([], $need);
        $saved = DotacionDocenteAsignacion::sole();
        $this->assertSame('99000002K', $saved->docente_rut_normalizado);
        $this->assertNull($saved->excepcion_prelacion);
        app(DotacionAsignacionController::class)->update($this->request([
            'docente_rut' => '99000003-K', 'estamento_cobertura' => 'docente', 'horas_plan_pedagogicas' => 2,
        ]), $this->ee, $saved);
        $this->assertSame('99000003K', $saved->fresh()->docente_rut_normalizado);
    }

    public function test_nombre_religion_en_formulario_no_exime_otra_asignatura(): void
    {
        $need = $this->basicSubject('Matemática');
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Esta asignatura aún tiene docentes');
        $this->store(['asignatura_nombre' => 'Religión'], $need);
    }

    public function test_pie_colaborativo_permite_elegir_sin_prelar_al_crear_y_editar(): void
    {
        $this->differentialNeed();
        $need = collect(data_get(DotacionEstablecimientoCalculator::build($this->ee, 2027), 'asignacion.necesidades.pie_colaborativo'))->sole();
        app(DotacionAsignacionController::class)->store($this->request([
            'anio' => 2027, 'docente_rut' => '99000002-K', 'estamento_cobertura' => 'docente',
            'tipo_asignacion' => 'pie_colaborativo', 'subtipo_asignacion' => $need['subtipo_asignacion'],
            'necesidad_key' => $need['key'], 'establecimiento_curso_id' => $need['establecimiento_curso_id'], 'horas_contrato' => 3,
        ]), $this->ee);
        $saved = DotacionDocenteAsignacion::sole();
        $this->assertSame('99000002K', $saved->docente_rut_normalizado);
        $this->assertNull($saved->excepcion_prelacion);
        app(DotacionAsignacionController::class)->update($this->request([
            'docente_rut' => '99000003-K', 'estamento_cobertura' => 'docente', 'horas_contrato' => 3,
        ]), $this->ee, $saved);
        $this->assertSame('99000003K', $saved->fresh()->docente_rut_normalizado);
    }

    public function test_reserva_titular_agotada_no_bloquea_otro_titular_por_saldo_contrata(): void
    {
        $need = $this->basicSubject('Matemática');
        $this->mixedContract();
        $this->protectedSituation('horas_gremiales');
        DB::table('reemplazos_personal')->where('rut', '99000003-K')->update(['tipocontrato' => 'PLANTA']);
        try {
            $this->store(['docente_rut' => '99000003-K'], $need);
            $this->fail('Antes de reservar, el docente protegido con saldo titular debe tener prioridad.');
        } catch (ValidationException $error) { $this->assertStringContainsString('prioridad superior', $error->getMessage()); }
        app(DotacionAsignacionController::class)->storeReserva($this->request([
            'anio' => 2027, 'docente_rut' => '99000002-K', 'horas_contrato' => 8,
        ]), $this->ee);
        $protected = collect(DotacionProceso2027Calculator::resumen($this->ee, 2027)['docentes'])->firstWhere('rut_normalizado', '99000002K');
        $this->assertEquals(0, $protected['horas_titulares_disponibles']);
        $this->assertEquals(36, $protected['horas_contrata_disponibles']);
        $xpath = $this->assignmentXpath();
        $form = $xpath->query('//form[input[@name="necesidad_key" and @value="'.$need['key'].'"]]')->item(0);
        $visibleRuts = [];
        foreach ($this->catalogOptions($xpath, $form) as $option) { $visibleRuts[] = $option->getAttribute('value'); }
        $this->assertNotContains('99000002-K', $visibleRuts);
        $this->assertContains('99000003-K', $visibleRuts);
        $this->store(['docente_rut' => '99000003-K'], $need);
        $this->assertSame('99000003K', DotacionDocenteAsignacion::where('tipo_asignacion', 'plan_estudio')->sole()->docente_rut_normalizado);
        $this->assertEquals(8, DotacionDocenteAsignacion::where('tipo_asignacion', 'reserva_no_normativa')->sole()->horas_contrato);
    }

    public static function protectedReasons(): array
    {
        return [['fuero_maternal'], ['horas_gremiales'], ['horas_lactancia', true]];
    }

    public function test_reserva_titular_parvularia_sin_margen_descuenta_cupo_global_y_se_libera(): void
    {
        $initial = $this->reserveParvulariaLimits(5);
        $this->assertEquals(0, $initial['bloques']['bloque_2']['saldo_maximo']);
        $this->reserveEducadora(3);
        $reserva = DotacionDocenteAsignacion::sole();
        $this->assertSame('titular', $reserva->subtipo_asignacion);
        $after = DotacionProceso2027Calculator::resumen($this->ee, 2027);
        $this->assertEquals(2, $after['capacidad_reserva_no_normativa']);
        $this->assertEquals(3, $after['bloques']['bloque_2']['reservadas_no_normativas']);
        $this->assertEquals(3, $after['bloques']['bloque_2']['titulares_otras_funciones_global']);
        $this->assertEquals(41, collect($after['docentes'])->firstWhere('rut_normalizado', '99000001K')['horas_titulares_disponibles']);
        $this->assertEquals($initial['bloques']['bloque_2']['pendientes'], $after['bloques']['bloque_2']['pendientes']);
        app(DotacionAsignacionController::class)->destroy($this->request([]), $this->ee, $reserva);
        $released = DotacionProceso2027Calculator::resumen($this->ee, 2027);
        $this->assertEquals(5, $released['capacidad_reserva_no_normativa']);
        $this->assertEquals(44, collect($released['docentes'])->firstWhere('rut_normalizado', '99000001K')['horas_titulares_disponibles']);
    }

    public function test_reservas_parvularia_acumuladas_no_superan_cupo_global(): void
    {
        $this->reserveParvulariaLimits(5);
        $this->reserveEducadora(3);
        try {
            $this->reserveEducadora(3);
            $this->fail('El segundo traspaso debe respetar las dos horas restantes.');
        } catch (ValidationException $error) { $this->assertArrayHasKey('horas_contrato', $error->errors()); }
        $this->reserveEducadora(2);
        $this->assertEquals(5, DotacionDocenteAsignacion::sum('horas_contrato'));
        $this->assertEquals(0, DotacionProceso2027Calculator::resumen($this->ee, 2027)['capacidad_reserva_no_normativa']);
        try {
            $this->reserveEducadora(1);
            $this->fail('Sin cupo global no se puede seguir reservando.');
        } catch (ValidationException $error) { $this->assertArrayHasKey('docente_rut', $error->errors()); }
    }

    public function test_reserva_parvularia_conserva_limite_individual_y_etapas_previas(): void
    {
        $this->reserveParvulariaLimits(50);
        try {
            $this->reserveEducadora(45);
            $this->fail('No puede reservar más que las 44 horas de la educadora.');
        } catch (ValidationException $error) { $this->assertArrayHasKey('horas_contrato', $error->errors()); }
        DotacionProceso2027Configuracion::first()->update(['decision_combinacion' => null]);
        try {
            $this->reserveEducadora(1);
            $this->fail('La excepción no permite omitir las etapas del proceso.');
        } catch (ValidationException $error) { $this->assertArrayHasKey('anio', $error->errors()); }
        $this->assertSame(0, DotacionDocenteAsignacion::count());
    }

    public function test_reserva_contrata_parvularia_protegida_conserva_margen_de_bloque(): void
    {
        DB::table('declaracion_sostenedores')->where('rut', '99000002-K')->update(['nombre_titulo' => 'Pedagogía en Educación de Párvulos']);
        $this->protectedSituation('fuero_maternal');
        $this->reserveParvulariaLimits(5);
        try {
            app(DotacionAsignacionController::class)->storeReserva($this->request([
                'anio' => 2027, 'docente_rut' => '99000002-K', 'horas_contrato' => 1,
            ]), $this->ee);
            $this->fail('La contrata protegida no tiene la excepción de margen del saldo titular.');
        } catch (ValidationException $error) { $this->assertArrayHasKey('docente_rut', $error->errors()); }
        $settings = DotacionProceso2027Configuracion::first();
        $settings->update(['max_horas_bloque_2' => $settings->max_horas_bloque_2 + 2]);
        app(DotacionAsignacionController::class)->storeReserva($this->request([
            'anio' => 2027, 'docente_rut' => '99000002-K', 'horas_contrato' => 2,
        ]), $this->ee);
        $after = DotacionProceso2027Calculator::resumen($this->ee, 2027);
        $this->assertEquals(0, $after['bloques']['bloque_2']['titulares_otras_funciones_global']);
        $this->assertEquals(0, $after['bloques']['bloque_2']['saldo_maximo']);
        $this->assertEquals(5, $after['capacidad_reserva_no_normativa']);
        $this->assertSame('contrata', DotacionDocenteAsignacion::sole()->subtipo_asignacion);
    }

    public function test_reserva_parvularia_no_bloquea_asignacion_curricular_con_saldo_individual(): void
    {
        $this->reserveParvulariaLimits(5);
        $this->reserveEducadora(5);
        $this->store(['docente_rut' => '99000001-K', 'horas_plan_pedagogicas' => 2], $this->need(false));
        $this->assertEquals(2, DotacionDocenteAsignacion::where('tipo_asignacion', 'plan_estudio')->sole()->horas_plan_pedagogicas);
        $this->assertEquals(0, DotacionProceso2027Calculator::resumen($this->ee, 2027)['capacidad_reserva_no_normativa']);
    }

    #[DataProvider('parvulariaReservationLinkHours')]
    public function test_vincula_reserva_parvularia_sin_margen_sin_duplicar_y_permite_editar(float $hours): void
    {
        $this->coverPlan();
        $need = $this->declaredFunction('otras_funciones_docentes');
        $this->reserveParvulariaLimits(5);
        $this->reserveEducadora(4);
        $reserva = DotacionDocenteAsignacion::where('tipo_asignacion', 'reserva_no_normativa')->sole();
        app(DotacionAsignacionController::class)->vincularReserva($this->request([
            'necesidad_key' => $need['key'], 'horas_contrato' => $hours,
        ]), $this->ee, $reserva);
        $after = DotacionProceso2027Calculator::resumen($this->ee, 2027);
        $this->assertEquals(1, $after['capacidad_reserva_no_normativa']);
        $this->assertEquals(4, $after['bloques']['bloque_2']['titulares_otras_funciones_global']);
        $this->assertEquals(4 - $hours, $after['bloques']['bloque_2']['reservadas_no_normativas']);
        $saved = DotacionDocenteAsignacion::where('dotacion_funcion_id', $need['dotacion_funcion_id'])->sole();
        app(DotacionAsignacionController::class)->update($this->request([
            'docente_rut' => '99000001-K', 'horas_contrato' => $hours,
        ]), $this->ee, $saved);
        $this->assertEquals(1, DotacionProceso2027Calculator::resumen($this->ee, 2027)['capacidad_reserva_no_normativa']);
    }

    public static function parvulariaReservationLinkHours(): array
    {
        return ['completa' => [4], 'parcial' => [2]];
    }

    public function test_edicion_de_funcion_vinculada_conserva_titularidad_en_educadora_mixta(): void
    {
        $this->mixedContract('99000001-K');
        $this->coverPlan();
        $need = $this->declaredFunction('otras_funciones_docentes');
        $this->reserveParvulariaLimits(5);
        $this->reserveEducadora(4);
        $reserva = DotacionDocenteAsignacion::where('tipo_asignacion', 'reserva_no_normativa')->sole();
        app(DotacionAsignacionController::class)->vincularReserva($this->request([
            'necesidad_key' => $need['key'], 'horas_contrato' => 4,
        ]), $this->ee, $reserva);
        app(DotacionAsignacionController::class)->store($this->request([
            'anio' => 2027, 'docente_rut' => '99000001-K', 'estamento_cobertura' => 'docente',
            'tipo_asignacion' => 'acompanamiento_parvularia', 'necesidad_key' => $this->need()['key'],
            'horas_plan_pedagogicas' => 6,
        ]), $this->ee);
        $before = DotacionProceso2027Calculator::resumen($this->ee, 2027);
        $this->assertEquals(0, collect($before['docentes'])->firstWhere('rut_normalizado', '99000001K')['horas_titulares_disponibles']);
        $this->assertEquals(4, $before['bloques']['bloque_2']['titulares_otras_funciones_por_asignacion'][$reserva->id]);
        app(DotacionAsignacionController::class)->update($this->request([
            'docente_rut' => '99000001-K', 'horas_contrato' => 4,
        ]), $this->ee, $reserva->fresh());
        $after = DotacionProceso2027Calculator::resumen($this->ee, 2027);
        $this->assertEquals($before['capacidad_reserva_no_normativa'], $after['capacidad_reserva_no_normativa']);
        $this->assertEquals(4, $after['bloques']['bloque_2']['titulares_otras_funciones_global']);
    }

    public function test_otras_funciones_de_otro_bloque_no_reutilizan_cupo_reservado_por_parvularia(): void
    {
        $this->coverPlan();
        $need = $this->declaredFunction('otras_funciones_docentes');
        $this->reserveParvulariaLimits(5);
        $this->reserveEducadora(5);
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('saldo no normativo disponible');
        app(DotacionAsignacionController::class)->store($this->request([
            'anio' => 2027, 'docente_rut' => '99000003-K', 'estamento_cobertura' => 'docente',
            'tipo_asignacion' => $need['tipo_asignacion'], 'subtipo_asignacion' => $need['subtipo_asignacion'],
            'necesidad_key' => $need['key'], 'dotacion_funcion_id' => $need['dotacion_funcion_id'], 'horas_contrato' => 1,
        ]), $this->ee);
    }

    private function reserveParvulariaLimits(float $capacity): array
    {
        $initial = DotacionProceso2027Calculator::resumen($this->ee, 2027);
        $limits = [];
        foreach ($initial['bloques'] as $key => $block) {
            $limits['max_horas_'.$key] = $block['contrato_comprometido'] + ($key === 'bloque_1' ? $capacity : 0);
        }
        DotacionProceso2027Configuracion::first()->update($limits);
        $process = DotacionProceso2027Calculator::resumen($this->ee, 2027);
        $this->assertTrue($process['asignacion_habilitada']);
        $this->assertEquals($capacity, $process['capacidad_reserva_no_normativa']);
        return $process;
    }

    private function reserveEducadora(float $hours): void
    {
        app(DotacionAsignacionController::class)->storeReserva($this->request([
            'anio' => 2027, 'docente_rut' => '99000001-K', 'horas_contrato' => $hours,
        ]), $this->ee);
    }

    #[DataProvider('protectedReasons')]
    public function test_reserva_contrata_con_situacion_registrada_y_limite_de_saldo(string $motivo, bool $fuero = false): void
    {
        $this->protectedSituation($motivo, $fuero);
        app(DotacionAsignacionController::class)->storeReserva($this->request([
            'anio' => 2027, 'docente_rut' => '99000002-K', 'horas_contrato' => 4,
        ]), $this->ee);
        $saved = DotacionDocenteAsignacion::sole();
        $this->assertSame('contrata', $saved->subtipo_asignacion);
        $this->assertEquals(4, $saved->horas_contrato);
        $this->expectException(ValidationException::class);
        app(DotacionAsignacionController::class)->storeReserva($this->request([
            'anio' => 2027, 'docente_rut' => '99000002-K', 'horas_contrato' => 41,
        ]), $this->ee);
    }

    public function test_reserva_no_puede_simular_fuero_en_el_formulario(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('La contrata sólo se permite');
        app(DotacionAsignacionController::class)->storeReserva($this->request([
            'anio' => 2027, 'docente_rut' => '99000002-K', 'horas_contrato' => 4,
            'motivo' => 'fuero_maternal', 'posee_fuero_maternal' => true,
        ]), $this->ee);
    }

    public function test_reserva_mixta_consume_primero_titulares_del_docente_y_luego_contrata_protegida(): void
    {
        $this->mixedContract();
        $this->protectedSituation('fuero_maternal');
        foreach ([8, 4] as $horas) {
            app(DotacionAsignacionController::class)->storeReserva($this->request([
                'anio' => 2027, 'docente_rut' => '99000002-K', 'horas_contrato' => $horas,
            ]), $this->ee);
        }
        $this->assertSame(['titular', 'contrata'], DotacionDocenteAsignacion::orderBy('id')->pluck('subtipo_asignacion')->all());
        $docente = collect(DotacionProceso2027Calculator::resumen($this->ee, 2027)['docentes'])->firstWhere('rut_normalizado', '99000002K');
        $this->assertEquals(32, $docente['horas_disponibles']);
        $this->assertEquals(32, $docente['horas_contrata_disponibles']);
    }

    public function test_selector_religion_y_pie_colaborativo_muestran_seleccion_sin_prelacion(): void
    {
        $religion = $this->basicSubject('Religión');
        $this->differentialNeed();
        $pie = collect(data_get(DotacionEstablecimientoCalculator::build($this->ee, 2027), 'asignacion.necesidades.pie_colaborativo'))->sole();
        $xpath = $this->assignmentXpath();
        foreach ([$religion, $pie] as $need) {
            $form = $xpath->query('//form[input[@name="necesidad_key" and @value="'.$need['key'].'"]]')->item(0);
            $this->assertNotNull($form);
            $this->assertStringContainsString('sin prelación', $form->textContent);
            $this->assertSame(0, $xpath->query('.//input[@name="excepcion_prelacion"]', $form)->length);
            $ruts = [];
            foreach ($this->catalogOptions($xpath, $form) as $option) { $ruts[] = $option->getAttribute('value'); }
            $this->assertContains('99000001-K', $ruts);
            $this->assertContains('99000002-K', $ruts);
        }
        $form = $xpath->query('//form[input[@name="necesidad_key" and @value="'.$religion['key'].'"]]')->item(0);
        $this->assertSame('', $xpath->query('.//select[@name="docente_rut"]', $form)->item(0)->getAttribute('data-fase-plan'));
    }

    public function test_religion_conserva_asociacion_y_saldo_contractual(): void
    {
        $need = $this->basicSubject('Religión');
        DB::table('reemplazos_personal')->where('rut', '99000002-K')->update(['jornada' => 1, 'jornada_basica' => 1]);
        try {
            $this->store([], $need);
            $this->fail('Religión debe conservar el saldo contractual.');
        } catch (ValidationException $error) { $this->assertStringContainsString('dispone de 1 hora(s)', $error->getMessage()); }
        DB::table('dotacion_docente_subsectores')->where('asignatura_key', DotacionDocentesSubsector::keyParaNecesidad($need))->where('docente_rut_normalizado', '99000002K')->delete();
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('El docente no está asociado');
        $this->store([], $need);
    }

    public function test_pie_colaborativo_sin_prelacion_conserva_restriccion_de_coordinador_pie(): void
    {
        $this->differentialNeed();
        $need = collect(data_get(DotacionEstablecimientoCalculator::build($this->ee, 2027), 'asignacion.necesidades.pie_colaborativo'))->sole();
        DB::table('declaracion_sostenedores')->where('rut', '99000002-K')->update(['nombre_funcion' => 'COORDINADOR PIE']);
        $response = app(DotacionAsignacionController::class)->store($this->request([
            'anio' => 2027, 'docente_rut' => '99000002-K', 'estamento_cobertura' => 'docente',
            'tipo_asignacion' => 'pie_colaborativo', 'necesidad_key' => $need['key'],
            'establecimiento_curso_id' => $need['establecimiento_curso_id'], 'horas_contrato' => 3,
        ]), $this->ee);
        $this->assertTrue($response->getSession()->get('errors')->has('docente_rut'));
        $this->assertSame(0, DotacionDocenteAsignacion::count());
    }

    private function assignmentXpath(): \DOMXPath
    {
        $data = DotacionEstablecimientoCalculator::build($this->ee, 2027);
        $this->app['view']->share('errors', new ViewErrorBag);
        $html = view('admin.dotacion-establecimiento.partials._asignacion', [
            'establecimiento' => $this->ee, 'anio' => 2027, 'docentes' => $data['docentes'],
            'asignacion' => $data['asignacion'], 'proceso2027' => DotacionProceso2027Calculator::resumen($this->ee, 2027, $data),
        ])->render();
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        return new \DOMXPath($dom);
    }

    private function basicSubject(string $nombre): array
    {
        $course = $this->createCourse('1B');
        DB::table('planes_estudio_asignaturas')->where('plan_estudio_id', $course->plan_estudio_id)
            ->where('tipo_bloque', 'plan_comun_formacion_general')->update(['asignatura' => $nombre]);
        $this->configureStages();
        $need = collect(data_get(DotacionEstablecimientoCalculator::build($this->ee, 2027), 'asignacion.necesidades.plan_estudio'))->firstWhere('titulo', $nombre);
        foreach (['99000002K', '99000003K'] as $rut) {
            DB::table('dotacion_docente_subsectores')->insert([
                'establecimiento_id' => $this->ee->id, 'anio' => 2027,
                'asignatura_key' => DotacionDocentesSubsector::keyParaNecesidad($need), 'nivel' => 'basica',
                'asignatura_nombre' => $nombre, 'docente_rut_normalizado' => $rut,
            ]);
        }
        return $need;
    }

    private function mixedContract(string $rut = '99000002-K'): void
    {
        $original = (array) DB::table('reemplazos_personal')->where('rut', $rut)->sole();
        DB::table('reemplazos_personal')->where('id', $original['id'])->update(['tipocontrato' => 'PLANTA', 'jornada' => 8, 'jornada_basica' => 8]);
        unset($original['id']);
        $original['jornada'] = $original['jornada_basica'] = 36;
        $original['tipocontrato'] = 'CONTRATA';
        $original['row_hash'] = 'synthetic-mixed-contract';
        DB::table('reemplazos_personal')->insert($original);
    }

    private function protectedSituation(string $motivo, bool $fuero = false): void
    {
        Schema::create('dotacion_docente_exclusiones', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('establecimiento_id'); $t->integer('anio');
            $t->string('docente_rut'); $t->string('docente_rut_normalizado'); $t->string('docente_nombre');
            $t->string('motivo'); $t->decimal('horas', 8, 2)->default(0); $t->boolean('posee_fuero_maternal')->default(false);
            $t->timestamps();
        });
        DB::table('dotacion_docente_exclusiones')->insert([
            'establecimiento_id' => $this->ee->id, 'anio' => 2027, 'docente_rut' => '99000002-K',
            'docente_rut_normalizado' => '99000002K', 'docente_nombre' => 'Especialista sintético B',
            'motivo' => $motivo, 'posee_fuero_maternal' => $fuero, 'horas' => 0,
        ]);
        $this->resetCalculators();
    }

    public function test_reasignacion_admite_otro_especialista_asociado(): void
    {
        $this->store();
        $this->associate('99000003K');
        $assignment = DotacionDocenteAsignacion::sole();
        app(DotacionAsignacionController::class)->update($this->request([
            'docente_rut' => '99000003-K', 'estamento_cobertura' => 'docente', 'horas_plan_pedagogicas' => 2,
        ]), $this->ee, $assignment);
        $this->assertSame('99000003K', $assignment->fresh()->docente_rut_normalizado);
        $this->assertNull($assignment->fresh()->excepcion_prelacion);
        $this->assertEquals(0, DotacionEstablecimientoCalculator::docentes($this->ee, 2027)->firstWhere('rut_normalizado', '99000002K')['horas_asignadas_total']);
    }

    public function test_libre_disposicion_admite_profesor_de_ingles_tercero_en_el_orden(): void
    {
        $this->personal('99000004-K', 'Educadora sintética B', 'PLANTA', 'Pedagogía en Educación de Párvulos');
        DB::table('declaracion_sostenedores')->where('rut', '99000002-K')->update(['nombres' => 'Profesor de Inglés sintético', 'nombre_titulo' => 'Pedagogía en Inglés']);
        DB::table('declaracion_sostenedores')->where('rut', '99000003-K')->update(['nombres' => 'Z docente sintético']);
        $process = DotacionProceso2027Calculator::resumen($this->ee, 2027);
        $this->assertSame('99000002K', collect($process['docentes'])->values()[2]['rut_normalizado']);
        $this->store();
        $this->assertSame('99000002K', DotacionDocenteAsignacion::sole()->docente_rut_normalizado);
    }

    public static function functionCategories(): array
    {
        return [
            'directiva' => ['directiva', 'funcion_directiva'],
            'técnico pedagógica' => ['tecnico_pedagogica', 'funcion_tecnico_pedagogica'],
            'planes' => ['planes_programas', 'plan_normativo'],
            'otras funciones' => ['otras_funciones_docentes', 'otra_funcion'],
        ];
    }

    #[DataProvider('functionCategories')]
    public function test_funcion_permite_docente_de_menor_prioridad_sin_excepcion(string $category, string $type): void
    {
        $this->coverPlan();
        $need = $this->declaredFunction($category);
        $this->assertTrue(DotacionProceso2027Calculator::resumen($this->ee, 2027)['funciones_no_normativas_habilitadas']);
        $response = app(DotacionAsignacionController::class)->store($this->request([
            'anio' => 2027, 'docente_rut' => '99000002-K', 'estamento_cobertura' => 'docente',
            'tipo_asignacion' => $type, 'subtipo_asignacion' => $need['subtipo_asignacion'],
            'necesidad_key' => $need['key'], 'dotacion_funcion_id' => $need['dotacion_funcion_id'],
            'horas_contrato' => 4,
        ]), $this->ee);
        $this->assertNotNull($response->getSession()->get('success'));
        $saved = DotacionDocenteAsignacion::where('tipo_asignacion', $type)->sole();
        $this->assertSame('99000002K', $saved->docente_rut_normalizado);
        $this->assertNull($saved->excepcion_prelacion);
        app(DotacionAsignacionController::class)->update($this->request([
            'docente_rut' => '99000003-K', 'estamento_cobertura' => 'docente', 'horas_contrato' => 4,
        ]), $this->ee, $saved);
        $this->assertSame('99000003K', $saved->fresh()->docente_rut_normalizado);
    }

    public function test_bolsa_excluye_otros_titulos_de_la_prelacion(): void
    {
        $need = $this->differentialNeed();
        $this->personal('99000005-K', 'Diferencial sintética', 'CONTRATA', 'Pedagogía en Educación Diferencial');
        $this->assignDifferential($need, '99000005-K');
        $this->assertSame('99000005K', DotacionDocenteAsignacion::sole()->docente_rut_normalizado);
    }

    public function test_bolsa_rechaza_otro_titulo_aunque_se_fuerce_el_formulario(): void
    {
        $need = $this->differentialNeed();
        try {
            $this->assignDifferential($need, '99000001-K');
            $this->fail('Un título de otra especialidad no puede recibir la bolsa diferencial.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('docente_rut', $exception->errors());
        }
        $this->assertSame(0, DotacionDocenteAsignacion::count());
    }

    public function test_bolsa_admite_sin_titulo_y_mantiene_preferencia_dentro_del_grupo(): void
    {
        $need = $this->differentialNeed();
        $this->personal('99000005-K', 'Diferencial sintética', 'CONTRATA', 'Pedagogía en Educación Diferencial');
        $this->personal('99000006-K', 'Sin título sintético', 'PLANTA', '');
        try {
            $this->assignDifferential($need, '99000005-K');
            $this->fail('La bolsa debe respetar la prelación de los candidatos elegibles.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('prioridad superior', $exception->getMessage());
        }
        $this->assignDifferential($need, '99000006-K');
        $this->assertSame('99000006K', DotacionDocenteAsignacion::sole()->docente_rut_normalizado);
    }

    public function test_bolsa_reasignacion_rechaza_otro_titulo_sin_modificar_el_registro(): void
    {
        $need = $this->differentialNeed();
        $this->personal('99000005-K', 'Diferencial sintética', 'CONTRATA', 'Pedagogía en Educación Diferencial');
        $this->assignDifferential($need, '99000005-K');
        $saved = DotacionDocenteAsignacion::sole();
        $before = $saved->getAttributes();
        try {
            app(DotacionAsignacionController::class)->update($this->request([
                'docente_rut' => '99000001-K', 'estamento_cobertura' => 'docente', 'horas_contrato' => 2,
            ]), $this->ee, $saved);
            $this->fail('La reasignación debe conservar la restricción de título de la bolsa.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('sólo admite', $exception->getMessage());
        }
        $this->assertSame($before, $saved->fresh()->getAttributes());
    }

    public function test_funcion_normativa_sin_prelar_conserva_sus_horas_definidas(): void
    {
        $process = DotacionProceso2027Calculator::resumen($this->ee, 2027);
        $potential = collect($process['funciones_normativas'])->first(fn ($item) =>
            ($item['subtipo'] ?? '') === 'tecnico_pedagogica'
            && (float) ($item['horas_potenciales'] ?? 0) >= 4
        );
        $this->assertNotNull($potential);
        $settings = DotacionProceso2027Configuracion::first()->funciones_normativas;
        $settings[$potential['key']] = true;
        $settings[DotacionFuncionesNormativas2027::HORAS_KEY] = [$potential['codigo'] => 4];
        DotacionProceso2027Configuracion::first()->update(['funciones_normativas' => $settings]);
        $need = DotacionAsignacionCalculator::funcionNormativaParaAsignacion($this->ee, 2027, [
            'necesidad_key' => $potential['key'],
        ]);
        $this->assertEquals(4, $need['horas_contrato_requeridas']);
        $fields = [
            'anio' => 2027, 'docente_rut' => '99000002-K', 'estamento_cobertura' => 'docente',
            'tipo_asignacion' => $need['tipo_asignacion'], 'subtipo_asignacion' => $need['subtipo_asignacion'],
            'necesidad_key' => $need['key'], 'dotacion_funcion_regla_id' => $need['dotacion_funcion_regla_id'],
            'horas_contrato' => 4,
        ];
        app(DotacionAsignacionController::class)->store($this->request($fields), $this->ee);
        $this->assertSame('99000002K', DotacionDocenteAsignacion::sole()->docente_rut_normalizado);
        try {
            $fields['horas_contrato'] = 0.25;
            app(DotacionAsignacionController::class)->store($this->request($fields), $this->ee);
            $this->fail('No se puede superar la definición normativa al quitar la prelación.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('horas_contrato', $exception->errors());
        }
        $this->assertSame(1, DotacionDocenteAsignacion::count());
    }

    public function test_selector_bolsa_filtra_perfiles_y_funcion_conserva_orden_informativo(): void
    {
        $bag = $this->differentialNeed();
        $this->personal('99000005-K', 'Diferencial sintética', 'CONTRATA', 'Educación Diferencial');
        $this->personal('99000006-K', 'Sin título sintético', 'PLANTA', '');
        $function = $this->declaredFunction('otras_funciones_docentes');
        $data = DotacionEstablecimientoCalculator::build($this->ee, 2027);
        $this->app['view']->share('errors', new ViewErrorBag);
        $html = view('admin.dotacion-establecimiento.partials._asignacion', [
            'establecimiento' => $this->ee, 'anio' => 2027, 'docentes' => $data['docentes'],
            'asignacion' => $data['asignacion'], 'proceso2027' => DotacionProceso2027Calculator::resumen($this->ee, 2027, $data),
        ])->render(function ($view, string $content): string {
            if (getenv('SGA_PRELACION_PREVIEW') === '1') {
                $manifest = json_decode(file_get_contents(public_path('build/manifest.json')), true);
                $styles = $this->app['view']->yieldPushContent('styles');
                $scripts = $this->app['view']->yieldPushContent('scripts');
                $preview = '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Asignación 2027 · Datos ficticios</title>'
                    .'<link rel="stylesheet" href="/build/'.$manifest['resources/scss/app.scss']['file'].'">'
                    .'<link rel="stylesheet" href="/build/'.$manifest['resources/css/dotacion-establecimiento.css']['file'].'">'.$styles.'</head><body>'
                    .'<main class="container-fluid p-3"><p class="text-muted">Prueba con datos ficticios.</p><div class="dotacion-workspace">'.$content.'</div></main>'
                    .'<script>document.addEventListener("submit",function(event){event.preventDefault();event.stopImmediatePropagation();},true);</script>'
                    .'<script type="module" src="/build/'.$manifest['resources/js/app.js']['file'].'"></script>'
                    .'<script type="module" src="/build/'.$manifest['resources/js/dotacion-asignacion.js']['file'].'"></script>'.$scripts.'</body></html>';
                file_put_contents(storage_path('framework/testing/prelacion-2027-preview.html'), $preview);
            }
            return $content;
        });
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new \DOMXPath($dom);
        $bagForm = $xpath->query('//form[input[@name="necesidad_key" and @value="'.$bag['key'].'"]]')->item(0);
        $this->assertNotNull($bagForm);
        $options = $this->catalogOptions($xpath, $bagForm);
        $this->assertSame(2, $options->length);
        $this->assertSame('99000006-K', $options[0]->getAttribute('value'));
        $this->assertSame('99000005-K', $options[1]->getAttribute('value'));
        $functionForm = $xpath->query('//form[input[@name="necesidad_key" and @value="'.$function['key'].'"]]')->item(0);
        $this->assertNotNull($functionForm);
        $this->assertStringContainsString('Orden informativo', $functionForm->textContent);
        $this->assertStringContainsString('no bloquea', $functionForm->textContent);
        $functionOptions = $this->catalogOptions($xpath, $functionForm);
        $this->assertSame('99000001-K', $functionOptions[0]->getAttribute('value'));
        $this->assertSame('99000002-K', $functionOptions[4]->getAttribute('value'));
        $this->assertTrue($functionOptions[4]->hasAttribute('data-prioridad-label'));
    }

    public function test_cupo_general_por_no_renovacion_debe_asociarse_y_puede_asignarse_y_editarse(): void
    {
        foreach (['2026_09_28_140000_create_dotacion_contrata_habilitaciones_table.php', '2026_10_13_200000_add_dotacion_no_renovaciones.php'] as $file) {
            (require database_path('migrations/'.$file))->up();
        }
        $need = $this->basicSubject('Religión');
        $this->store([], $need);
        $previous = DotacionDocenteAsignacion::sole();
        app(\App\Services\Dotacion\NoRenovacionService::class)->reemplazar($this->ee, 2027, 'plan_estudio', '99000002-K', 'No renovación sintética justificada.', auth()->id());
        $cupo = DB::table('dotacion_contrata_habilitaciones')->sole();
        $rut = 'VACANTE-'.$cupo->id;
        $this->assertSame('no_renovada', $previous->fresh()->estado);
        $this->assertFalse(DB::table('dotacion_docente_subsectores')->where('docente_rut_normalizado', 'VACANTE_'.$cupo->id)->exists());
        try {
            $this->store(['docente_rut' => $rut], $need);
            $this->fail('Debe asociar expresamente el cupo a la asignatura.');
        } catch (ValidationException $error) { $this->assertStringContainsString('no está asociado', $error->getMessage()); }
        app(\App\Http\Controllers\Admin\DotacionProceso2027Controller::class)->syncDocentesSubsector($this->request([
            'anio' => 2027, 'asignatura_key' => DotacionDocentesSubsector::keyParaNecesidad($need), 'docentes' => [$rut],
        ]), $this->ee);
        $this->store(['docente_rut' => $rut], $need);
        $saved = DotacionDocenteAsignacion::where('estado', 'activa')->sole();
        $this->assertSame('VACANTE_'.$cupo->id, $saved->docente_rut_normalizado);
        $this->assertEquals(2, $saved->horas_plan_pedagogicas);
        $this->assertGreaterThan(0, $saved->horas_contrato);
        $virtual = app(\App\Services\Dotacion\ContratacionHabilitacionService::class)->docenteVirtual($this->ee, 2027, $rut);
        $this->assertSame('Pedagogía en Educación Física', $virtual['titulo']);
        $this->assertGreaterThan(0, $virtual['horas_asignadas_total']);
        app(DotacionAsignacionController::class)->update($this->request([
            'docente_rut' => $rut, 'horas_plan_pedagogicas' => 3,
        ]), $this->ee, $saved);
        $this->assertEquals(3, $saved->fresh()->horas_plan_pedagogicas);
        $xpath = $this->assignmentXpath();
        $form = $xpath->query('//form[input[@name="necesidad_key" and @value="'.$need['key'].'"]]')->item(0);
        $options = $this->catalogOptions($xpath, $form);
        $values = [];
        foreach ($options as $option) { $values[] = $option->getAttribute('value'); }
        $this->assertContains($rut, $values);
        $this->assertNotContains('99000002-K', $values);
    }

    public static function cuposConSaldoFraccionario(): array
    {
        return [
            'básica con 0,5 h de saldo' => ['1B', 2.5],
            'NT JEC con el contrato completo' => ['NT1', 2.0],
        ];
    }

    #[DataProvider('cuposConSaldoFraccionario')]
    public function test_cupo_de_plan_puede_asignar_media_hora_de_libre_disposicion_dentro_del_contrato(string $nivel, float $horasCupo): void
    {
        (require database_path('migrations/2026_09_28_140000_create_dotacion_contrata_habilitaciones_table.php'))->up();
        $cupos = app(\App\Services\Dotacion\ContratacionHabilitacionService::class);
        $cupos->habilitar($this->ee, 2027, 'plan_estudio', 1, $horasCupo, auth()->id());
        $rut = 'VACANTE-'.DB::table('dotacion_contrata_habilitaciones')->sole()->id;
        $rutNormalizado = DotacionEstablecimientoCalculator::normalizeRut($rut);
        $course = $nivel === 'NT1' ? $this->course : $this->createCourse($nivel);
        $this->configureStages();
        $need = collect(data_get(DotacionEstablecimientoCalculator::build($this->ee, 2027), 'asignacion.necesidades.plan_estudio'))
            ->where('establecimiento_curso_id', $course->id)->firstWhere('subtipo_asignacion', 'libre_disposicion');
        $subsector = DotacionDocentesSubsector::keyParaNecesidad($need);
        DB::table('dotacion_docente_subsectores')->where('asignatura_key', $subsector)->delete();
        DB::table('dotacion_docente_subsectores')->insert([
            'establecimiento_id' => $this->ee->id, 'anio' => 2027, 'asignatura_key' => $subsector,
            'nivel' => $nivel === 'NT1' ? 'parvularia' : 'basica', 'asignatura_nombre' => $need['titulo'],
            'docente_rut_normalizado' => $rutNormalizado,
        ]);

        $this->store(['docente_rut' => $rut, 'horas_plan_pedagogicas' => 1.5], $need);
        $this->assertEquals(2, DotacionDocenteAsignacion::sole()->horas_contrato);

        $xpath = $this->assignmentXpath();
        $form = $xpath->query('//form[input[@name="necesidad_key" and @value="'.$need['key'].'"]]')->item(0);
        $this->assertNotNull($form);
        $values = [];
        foreach ($this->catalogOptions($xpath, $form) as $option) {
            $values[] = $option->getAttribute('value');
        }
        $this->assertContains($rut, $values);

        $this->store(['docente_rut' => $rut, 'horas_plan_pedagogicas' => 0.5], $need);
        $asignaciones = DotacionDocenteAsignacion::where('docente_rut_normalizado', $rutNormalizado)->get();
        $this->assertCount(2, $asignaciones);
        $this->assertEquals(2, $asignaciones->sum('horas_plan_pedagogicas'));
        $this->assertEquals(2, $asignaciones->sum('horas_contrato'));

        $fraccion = $asignaciones->firstWhere('horas_plan_pedagogicas', 0.5);
        app(DotacionAsignacionController::class)->update($this->request([
            'docente_rut' => $rut, 'horas_plan_pedagogicas' => 0.25,
        ]), $this->ee, $fraccion);
        $this->assertEquals(0.25, $fraccion->fresh()->horas_plan_pedagogicas);
        $this->assertEquals(0, $fraccion->fresh()->horas_contrato);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('superan el cupo');
        $this->store(['docente_rut' => $rut, 'horas_plan_pedagogicas' => 0.5], $need);
    }

    public static function justificacionesPorBloqueYCalidad(): array
    {
        return [
            'general contrata directiva' => ['plan_estudio', 'contrata', 'directiva'],
            'general titular otras' => ['plan_estudio', 'titular', 'otras_funciones_docentes'],
            'parvularia titular técnica' => ['parvularia', 'titular', 'tecnico_pedagogica'],
            'parvularia contrata otras' => ['parvularia', 'contrata', 'otras_funciones_docentes'],
            'PIE contrata plan' => ['pie', 'contrata', 'planes_programas'],
            'PIE titular otras' => ['pie', 'titular', 'otras_funciones_docentes'],
        ];
    }

    #[DataProvider('justificacionesPorBloqueYCalidad')]
    public function test_sobredotacion_justificada_excluye_selector_y_bloquea_creacion_y_reasignacion(string $block, string $quality, string $category): void
    {
        $rut = $block === 'parvularia' && $quality === 'titular' ? '99000001-K' : '99000002-K';
        if ($block === 'pie') {
            $rut = '99000005-K';
            $this->personal($rut, 'Diferencial sintética justificada', $quality === 'titular' ? 'PLANTA' : 'CONTRATA', 'Pedagogía en Educación Diferencial');
        } elseif ($block === 'plan_estudio' && $quality === 'titular') {
            DB::table('reemplazos_personal')->where('rut', $rut)->update(['tipocontrato' => 'PLANTA']);
        } elseif ($block === 'parvularia' && $quality === 'contrata') {
            DB::table('declaracion_sostenedores')->where('rut', $rut)->update(['nombre_titulo' => 'Pedagogía en Educación de Párvulos']);
        }
        $this->coverPlan();
        $need = $this->declaredFunction($category);
        $fields = [
            'anio' => 2027, 'docente_rut' => '99000003-K', 'estamento_cobertura' => 'docente',
            'tipo_asignacion' => $need['tipo_asignacion'], 'subtipo_asignacion' => $need['subtipo_asignacion'],
            'necesidad_key' => $need['key'], 'dotacion_funcion_id' => $need['dotacion_funcion_id'], 'horas_contrato' => 2,
        ];
        $controller = app(DotacionAsignacionController::class);
        $controller->store($this->request($fields), $this->ee);
        $saved = DotacionDocenteAsignacion::where('dotacion_funcion_id', $need['dotacion_funcion_id'])->sole();
        $before = $saved->getAttributes();
        $processBefore = DotacionProceso2027Calculator::resumen($this->ee, 2027);
        $this->justify($rut, $block, $quality);
        $processAfter = DotacionProceso2027Calculator::resumen($this->ee, 2027);
        $this->assertSame($processBefore['bloques'], $processAfter['bloques']);
        $this->assertSame($processBefore['capacidad_no_normativas'], $processAfter['capacidad_no_normativas']);
        $normalized = DotacionEstablecimientoCalculator::normalizeRut($rut);
        $this->assertTrue(collect($processAfter['docentes'])->firstWhere('rut_normalizado', $normalized)['sobredotacion_justificada']);
        $this->assertNotContains($rut, DotacionAsignacionElegibilidad2027::candidatosParaPrelacion(collect($processAfter['docentes']), $fields)->pluck('rut')->all());

        $xpath = $this->assignmentXpath();
        $form = $xpath->query('//form[input[@name="necesidad_key" and @value="'.$need['key'].'"]]')->item(0);
        $this->assertNotNull($form);
        $values = [];
        foreach ($this->catalogOptions($xpath, $form) as $option) { $values[] = $option->getAttribute('value'); }
        $this->assertNotContains($rut, $values);
        $this->assertContains('99000003-K', $values);
        $this->assertStringContainsString('justificación registrada en Sobredotación', $form->textContent);
        $count = DotacionDocenteAsignacion::count();
        $fields['docente_rut'] = $rut;
        // No se acepta un indicador falso enviado por un formulario anterior.
        $fields['sobredotacion_justificada'] = false;
        foreach (['crear', 'reasignar'] as $action) {
            try {
                $request = $this->request($fields);
                $action === 'crear' ? $controller->store($request, $this->ee) : $controller->update($request, $this->ee, $saved);
                $this->fail('Un docente justificado no debe recibir horas de otras funciones.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('docente_rut', $error->errors());
                $this->assertStringContainsString('justificación de horas de contrato sin asignación', $error->getMessage());
            }
            $this->assertSame($before, $saved->fresh()->getAttributes());
            $this->assertSame($count, DotacionDocenteAsignacion::count());
        }
        $fields['docente_rut'] = '99000003-K';
        $controller->update($this->request($fields), $this->ee, $saved);
        $this->assertSame('99000003K', $saved->fresh()->docente_rut_normalizado);
    }

    public function test_sobredotacion_justificada_bloquea_reservas_plan_y_pie_sin_borrar_asignaciones(): void
    {
        $this->store();
        $saved = DotacionDocenteAsignacion::sole();
        $before = $saved->getAttributes();
        $this->justify('99000001-K', 'parvularia', 'titular');
        $process = DotacionProceso2027Calculator::resumen($this->ee, 2027);
        $this->assertNotContains('99000001-K', \App\Support\DotacionReservaNoNormativa::candidatos($process)->pluck('rut')->all());
        $xpath = $this->assignmentXpath();
        $this->assertSame(0, $xpath->query('//select[@id="docente-reserva-no-normativa"]/option[@value="99000001-K"]')->length);
        try {
            $this->reserveEducadora(2);
            $this->fail('No debe reservar contrato del docente ya justificado.');
        } catch (ValidationException $error) { $this->assertArrayHasKey('docente_rut', $error->errors()); }
        $this->assertSame(0, $xpath->query('//select[starts-with(@id,"acompanamiento-docente-")]/option[@value="99000001-K"]')->length);
        try {
            $this->store(['docente_rut' => '99000001-K'], $this->need(false));
            $this->fail('El docente justificado no debe recibir nuevas horas del plan.');
        } catch (ValidationException $error) { $this->assertArrayHasKey('docente_rut', $error->errors()); }
        $this->differentialNeed();
        $pie = collect(data_get(DotacionEstablecimientoCalculator::build($this->ee, 2027), 'asignacion.necesidades.pie_colaborativo'))->sole();
        try {
            app(DotacionAsignacionController::class)->store($this->request([
                'anio' => 2027, 'docente_rut' => '99000001-K', 'estamento_cobertura' => 'docente',
                'tipo_asignacion' => 'pie_colaborativo', 'necesidad_key' => $pie['key'],
                'establecimiento_curso_id' => $pie['establecimiento_curso_id'], 'horas_contrato' => 3,
            ]), $this->ee);
            $this->fail('El docente justificado no debe recibir nuevas horas PIE.');
        } catch (ValidationException $error) { $this->assertArrayHasKey('docente_rut', $error->errors()); }
        $this->assertSame(1, DotacionDocenteAsignacion::count());
        $this->assertSame($before, $saved->fresh()->getAttributes());
    }

    public static function destinosCurricularesJustificados(): array
    {
        return [
            'plan obligatorio' => ['plan'],
            'libre disposición NT' => ['libre'],
            'Religión' => ['religion'],
            'trabajo colaborativo PIE' => ['colaborativo'],
            'bolsa diferencial PIE' => ['diferencial'],
        ];
    }

    #[DataProvider('destinosCurricularesJustificados')]
    public function test_justificado_no_aparece_en_plan_o_pie_y_no_admite_creacion_ni_reasignacion(string $destination): void
    {
        $target = '99000002-K';
        $owner = '99000003-K';
        $block = 'plan_estudio';
        if ($destination === 'diferencial') {
            $this->personal($owner = '99000005-K', 'Diferencial titular sintética', 'PLANTA', 'Educación Diferencial');
            $this->personal($target = '99000006-K', 'Diferencial contrata sintética', 'CONTRATA', 'Educación Diferencial');
            $need = $this->differentialNeed();
            $fields = ['tipo_asignacion' => 'pie_educadora_diferencial', 'subtipo_asignacion' => 'bolsa_total', 'horas_contrato' => 2];
            $block = 'pie';
        } elseif ($destination === 'colaborativo') {
            $this->differentialNeed();
            $need = collect(data_get(DotacionEstablecimientoCalculator::build($this->ee, 2027), 'asignacion.necesidades.pie_colaborativo'))->sole();
            $fields = ['tipo_asignacion' => 'pie_colaborativo', 'horas_contrato' => 1];
        } else {
            if ($destination === 'libre') {
                $this->associate('99000003K');
                $need = $this->need();
            } else {
                $need = $this->basicSubject($destination === 'religion' ? 'Religión Católica' : 'Matemática');
                DB::table('dotacion_docente_subsectores')->where('asignatura_key', DotacionDocentesSubsector::keyParaNecesidad($need))
                    ->where('docente_rut_normalizado', '99000001K')->delete();
            }
            $fields = ['tipo_asignacion' => 'plan_estudio', 'subtipo_asignacion' => $need['subtipo_asignacion'], 'horas_plan_pedagogicas' => 2];
        }
        $fields += ['anio' => 2027, 'estamento_cobertura' => 'docente', 'necesidad_key' => $need['key'],
            'establecimiento_curso_id' => $need['establecimiento_curso_id'] ?? null, 'docente_rut' => $owner];
        $controller = app(DotacionAsignacionController::class);
        $controller->store($this->request($fields), $this->ee);
        $saved = DotacionDocenteAsignacion::sole();
        $before = $saved->getAttributes();
        $this->justify($target, $block, 'contrata');

        $xpath = $this->assignmentXpath();
        $form = $xpath->query('//form[input[@name="necesidad_key" and @value="'.$need['key'].'"]]')->item(0);
        $this->assertNotNull($form);
        $values = [];
        foreach ($this->catalogOptions($xpath, $form) as $option) { $values[] = $option->getAttribute('value'); }
        $this->assertNotContains($target, $values);
        $this->assertContains($owner, $values);

        $fields['docente_rut'] = $target;
        $fields['sobredotacion_justificada'] = false;
        foreach (['crear', 'reasignar'] as $action) {
            try {
                $request = $this->request($fields);
                $action === 'crear' ? $controller->store($request, $this->ee) : $controller->update($request, $this->ee, $saved);
                $this->fail('Un formulario anterior no puede asignar horas a un docente justificado.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('docente_rut', $error->errors());
                $this->assertStringContainsString('justificación de horas de contrato sin asignación', $error->getMessage());
            }
            $this->assertSame(1, DotacionDocenteAsignacion::count());
            $this->assertSame($before, $saved->fresh()->getAttributes());
        }
    }

    public function test_justificaciones_se_acotan_por_anio_y_establecimiento_y_normalizan_rut(): void
    {
        $this->assertSame([], DotacionSobredotacionJustificacion::rutsJustificados((int) $this->ee->id, 2027));
        (require database_path('migrations/2026_09_29_190000_create_dotacion_sobredotacion_justificaciones_table.php'))->up();
        $otro = Establecimiento::create(['rbd' => 99998, 'cod_estab' => 'SYNTHETIC-OTHER', 'nombre_establecimiento' => 'Otro establecimiento sintético']);
        $base = [
            'establecimiento_id' => $this->ee->id, 'anio' => 2027, 'docente_rut_normalizado' => '99000002K',
            'bloque' => 'plan_estudio', 'tipo_horas' => 'contrata', 'horas_detectadas' => 10,
            'justificacion' => 'Fundamento sintético de otro contexto.',
        ];
        foreach ([['anio' => 2026], ['establecimiento_id' => $otro->id], ['justificacion' => '   '],
            ['bloque' => 'pie', 'horas_detectadas' => 0]] as $changes) {
            DotacionSobredotacionJustificacion::create(array_replace($base, $changes));
        }
        $process = DotacionProceso2027Calculator::resumen($this->ee, 2027);
        $this->assertFalse(collect($process['docentes'])->firstWhere('rut_normalizado', '99000002K')['sobredotacion_justificada']);
        $this->assertSame([], DotacionSobredotacionJustificacion::rutsJustificados((int) $this->ee->id, 2027));
        DotacionSobredotacionJustificacion::create(array_replace($base, [
            'docente_rut_normalizado' => '99.000.002-k', 'bloque' => 'parvularia',
        ]));
        DotacionSobredotacionJustificacion::create(array_replace($base, ['bloque' => 'parvularia']));
        $this->assertSame(['99000002K'], DotacionSobredotacionJustificacion::rutsJustificados((int) $this->ee->id, 2027));
        DB::enableQueryLog();
        $process = DotacionProceso2027Calculator::resumen($this->ee, 2027);
        $queries = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'from "dotacion_sobredotacion_justificaciones"'));
        DB::disableQueryLog();
        $this->assertCount(1, $queries);
        $this->assertTrue(collect($process['docentes'])->firstWhere('rut_normalizado', '99000002K')['sobredotacion_justificada']);
        $this->assertFalse(collect($process['docentes'])->firstWhere('rut_normalizado', '99000001K')['sobredotacion_justificada']);
    }

    #[DataProvider('parvulariaReservationLinkHours')]
    public function test_justificacion_posterior_a_reserva_impide_vincular_sin_perder_reserva(float $hours): void
    {
        $this->coverPlan();
        $need = $this->declaredFunction('otras_funciones_docentes');
        $this->reserveEducadora(4);
        $reserva = DotacionDocenteAsignacion::where('tipo_asignacion', 'reserva_no_normativa')->sole();
        $before = $reserva->getAttributes();
        $count = DotacionDocenteAsignacion::count();
        $this->justify('99000001-K', 'parvularia', 'titular');
        try {
            app(DotacionAsignacionController::class)->vincularReserva($this->request([
                'necesidad_key' => $need['key'], 'horas_contrato' => $hours,
            ]), $this->ee, $reserva);
            $this->fail('La vinculación tampoco puede omitir la justificación.');
        } catch (ValidationException $error) {
            $this->assertStringContainsString('justificación de horas de contrato sin asignación', $error->getMessage());
        }
        $this->assertSame($before, $reserva->fresh()->getAttributes());
        $this->assertSame($count, DotacionDocenteAsignacion::count());
        app(DotacionAsignacionController::class)->destroy($this->request([]), $this->ee, $reserva);
        $this->assertNull($reserva->fresh());
        $this->assertSame(1, DotacionSobredotacionJustificacion::count());
    }

    private function justify(string $rut, string $block, string $quality): void
    {
        if (! Schema::hasTable('dotacion_sobredotacion_justificaciones')) {
            (require database_path('migrations/2026_09_29_190000_create_dotacion_sobredotacion_justificaciones_table.php'))->up();
        }
        if (! DotacionSobredotacionJustificacion::ensenanzaDisponible()) {
            (require database_path('migrations/2026_11_11_140000_add_ensenanza_to_dotacion_justificaciones.php'))->up();
        }
        if (! Schema::hasTable('areas_desempeno')) {
            (require database_path('migrations/2026_01_30_173934_create_areas_desempeno_tables.php'))->up();
        }
        $area = DB::table('areas_desempeno')->insertGetId(['nombre' => 'Área sintética de '.$block, 'estamento' => 'docente']);
        $response = app(DotacionSobredotacionJustificacionController::class)->store($this->request([
            'anio' => 2027, 'docente_rut' => $rut, 'bloque' => $block, 'tipo_horas' => $quality,
            'justificacion' => 'Fundamento sintético de contrato sin asignación para esta prueba.',
            'nivel_ensenanza' => $block === 'plan_estudio' ? 'basica' : $block, 'areas_desempeno_ids' => [$area],
        ]), $this->ee);
        $this->assertNotNull($response->getSession()->get('success'));
    }

    private function coverPlan(): void
    {
        $this->personal('99000007-K', 'Titular sintético de cobertura', 'PLANTA', 'Pedagogía en Educación Básica');
        $need = $this->need(false);
        DB::table('dotacion_docente_subsectores')->insert([
            'establecimiento_id' => $this->ee->id, 'anio' => 2027,
            'asignatura_key' => DotacionDocentesSubsector::keyParaNecesidad($need),
            'nivel' => 'parvularia', 'asignatura_nombre' => $need['titulo'], 'docente_rut_normalizado' => '99000007K',
        ]);
        $this->store(['docente_rut' => '99000007-K', 'horas_plan_pedagogicas' => 32], $need);
        $this->store(['horas_plan_pedagogicas' => 6]);
    }

    private function declaredFunction(string $category): array
    {
        $function = DotacionFuncionEstablecimiento::create([
            'establecimiento_id' => $this->ee->id, 'anio' => 2027, 'categoria' => $category,
            'nombre_funcion' => 'Función sintética '.$category, 'horas_declaradas' => 4, 'estado' => 'borrador',
        ]);
        return collect(data_get(DotacionEstablecimientoCalculator::build($this->ee, 2027), 'asignacion.necesidades.funciones'))
            ->firstWhere('dotacion_funcion_id', $function->id);
    }

    private function differentialNeed(): array
    {
        DB::table('establecimiento_curso_pie')->insert([
            'establecimiento_id' => $this->ee->id, 'establecimiento_curso_id' => $this->course->id,
            'curso_id' => $this->course->curso_id, 'anio' => 2027, 'total_pie' => 6,
            'necesidades_transitorias' => 5, 'necesidades_permanentes' => 1, 'prof_educ_dif_minutos' => 600,
        ]);
        $this->configureStages();
        return collect(data_get(DotacionEstablecimientoCalculator::build($this->ee, 2027), 'asignacion.necesidades.pie_educadora_diferencial'))->sole();
    }

    private function assignDifferential(array $need, string $rut): void
    {
        app(DotacionAsignacionController::class)->store($this->request([
            'anio' => 2027, 'docente_rut' => $rut, 'estamento_cobertura' => 'docente',
            'tipo_asignacion' => 'pie_educadora_diferencial', 'subtipo_asignacion' => 'bolsa_total',
            'necesidad_key' => $need['key'], 'horas_contrato' => 2,
        ]), $this->ee);
    }

    public function test_curso_combinado_nt1_nt2_admite_especialista_asociado_sin_prelacion(): void
    {
        $second = $this->createCourse('NT2');
        $group = DB::table('dotacion_cursos_combinados')->insertGetId([
            'establecimiento_id' => $this->ee->id, 'anio' => 2027,
            'nombre' => 'NT1 + NT2 sintético', 'proporcion' => 'auto', 'activo' => true,
        ]);
        foreach ([$this->course->id, $second->id] as $id) {
            DB::table('dotacion_curso_combinado_miembros')->insert([
                'dotacion_curso_combinado_id' => $group, 'establecimiento_curso_id' => $id,
            ]);
        }
        DotacionCursoCombinadoCalculator::clearCache();
        DotacionProceso2027Configuracion::first()->update(['decision_combinacion' => 'combinaciones_configuradas']);
        $this->configureStages();
        $this->store();
        $assignment = DotacionDocenteAsignacion::sole();
        $this->assertSame($group, $assignment->dotacion_curso_combinado_id);
        $this->assertSame('99000002K', $assignment->docente_rut_normalizado);
        $this->assertNull($assignment->excepcion_prelacion);
    }

    public function test_acompanamiento_combinado_reconoce_libre_personalizada_asociada_a_plan_comun(): void
    {
        $need = $this->combinedCustomNeed();
        $this->seedCombinedExternal($need, 12);
        $before = DotacionEstablecimientoCalculator::build($this->ee, 2027);
        $current = DotacionAsignacionCalculator::planNeedForKey($this->ee, 2027, $need['key']);
        $this->assertFalse($current['curso_combinado_libre_disposicion']);
        $this->assertSame(6.0, $current['curso_combinado_horas_libre_disposicion']);
        $this->assertSame(['Taller de Inglés sintético'], $current['curso_combinado_libre_disposicion_nombres']);
        $this->assertFalse(DotacionPlanTitularPrimero::permiteSeleccionLibre($current));
        $xpath = $this->assignmentXpath();
        $form = $xpath->query('//form[input[@name="tipo_asignacion" and @value="acompanamiento_parvularia"] and input[@name="necesidad_key" and @value="'.$need['key'].'"]]')->item(0);
        $this->assertNotNull($form);
        $this->assertSame('6', $xpath->query('.//input[@name="horas_plan_pedagogicas"]', $form)->item(0)->getAttribute('max'));
        $this->assignCombinedAcompanamiento($need, 6);
        $saved = DotacionDocenteAsignacion::where('tipo_asignacion', 'acompanamiento_parvularia')->sole();
        $this->assertSame('libre_disposicion', $saved->subtipo_asignacion);
        $this->assertSame($need['dotacion_curso_combinado_id'], $saved->dotacion_curso_combinado_id);
        $this->assertEquals(6, $saved->horas_plan_pedagogicas);
        $this->assertEquals(9, $saved->horas_contrato);
        $this->assertStringContainsString('NT Con JEC', $saved->proporcion_aplicada);
        $this->assertSame($need['key'], $saved->necesidad_key);
        $after = DotacionEstablecimientoCalculator::build($this->ee, 2027);
        $this->assertEquals($before['asignacion']['resumen']['horas_aula_asignadas'], $after['asignacion']['resumen']['horas_aula_asignadas']);
        app(DotacionAsignacionController::class)->update($this->request([
            'docente_rut' => '99000001-K', 'horas_plan_pedagogicas' => 4,
        ]), $this->ee, $saved);
        $this->assertEquals(4, $saved->fresh()->horas_plan_pedagogicas);
        $this->assertSame('libre_disposicion', $saved->fresh()->subtipo_asignacion);
    }

    public function test_acompanamiento_mixto_no_usa_horas_comunes_ni_acepta_limite_enviado(): void
    {
        $need = $this->combinedCustomNeed();
        $this->seedCombinedExternal($need, 12);
        try {
            $this->assignCombinedAcompanamiento($need, 7, ['curso_combinado_horas_libre_disposicion' => 12]);
            $this->fail('No debe usar las horas del plan común como acompañamiento.');
        } catch (ValidationException $error) { $this->assertArrayHasKey('horas_plan_pedagogicas', $error->errors()); }
        $this->assignCombinedAcompanamiento($need, 4);
        try {
            $this->assignCombinedAcompanamiento($need, 3);
            $this->fail('Debe descontar el acompañamiento ya asignado.');
        } catch (ValidationException $error) { $this->assertArrayHasKey('horas_plan_pedagogicas', $error->errors()); }
        $this->assertSame(1, DotacionDocenteAsignacion::where('tipo_asignacion', 'acompanamiento_parvularia')->count());
    }

    public function test_reducir_cobertura_externa_conserva_acompanamiento_solo_si_queda_cobertura_suficiente(): void
    {
        $need = $this->combinedCustomNeed();
        $source = $this->seedCombinedExternal($need, 12);
        $this->assignCombinedAcompanamiento($need, 6);
        $second = $this->seedCombinedExternal($need, 6);
        app(DotacionAsignacionController::class)->destroy($this->request([]), $this->ee, $source);
        $this->assertNull($source->fresh());
        try {
            app(DotacionAsignacionController::class)->destroy($this->request([]), $this->ee, $second);
            $this->fail('No debe eliminar la cobertura externa que sostiene el acompañamiento.');
        } catch (ValidationException $error) { $this->assertStringContainsString('Reduzca primero el acompañamiento', $error->getMessage()); }
        $this->assertNotNull($second->fresh());
    }

    public static function combinedAcompanamientoModes(): array
    {
        return [['conjunta', 38, 6], ['separada', 76, 12], ['personalizada', 30, 6], ['mixta', 42, 10]];
    }

    public function test_plan_comun_combinado_sin_libre_no_admite_acompanamiento_ni_campos_falsificados(): void
    {
        $need = $this->combinedCustomNeed();
        DB::table('establecimiento_planes_estudio_asignaturas')->delete();
        $current = DotacionAsignacionCalculator::planNeedForKey($this->ee, 2027, $need['key']);
        $this->assertEquals(0, $current['curso_combinado_horas_libre_disposicion']);
        $this->seedCombinedExternal($need, 6);
        try {
            $this->assignCombinedAcompanamiento($need, 2, [
                'subtipo_asignacion' => 'libre_disposicion', 'curso_combinado_libre_disposicion' => true,
                'curso_combinado_horas_libre_disposicion' => 6,
            ]);
            $this->fail('El nombre y los campos enviados no habilitan acompañamiento sin libre disposición configurada.');
        } catch (ValidationException $error) { $this->assertArrayHasKey('necesidad_key', $error->errors()); }
        $this->assertSame(0, DotacionDocenteAsignacion::where('tipo_asignacion', 'acompanamiento_parvularia')->count());
    }

    public function test_acompanamiento_personalizado_exige_otro_docente_y_titulo_de_parvulos(): void
    {
        $need = $this->combinedCustomNeed();
        try {
            $this->assignCombinedAcompanamiento($need, 2);
            $this->fail('Se necesita cobertura externa antes de acompañar.');
        } catch (ValidationException $error) { $this->assertArrayHasKey('horas_plan_pedagogicas', $error->errors()); }
        $this->seedCombinedExternal($need, 6);
        try {
            $this->assignCombinedAcompanamiento($need, 2, ['docente_rut' => '99000002-K', 'titulo' => 'Pedagogía en Educación de Párvulos']);
            $this->fail('Sólo el título registrado habilita a la educadora.');
        } catch (ValidationException $error) { $this->assertArrayHasKey('docente_rut', $error->errors()); }
        $this->assertSame(0, DotacionDocenteAsignacion::where('tipo_asignacion', 'acompanamiento_parvularia')->count());
    }

    #[DataProvider('combinedAcompanamientoModes')]
    public function test_limite_libre_del_grupo_respeta_modalidad_y_no_marca_todo_como_libre(string $mode, float $total, float $libre): void
    {
        $need = $this->combinedCustomNeed($mode);
        $this->assertEquals($total, $need['horas_plan_requeridas']);
        $this->assertEquals($libre, $need['curso_combinado_horas_libre_disposicion']);
        $this->assertFalse($need['curso_combinado_libre_disposicion']);
        $this->assertSame('Núcleo sintético', $need['titulo']);
    }

    private function combinedCustomNeed(string $mode = 'conjunta'): array
    {
        $second = $this->createCourse('NT2');
        // Esquema aislado: no se ejecuta la migración histórica que borra tablas.
        Schema::create('asignaturas', function (Blueprint $t): void {
            $t->id(); $t->string('nombre');
        });
        Schema::create('establecimiento_planes_estudio', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('establecimiento_id'); $t->unsignedBigInteger('establecimiento_curso_id');
            $t->unsignedBigInteger('plan_estudio_id'); $t->unsignedBigInteger('curso_id');
            $t->integer('anio'); $t->string('estado'); $t->timestamps();
        });
        Schema::create('establecimiento_planes_estudio_asignaturas', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('establecimiento_plan_estudio_id'); $t->unsignedBigInteger('plan_estudio_bloque_id');
            $t->unsignedBigInteger('asignatura_id'); $t->unsignedBigInteger('asignatura_plan_comun_id');
            $t->string('nombre_asignatura_personalizada'); $t->decimal('horas_semanales', 8, 2);
            $t->decimal('horas_anuales', 8, 2)->nullable(); $t->string('origen'); $t->string('observacion')->nullable();
            $t->integer('orden'); $t->timestamps();
        });
        $comun = DB::table('asignaturas')->insertGetId(['nombre' => 'Núcleo sintético']);
        $ld = DB::table('asignaturas')->insertGetId(['nombre' => 'Horas de libre disposición']);
        foreach ([$this->course, $second] as $course) {
            $block = DB::table('planes_estudio_bloques')->insertGetId([
                'plan_estudio_id' => $course->plan_estudio_id, 'nombre' => 'Libre disposición',
                'tipo_bloque' => 'libre_disposicion', 'horas_semanales' => 6,
                'permite_asignaturas_establecimiento' => true, 'permite_asignaturas_personalizadas' => true,
            ]);
            $config = DB::table('establecimiento_planes_estudio')->insertGetId([
                'establecimiento_id' => $this->ee->id, 'establecimiento_curso_id' => $course->id,
                'plan_estudio_id' => $course->plan_estudio_id, 'curso_id' => $course->curso_id, 'anio' => 2027, 'estado' => 'enviado',
            ]);
            DB::table('establecimiento_planes_estudio_asignaturas')->insert([
                'establecimiento_plan_estudio_id' => $config, 'plan_estudio_bloque_id' => $block,
                'asignatura_id' => $ld, 'asignatura_plan_comun_id' => $comun,
                'nombre_asignatura_personalizada' => 'Taller de Inglés sintético', 'horas_semanales' => 6, 'origen' => 'personalizado', 'orden' => 1,
            ]);
        }
        $group = DB::table('dotacion_cursos_combinados')->insertGetId([
            'establecimiento_id' => $this->ee->id, 'anio' => 2027, 'nombre' => 'NT1 + NT2 sintético', 'proporcion' => 'auto', 'activo' => true,
        ]);
        foreach ([$this->course->id, $second->id] as $id) {
            DB::table('dotacion_curso_combinado_miembros')->insert(['dotacion_curso_combinado_id' => $group, 'establecimiento_curso_id' => $id]);
        }
        $subjectKey = DotacionCursoCombinadoCalculator::subjectKey(['titulo' => 'Núcleo sintético']);
        DB::table('dotacion_curso_combinado_asignaturas')->insert([
            'dotacion_curso_combinado_id' => $group, 'asignatura_key' => $subjectKey, 'asignatura_nombre' => 'Núcleo sintético',
            'modalidad' => $mode, 'horas_conjuntas' => 38, 'horas_personalizadas' => 30,
            'horas_exclusivas' => json_encode([$this->course->id => 4, $second->id => 0]),
        ]);
        $this->resetCalculators();
        DotacionProceso2027Configuracion::first()->update(['decision_combinacion' => 'combinaciones_configuradas']);
        $this->configureStages();
        return DotacionAsignacionCalculator::planNeedForKey($this->ee, 2027, DotacionCursoCombinadoCalculator::needKey($group, $subjectKey));
    }

    private function seedCombinedExternal(array $need, float $hours): DotacionDocenteAsignacion
    {
        return DotacionDocenteAsignacion::create([
            'establecimiento_id' => $this->ee->id, 'anio' => 2027, 'docente_rut' => '99000002-K', 'docente_rut_normalizado' => '99000002K',
            'docente_nombre' => 'Especialista sintético B', 'estamento_cobertura' => 'docente',
            'declaracion_sostenedor_id' => DB::table('declaracion_sostenedores')->where('rut', '99000002-K')->value('id'),
            'tipo_asignacion' => 'plan_estudio', 'subtipo_asignacion' => 'curso_combinado', 'necesidad_key' => $need['key'],
            'establecimiento_curso_id' => $need['establecimiento_curso_id'], 'dotacion_curso_combinado_id' => $need['dotacion_curso_combinado_id'],
            'asignatura_nombre' => $need['titulo'], 'horas_plan_pedagogicas' => $hours, 'horas_contrato' => $hours,
            'proporcion_aplicada' => '65/35', 'estado' => 'activa',
        ]);
    }

    private function assignCombinedAcompanamiento(array $need, float $hours, array $extra = []): void
    {
        app(DotacionAsignacionController::class)->store($this->request([
            'anio' => 2027, 'docente_rut' => '99000001-K', 'estamento_cobertura' => 'docente',
            'tipo_asignacion' => 'acompanamiento_parvularia', 'necesidad_key' => $need['key'],
            'horas_plan_pedagogicas' => $hours, ...$extra,
        ]), $this->ee);
    }

    public function test_selector_es_individual_y_muestra_solo_docentes_asociados(): void
    {
        $data = DotacionEstablecimientoCalculator::build($this->ee, 2027);
        $this->app['view']->share('errors', new ViewErrorBag);
        $html = view('admin.dotacion-establecimiento.partials._asignacion', [
            'establecimiento' => $this->ee, 'anio' => 2027, 'docentes' => $data['docentes'],
            'asignacion' => $data['asignacion'], 'proceso2027' => DotacionProceso2027Calculator::resumen($this->ee, 2027, $data),
        ])->render();
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new \DOMXPath($dom);
        $form = $xpath->query('//form[input[@name="necesidad_key" and @value="'.$this->need()['key'].'"]]')->item(0);
        $this->assertNotNull($form);
        $select = $xpath->query('.//select[@name="docente_rut"]', $form)->item(0);
        $this->assertFalse($select->hasAttribute('multiple'));
        $this->assertSame('', $select->getAttribute('data-fase-plan'));
        $this->assertSame(0, $xpath->query('.//input[@name="excepcion_prelacion"]', $form)->length);
        $this->assertStringContainsString('Elija un docente asociado a esta asignatura', $form->textContent);
        $this->assertStringContainsString('No se exige prelación ni justificación', $form->textContent);
        $this->assertSame(0, $xpath->query('.//option[@data-estamento="docente"]', $select)->length);
        $options = $this->catalogOptions($xpath, $select);
        $this->assertSame(2, $options->length);
        $this->assertSame('99000001-K', $options->item(0)->getAttribute('value'));
        $this->assertSame('99000002-K', $options->item(1)->getAttribute('value'));
    }

    private function catalogOptions(\DOMXPath $xpath, \DOMNode $scope): \DOMNodeList
    {
        $paths = [];
        foreach ($xpath->query('.//optgroup[@data-personal-catalogo]', $scope) as $reference) {
            $paths[] = '//template[@id="'.$reference->getAttribute('data-personal-catalogo').'"]//option[@data-estamento="docente"]';
        }
        return $xpath->query(implode(' | ', $paths), $scope);
    }

    public function test_libre_disposicion_rechaza_docente_no_asociado_a_la_asignatura(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('El docente no está asociado a esta asignatura');
        $this->store(['docente_rut' => '99000003-K']);
    }

    public function test_reasignacion_no_admite_docente_no_asociado_y_conserva_asignacion(): void
    {
        $this->store();
        $assignment = DotacionDocenteAsignacion::sole();
        $before = $assignment->getAttributes();
        try {
            app(DotacionAsignacionController::class)->update($this->request([
                'docente_rut' => '99000003-K', 'estamento_cobertura' => 'docente', 'horas_plan_pedagogicas' => 2,
            ]), $this->ee, $assignment);
            $this->fail('Una reasignación requiere un docente asociado a la asignatura.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('El docente no está asociado', $exception->getMessage());
        }
        $this->assertSame($before, $assignment->fresh()->getAttributes());
        $this->assertSame(1, DotacionDocenteAsignacion::count());
    }

    public function test_subtipo_enviado_no_exime_asignatura_obligatoria(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('El docente no está asociado');
        $this->store(['subtipo_asignacion' => 'libre_disposicion'], $this->need(false));
    }

    public function test_asignatura_obligatoria_conserva_titulares_primero(): void
    {
        $need = $this->need(false);
        DB::table('dotacion_docente_subsectores')->insert([
            'establecimiento_id' => $this->ee->id, 'anio' => 2027,
            'asignatura_key' => DotacionDocentesSubsector::keyParaNecesidad($need),
            'nivel' => 'parvularia', 'asignatura_nombre' => $need['titulo'],
            'docente_rut_normalizado' => '99000002K',
        ]);
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Esta asignatura aún tiene docentes');
        $this->store([], $need);
    }

    public function test_libre_seleccion_conserva_maximo_autorizado(): void
    {
        DotacionProceso2027Configuracion::first()->update(['max_horas_bloque_1' => 0]);
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('La asignación supera el máximo autorizado');
        $this->store();
    }

    public function test_libre_seleccion_conserva_saldo_individual(): void
    {
        DB::table('reemplazos_personal')->where('rut', '99000002-K')->update(['jornada' => 1, 'jornada_basica' => 1]);
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('dispone de 1 hora(s)');
        $this->store(['horas_plan_pedagogicas' => 6]);
    }

    public function test_libre_seleccion_conserva_cobertura_maxima_del_plan(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('La asignatura dispone de 6 hora(s) aula');
        $this->store(['horas_plan_pedagogicas' => 7]);
    }

    public function test_docente_fuera_del_establecimiento_no_puede_asignarse(): void
    {
        $response = $this->store(['docente_rut' => '99000099-K']);
        $this->assertTrue($response->getSession()->get('errors')->has('docente_rut'));
        $this->assertSame(0, DotacionDocenteAsignacion::count());
    }

    public static function needs(): array
    {
        return [
            'NT1 libre disposición con JEC' => ['NT1', 'plan_estudio', 'libre_disposicion', true, false, true],
            'NT2 libre disposición con JEC' => ['NT2', 'plan_estudio', 'libre_disposicion', true, false, true],
            'NT combinado libre disposición' => ['NT1', 'plan_estudio', 'curso_combinado', true, true, true],
            'NT combinado plan común' => ['NT1', 'plan_estudio', 'curso_combinado', true, false, false],
            'NT sin JEC' => ['NT1', 'plan_estudio', 'libre_disposicion', false, false, false],
            'básica libre disposición' => ['1B', 'plan_estudio', 'libre_disposicion', true, false, false],
            'NT asignatura obligatoria' => ['NT1', 'plan_estudio', 'plan_comun_formacion_general', true, false, false],
            'NT acompañamiento' => ['NT1', 'acompanamiento_parvularia', 'libre_disposicion', true, false, false],
        ];
    }

    #[DataProvider('needs')]
    public function test_excepcion_se_limita_a_necesidad_nt_de_libre_disposicion_con_jec(string $code, string $type, string $subtype, bool $jec, bool $combinedLd, bool $expected): void
    {
        $course = new EstablecimientoCurso(['regimen_jec' => $jec ? 'Con JEC' : 'Sin JEC']);
        $course->setRelation('curso', Curso::where('codigo', $code)->firstOrFail());
        $course->setRelation('planEstudio', null);
        $this->assertSame($expected, DotacionPlanTitularPrimero::permiteSeleccionLibre([
            'curso' => $course, 'tipo_asignacion' => $type, 'subtipo_asignacion' => $subtype,
            'curso_combinado' => $subtype === 'curso_combinado', 'curso_combinado_libre_disposicion' => $combinedLd,
        ]));
    }

    private function createCourse(string $code): EstablecimientoCurso
    {
        $catalog = Curso::where('codigo', $code)->firstOrFail();
        $plan = PlanEstudio::create([
            'curso_id' => $catalog->id, 'anio' => 2027, 'nombre_plan' => 'Plan sintético '.$code,
            'regimen_jec' => 'Con JEC', 'horas_semanales_total' => 38,
            'horas_semanales_subtotal' => 32, 'horas_semanales_libre_disposicion' => 6, 'activo' => true,
        ]);
        foreach ([['Núcleo sintético', 'plan_comun_formacion_general', 32], ['Deporte sintético', 'libre_disposicion', 6]] as [$name, $type, $hours]) {
            DB::table('planes_estudio_asignaturas')->insert([
                'plan_estudio_id' => $plan->id, 'asignatura' => $name, 'tipo_bloque' => $type, 'horas_semanales' => $hours,
            ]);
        }
        return EstablecimientoCurso::create([
            'establecimiento_id' => $this->ee->id, 'rbd' => $this->ee->rbd,
            'curso_id' => $catalog->id, 'plan_estudio_id' => $plan->id, 'anio' => 2027, 'letra' => 'A',
            'nombre_seccion' => $code.' sintético A', 'matricula' => 20, 'regimen_jec' => 'Con JEC', 'activo' => true,
        ]);
    }

    private function personal(string $rut, string $name, string $type, string $title): void
    {
        DB::table('reemplazos_personal')->insert([
            'establecimiento_id' => $this->ee->id, 'rbd' => $this->ee->rbd,
            'rut' => $rut, 'nombre' => $name, 'anio' => 2026, 'mes' => 8, 'jornada' => 44,
            'jornada_basica' => 44, 'tipocontrato' => $type, 'estatuto' => 'DOCENTE', 'escalafon' => 'DOCENTE', 'row_hash' => 'synthetic-'.$rut,
        ]);
        DB::table('declaracion_sostenedores')->insert([
            'rbd' => $this->ee->rbd, 'rut' => $rut, 'nombres' => $name,
            'nombre_titulo' => $title, 'nombre_funcion' => 'DOCENTE', 'estamento' => 'DOCENTE', 'horas_contratadas' => 44,
        ]);
    }

    private function configureStages(): void
    {
        $process = DotacionProceso2027Calculator::resumen($this->ee, 2027);
        DotacionProceso2027Configuracion::first()->update([
            'funciones_normativas' => collect($process['funciones_normativas'])->mapWithKeys(fn ($f) => [$f['key'] => false])->all(),
        ]);
        foreach ($process['docentes_subsector']['asignaturas'] as $subject) {
            DB::table('dotacion_docente_subsectores')->updateOrInsert([
                'establecimiento_id' => $this->ee->id, 'anio' => 2027,
                'asignatura_key' => $subject['key'], 'docente_rut_normalizado' => '99000001K',
            ], ['nivel' => 'parvularia', 'asignatura_nombre' => $subject['nombre']]);
        }
    }

    private function need(bool $ld = true): array
    {
        $items = data_get(DotacionEstablecimientoCalculator::build($this->ee, 2027), 'asignacion.necesidades.plan_estudio');
        return collect($items)->first(fn ($item) => DotacionPlanTitularPrimero::permiteSeleccionLibre($item) === $ld);
    }

    private function associate(string $rut): void
    {
        $need = $this->need();
        DB::table('dotacion_docente_subsectores')->insert([
            'establecimiento_id' => $this->ee->id, 'anio' => 2027,
            'asignatura_key' => DotacionDocentesSubsector::keyParaNecesidad($need),
            'nivel' => 'parvularia', 'asignatura_nombre' => $need['titulo'],
            'docente_rut_normalizado' => $rut,
        ]);
    }

    private function store(array $overrides = [], ?array $need = null): \Illuminate\Http\RedirectResponse
    {
        $need ??= $this->need();
        return app(DotacionAsignacionController::class)->store($this->request(array_merge([
            'anio' => 2027, 'docente_rut' => '99000002-K', 'estamento_cobertura' => 'docente',
            'tipo_asignacion' => 'plan_estudio', 'subtipo_asignacion' => $need['subtipo_asignacion'],
            'necesidad_key' => $need['key'], 'establecimiento_curso_id' => $need['establecimiento_curso_id'],
            'dotacion_curso_combinado_id' => $need['dotacion_curso_combinado_id'] ?? null,
            'dotacion_curso_combinado_asignatura_id' => $need['dotacion_curso_combinado_asignatura_id'] ?? null,
            'plan_estudio_id' => $need['plan_estudio_id'], 'asignatura_nombre' => $need['titulo'],
            'horas_plan_pedagogicas' => 2, 'subvencion' => 'General',
        ], $overrides)), $this->ee);
    }

    private function request(array $data): Request
    {
        $request = Request::create('/asignaciones-sinteticas', 'POST', $data);
        $request->setLaravelSession($this->app['session.store']);
        $request->setUserResolver(fn () => auth()->user());
        $this->app->instance('request', $request);
        return $request;
    }

    private function resetCalculators(): void
    {
        foreach ([DotacionEstablecimientoCalculator::class, DotacionAsignacionCalculator::class] as $class) {
            foreach (['schemaTableCache', 'schemaColumnCache'] as $property) {
                (new ReflectionProperty($class, $property))->setValue(null, []);
            }
        }
        (new ReflectionProperty(DocenteHorasNoLectivasCalculator::class, 'proportionRowsCache'))->setValue(null, []);
        DocenteHorasNoLectivasCalculator::clearExceptionCache();
        DotacionCursoCombinadoCalculator::clearCache();
    }

    private function planConNoRegido(): array
    {
        Schema::table('reemplazos_personal', fn (Blueprint $table) => $table->string('tramo')->nullable());
        DB::table('reemplazos_personal')->update(['tramo' => 'Avanzado']);
        DB::table('reemplazos_personal')->where('rut', '99000002-K')->update(['tramo' => 'No Regido Ley 20903']);
        $this->resetCalculators();
        return $this->basicSubject('Matemática');
    }

    public function test_no_regido_contrata_se_asigna_antes_de_titular_avanzado_y_puede_editarse(): void
    {
        $need = $this->planConNoRegido();
        $this->store([], $need);
        $assignment = DotacionDocenteAsignacion::sole();
        $this->assertSame('99000002K', $assignment->docente_rut_normalizado);
        $this->assertGreaterThan(0, $assignment->horas_contrato);
        app(DotacionAsignacionController::class)->update($this->request([
            'docente_rut' => '99000002-K', 'horas_plan_pedagogicas' => 3,
        ]), $this->ee, $assignment);
        $this->assertSame('99000002K', $assignment->fresh()->docente_rut_normalizado);
        $this->assertEquals(3, $assignment->fresh()->horas_plan_pedagogicas);
    }

    public function test_no_regido_contrata_bloquea_titular_avanzado_con_saldo_suficiente(): void
    {
        $need = $this->planConNoRegido();
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Existen docentes de prioridad superior');
        $this->store(['docente_rut' => '99000001-K'], $need);
    }

    public function test_enviar_tramo_no_regido_en_formulario_no_otorga_prioridad(): void
    {
        $need = $this->planConNoRegido();
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Seleccione un docente asociado con saldo titular');
        $this->store(['docente_rut' => '99000003-K', 'tramo' => 'No Regido Ley 20903'], $need);
    }

    public function test_nuevo_grupo_no_elimina_asociacion_y_tampoco_bloquea_libre_disposicion_nt(): void
    {
        $need = $this->planConNoRegido();
        DB::table('dotacion_docente_subsectores')->where('asignatura_key', DotacionDocentesSubsector::keyParaNecesidad($need))
            ->where('docente_rut_normalizado', '99000002K')->delete();
        try {
            $this->store([], $need);
            $this->fail('El grupo no permite asignar un docente sin asociación.');
        } catch (ValidationException $exception) { $this->assertStringContainsString('no está asociado', $exception->getMessage()); }
        $this->associate('99000003K');
        $this->store(['docente_rut' => '99000003-K']);
        $this->assertSame('99000003K', DotacionDocenteAsignacion::sole()->docente_rut_normalizado);
    }

    public function test_selector_muestra_no_regido_contrata_antes_de_avanzado_y_saldo_correcto(): void
    {
        $need = $this->planConNoRegido();
        $xpath = $this->assignmentXpath();
        $form = $xpath->query('//form[input[@name="necesidad_key" and @value="'.$need['key'].'"]]')->item(0);
        $this->assertNotNull($form);
        $select = $xpath->query('.//select[@name="docente_rut"]', $form)->item(0);
        $this->assertSame('preferente', $select->getAttribute('data-fase-plan'));
        $options = $this->catalogOptions($xpath, $select);
        $this->assertSame(2, $options->length);
        $this->assertSame('99000002-K', $options[0]->getAttribute('value'));
        $this->assertStringContainsString('No Regido Ley 20903', $options[0]->getAttribute('data-prioridad-label'));
        $this->assertSame('44', $options[0]->getAttribute('data-fase-disponible'));
        $this->assertSame('0', $options[0]->getAttribute('data-titular-disponible'));
        $this->assertSame('99000001-K', $options[1]->getAttribute('value'));
        $this->assertStringContainsString('Prioridad No Regido Ley 20903', $form->textContent);
    }
}
