<?php

namespace Tests\Feature;

use App\Exports\DescuentosCgrMensualExport;
use App\Http\Controllers\Remuneraciones\DescuentoCgrController;
use App\Http\Middleware\CoordinarEscrituraPadron;
use App\Http\Middleware\EnsureModuleAccess;
use App\Mail\DescuentoCgrEtapaMail;
use App\Http\Requests\Remuneraciones\GuardarDescuentoCgrRequest;
use App\Models\DescuentoCgr;
use App\Models\DescuentoCgrNotificacion;
use App\Models\UtmValor;
use App\Services\Remuneraciones\CronogramaDescuentoCgrService;
use App\Services\Remuneraciones\DescuentoCgrPdfService;
use App\Services\Remuneraciones\DescuentoCgrWorkflowService;
use App\Services\Remuneraciones\DescuentoCgrCertificadoService;
use App\Services\Remuneraciones\DescuentoCgrExpedienteService;
use App\Services\Remuneraciones\ReemplazoPersonalRutService;
use App\Services\Remuneraciones\UtmImportService;
use App\Support\ModuleRegistry;
use App\Support\SlepUiRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\IsolatedSecurityTestCase;

class DescuentosCgrModuleTest extends IsolatedSecurityTestCase
{
    private const MIGRACION_OBSERVACIONES = '2026_11_26_120000_create_descuentos_cgr_observaciones_table.php';
    private const MIGRACION_INTERES = '2026_12_07_120000_add_certificado_interes_nominal_to_descuentos_cgr.php';
    private const MIGRACION_CORTE = '2026_12_15_120000_add_certificado_interes_desde_to_descuentos_cgr.php';

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('roles')->insert([
            ['id' => 4, 'name' => 'auditoria_slep', 'guard_name' => 'web'],
            ['id' => 5, 'name' => 'funcionario_slep', 'guard_name' => 'web'],
            ['id' => 6, 'name' => 'funcionario_daf', 'guard_name' => 'web'],
        ]);

        Schema::dropIfExists('utm_valores');
        Schema::create('utm_valores', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('anio');
            $table->unsignedTinyInteger('mes');
            $table->decimal('valor', 12, 2);
            $table->unsignedBigInteger('creado_por_id')->nullable();
            $table->unsignedBigInteger('actualizado_por_id')->nullable();
            $table->timestamps();
            $table->unique(['anio', 'mes']);
        });

        Schema::dropIfExists('reemplazos_personal');
        Schema::create('reemplazos_personal', function (Blueprint $table) {
            $table->id();
            $table->string('rut', 20);
            $table->string('nombre');
            $table->unsignedSmallInteger('anio');
            $table->unsignedTinyInteger('mes');
            $table->timestamps();
        });

        Schema::dropIfExists('funcionarios_ac_autorizados');
        Schema::create('funcionarios_ac_autorizados', function (Blueprint $table) {
            $table->id();
            $table->string('periodo_nomina', 20)->nullable();
            $table->string('run_normalizado', 30)->nullable();
            $table->string('rut_normalizado', 30)->nullable();
            $table->string('nombres', 180)->nullable();
            $table->string('apellido_paterno', 120)->nullable();
            $table->string('apellido_materno', 120)->nullable();
            $table->timestamps();
        });

        Schema::dropIfExists('descuentos_cgr_documentos_mensuales');
        Schema::dropIfExists('descuentos_cgr');
        Schema::create('descuentos_cgr', function (Blueprint $table) {
            $table->id();
            $table->string('rut', 12);
            $table->string('nombre');
            $table->string('origen_funcionario', 30)->nullable()->index();
            $table->string('estado', 32)->default('ingresado');
            $table->string('institucion_reintegro')->nullable();
            $table->string('estamento_funcionario')->nullable();
            $table->timestamp('enviado_finanzas_en')->nullable();
            $table->timestamp('enviado_auditoria_en')->nullable();
            $table->timestamp('cerrado_en')->nullable();
            $table->timestamp('certificado_generado_en')->nullable();
            $table->unsignedBigInteger('certificado_generado_por_id')->nullable();
            $table->decimal('certificado_residuo_utm_aceptado', 14, 4)->nullable();
            $table->string('certificado_firmado_path')->nullable();
            $table->string('certificado_firmado_nombre')->nullable();
            $table->timestamp('certificado_firmado_en')->nullable();
            $table->unsignedBigInteger('certificado_firmado_por_id')->nullable();
            $table->string('numero_resolucion', 100);
            $table->string('numero_resolucion_clave', 100)->nullable()->unique();
            $table->date('fecha_resolucion')->nullable();
            $table->unsignedBigInteger('deuda_definitiva_pesos');
            $table->decimal('deuda_equivalente_utm', 14, 4);
            $table->decimal('cuota_utm', 14, 4);
            $table->unsignedSmallInteger('numero_cuotas');
            $table->decimal('tasa_interes_anual', 8, 4);
            $table->decimal('tasa_interes_mensual', 8, 4);
            $table->date('fecha_primer_descuento');
            $table->string('resolucion_pdf_path')->nullable();
            $table->string('resolucion_pdf_nombre')->nullable();
            $table->unsignedBigInteger('resolucion_pdf_tamano')->nullable();
            $table->text('observaciones')->nullable();
            $table->string('codigo_verificacion', 40)->nullable()->unique();
            $table->char('documento_hash', 64)->nullable();
            $table->timestamp('documento_emitido_en')->nullable();
            $table->unsignedBigInteger('creado_por_id')->nullable();
            $table->unsignedBigInteger('actualizado_por_id')->nullable();
            $table->timestamps();
        });

        Schema::create('descuentos_cgr_archivos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('descuento_cgr_id');
            $table->unsignedSmallInteger('numero_cuota');
            $table->string('tipo', 32);
            $table->uuid('grupo_archivo');
            $table->string('path');
            $table->string('nombre_original');
            $table->unsignedBigInteger('tamano');
            $table->string('folio')->nullable();
            $table->date('fecha_reintegro')->nullable();
            $table->unsignedBigInteger('monto_reintegro_pesos')->nullable();
            $table->unsignedBigInteger('cargado_por_id')->nullable();
            $table->timestamps();
            $table->unique(['descuento_cgr_id', 'numero_cuota', 'tipo']);
        });

        Schema::create('descuentos_cgr_notificaciones', function (Blueprint $table) {
            $table->id();
            $table->string('evento', 32)->unique();
            $table->text('correos_adicionales')->nullable();
            $table->timestamps();
        });

        Schema::create('descuentos_cgr_documentos_mensuales', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('descuento_cgr_id');
            $table->unsignedSmallInteger('numero_cuota');
            $table->date('periodo');
            $table->string('codigo_verificacion', 40)->unique();
            $table->char('documento_hash', 64);
            $table->timestamp('documento_emitido_en');
            $table->timestamps();
            $table->unique(['descuento_cgr_id', 'numero_cuota']);
        });
        (require database_path('migrations/'.self::MIGRACION_OBSERVACIONES))->up();
        (require database_path('migrations/'.self::MIGRACION_INTERES))->up();
        (require database_path('migrations/'.self::MIGRACION_CORTE))->up();
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('descuentos_cgr_observaciones');
        Schema::dropIfExists('descuentos_cgr_notificaciones');
        Schema::dropIfExists('descuentos_cgr_archivos');
        Schema::dropIfExists('descuentos_cgr_documentos_mensuales');
        Schema::dropIfExists('descuentos_cgr');
        Schema::dropIfExists('funcionarios_ac_autorizados');
        Schema::dropIfExists('reemplazos_personal');
        Schema::dropIfExists('utm_valores');
        parent::tearDown();
    }

    public function test_cronograma_finalizado_historico_conserva_el_calculo_anterior(): void
    {
        foreach ([2 => 69611, 3 => 69889, 4 => 69889, 5 => 70588] as $mes => $valor) {
            UtmValor::create(['anio' => 2026, 'mes' => $mes, 'valor' => $valor]);
        }

        $descuento = new DescuentoCgr([
            'estado' => 'cerrado',
            'deuda_definitiva_pesos' => 568000,
            'deuda_equivalente_utm' => 8.2240,
            'cuota_utm' => 2.0560,
            'numero_cuotas' => 4,
            'tasa_interes_mensual' => 1.0,
            'fecha_primer_descuento' => '2026-02-01',
        ]);

        $resultado = app(CronogramaDescuentoCgrService::class)->calcular($descuento);

        $this->assertCount(4, $resultado['filas']);
        $this->assertSame([], $resultado['utm_faltantes']);
        $this->assertEqualsWithDelta(0.0, $resultado['saldo_final_utm'], 0.000001);
        $this->assertEqualsWithDelta(575632.712, $resultado['totales']['capital_pesos'], 0.000001);
        $this->assertEqualsWithDelta(14360.68712, $resultado['totales']['interes_pesos'], 0.000001);
        $this->assertEqualsWithDelta(589993.39912, $resultado['totales']['descuento_pesos'], 0.000001);
    }

    public function test_cronograma_aplica_el_saldo_nominal_en_todas_las_etapas_abiertas(): void
    {
        foreach ([2026 => [12 => 47396], 2027 => [1 => 47538, 9 => 48305]] as $anio => $valores) {
            foreach ($valores as $mes => $valor) {
                UtmValor::create(['anio' => $anio, 'mes' => $mes, 'valor' => $valor]);
            }
        }

        $cronograma = app(CronogramaDescuentoCgrService::class);
        foreach (['ingresado', 'descuentos_realizados', 'en_auditoria'] as $estado) {
            $registro = $this->crearDescuento([
                'estado' => $estado,
                'numero_resolucion' => 'NOMINAL-'.$estado,
                'deuda_definitiva_pesos' => 1000000,
                'deuda_equivalente_utm' => 21.1412,
                'cuota_utm' => 2.1141,
                'numero_cuotas' => 10,
                'fecha_primer_descuento' => '2026-12-01',
            ])->refresh();
            $calculo = $cronograma->calcular($registro);

            $this->assertSame([10000.0, 9000.0, 8000.0, 7000.0, 6000.0, 5000.0, 4000.0, 3000.0, 2000.0, 1000.0], array_column($calculo['filas'], 'interes_pesos'));
            $this->assertSame(100200.0, $calculo['filas'][0]['capital_pesos']);
            $this->assertSame(110200.0, $calculo['filas'][0]['descuento_pesos']);
            $this->assertSame(109500.0, $calculo['filas'][1]['descuento_pesos']);
            $this->assertSame(103122.0, $calculo['filas'][9]['descuento_pesos']);
            $this->assertSame(20000.0, $calculo['totales']['interes_pesos']);
            $this->assertSame(0.0002, $calculo['saldo_final_utm']);
            $this->assertSame($registro->getAttributes(), $registro->fresh()->getAttributes());
        }
    }

    public function test_cronograma_redondea_el_capital_y_el_interes_al_peso_antes_de_sumarlos(): void
    {
        UtmValor::create(['anio' => 2026, 'mes' => 12, 'valor' => 69500]);
        $descuento = $this->crearDescuento([
            'fecha_primer_descuento' => '2026-12-01',
            'deuda_definitiva_pesos' => 1050,
            'deuda_equivalente_utm' => 0.001,
            'cuota_utm' => 0.001,
        ]);

        $fila = app(CronogramaDescuentoCgrService::class)->calcular($descuento)['filas'][0];
        $this->assertSame(70.0, $fila['capital_pesos']);
        $this->assertSame(11.0, $fila['interes_pesos']);
        $this->assertSame(81.0, $fila['descuento_pesos']);
    }

    public function test_cronograma_marca_periodos_sin_utm_sin_inventar_montos_en_pesos(): void
    {
        UtmValor::create(['anio' => 2026, 'mes' => 12, 'valor' => 69611]);

        $resultado = app(CronogramaDescuentoCgrService::class)->calcular(new DescuentoCgr([
            'deuda_definitiva_pesos' => 284000,
            'deuda_equivalente_utm' => 4.112,
            'cuota_utm' => 2.056,
            'numero_cuotas' => 2,
            'tasa_interes_mensual' => 1,
            'fecha_primer_descuento' => '2026-12-01',
        ]));

        $this->assertSame(['01-2027'], $resultado['utm_faltantes']);
        $this->assertNull($resultado['filas'][1]['capital_pesos']);
        $this->assertSame(1420.0, $resultado['filas'][1]['interes_pesos']);
        $this->assertNull($resultado['filas'][1]['descuento_pesos']);
        $this->assertTrue($resultado['filas'][1]['pendiente_utm']);
    }

    public function test_excedente_sin_pdf_se_rebaja_una_vez_desde_diciembre_y_coincide_con_las_nominas(): void
    {
        foreach ([10 => 71500, 11 => 72000, 12 => 74000] as $mes => $valor) {
            UtmValor::create(['anio' => 2026, 'mes' => $mes, 'valor' => $valor]);
        }
        UtmValor::create(['anio' => 2027, 'mes' => 1, 'valor' => 75000]);
        $registro = $this->crearDescuento([
            'fecha_primer_descuento' => '2026-10-01', 'numero_cuotas' => 4,
            'deuda_definitiva_pesos' => 280000, 'deuda_equivalente_utm' => 4, 'cuota_utm' => 1,
        ]);
        $servicio = app(CronogramaDescuentoCgrService::class);
        $calculo = $servicio->calcular($registro);
        $this->assertSame([2860.0, 2160.0, 1280.0, 700.0], array_column($calculo['filas'], 'interes_pesos'));
        $this->assertSame([60, 60, 0, 0], array_column($calculo['filas'], 'excedente_pesos'));
        $this->assertSame([0, 0, 120, 0], array_column($calculo['filas'], 'abono_pesos'));
        $this->assertSame([74360.0, 74160.0, 75280.0, 75700.0], array_column($calculo['filas'], 'descuento_pesos'));
        $this->assertSame(299500.0, $calculo['totales']['descuento_pesos']);
        $this->assertSame(0, $calculo['ajuste']['pendiente_pesos']);
        $this->assertSame($calculo['ajuste'], $servicio->calcular($registro->fresh())['ajuste']);

        $this->withoutMiddleware([EnsureModuleAccess::class, CoordinarEscrituraPadron::class]);
        $this->withoutVite();
        $this->actingAs($this->testUser(1, 5));
        $this->get(route('descuentos-cgr.index'))->assertOk()->assertSee('Excedente de interés $120');
        $this->get(route('descuentos-cgr.show', $registro))->assertOk()
            ->assertSee('Excedente $60')->assertSee('Abono −$120')->assertSee('$75.280');
        $periodo = CarbonImmutable::create(2026, 12, 1);
        $mensual = app(DescuentosCgrMensualExport::class);
        $libro = $mensual->workbook($mensual->rowsForPeriod($periodo), $periodo);
        $hoja = $libro->getActiveSheet();
        $this->assertSame(1280.0, $hoja->getCell('K2')->getValue());
        $this->assertSame(1400.0, $hoja->getCell('Q2')->getValue());
        $this->assertSame(75280.0, $hoja->getCell('L2')->getValue());
        $this->assertSame(120, $hoja->getCell('O2')->getValue());
        $libro->disconnectWorksheets();

        $respuesta = $this->get(route('descuentos-cgr.index', ['estado' => 'ingresado', 'exportar_etapa' => 1]))->assertOk();
        $etapa = $this->leerExcelEtapa($respuesta->streamedContent());
        $this->assertSame(120, $etapa->getSheet(0)->getCell('X2')->getValue());
        $this->assertSame(120, $etapa->getSheet(0)->getCell('Y2')->getValue());
        $this->assertSame(60, $etapa->getSheet(1)->getCell('O3')->getValue());
        $this->assertSame(120, $etapa->getSheet(1)->getCell('P4')->getValue());
        $this->assertSame(75280, $etapa->getSheet(1)->getCell('M4')->getValue());
        $etapa->disconnectWorksheets();

        $pdf = app(DescuentoCgrPdfService::class);
        $diciembre = $pdf->generarMensual($registro, 3);
        $this->assertSame(75280.0, $diciembre['fila']['descuento_pesos']);
        $this->assertTrue($pdf->verificarIntegridadMensual($diciembre['documento'])['integro']);
        UtmValor::query()->where(['anio' => 2026, 'mes' => 11])->update(['valor' => 73000]);
        $this->assertFalse($pdf->verificarIntegridadMensual($diciembre['documento']->fresh())['integro']);
    }

    public function test_solo_suma_diferencias_positivas_con_utm_y_respeta_los_cierres_anteriores(): void
    {
        UtmValor::create(['anio' => 2026, 'mes' => 9, 'valor' => 65000]);
        UtmValor::create(['anio' => 2026, 'mes' => 11, 'valor' => 72000]);
        $registro = $this->crearDescuento([
            'fecha_primer_descuento' => '2026-09-01', 'numero_cuotas' => 4, 'estado' => 'descuentos_realizados',
            'deuda_definitiva_pesos' => 280000, 'deuda_equivalente_utm' => 4, 'cuota_utm' => 1,
        ]);
        $servicio = app(CronogramaDescuentoCgrService::class);
        $resultado = $servicio->calcular($registro);
        $this->assertSame([2600.0, null, 1440.0, 660.0], array_column($resultado['filas'], 'interes_pesos'));
        $this->assertSame(40, $resultado['ajuste']['excedente_pesos']);
        $this->assertSame(40, $resultado['ajuste']['abono_pesos']);
        $this->assertNull($resultado['filas'][3]['descuento_pesos']);
        UtmValor::create(['anio' => 2026, 'mes' => 12, 'valor' => 73000]);
        $this->assertSame(73660.0, $servicio->calcular($registro)['filas'][3]['descuento_pesos']);

        $registro->estado = 'cerrado';
        $historico = $servicio->calcular($registro);
        $this->assertSame(73730.0, $historico['filas'][3]['descuento_pesos']);
        $this->assertSame(0, $historico['ajuste']['excedente_pesos']);
        $registro->certificado_interes_nominal = true;
        $nominal = $servicio->calcular($registro);
        $this->assertSame([2800.0, 2100.0, 1400.0, 700.0], array_column($nominal['filas'], 'interes_pesos'));
        $this->assertSame(73700.0, $nominal['filas'][3]['descuento_pesos']);
        $this->assertSame(0, $nominal['ajuste']['abono_pesos']);
    }

    public function test_excedente_sin_cuota_en_diciembre_queda_pendiente_y_no_cambia_noviembre(): void
    {
        UtmValor::create(['anio' => 2026, 'mes' => 11, 'valor' => 71000]);
        $registro = $this->crearDescuento([
            'fecha_primer_descuento' => '2026-11-01', 'deuda_definitiva_pesos' => 70000,
            'deuda_equivalente_utm' => 1, 'cuota_utm' => 1,
        ]);
        $resultado = app(CronogramaDescuentoCgrService::class)->calcular($registro);
        $this->assertSame(71710.0, $resultado['filas'][0]['descuento_pesos']);
        $this->assertSame(10, $resultado['ajuste']['pendiente_pesos']);
        $this->assertSame(0, $resultado['ajuste']['abono_pesos']);
        $this->assertNull($resultado['ajuste']['abono_diciembre_pesos']);
    }

    public function test_el_abono_solo_reduce_intereses_y_arrastra_el_saldo_hasta_agotarlo_o_terminar_el_cronograma(): void
    {
        UtmValor::create(['anio' => 2026, 'mes' => 11, 'valor' => 120000]);
        UtmValor::create(['anio' => 2026, 'mes' => 12, 'valor' => 71000]);
        UtmValor::create(['anio' => 2027, 'mes' => 1, 'valor' => 72000]);
        $registro = $this->crearDescuento([
            'fecha_primer_descuento' => '2026-11-01', 'numero_cuotas' => 3,
            'deuda_definitiva_pesos' => 210000, 'deuda_equivalente_utm' => 3, 'cuota_utm' => 1,
        ]);
        $servicio = app(CronogramaDescuentoCgrService::class);
        $calculo = $servicio->calcular($registro);
        $filas = $calculo['filas'];
        $this->assertSame([1500, 0, 0], array_column($filas, 'excedente_pesos'));
        $this->assertSame([0, 1400, 100], array_column($filas, 'abono_pesos'));
        $this->assertSame([1500, 100, 0], array_column($filas, 'saldo_favor_final_pesos'));
        $this->assertSame([3600.0, 0.0, 600.0], array_column($filas, 'interes_pesos'));
        $this->assertSame([123600.0, 71000.0, 72600.0], array_column($filas, 'descuento_pesos'));
        $this->assertSame(4200.0, $calculo['totales']['interes_pesos']);
        $this->assertSame(267200.0, $calculo['totales']['descuento_pesos']);
        $this->assertSame($calculo['ajuste'], $servicio->ajustesParaListado(collect([$registro]))[$registro->id]);
        $this->assertSame(0, $calculo['ajuste']['pendiente_pesos']);

        // Si incluso el último interés resulta insuficiente, no se rebaja el capital.
        UtmValor::query()->where(['anio' => 2026, 'mes' => 11])->update(['valor' => 150000]);
        $exceso = $servicio->calcular($registro);
        $this->assertSame(300, $exceso['ajuste']['pendiente_pesos']);
        $this->assertSame(72000.0, $exceso['filas'][2]['descuento_pesos']);
        $this->assertSame(0.0, $exceso['filas'][2]['interes_pesos']);
        $this->assertSame(0.0, $exceso['saldo_final_utm']);
        $pdf = app(DescuentoCgrPdfService::class);
        $this->assertStringStartsWith('%PDF', $pdf->generar($registro));
        $enero = $pdf->generarMensual($registro, 3);
        $this->assertSame(300, $enero['fila']['saldo_favor_final_pesos']);
        $this->assertTrue($pdf->verificarIntegridadMensual($enero['documento'])['integro']);
        UtmValor::query()->where(['anio' => 2026, 'mes' => 11])->update(['valor' => 151000]);
        $this->assertFalse($pdf->verificarIntegridadMensual($enero['documento']->fresh())['integro']);
    }

    public function test_importacion_utm_es_atomica_frente_a_periodos_duplicados(): void
    {
        UtmValor::create(['anio' => 2026, 'mes' => 2, 'valor' => 69611]);
        $ruta = tempnam(sys_get_temp_dir(), 'utm_test_');
        file_put_contents($ruta, "ANIO,MES,VALOR_UTM\n2026,3,69889\n2026,2,69611\n");
        $archivo = new UploadedFile($ruta, 'valores.csv', 'text/csv', null, true);

        try {
            app(UtmImportService::class)->importar($archivo, 1);
            $this->fail('La importación debió rechazar el periodo existente.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('2026-02', implode(' ', $exception->errors()['archivo']));
        } finally {
            @unlink($ruta);
        }

        $this->assertDatabaseMissing('utm_valores', ['anio' => 2026, 'mes' => 3]);
    }

    public function test_busqueda_normaliza_rut_con_puntos_y_obtiene_nombre_del_periodo_mas_reciente(): void
    {
        \App\Models\ReemplazoPersonal::create([
            'rut' => '12345678-5',
            'nombre' => 'Persona Ejemplo Anterior',
            'anio' => 2025,
            'mes' => 12,
        ]);
        \App\Models\ReemplazoPersonal::create([
            'rut' => '12345678-5',
            'nombre' => '  Persona   Ejemplo   Vigente  ',
            'anio' => 2026,
            'mes' => 8,
        ]);

        $resultado = app(ReemplazoPersonalRutService::class)->buscar('12.345.678-5');

        $this->assertSame('12345678-5', $resultado['rut']);
        $this->assertSame('Persona Ejemplo Vigente', $resultado['nombre']);
        $this->assertSame('2026-08', $resultado['periodo']);
        $this->assertSame('el padrón de reemplazos personal', $resultado['fuente']);
        $this->assertSame(ReemplazoPersonalRutService::ORIGEN_ESTABLECIMIENTO, $resultado['origen']);
    }

    public function test_busqueda_prioriza_funcionario_ac_y_admite_run_normalizado_historico(): void
    {
        \App\Models\ReemplazoPersonal::create([
            'rut' => '12345678-5',
            'nombre' => 'Nombre desde reemplazos personal',
            'anio' => 2026,
            'mes' => 8,
        ]);

        DB::table('funcionarios_ac_autorizados')->insert([
            'periodo_nomina' => '2026-08',
            'run_normalizado' => '123456785',
            'nombres' => '  Persona   Administración ',
            'apellido_paterno' => ' Central ',
            'apellido_materno' => ' Autorizada ',
        ]);

        $resultado = app(ReemplazoPersonalRutService::class)->buscar('12.345.678-5');

        $this->assertSame('12345678-5', $resultado['rut']);
        $this->assertSame('Persona Administración Central Autorizada', $resultado['nombre']);
        $this->assertSame('2026-08', $resultado['periodo']);
        $this->assertSame('funcionarios autorizados de Administración Central', $resultado['fuente']);
        $this->assertSame(ReemplazoPersonalRutService::ORIGEN_ADMINISTRACION_CENTRAL, $resultado['origen']);
    }

    public function test_busqueda_funcionario_ac_usa_rut_normalizado_del_esquema_actual(): void
    {
        DB::table('funcionarios_ac_autorizados')->insert([
            'rut_normalizado' => '111111111',
            'nombres' => 'Nombre',
            'apellido_paterno' => 'Apellido Uno',
            'apellido_materno' => 'Apellido Dos',
        ]);

        $resultado = app(ReemplazoPersonalRutService::class)->buscar('11.111.111-1');

        $this->assertSame('Nombre Apellido Uno Apellido Dos', $resultado['nombre']);
        $this->assertNull($resultado['periodo']);
    }

    public function test_rutas_permisos_y_navegacion_del_modulo(): void
    {
        foreach (['descuentos-cgr.index', 'descuentos-cgr.create', 'descuentos-cgr.funcionario.buscar', 'descuentos-cgr.destroy', 'descuentos-cgr.informe.pdf', 'descuentos-cgr.cronograma.pdf', 'descuentos-cgr.utm.index', 'descuentos-cgr.utm.importar'] as $nombre) {
            $ruta = app('router')->getRoutes()->getByName($nombre);
            $middlewares = implode('|', $ruta?->gatherMiddleware() ?? []);
            $this->assertNotNull($ruta, "No se encontró la ruta {$nombre}.");
            $this->assertStringContainsString('ensure.role:admin|funcionario_slep', $middlewares);
        }

        $this->assertSame('Remuneraciones', ModuleRegistry::defaultMeta('descuentos-cgr')['section']);
        $this->assertSame('Descuentos CGR', ModuleRegistry::defaultMeta('descuentos-cgr')['name']);

        $usuario = new class
        {
            public function can(string $permission): bool
            {
                return false;
            }

            public function canModule(string $module, ?string $role = null): bool
            {
                return false;
            }
        };
        $grupos = SlepUiRegistry::menuGroups($usuario, 'funcionario_slep');
        $labels = collect($grupos)->flatten(1)->pluck('label');
        $this->assertArrayHasKey('Remuneraciones', $grupos);
        $this->assertContains('Descuentos CGR', $labels);
        $this->assertContains('Valores UTM', $labels);
    }

    public function test_listado_filtra_tipo_de_funcionario_y_busca_por_nombre_o_rut(): void
    {
        $administracionCentral = $this->crearDescuento([
            'nombre' => 'Ana Administración Central',
            'rut' => '12345678-5',
            'numero_resolucion' => 'CGR-AC-2026',
            'origen_funcionario' => ReemplazoPersonalRutService::ORIGEN_ADMINISTRACION_CENTRAL,
        ]);
        $establecimiento = $this->crearDescuento([
            'nombre' => 'Bruno Escuela Ejemplo',
            'rut' => '11111111-1',
            'numero_resolucion' => 'CGR-EST-2026',
            'origen_funcionario' => ReemplazoPersonalRutService::ORIGEN_ESTABLECIMIENTO,
        ]);
        $this->crearDescuento([
            'nombre' => 'Registro Histórico',
            'rut' => '99999999-9',
            'numero_resolucion' => 'CGR-HIST-2026',
            'origen_funcionario' => null,
        ]);

        $vistaAc = app(DescuentoCgrController::class)->index(Request::create('/descuentos-cgr', 'GET', [
            'origen' => ReemplazoPersonalRutService::ORIGEN_ADMINISTRACION_CENTRAL,
            'buscar' => 'Ana',
        ]));
        $this->assertSame([$administracionCentral->id], $vistaAc->getData()['descuentos']->pluck('id')->all());
        $this->assertStringContainsString('Administración Central', $vistaAc->render());
        $this->assertStringNotContainsString('Exportar Excel mensual', $vistaAc->render());

        $vistaEstablecimiento = app(DescuentoCgrController::class)->index(Request::create('/descuentos-cgr', 'GET', [
            'origen' => ReemplazoPersonalRutService::ORIGEN_ESTABLECIMIENTO,
            'buscar' => '11.111.111-1',
        ]));
        $this->assertSame([$establecimiento->id], $vistaEstablecimiento->getData()['descuentos']->pluck('id')->all());

        $vistaSinClasificar = app(DescuentoCgrController::class)->index(Request::create('/descuentos-cgr', 'GET', [
            'origen' => 'sin_clasificar',
        ]));
        $this->assertSame(['Registro Histórico'], $vistaSinClasificar->getData()['descuentos']->pluck('nombre')->all());
    }

    public function test_listado_filtra_ultimo_mes_y_mes_de_cualquier_cuota_incluso_al_cruzar_de_anio(): void
    {
        $cruzaAnio = $this->crearDescuento([
            'numero_resolucion' => 'CRUZA-2025',
            'fecha_primer_descuento' => '2025-11-01',
            'numero_cuotas' => 3,
        ]);
        $soloEnero = $this->crearDescuento([
            'numero_resolucion' => 'ENERO-2026',
            'fecha_primer_descuento' => '2026-01-01',
            'numero_cuotas' => 1,
        ]);
        $posterior = $this->crearDescuento([
            'numero_resolucion' => 'FEBRERO-2026',
            'fecha_primer_descuento' => '2026-02-01',
            'numero_cuotas' => 2,
        ]);

        $ultimoEnero = app(DescuentoCgrController::class)->index(Request::create('/descuentos-cgr', 'GET', ['ultimo_mes' => '2026-01']));
        $this->assertEqualsCanonicalizing([$cruzaAnio->id, $soloEnero->id], $ultimoEnero->getData()['descuentos']->pluck('id')->all());

        $descuentoDiciembre = app(DescuentoCgrController::class)->index(Request::create('/descuentos-cgr', 'GET', ['mes_descuento' => '2025-12']));
        $this->assertSame([$cruzaAnio->id], $descuentoDiciembre->getData()['descuentos']->pluck('id')->all());

        $ambos = app(DescuentoCgrController::class)->index(Request::create('/descuentos-cgr', 'GET', [
            'ultimo_mes' => '2026-01',
            'mes_descuento' => '2026-01',
        ]));
        $this->assertEqualsCanonicalizing([$cruzaAnio->id, $soloEnero->id], $ambos->getData()['descuentos']->pluck('id')->all());
        $this->assertNotContains($posterior->id, $ambos->getData()['descuentos']->pluck('id')->all());
    }

    public function test_filtros_de_cada_pestana_se_restauran_y_se_limpian_por_separado(): void
    {
        $ingresado = $this->crearDescuento(['nombre' => 'Persona Ingresada', 'numero_resolucion' => 'ING-2026']);
        $finanzas = $this->crearDescuento(['nombre' => 'Persona Finanzas', 'numero_resolucion' => 'FIN-2026', 'estado' => 'descuentos_realizados']);
        $sesion = app('session')->driver();
        $listar = static function (array $parametros) use ($sesion) {
            $solicitud = Request::create('/descuentos-cgr', 'GET', $parametros);
            $solicitud->setLaravelSession($sesion);

            return app(DescuentoCgrController::class)->index($solicitud)->getData();
        };

        $vistaIngresados = $listar(['estado' => 'ingresado', 'filtrar' => 1, 'buscar' => 'Ingresada', 'ultimo_mes' => '2026-02']);
        $this->assertSame([$ingresado->id], $vistaIngresados['descuentos']->pluck('id')->all());

        $vistaFinanzas = $listar(['estado' => 'descuentos_realizados', 'filtrar' => 1, 'buscar' => 'Finanzas']);
        $this->assertSame([$finanzas->id], $vistaFinanzas['descuentos']->pluck('id')->all());
        $this->assertSame('', $vistaFinanzas['ultimoMes']);

        $restaurada = $listar(['estado' => 'ingresado']);
        $this->assertSame('Ingresada', $restaurada['buscar']);
        $this->assertSame('2026-02', $restaurada['ultimoMes']);
        $this->assertSame([$ingresado->id], $restaurada['descuentos']->pluck('id')->all());

        $limpia = $listar(['estado' => 'ingresado', 'limpiar' => 1]);
        $this->assertSame('', $limpia['buscar']);
        $this->assertSame('', $limpia['ultimoMes']);
        $this->assertSame('Finanzas', $listar(['estado' => 'descuentos_realizados'])['buscar']);
    }

    public function test_indicadores_de_ingresados_y_finanzas_respetan_filtros_y_documentos_por_cuota(): void
    {
        $incompleto = $this->crearDescuento(['numero_resolucion' => 'KPI-ING-1', 'nombre' => 'KPI Incompleto', 'numero_cuotas' => 2, 'deuda_definitiva_pesos' => 100000]);
        $completo = $this->crearDescuento(['numero_resolucion' => 'KPI-ING-2', 'nombre' => 'KPI Completo', 'numero_cuotas' => 1, 'deuda_definitiva_pesos' => 200000]);
        $this->crearDescuento(['numero_resolucion' => 'OTRO-ING', 'nombre' => 'Otro registro', 'deuda_definitiva_pesos' => 900000]);
        $this->registrarArchivoKpi($incompleto, 1, 'liquidacion');
        $this->registrarArchivoKpi($completo, 1, 'liquidacion');

        $ingresados = app(DescuentoCgrController::class)->index(Request::create('/descuentos-cgr', 'GET', ['buscar' => 'KPI']))->getData()['indicadores'];
        $this->assertSame(['registros' => 2, 'deuda_pesos' => 300000, 'cuotas' => 3, 'documentos' => 2, 'listos' => 1, 'firmados' => 0, 'cierres_mes' => 0], $ingresados);

        $finanzas = $this->crearDescuento(['numero_resolucion' => 'KPI-FIN-1', 'estado' => 'descuentos_realizados', 'numero_cuotas' => 2]);
        $this->registrarArchivoKpi($finanzas, 1, 'sigfe');
        $this->registrarArchivoKpi($finanzas, 2, 'sigfe');
        $this->registrarArchivoKpi($finanzas, 1, 'tgr');
        $datosFinanzas = app(DescuentoCgrController::class)->index(Request::create('/descuentos-cgr', 'GET', ['estado' => 'descuentos_realizados']))->getData();
        $this->assertSame(1, $datosFinanzas['indicadores']['registros']);
        $this->assertSame(2, $datosFinanzas['indicadores']['cuotas']);
        $this->assertSame(3, $datosFinanzas['indicadores']['documentos']);
        $this->assertSame(0, $datosFinanzas['indicadores']['listos']);

        $this->registrarArchivoKpi($finanzas, 2, 'tgr');
        $finanzasCompletas = app(DescuentoCgrController::class)->index(Request::create('/descuentos-cgr', 'GET', ['estado' => 'descuentos_realizados']))->getData()['indicadores'];
        $this->assertSame(4, $finanzasCompletas['documentos']);
        $this->assertSame(1, $finanzasCompletas['listos']);
    }

    public function test_indicadores_de_auditoria_y_finalizados_reflejan_firmas_y_cierres_del_mes(): void
    {
        $auditoria = $this->crearDescuento(['numero_resolucion' => 'KPI-AUD-1', 'estado' => 'en_auditoria', 'numero_cuotas' => 2]);
        $firmado = $this->crearDescuento(['numero_resolucion' => 'KPI-AUD-2', 'estado' => 'en_auditoria', 'certificado_firmado_path' => 'certificados/firmado.pdf']);
        $this->registrarArchivoKpi($auditoria, 1, 'liquidacion_validada');
        $this->registrarArchivoKpi($firmado, 1, 'liquidacion_validada');
        $auditoriaIndicadores = app(DescuentoCgrController::class)->index(Request::create('/descuentos-cgr', 'GET', ['estado' => 'en_auditoria']))->getData()['indicadores'];
        $this->assertSame(2, $auditoriaIndicadores['registros']);
        $this->assertSame(3, $auditoriaIndicadores['cuotas']);
        $this->assertSame(2, $auditoriaIndicadores['documentos']);
        $this->assertSame(1, $auditoriaIndicadores['firmados']);

        $this->crearDescuento(['numero_resolucion' => 'KPI-CER-1', 'estado' => 'cerrado', 'numero_cuotas' => 2, 'cerrado_en' => now()]);
        $this->crearDescuento(['numero_resolucion' => 'KPI-CER-2', 'estado' => 'cerrado', 'cerrado_en' => now()->subMonth()]);
        $vistaCerrados = app(DescuentoCgrController::class)->index(Request::create('/descuentos-cgr', 'GET', ['estado' => 'cerrado']));
        $cerrados = $vistaCerrados->getData();
        $this->assertSame(2, $cerrados['indicadores']['registros']);
        $this->assertSame(3, $cerrados['indicadores']['cuotas']);
        $this->assertSame(1, $cerrados['indicadores']['cierres_mes']);
        $this->assertStringContainsString('Cerrados este mes', $vistaCerrados->render());
    }

    public function test_indicadores_incluyen_registros_fuera_de_la_primera_pagina(): void
    {
        for ($numero = 1; $numero <= 21; $numero++) {
            $this->crearDescuento(['numero_resolucion' => 'KPI-PAG-'.$numero, 'deuda_definitiva_pesos' => 1000]);
        }

        $datos = app(DescuentoCgrController::class)->index(Request::create('/descuentos-cgr', 'GET'))->getData();
        $this->assertCount(20, $datos['descuentos']);
        $this->assertSame(21, $datos['indicadores']['registros']);
        $this->assertSame(21000, $datos['indicadores']['deuda_pesos']);
        $this->assertSame(21, $datos['indicadores']['cuotas']);
    }

    public function test_migracion_clasifica_registros_historicos_sin_inventar_origenes(): void
    {
        DB::table('funcionarios_ac_autorizados')->insert([
            'rut_normalizado' => '123456785',
            'nombres' => 'Persona Central',
        ]);
        DB::table('reemplazos_personal')->insert([
            'rut' => '11111111-1',
            'nombre' => 'Persona Establecimiento',
            'anio' => 2026,
            'mes' => 8,
        ]);

        $administracionCentral = $this->crearDescuento([
            'rut' => '12345678-5',
            'numero_resolucion' => 'HIST-AC-2026',
        ]);
        $establecimiento = $this->crearDescuento([
            'rut' => '11111111-1',
            'numero_resolucion' => 'HIST-EST-2026',
        ]);
        $sinClasificar = $this->crearDescuento([
            'rut' => '99999999-9',
            'numero_resolucion' => 'HIST-SIN-2026',
        ]);

        Schema::table('descuentos_cgr', function (Blueprint $table) {
            $table->dropIndex(['origen_funcionario']);
            $table->dropColumn('origen_funcionario');
        });
        $migracion = require database_path('migrations/2026_08_27_190000_add_origen_funcionario_to_descuentos_cgr_table.php');
        $migracion->up();

        $this->assertDatabaseHas('descuentos_cgr', [
            'id' => $administracionCentral->id,
            'origen_funcionario' => ReemplazoPersonalRutService::ORIGEN_ADMINISTRACION_CENTRAL,
        ]);
        $this->assertDatabaseHas('descuentos_cgr', [
            'id' => $establecimiento->id,
            'origen_funcionario' => ReemplazoPersonalRutService::ORIGEN_ESTABLECIMIENTO,
        ]);
        $this->assertDatabaseHas('descuentos_cgr', [
            'id' => $sinClasificar->id,
            'origen_funcionario' => null,
        ]);
    }

    public function test_exportador_mensual_incluye_solo_cuotas_del_periodo_y_formatea_excel(): void
    {
        UtmValor::create(['anio' => 2026, 'mes' => 2, 'valor' => 69611]);
        UtmValor::create(['anio' => 2026, 'mes' => 3, 'valor' => 69889]);
        $incluido = $this->crearDescuento([
            'rut' => '12345678-5',
            'nombre' => 'Persona con descuento vigente',
            'numero_resolucion' => 'EXPORT-2026',
            'deuda_definitiva_pesos' => 284000,
            'deuda_equivalente_utm' => 4.1120,
            'cuota_utm' => 2.0560,
            'numero_cuotas' => 2,
            'tasa_interes_mensual' => 1,
            'fecha_primer_descuento' => '2026-02-01',
        ]);
        $this->crearDescuento([
            'rut' => '11111111-1',
            'nombre' => 'Persona con descuento futuro',
            'numero_resolucion' => 'FUTURO-2026',
            'fecha_primer_descuento' => '2026-04-01',
        ]);

        $periodo = CarbonImmutable::create(2026, 3, 1);
        $exportador = app(DescuentosCgrMensualExport::class);
        $filas = $exportador->rowsForPeriod($periodo);

        $this->assertCount(1, $filas);
        $fila = $filas->first();
        $this->assertSame($incluido->numero_resolucion, $fila['numero_resolucion']);
        $this->assertSame('12.345.678-5', $fila['rut']);
        $this->assertSame('03-2026', $fila['mes']);
        $this->assertSame(69889.0, $fila['valor_utm']);
        $this->assertEqualsWithDelta(2.056, $fila['saldo_inicial_utm'], 0.000001);
        $this->assertEqualsWithDelta(2.056, $fila['capital_utm'], 0.000001);
        $this->assertEqualsWithDelta(0.0, $fila['saldo_final_utm'], 0.000001);
        $this->assertSame(143691.784, $fila['saldo_inicial_pesos']);
        $this->assertSame(1436.91784, $fila['interes_pesos']);
        $this->assertSame(145128.70184, $fila['descuento_pesos']);

        $this->assertSame(17, $fila['excedente_pesos']);
        $this->assertSame(0, $fila['abono_pesos']);
        $libro = $exportador->workbook($filas, $periodo);
        $hoja = $libro->getActiveSheet();
        $this->assertSame('RUT', $hoja->getCell('A1')->getValue());
        $this->assertSame('Descuento total', $hoja->getCell('L1')->getValue());
        $this->assertSame('12.345.678-5', $hoja->getCell('A2')->getValue());
        $this->assertSame('EXPORT-2026', $hoja->getCell('C2')->getValue());
        $this->assertSame(145128.70184, $hoja->getCell('L2')->getValue());
        $libro->disconnectWorksheets();

        $solicitud = Request::create('/descuentos-cgr', 'GET', [
            'exportar' => 1,
            'mes_exportacion' => '2026-03',
        ]);
        $solicitud->setUserResolver(fn () => new class {
            public function hasAnyRole(array $roles): bool { return true; }
        });
        $respuesta = app(DescuentoCgrController::class)->index($solicitud);
        $this->assertInstanceOf(StreamedResponse::class, $respuesta);
        $this->assertStringContainsString('descuentos_cgr_2026_03_', (string) $respuesta->headers->get('content-disposition'));
    }

    public function test_exportacion_de_etapa_incluye_todos_los_registros_y_el_calculo_vigente_de_cada_cuota(): void
    {
        $this->withoutMiddleware([EnsureModuleAccess::class, CoordinarEscrituraPadron::class]);
        $this->withoutVite();
        $this->actingAs($this->testUser(1, 5));
        UtmValor::create(['anio' => 2026, 'mes' => 2, 'valor' => 69611]);
        UtmValor::create(['anio' => 2026, 'mes' => 3, 'valor' => 69889]);

        $principal = $this->crearDescuento([
            'nombre' => 'Registro visible al filtrar',
            'numero_resolucion' => '=RESOLUCION-PRUEBA',
            'deuda_definitiva_pesos' => 426000,
            'deuda_equivalente_utm' => 6.168,
            'numero_cuotas' => 3,
        ]);
        for ($i = 1; $i <= 20; $i++) {
            $this->crearDescuento([
                'numero_resolucion' => 'INGRESADO-PRUEBA-'.$i,
                'fecha_primer_descuento' => '2026-04-01',
            ]);
        }
        $this->crearDescuento(['numero_resolucion' => 'AUDITORIA-PRUEBA', 'estado' => 'en_auditoria']);

        $exportar = ['estado' => 'ingresado', 'exportar_etapa' => 1];
        $this->get(route('descuentos-cgr.index', ['estado' => 'ingresado', 'buscar' => $principal->nombre]))
            ->assertOk()->assertSee('Exportar toda la pestaña')->assertSee(route('descuentos-cgr.index', $exportar));

        $respuesta = $this->get(route('descuentos-cgr.index', $exportar + ['page' => 2, 'buscar' => 'Sin coincidencias']));
        $respuesta->assertOk()->assertStreamed();
        $this->assertStringContainsString('descuentos_cgr_ingresados_', $respuesta->headers->get('content-disposition'));
        $this->assertStringContainsString('no-store', $respuesta->headers->get('cache-control'));
        $libro = $this->leerExcelEtapa($respuesta->streamedContent());
        try {
            $this->assertSame(['Registros', 'Cuotas'], $libro->getSheetNames());
            $registros = $libro->getSheet(0);
            $cuotas = $libro->getSheet(1);
            $this->assertSame(22, $registros->getHighestRow());
            $this->assertSame(24, $cuotas->getHighestRow());
            $this->assertSame($principal->id, $registros->getCell('A2')->getValue());
            $this->assertSame('12.345.678-5', (string) $registros->getCell('C2')->getValue());
            $this->assertSame('=RESOLUCION-PRUEBA', (string) $registros->getCell('H2')->getValue());
            $this->assertFalse($registros->getCell('H2')->isFormula());
            $this->assertSame('INGRESADO-PRUEBA-20', (string) $registros->getCell('H22')->getValue());
            $this->assertSame(1, $registros->getCell('V2')->getValue());
            $this->assertNull($registros->getCell('T22')->getValue());
            $this->assertSame($principal->id, $cuotas->getCell('A3')->getValue());
            $this->assertSame('2026-03', (string) $cuotas->getCell('E3')->getValue());
            $this->assertSame(69889, $cuotas->getCell('F3')->getValue());
            $this->assertSame(2873.83568, $cuotas->getCell('L3')->getValue());
            $this->assertSame(146565.61968, $cuotas->getCell('M3')->getValue());
            $this->assertNull($cuotas->getCell('L4')->getValue());
            $this->assertNull($cuotas->getCell('M4')->getValue());
            $this->assertSame('UTM pendiente', (string) $cuotas->getCell('N4')->getValue());
        } finally {
            $libro->disconnectWorksheets();
        }
    }

    public function test_exportacion_separa_las_cuatro_etapas_y_aplica_los_permisos_del_exportador_mensual(): void
    {
        $this->withoutMiddleware([EnsureModuleAccess::class, CoordinarEscrituraPadron::class]);
        $this->withoutVite();
        $this->actingAs($this->testUser(1, 3));
        $listado = route('descuentos-cgr.index');
        foreach (array_keys(DescuentoCgr::ETAPAS) as $estado) {
            $this->crearDescuento(['numero_resolucion' => 'PRUEBA-'.$estado, 'estado' => $estado]);
        }

        foreach (DescuentoCgr::ETAPAS as $estado => $etapa) {
            $ruta = route('descuentos-cgr.index', ['estado' => $estado, 'exportar_etapa' => 1]);
            $respuesta = $this->get($ruta)->assertOk()->assertStreamed();
            $libro = $this->leerExcelEtapa($respuesta->streamedContent());
            try {
                $this->assertSame(2, $libro->getSheet(0)->getHighestRow());
                $this->assertSame($etapa, (string) $libro->getSheet(0)->getCell('B2')->getValue());
                $this->assertSame('PRUEBA-'.$estado, (string) $libro->getSheet(0)->getCell('H2')->getValue());
                $this->assertSame('PRUEBA-'.$estado, (string) $libro->getSheet(1)->getCell('C2')->getValue());
            } finally {
                $libro->disconnectWorksheets();
            }
        }

        $this->getJson($listado.'?exportar_etapa=1&estado=invalido')->assertUnprocessable()->assertJsonValidationErrors('estado');
        foreach ([4, 6] as $rol) {
            $this->actingAs($this->testUser($rol, $rol));
            $this->get($listado)->assertOk()->assertDontSee('Exportar toda la pestaña');
            $this->get($listado.'?exportar_etapa=1&estado=ingresado')->assertForbidden();
        }
    }

    public function test_resolucion_no_se_puede_duplicar_y_edicion_ignora_el_registro_actual(): void
    {
        $descuento = $this->crearDescuento();
        $this->assertSame('4553-2026', $descuento->numero_resolucion_clave);
        DB::table('descuentos_cgr')->insert([
            'rut' => '11111111-1',
            'nombre' => 'Registro Histórico Duplicado',
            'numero_resolucion' => $descuento->numero_resolucion,
            'numero_resolucion_clave' => null,
            'deuda_definitiva_pesos' => 100000,
            'deuda_equivalente_utm' => 2,
            'cuota_utm' => 1,
            'numero_cuotas' => 2,
            'tasa_interes_anual' => 0,
            'tasa_interes_mensual' => 0,
            'fecha_primer_descuento' => '2026-02-01',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $datos = [
            'rut' => '12345678-5',
            'numero_resolucion' => $descuento->numero_resolucion,
            'deuda_definitiva_pesos' => 142000,
            'deuda_equivalente_utm' => 2.0560,
            'cuota_utm' => 2.0560,
            'numero_cuotas' => 1,
            'tasa_interes_anual' => 12,
            'tasa_interes_mensual' => 1,
            'fecha_primer_descuento' => '2026-02-01',
            'resolucion_pdf' => UploadedFile::fake()->create('resolucion.pdf', 10, 'application/pdf'),
        ];

        $crear = GuardarDescuentoCgrRequest::create('/descuentos-cgr', 'POST', $datos);
        $crear->setRouteResolver(fn () => null);
        $validadorCrear = Validator::make($datos, $crear->rules(), $crear->messages(), $crear->attributes());

        $this->assertTrue($validadorCrear->fails());
        $this->assertSame(
            'La resolución ingresada ya está registrada en Descuentos CGR.',
            $validadorCrear->errors()->first('numero_resolucion')
        );

        $rutaEdicion = new class($descuento)
        {
            public function __construct(private readonly DescuentoCgr $descuento) {}

            public function parameter(string $nombre): mixed
            {
                return $nombre === 'descuentoCgr' ? $this->descuento : null;
            }
        };
        $editar = GuardarDescuentoCgrRequest::create('/descuentos-cgr/'.$descuento->id, 'PUT', $datos);
        $editar->setRouteResolver(fn () => $rutaEdicion);
        $validadorEditar = Validator::make($datos, $editar->rules(), $editar->messages(), $editar->attributes());

        $this->assertFalse($validadorEditar->fails());
    }

    public function test_eliminacion_borra_descuento_cronograma_persistido_y_resolucion_pdf(): void
    {
        Storage::fake('local');
        $descuento = $this->crearDescuento();
        Storage::disk('local')->put($descuento->resolucion_pdf_path, '%PDF-resolucion');
        $documento = $descuento->documentosMensuales()->create([
            'numero_cuota' => 1,
            'periodo' => '2026-02-01',
            'codigo_verificacion' => 'CGR-M-PRUEBA-ELIMINACION',
            'documento_hash' => str_repeat('a', 64),
            'documento_emitido_en' => now(),
        ]);

        $solicitud = Request::create('/descuentos-cgr/'.$descuento->id, 'DELETE');
        $solicitud->setUserResolver(fn () => new class {
            public function hasAnyRole(array $roles): bool { return true; }
        });
        request()->setUserResolver($solicitud->getUserResolver());
        $respuesta = app(DescuentoCgrController::class)->destroy($descuento);

        $this->assertSame(route('descuentos-cgr.index'), $respuesta->getTargetUrl());
        $this->assertDatabaseMissing('descuentos_cgr', ['id' => $descuento->id]);
        $this->assertDatabaseMissing('descuentos_cgr_documentos_mensuales', ['id' => $documento->id]);
        Storage::disk('local')->assertMissing($descuento->resolucion_pdf_path);
    }

    public function test_vistas_ofrecen_eliminacion_con_confirmacion(): void
    {
        foreach (['index', 'show'] as $vista) {
            $contenido = file_get_contents(resource_path("views/remuneraciones/descuentos-cgr/{$vista}.blade.php"));

            $this->assertStringContainsString("route('descuentos-cgr.destroy'", $contenido);
            $this->assertStringContainsString("@method('DELETE')", $contenido);
            $this->assertStringContainsString('Esta acción no se puede deshacer', $contenido);
        }
    }

    public function test_informe_pdf_genera_verificacion_y_detecta_cambios_posteriores(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('descuentos-cgr/resoluciones/2026/resolucion.pdf', '%PDF-resolucion');
        UtmValor::create(['anio' => 2026, 'mes' => 2, 'valor' => 69611]);

        $descuento = DescuentoCgr::create([
            'rut' => '12345678-5',
            'nombre' => 'Persona Ejemplo',
            'origen_funcionario' => ReemplazoPersonalRutService::ORIGEN_ESTABLECIMIENTO,
            'numero_resolucion' => '4553-2026',
            'fecha_resolucion' => '2026-01-15',
            'deuda_definitiva_pesos' => 142000,
            'deuda_equivalente_utm' => 2.0560,
            'cuota_utm' => 2.0560,
            'numero_cuotas' => 1,
            'tasa_interes_anual' => 12,
            'tasa_interes_mensual' => 1,
            'fecha_primer_descuento' => '2026-02-01',
            'resolucion_pdf_path' => 'descuentos-cgr/resoluciones/2026/resolucion.pdf',
            'resolucion_pdf_nombre' => 'resolucion.pdf',
            'resolucion_pdf_tamano' => 15,
        ]);

        $servicio = app(DescuentoCgrPdfService::class);
        $pdf = $servicio->generar($descuento);
        $descuento->refresh();

        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertMatchesRegularExpression('/^CGR-[A-F0-9]{20}$/', $descuento->codigo_verificacion);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $descuento->documento_hash);
        $this->assertNotNull($descuento->documento_emitido_en);
        $this->assertTrue($servicio->verificarIntegridad($descuento)['integro']);

        $this->get(route('descuentos-cgr.verificar', $descuento->codigo_verificacion))
            ->assertOk()
            ->assertSee('Documento válido e íntegro.');

        $descuento->update(['deuda_definitiva_pesos' => 143000]);
        $this->assertFalse($servicio->verificarIntegridad($descuento->fresh())['integro']);
    }

    public function test_pdf_mensual_identifica_cuota_y_verifica_sus_valores(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('descuentos-cgr/resoluciones/2026/resolucion.pdf', '%PDF-resolucion');
        UtmValor::create(['anio' => 2026, 'mes' => 2, 'valor' => 69611]);

        $descuento = DescuentoCgr::create([
            'rut' => '12345678-5',
            'nombre' => 'Persona Ejemplo',
            'numero_resolucion' => '4553-2026',
            'fecha_resolucion' => '2026-01-15',
            'deuda_definitiva_pesos' => 142000,
            'deuda_equivalente_utm' => 2.0560,
            'cuota_utm' => 2.0560,
            'numero_cuotas' => 1,
            'tasa_interes_anual' => 12,
            'tasa_interes_mensual' => 1,
            'fecha_primer_descuento' => '2026-02-01',
            'resolucion_pdf_path' => 'descuentos-cgr/resoluciones/2026/resolucion.pdf',
            'resolucion_pdf_nombre' => 'resolucion.pdf',
            'resolucion_pdf_tamano' => 15,
        ]);

        $servicio = app(DescuentoCgrPdfService::class);
        $resultado = $servicio->generarMensual($descuento, 1);
        $documento = $resultado['documento']->fresh();

        $this->assertStringStartsWith('%PDF', $resultado['contenido']);
        $this->assertSame('2026-02-01', $documento->periodo->toDateString());
        $this->assertSame(1, $documento->numero_cuota);
        $this->assertMatchesRegularExpression('/^CGR-M-[A-F0-9]{20}$/', $documento->codigo_verificacion);
        $this->assertTrue($servicio->verificarIntegridadMensual($documento)['integro']);

        $this->get(route('descuentos-cgr.mensual.verificar', $documento->codigo_verificacion))
            ->assertOk()
            ->assertSee('Documento mensual válido e íntegro.');

        UtmValor::query()->where(['anio' => 2026, 'mes' => 2])->update(['valor' => 70000]);
        $this->assertFalse($servicio->verificarIntegridadMensual($documento->fresh())['integro']);
        $this->assertDatabaseHas('descuentos_cgr_documentos_mensuales', [
            'descuento_cgr_id' => $descuento->id,
            'numero_cuota' => 1,
        ]);
    }

    public function test_logos_de_informes_pdf_conservan_su_proporcion_original(): void
    {
        foreach (['informe', 'mensual'] as $vista) {
            $contenido = file_get_contents(resource_path("views/pdf/descuentos-cgr/{$vista}.blade.php"));

            $this->assertStringContainsString('.logo { height: auto; width: 80px; }', $contenido);
            $this->assertStringNotContainsString('max-height:', $contenido);
        }
    }

    public function test_flujo_exige_respaldo_por_cuota_y_permite_comprobante_compartido(): void
    {
        Storage::fake('local');
        $descuento = $this->crearDescuento(['numero_cuotas' => 2]);
        $flujo = app(DescuentoCgrWorkflowService::class);

        $flujo->guardarArchivos($descuento, 'liquidacion', [[
            'archivo' => UploadedFile::fake()->create('liquidacion-1.pdf', 10, 'application/pdf'), 'cuotas' => [1],
        ]], 1);
        $this->assertFalse($flujo->completos($descuento, ['liquidacion']));
        try {
            $flujo->avanzar($descuento, 'ingresado', 'descuentos_realizados', ['liquidacion'], 'enviado_finanzas_en', 'funcionario_daf', 'finanzas');
            $this->fail('El envío sin todas las liquidaciones debió fallar.');
        } catch (ValidationException) {
            $this->assertSame('ingresado', $descuento->fresh()->estadoActual());
        }

        $flujo->guardarArchivos($descuento, 'liquidacion', [[
            'archivo' => UploadedFile::fake()->create('liquidacion-2.pdf', 10, 'application/pdf'), 'cuotas' => [2],
        ]], 1);
        $flujo->avanzar($descuento, 'ingresado', 'descuentos_realizados', ['liquidacion'], 'enviado_finanzas_en', 'funcionario_daf', 'finanzas');
        $this->assertSame('descuentos_realizados', $descuento->fresh()->estadoActual());

        foreach (['sigfe', 'tgr'] as $tipo) {
            $flujo->guardarArchivos($descuento, $tipo, [[
                'archivo' => UploadedFile::fake()->create($tipo.'.pdf', 10, 'application/pdf'), 'cuotas' => [1, 2],
            ]], 2, ['folio' => 'F-1', 'fecha_reintegro' => '2026-05-01', 'monto_reintegro_pesos' => 100000]);
        }
        $this->assertTrue($flujo->completos($descuento, ['sigfe', 'tgr']));
        $this->assertSame(0, $descuento->archivos()->where('tipo', 'transferencia_institucion')->count());
        $this->assertSame(1, $descuento->archivos()->where('tipo', 'sigfe')->distinct()->count('grupo_archivo'));
        $flujo->avanzar($descuento, 'descuentos_realizados', 'en_auditoria', ['sigfe', 'tgr'], 'enviado_auditoria_en', 'auditoria_slep', 'auditoria');
        $this->assertSame('en_auditoria', $descuento->fresh()->estadoActual());

        $this->expectException(ValidationException::class);
        $flujo->guardarArchivos($descuento, 'sigfe', [[
            'archivo' => UploadedFile::fake()->create('tarde.pdf', 10, 'application/pdf'), 'cuotas' => [1],
        ]], 2);
    }

    public function test_finanzas_asocia_y_corrige_transferencia_opcional_en_varias_cuotas(): void
    {
        Storage::fake('local');
        $descuento = $this->crearDescuento(['numero_cuotas' => 2, 'estado' => 'descuentos_realizados']);
        $flujo = app(DescuentoCgrWorkflowService::class);

        $flujo->guardarArchivos($descuento, 'transferencia_institucion', [[
            'archivo' => UploadedFile::fake()->create('transferencia.pdf', 10, 'application/pdf'),
            'cuotas' => [1, 2],
        ]], 2, ['folio' => 'TR-1', 'fecha_reintegro' => '2026-03-15', 'monto_reintegro_pesos' => 150000]);

        $archivos = $descuento->archivos()->where('tipo', 'transferencia_institucion')->orderBy('numero_cuota')->get();
        $this->assertCount(2, $archivos);
        $this->assertSame($archivos[0]->grupo_archivo, $archivos[1]->grupo_archivo);
        $this->assertSame('TR-1', $archivos[0]->folio);
        $this->assertSame('2026-03-15', $archivos[0]->fecha_reintegro->format('Y-m-d'));
        $this->assertSame(150000, $archivos[0]->monto_reintegro_pesos);
        Storage::disk('local')->assertExists($archivos[0]->path);

        $flujo->guardarArchivos($descuento, 'transferencia_institucion', [[
            'archivo' => UploadedFile::fake()->create('transferencia-corregida.pdf', 10, 'application/pdf'),
            'cuotas' => [1],
        ]], 2, ['folio' => 'TR-2', 'fecha_reintegro' => '2026-03-16', 'monto_reintegro_pesos' => 75000]);

        $this->assertSame('TR-2', $descuento->archivos()->where('tipo', 'transferencia_institucion')->where('numero_cuota', 1)->value('folio'));
        $this->assertSame('TR-1', $descuento->archivos()->where('tipo', 'transferencia_institucion')->where('numero_cuota', 2)->value('folio'));
        Storage::disk('local')->assertExists($archivos[0]->path);

        $descuento->update(['estado' => 'en_auditoria']);
        $this->expectException(ValidationException::class);
        $flujo->guardarArchivos($descuento, 'transferencia_institucion', [[
            'archivo' => UploadedFile::fake()->create('fuera-de-etapa.pdf', 10, 'application/pdf'),
            'cuotas' => [1],
        ]], 2);
    }

    public function test_expediente_zip_organiza_documentos_y_no_duplica_comprobantes_compartidos(): void
    {
        Storage::fake('local');
        $descuento = $this->crearDescuento(['numero_cuotas' => 3, 'estado' => 'en_auditoria']);
        Storage::disk('local')->put($descuento->resolucion_pdf_path, 'PDF de resolución de prueba');
        $documentos = [
            ['liquidacion', [1], 'liquidacion.pdf'],
            ['sigfe', [1, 3], 'sigfe-compartido.pdf'],
            ['tgr', [2], 'tgr.pdf'],
            ['transferencia_institucion', [1, 2, 3], 'transferencia-compartida.pdf'],
            ['liquidacion_validada', [2], 'validada.pdf'],
        ];

        foreach ($documentos as [$tipo, $cuotas, $nombre]) {
            $path = 'descuentos-cgr/pruebas/'.$nombre;
            Storage::disk('local')->put($path, 'PDF de prueba: '.$tipo);
            $grupo = (string) \Illuminate\Support\Str::uuid();
            foreach ($cuotas as $cuota) {
                $descuento->archivos()->create([
                    'numero_cuota' => $cuota,
                    'tipo' => $tipo,
                    'grupo_archivo' => $grupo,
                    'path' => $path,
                    'nombre_original' => $nombre,
                    'tamano' => 20,
                    'folio' => 'F-1',
                ]);
            }
        }

        $path = app(DescuentoCgrExpedienteService::class)->generar($descuento);
        $zip = new \ZipArchive;
        try {
            $this->assertTrue($zip->open($path));
            $nombres = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $nombres[] = $zip->getNameIndex($i);
            }

            $pdfs = array_values(array_filter($nombres, fn (string $nombre) => str_ends_with($nombre, '.pdf')));
            $this->assertCount(6, $pdfs);
            $this->assertContains('00-resolucion/resolucion-cgr-12345678-5-4553-2026.pdf', $pdfs);
            $this->assertContains('01-liquidaciones/liquidacion-12345678-5-02-2026.pdf', $pdfs);
            $this->assertContains('02-comprobantes-sigfe/comprobante-sigfe-12345678-5-02-2026_a_04-2026-2-meses.pdf', $pdfs);
            $this->assertContains('04-transferencias-otras-instituciones/comprobante-transferencia-12345678-5-02-2026_a_04-2026-3-meses.pdf', $pdfs);
            $this->assertSame('PDF de prueba: sigfe', $zip->getFromName('02-comprobantes-sigfe/comprobante-sigfe-12345678-5-02-2026_a_04-2026-2-meses.pdf'));
            $this->assertSame('PDF de resolución de prueba', $zip->getFromName('00-resolucion/resolucion-cgr-12345678-5-4553-2026.pdf'));
            $indice = $zip->getFromName('indice-documentos.csv');
            $this->assertStringContainsString('resolucion,00-resolucion/resolucion-cgr-12345678-5-4553-2026.pdf', $indice);
            $this->assertNotContains('06-certificado-firmado/certificado-firmado-12345678-5-'.$descuento->id.'.pdf', $pdfs);
            $this->assertStringContainsString('02-2026, 04-2026', $indice);
            $this->assertStringContainsString('1, 3', $indice);
        } finally {
            $zip->close();
            @unlink($path);
        }
    }

    public function test_expediente_incluye_certificado_firmado_si_esta_cargado(): void
    {
        Storage::fake('local');
        $descuento = $this->crearDescuento([
            'estado' => 'cerrado',
            'certificado_firmado_path' => 'descuentos-cgr/pruebas/certificado-firmado.pdf',
            'certificado_firmado_nombre' => 'certificado.pdf',
            'certificado_firmado_en' => '2026-09-28 10:30:00',
        ]);
        Storage::disk('local')->put($descuento->resolucion_pdf_path, 'PDF de resolución');
        Storage::disk('local')->put($descuento->certificado_firmado_path, 'PDF firmado');

        $path = app(DescuentoCgrExpedienteService::class)->generar($descuento);
        $zip = new \ZipArchive;
        try {
            $this->assertTrue($zip->open($path));
            $destino = '06-certificado-firmado/certificado-firmado-12345678-5-'.$descuento->id.'.pdf';
            $this->assertSame('PDF firmado', $zip->getFromName($destino));
            $this->assertSame('PDF de resolución', $zip->getFromName('00-resolucion/resolucion-cgr-12345678-5-4553-2026.pdf'));
            $this->assertStringContainsString('certificado_firmado,'.$destino, $zip->getFromName('indice-documentos.csv'));
        } finally {
            $zip->close();
            @unlink($path);
        }
    }

    public function test_descarga_de_expediente_solo_aparece_en_las_etapas_permitidas(): void
    {
        $ruta = app('router')->getRoutes()->getByName('descuentos-cgr.expediente.zip');
        $this->assertNotNull($ruta);
        $this->assertContains('ensure.role:admin|funcionario_slep|funcionario_daf|auditoria_slep', $ruta->gatherMiddleware());

        $descuento = $this->crearDescuento(['estado' => 'en_auditoria']);
        $usuario = \Mockery::mock();
        $usuario->shouldReceive('hasAnyRole')->andReturn(false, true, true);
        $request = Request::create('/');
        $request->setUserResolver(fn () => $usuario);
        $controlador = app(\App\Http\Controllers\Remuneraciones\DescuentoCgrWorkflowController::class);

        try {
            $controlador->descargarExpediente($request, $descuento, app(DescuentoCgrExpedienteService::class));
            $this->fail('Finanzas no debe descargar el expediente en Auditoría.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }

        $descuento->update(['estado' => 'cerrado']);
        Storage::fake('local');
        Storage::disk('local')->put($descuento->resolucion_pdf_path, 'PDF de resolución de prueba');
        $respuesta = $controlador->descargarExpediente($request, $descuento, app(DescuentoCgrExpedienteService::class));
        $this->assertSame('application/zip', $respuesta->headers->get('Content-Type'));
        @unlink($respuesta->getFile()->getPathname());
    }

    public function test_certificado_resalta_valores_en_negrita_sin_amarillo_y_repite_fila_de_plantilla(): void
    {
        UtmValor::create(['anio' => 2026, 'mes' => 2, 'valor' => 69611]);
        UtmValor::create(['anio' => 2026, 'mes' => 3, 'valor' => 69889]);
        $descuento = $this->crearDescuento(['numero_cuotas' => 2, 'estamento_funcionario' => 'Docente']);
        $auditor = new \App\Models\User(['nombres' => 'Auditor', 'apellido_paterno' => 'Ejemplo']);
        $contenido = app(DescuentoCgrCertificadoService::class)->generar($descuento, $auditor);
        $temporal = tempnam(sys_get_temp_dir(), 'cgr_test_');
        file_put_contents($temporal, $contenido);
        $plantilla = new \ZipArchive;
        $generado = new \ZipArchive;
        try {
            $this->assertTrue($plantilla->open(resource_path('templates/descuentos-cgr/certificado-auditoria.docx')));
            $this->assertTrue($generado->open($temporal));
            $xml = $generado->getFromName('word/document.xml');
            $this->assertStringContainsString('Auditor Ejemplo', $xml);
            $this->assertStringContainsString('Docente', $xml);
            $this->assertStringNotContainsString('{Nombre completo}', $xml);
            $this->assertStringNotContainsString('{Capital $}', $xml);
            $documento = new \DOMDocument;
            $this->assertTrue($documento->loadXML($xml));
            $xpath = new \DOMXPath($documento);
            $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
            $this->assertSame(0, $xpath->query('//w:highlight')->length);
            $registro = $descuento->id.'-'.now()->format('Y');
            $this->assertStringContainsString('N° de Registro: '.$registro, $documento->textContent);
            foreach ([$registro, 'Auditor Ejemplo', 'Docente', '142.000', '2,0560'] as $valor) {
                $enNegrita = false;
                foreach ($xpath->query('//w:r[w:rPr/w:b]') as $run) {
                    if (str_contains($run->textContent, $valor)) {
                        $enNegrita = true;
                        break;
                    }
                }
                $this->assertTrue($enNegrita, "El valor {$valor} debe insertarse en negrita.");
            }
            $this->assertSame($plantilla->getFromName('word/styles.xml'), $generado->getFromName('word/styles.xml'));
            $this->assertSame($plantilla->getFromName('word/media/image1.png'), $generado->getFromName('word/media/image1.png'));
        } finally {
            $plantilla->close();
            $generado->close();
            @unlink($temporal);
        }
    }

    public function test_certificado_incluye_transferencia_solo_si_finanzas_cargo_comprobante(): void
    {
        UtmValor::create(['anio' => 2026, 'mes' => 2, 'valor' => 69611]);
        UtmValor::create(['anio' => 2026, 'mes' => 3, 'valor' => 69889]);
        $descuento = $this->crearDescuento([
            'numero_cuotas' => 2,
            'institucion_reintegro' => 'Institución de prueba',
        ]);
        $auditor = new \App\Models\User(['nombres' => 'Auditor']);
        $servicio = app(DescuentoCgrCertificadoService::class);
        $sinTransferencia = $this->textoCertificado($servicio->generar($descuento, $auditor));
        $this->assertStringNotContainsString('comprobantes de transferencia a', $sinTransferencia);

        $descuento->archivos()->create([
            'numero_cuota' => 2,
            'tipo' => 'transferencia_institucion',
            'grupo_archivo' => (string) \Illuminate\Support\Str::uuid(),
            'path' => 'descuentos-cgr/pruebas/transferencia.pdf',
            'nombre_original' => 'transferencia.pdf',
            'tamano' => 100,
            'folio' => 'TR-1',
            'fecha_reintegro' => '2026-03-15',
            'monto_reintegro_pesos' => 150000,
        ]);
        $conTransferencia = $this->textoCertificado($servicio->generar($descuento, $auditor));
        $this->assertStringContainsString('comprobantes de transferencia a Institución de prueba correspondientes a marzo 2026', $conTransferencia);
    }

    public function test_certificado_no_declara_reintegro_completo_si_falta_valor_utm(): void
    {
        $descuento = $this->crearDescuento();
        $auditor = new \App\Models\User(['nombres' => 'Auditor']);

        $this->expectException(ValidationException::class);
        app(DescuentoCgrCertificadoService::class)->generar($descuento, $auditor);
    }

    public function test_auditoria_confirma_residuo_minimo_para_generar_certificado_y_deja_registro(): void
    {
        UtmValor::create(['anio' => 2026, 'mes' => 2, 'valor' => 69611]);
        $descuento = $this->crearDescuento([
            'estado' => 'en_auditoria',
            'deuda_equivalente_utm' => 2.0561,
        ]);
        $this->registrarArchivoKpi($descuento, 1, 'liquidacion_validada');
        $auditor = \Mockery::mock(\App\Models\User::class)->makePartial();
        $auditor->id = 777;
        $auditor->name = 'Auditor de prueba';
        $auditor->shouldReceive('hasAnyRole')->andReturn(true);
        $controlador = app(\App\Http\Controllers\Remuneraciones\DescuentoCgrWorkflowController::class);
        $flujo = app(DescuentoCgrWorkflowService::class);
        $certificados = app(DescuentoCgrCertificadoService::class);

        $sinConfirmacion = Request::create('/certificado', 'GET');
        $sinConfirmacion->setUserResolver(fn () => $auditor);
        try {
            $controlador->certificado($sinConfirmacion, $descuento, $flujo, $certificados);
            $this->fail('El saldo residual requiere confirmación expresa.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('cronograma', $error->errors());
        }

        $sinCasilla = Request::create('/certificado/residuo', 'POST');
        $sinCasilla->setUserResolver(fn () => $auditor);
        try {
            $controlador->certificado($sinCasilla, $descuento, $flujo, $certificados);
            $this->fail('La casilla debe ser obligatoria.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('aceptar_residuo_utm', $error->errors());
        }
        $this->assertNull($descuento->fresh()->certificado_generado_en);

        $confirmacion = Request::create('/certificado/residuo', 'POST', ['aceptar_residuo_utm' => '1']);
        $confirmacion->setUserResolver(fn () => $auditor);
        $respuesta = $controlador->certificado($confirmacion, $descuento, $flujo, $certificados);
        $this->assertStringContainsString('wordprocessingml.document', $respuesta->headers->get('Content-Type'));
        $this->assertNotEmpty($respuesta->getContent());
        $this->assertSame('0.0001', $descuento->fresh()->certificado_residuo_utm_aceptado);
        $this->assertSame(777, $descuento->fresh()->certificado_generado_por_id);
    }

    public function test_confirmacion_no_permite_saldo_superior_ni_utm_faltante(): void
    {
        $auditor = new \App\Models\User(['nombres' => 'Auditor']);
        $servicio = app(DescuentoCgrCertificadoService::class);
        $descuento = $this->crearDescuento(['deuda_equivalente_utm' => 2.0562]);

        foreach ([false, true] as $conUtm) {
            if ($conUtm) {
                UtmValor::create(['anio' => 2026, 'mes' => 2, 'valor' => 69611]);
            }
            try {
                $servicio->generar($descuento, $auditor, true);
                $this->fail('La confirmación no debe omitir valores UTM ni aceptar saldos mayores.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('cronograma', $error->errors());
            }
        }
    }

    public function test_auditoria_actualiza_el_certificado_antes_de_cerrar_y_conserva_el_calculo_al_finalizar(): void
    {
        $this->withoutMiddleware([EnsureModuleAccess::class, CoordinarEscrituraPadron::class]);
        $this->withoutVite();
        $this->actingAs($this->testUser(1, 4));
        UtmValor::create(['anio' => 2026, 'mes' => 11, 'valor' => 73000]);
        UtmValor::create(['anio' => 2026, 'mes' => 12, 'valor' => 74000]);

        $anterior = 'descuentos-cgr/pruebas/certificado-previo.pdf';
        Storage::disk('local')->put($anterior, '%PDF-certificado-previo');
        $registro = $this->crearDescuento([
            'estado' => 'en_auditoria',
            'fecha_primer_descuento' => '2026-11-01',
            'deuda_definitiva_pesos' => 140000, 'deuda_equivalente_utm' => 2,
            'cuota_utm' => 1, 'numero_cuotas' => 2,
            'certificado_interes_nominal' => true,
            'certificado_generado_en' => now()->subDay(),
            'certificado_firmado_path' => $anterior,
            'certificado_firmado_nombre' => 'certificado-previo.pdf',
        ]);
        $this->registrarArchivoKpi($registro, 1, 'liquidacion_validada');
        $this->registrarArchivoKpi($registro, 2, 'liquidacion_validada');
        $cierre = route('descuentos-cgr.auditoria.cerrar', $registro);
        $firma = route('descuentos-cgr.auditoria.certificado-firmado', $registro);
        $cronograma = app(CronogramaDescuentoCgrService::class);
        $previoAlCierre = $cronograma->calcular($registro)['totales'];

        $this->get(route('descuentos-cgr.show', $registro))
            ->assertOk()->assertSee('Genera el certificado Word con el interés recalculado');
        $this->post($firma)->assertSessionHasErrors('certificado_pdf');
        $this->post($cierre)->assertSessionHasErrors('certificado_pdf');
        $this->assertSame('en_auditoria', $registro->fresh()->estado);
        Storage::disk('local')->assertExists($anterior);

        $respuesta = $this->get(route('descuentos-cgr.auditoria.certificado', $registro))->assertOk();
        $texto = $this->textoCertificado($respuesta->getContent());
        $this->assertStringContainsString('rebaja de $60', $texto);
        $this->assertStringContainsString('74.640', $texto);
        $this->assertSame('2026-12', $registro->fresh()->certificado_interes_desde);
        $this->assertTrue($registro->fresh()->certificado_interes_nominal);
        $this->post($firma, ['certificado_pdf' => UploadedFile::fake()->create('certificado.pdf', 10, 'application/pdf')])
            ->assertSessionHasNoErrors();
        $this->post($cierre)->assertRedirect(route('descuentos-cgr.index', ['estado' => 'cerrado']));

        $registro->refresh();
        $this->assertSame('cerrado', $registro->estado);
        $this->assertSame(60, $cronograma->calcular($registro)['ajuste']['abono_pesos']);
        $this->assertSame(2100.0, $previoAlCierre['interes_pesos']);
        $this->assertSame($previoAlCierre, $cronograma->calcular($registro)['totales']);
        Storage::disk('local')->assertExists($registro->certificado_firmado_path);
    }

    public function test_migracion_de_interes_es_reintentable_y_conserva_el_metodo_de_cierres_previos(): void
    {
        $historico = $this->crearDescuento(['estado' => 'cerrado'])->refresh();
        $migracion = require database_path('migrations/'.self::MIGRACION_INTERES);
        (require database_path('migrations/'.self::MIGRACION_CORTE))->up();
        $migracion->up();

        $this->assertFalse($historico->fresh()->certificado_interes_nominal);
        $this->assertSame($historico->getAttributes(), $historico->fresh()->getAttributes());
    }

    public function test_confirmacion_no_omite_liquidaciones_validadas(): void
    {
        UtmValor::create(['anio' => 2026, 'mes' => 2, 'valor' => 69611]);
        $descuento = $this->crearDescuento(['estado' => 'en_auditoria', 'deuda_equivalente_utm' => 2.0561]);
        $auditor = \Mockery::mock(\App\Models\User::class)->makePartial();
        $auditor->shouldReceive('hasAnyRole')->andReturn(true);
        $solicitud = Request::create('/certificado/residuo', 'POST', ['aceptar_residuo_utm' => '1']);
        $solicitud->setUserResolver(fn () => $auditor);

        try {
            app(\App\Http\Controllers\Remuneraciones\DescuentoCgrWorkflowController::class)->certificado(
                $solicitud, $descuento, app(DescuentoCgrWorkflowService::class), app(DescuentoCgrCertificadoService::class)
            );
            $this->fail('Las liquidaciones validadas siguen siendo obligatorias.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('documentos', $error->errors());
        }
        $this->assertNull($descuento->fresh()->certificado_generado_en);
    }

    public function test_notificaciones_aceptan_varios_correos_sin_duplicados_y_rutas_restringen_acciones(): void
    {
        DescuentoCgrNotificacion::create([
            'evento' => 'finanzas',
            'correos_adicionales' => "uno@example.test; dos@example.test\nUNO@example.test",
        ]);
        $this->assertSame(['uno@example.test', 'dos@example.test'], DescuentoCgrNotificacion::destinatarios('finanzas', 'funcionario_daf'));

        foreach ([
            'descuentos-cgr.liquidaciones' => 'ensure.role:admin|funcionario_slep',
            'descuentos-cgr.comprobantes' => 'ensure.role:admin|funcionario_daf',
            'descuentos-cgr.auditoria.liquidaciones' => 'ensure.role:admin|auditoria_slep',
            'descuentos-cgr.auditoria.certificado-residuo' => 'ensure.role:admin|auditoria_slep',
            'descuentos-cgr.auditoria.cerrar' => 'ensure.role:admin|auditoria_slep',
            'descuentos-cgr.notificaciones.update' => 'ensure.role:admin',
        ] as $nombre => $middleware) {
            $ruta = app('router')->getRoutes()->getByName($nombre);
            $this->assertNotNull($ruta);
            $this->assertContains($middleware, $ruta->gatherMiddleware());
        }
    }

    public function test_migracion_agrega_estado_ingresado_a_registros_historicos(): void
    {
        Schema::dropIfExists('descuentos_cgr_archivos');
        Schema::dropIfExists('descuentos_cgr_notificaciones');
        Schema::dropIfExists('descuentos_cgr');
        Schema::create('descuentos_cgr', function (Blueprint $table): void {
            $table->id();
            $table->string('nombre');
        });
        $id = DB::table('descuentos_cgr')->insertGetId(['nombre' => 'Registro histórico de prueba']);
        $migracion = require database_path('migrations/2026_09_25_150000_add_flujo_reintegro_descuentos_cgr.php');
        $migracion->up();

        $this->assertSame('ingresado', DB::table('descuentos_cgr')->where('id', $id)->value('estado'));
        $this->assertTrue(Schema::hasTable('descuentos_cgr_archivos'));
        $this->assertTrue(Schema::hasTable('descuentos_cgr_notificaciones'));
        $migracion->down();
        $this->assertFalse(Schema::hasColumn('descuentos_cgr', 'estado'));
    }

    public function test_detalle_muestra_estado_cronograma_y_respaldo_pendiente(): void
    {
        $descuento = $this->crearDescuento();
        $html = app(DescuentoCgrController::class)->show($descuento, app(CronogramaDescuentoCgrService::class))->render();

        $this->assertStringContainsString('Avance del cronograma', $html);
        $this->assertStringContainsString('Ingresado', $html);
        $this->assertStringContainsString('Liquidación', $html);
        $this->assertStringContainsString('Pendiente', $html);
    }

    public function test_controles_de_finanzas_y_auditoria_se_renderizan_por_etapa(): void
    {
        $descuentoCgr = $this->crearDescuento();
        $calculo = app(CronogramaDescuentoCgrService::class)->calcular($descuentoCgr);
        $archivosPorCuota = collect();
        $completos = fn (string $tipo) => false;
        $errors = new \Illuminate\Support\ViewErrorBag;

        $estado = 'descuentos_realizados';
        $puedeRegistrar = false;
        $puedeFinanzas = true;
        $puedeAuditoria = false;
        $finanzas = view('remuneraciones.descuentos-cgr._workflow', compact('descuentoCgr', 'calculo', 'archivosPorCuota', 'completos', 'errors', 'estado', 'puedeRegistrar', 'puedeFinanzas', 'puedeAuditoria'))->render();
        $this->assertStringContainsString('Comprobante de reintegro SIGFE', $finanzas);
        $this->assertStringContainsString('Comprobante de reintegro a TGR', $finanzas);
        $this->assertStringContainsString('Comprobante de transferencia a otra institución', $finanzas);
        $this->assertStringContainsString('Esta carga es opcional', $finanzas);

        $estado = 'en_auditoria';
        $puedeFinanzas = false;
        $puedeAuditoria = true;
        $auditoria = view('remuneraciones.descuentos-cgr._workflow', compact('descuentoCgr', 'calculo', 'archivosPorCuota', 'completos', 'errors', 'estado', 'puedeRegistrar', 'puedeFinanzas', 'puedeAuditoria'))->render();
        $this->assertStringContainsString('Liquidaciones validadas', $auditoria);
        $this->assertStringContainsString('Generar certificado Word', $auditoria);

        $calculo['utm_faltantes'] = [];
        $calculo['saldo_final_utm'] = 0.0001;
        $completos = fn (string $tipo) => true;
        $conResiduo = view('remuneraciones.descuentos-cgr._workflow', compact('descuentoCgr', 'calculo', 'archivosPorCuota', 'completos', 'errors', 'estado', 'puedeRegistrar', 'puedeFinanzas', 'puedeAuditoria'))->render();
        $this->assertStringContainsString('aceptar_residuo_utm', $conResiduo);
        $this->assertStringContainsString('0,0001 UTM', $conResiduo);
    }

    public function test_correo_de_cambio_de_etapa_utiliza_layout_institucional(): void
    {
        $descuento = $this->crearDescuento(['estado' => 'descuentos_realizados']);
        $html = (new DescuentoCgrEtapaMail($descuento, 'finanzas'))->render();

        $this->assertStringContainsString('Descuento CGR para Finanzas', $html);
        $this->assertStringContainsString('Plataforma SLEP', $html);
        $this->assertStringContainsString($descuento->numero_resolucion, $html);
    }

    public function test_auditoria_devuelve_a_finanzas_y_exige_corregir_el_archivo_y_el_folio_seleccionados(): void
    {
        $this->withoutMiddleware([EnsureModuleAccess::class, CoordinarEscrituraPadron::class]);
        $this->withoutVite();
        Mail::fake();
        $auditor = $this->testUser(1, 4);
        $ingreso = $this->testUser(2, 5);
        $finanzas = $this->testUser(3, 6);
        $descuento = $this->crearDescuento(['estado' => 'descuentos_realizados', 'numero_cuotas' => 2]);
        $flujo = app(DescuentoCgrWorkflowService::class);
        foreach (['sigfe', 'tgr'] as $tipo) {
            $flujo->guardarArchivos($descuento, $tipo, [[
                'archivo' => UploadedFile::fake()->create($tipo.'.pdf', 10, 'application/pdf'),
                'cuotas' => [1, 2],
            ]], $finanzas->id, ['folio' => 'F-1', 'fecha_reintegro' => '2026-06-10', 'monto_reintegro_pesos' => 142000]);
        }
        $descuento->update(['estado' => 'en_auditoria', 'enviado_auditoria_en' => now()->subDay()]);
        $observar = route('descuentos-cgr.auditoria.observar', $descuento);
        $reenviar = route('descuentos-cgr.reenviar-auditoria', $descuento);
        $detalle = route('descuentos-cgr.show', $descuento);
        $devolucion = [
            'etapa_destino' => 'descuentos_realizados',
            'observacion' => 'Corregir el folio SIGFE y reemplazar el PDF TGR de la cuota 1.',
        ];

        $this->actingAs($finanzas)->post($observar, $devolucion)->assertForbidden();
        $this->actingAs($auditor)->get($detalle)->assertOk()
            ->assertSee('Observar y devolver')
            ->assertSee('Comprobante SIGFE · Cuota 1 · Folio');
        $this->post($observar, ['etapa_destino' => 'descuentos_realizados'])->assertSessionHasErrors(['observacion', 'elementos']);
        $this->post($observar, $devolucion + ['elementos' => ['numero_resolucion']])->assertSessionHasErrors('elementos');
        $this->post($observar, $devolucion + ['elementos_json' => '["sigfe:1:folio","tgr:1"]'])
            ->assertRedirect($detalle);

        $this->assertSame('descuentos_realizados', $descuento->fresh()->estadoActual());
        $this->actingAs($ingreso)->post($reenviar)->assertForbidden();
        $this->actingAs($finanzas)->get(route('descuentos-cgr.index', ['estado' => 'descuentos_realizados']))
            ->assertOk()->assertSee('Observado por Auditoría');
        $this->get($detalle)->assertOk()->assertSee($devolucion['observacion'])->assertSee('Reenviar a Auditoría');
        $this->post(route('descuentos-cgr.enviar-auditoria', $descuento))->assertSessionHasErrors('estado');
        $this->post($reenviar)->assertSessionHasErrors('elementos');

        $sigfeAntes = $descuento->archivos()->where('tipo', 'sigfe')->where('numero_cuota', 1)->sole();
        $tgrAntes = $descuento->archivos()->where('tipo', 'tgr')->where('numero_cuota', 2)->sole();
        $datos = ['cuotas' => [1], 'folio' => 'F-2', 'fecha_reintegro' => '2026-06-10', 'monto_reintegro_pesos' => 142000];
        $this->post(route('descuentos-cgr.comprobantes', [$descuento, 'sigfe']), $datos)
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['F-2', 'F-2'], $descuento->archivos()->where('tipo', 'sigfe')->orderBy('numero_cuota')->pluck('folio')->all());
        $this->assertSame($sigfeAntes->path, $sigfeAntes->fresh()->path);
        $this->post($reenviar)->assertSessionHasErrors('elementos');
        $this->post(route('descuentos-cgr.comprobantes', [$descuento, 'tgr']), $datos + [
            'archivo' => UploadedFile::fake()->create('tgr-corregido.pdf', 10, 'application/pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->post($reenviar)->assertRedirect($detalle)->assertSessionHasNoErrors();
        $this->assertSame('en_auditoria', $descuento->fresh()->estadoActual());
        $this->assertSame($tgrAntes->path, $tgrAntes->fresh()->path);
        $historial = $descuento->observacionesAuditoria()->sole();
        $this->assertSame($auditor->id, $historial->observada_por_id);
        $this->assertSame($finanzas->id, $historial->reenviada_por_id);
        $this->assertNotNull($historial->reenviada_en);
        $this->actingAs($auditor)->get($detalle)->assertOk()->assertSee('Reenviada')->assertSee($devolucion['observacion']);
    }

    public function test_auditoria_devuelve_a_ingresados_y_retorna_directamente_tras_corregir_el_registro(): void
    {
        $this->withoutMiddleware([EnsureModuleAccess::class, CoordinarEscrituraPadron::class]);
        Mail::fake();
        $auditor = $this->testUser(1, 4);
        $ingreso = $this->testUser(2, 5);
        $descuento = $this->crearDescuento([
            'estado' => 'en_auditoria', 'certificado_generado_en' => now(),
            'certificado_interes_nominal' => true,
            'certificado_firmado_path' => 'descuentos-cgr/pruebas/firmado.pdf',
        ]);
        Storage::disk('local')->put($descuento->certificado_firmado_path, '%PDF');
        foreach (['liquidacion', 'sigfe', 'tgr', 'liquidacion_validada'] as $tipo) {
            $this->registrarArchivoKpi($descuento, 1, $tipo);
        }

        $detalle = route('descuentos-cgr.show', $descuento);
        $observar = route('descuentos-cgr.auditoria.observar', $descuento);
        $reenviar = route('descuentos-cgr.reenviar-auditoria', $descuento);
        $devolver = [
            'etapa_destino' => 'ingresado', 'observacion' => 'Revisar deuda en pesos y liquidación de sueldo.',
            'elementos' => ['deuda_definitiva_pesos', 'liquidacion:1'],
        ];
        $this->actingAs($auditor)->post($observar, $devolver)->assertRedirect($detalle);
        $this->post($observar, $devolver)->assertSessionHasErrors('estado');
        $this->assertNull($descuento->fresh()->certificado_firmado_path);
        $this->assertFalse($descuento->fresh()->certificado_interes_nominal);
        $this->assertFalse($descuento->archivos()->where('tipo', 'liquidacion_validada')->exists());
        $this->assertSame($descuento->certificado_firmado_path, $descuento->observacionesAuditoria()->sole()->respaldos_previos['certificado']['certificado_firmado_path']);
        Storage::disk('local')->assertExists($descuento->certificado_firmado_path);

        $datos = $descuento->only([
            'rut', 'numero_resolucion', 'deuda_equivalente_utm', 'cuota_utm',
            'numero_cuotas', 'tasa_interes_anual', 'tasa_interes_mensual',
        ]) + ['fecha_primer_descuento' => '2026-02', 'deuda_definitiva_pesos' => 150000];
        $editar = route('descuentos-cgr.update', $descuento);
        $this->actingAs($ingreso)->delete(route('descuentos-cgr.destroy', $descuento))->assertForbidden();
        $this->put($editar, array_replace($datos, ['numero_cuotas' => 2]))->assertSessionHasErrors('numero_cuotas');
        $this->put($editar, $datos)->assertRedirect($detalle)->assertSessionHasNoErrors();
        $this->post($reenviar)->assertSessionHasErrors('elementos');
        $this->post(route('descuentos-cgr.liquidaciones', $descuento), [
            'liquidaciones' => [1 => UploadedFile::fake()->create('liquidacion-corregida.pdf', 10, 'application/pdf')],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($reenviar)->assertRedirect($detalle)->assertSessionHasNoErrors();

        $this->assertSame('en_auditoria', $descuento->fresh()->estadoActual());
        $this->assertSame(150000, $descuento->fresh()->deuda_definitiva_pesos);
        $this->assertSame($ingreso->id, $descuento->observacionesAuditoria()->sole()->reenviada_por_id);
        $this->assertCount(3, $descuento->archivos);
    }

    public function test_ajustar_numero_de_cuotas_exige_completar_los_respaldos_nuevos_en_su_etapa(): void
    {
        $this->withoutMiddleware([EnsureModuleAccess::class, CoordinarEscrituraPadron::class]);
        Mail::fake();
        $auditor = $this->testUser(1, 4);
        $ingreso = $this->testUser(2, 5);
        $finanzas = $this->testUser(3, 6);
        $descuento = $this->crearDescuento(['estado' => 'en_auditoria']);
        foreach (['liquidacion', 'sigfe', 'tgr'] as $tipo) {
            $this->registrarArchivoKpi($descuento, 1, $tipo);
        }
        $detalle = route('descuentos-cgr.show', $descuento);
        $reenviar = route('descuentos-cgr.reenviar-auditoria', $descuento);
        $this->actingAs($auditor)->post(route('descuentos-cgr.auditoria.observar', $descuento), [
            'etapa_destino' => 'ingresado', 'observacion' => 'Falta una cuota en el cronograma.',
            'elementos' => ['numero_cuotas'],
        ])->assertRedirect($detalle);

        $datos = $descuento->only([
            'rut', 'numero_resolucion', 'deuda_definitiva_pesos', 'deuda_equivalente_utm',
            'cuota_utm', 'tasa_interes_anual', 'tasa_interes_mensual',
        ]) + ['fecha_primer_descuento' => '2026-02', 'numero_cuotas' => 2];
        $this->actingAs($ingreso)->put(route('descuentos-cgr.update', $descuento), $datos)
            ->assertRedirect($detalle)->assertSessionHasNoErrors();
        $this->post($reenviar)->assertSessionHasErrors('documentos');
        $this->registrarArchivoKpi($descuento, 2, 'liquidacion');
        $this->post($reenviar)->assertRedirect($detalle)->assertSessionHasNoErrors();
        $this->assertSame('descuentos_realizados', $descuento->fresh()->estadoActual());
        $this->assertNull($descuento->observacionesAuditoria()->sole()->reenviada_en);

        $this->actingAs($finanzas)->post($reenviar)->assertSessionHasErrors('documentos');
        $this->registrarArchivoKpi($descuento, 2, 'sigfe');
        $this->registrarArchivoKpi($descuento, 2, 'tgr');
        $this->post($reenviar)->assertRedirect($detalle)->assertSessionHasNoErrors();
        $this->assertSame('en_auditoria', $descuento->fresh()->estadoActual());
        $this->assertSame($finanzas->id, $descuento->observacionesAuditoria()->sole()->reenviada_por_id);
    }

    private function leerExcelEtapa(string $contenido): Spreadsheet
    {
        $temporal = tempnam(sys_get_temp_dir(), 'cgr_excel_');
        try {
            file_put_contents($temporal, $contenido);

            return (new Xlsx)->load($temporal);
        } finally {
            unlink($temporal);
        }
    }

    private function crearDescuento(array $atributos = []): DescuentoCgr
    {
        return DescuentoCgr::create(array_merge([
            'rut' => '12345678-5',
            'nombre' => 'Persona Ejemplo',
            'origen_funcionario' => ReemplazoPersonalRutService::ORIGEN_ESTABLECIMIENTO,
            'numero_resolucion' => '4553-2026',
            'fecha_resolucion' => '2026-01-15',
            'deuda_definitiva_pesos' => 142000,
            'deuda_equivalente_utm' => 2.0560,
            'cuota_utm' => 2.0560,
            'numero_cuotas' => 1,
            'tasa_interes_anual' => 12,
            'tasa_interes_mensual' => 1,
            'fecha_primer_descuento' => '2026-02-01',
            'resolucion_pdf_path' => 'descuentos-cgr/resoluciones/2026/resolucion.pdf',
            'resolucion_pdf_nombre' => 'resolucion.pdf',
            'resolucion_pdf_tamano' => 15,
        ], $atributos));
    }

    private function registrarArchivoKpi(DescuentoCgr $descuento, int $cuota, string $tipo): void
    {
        DB::table('descuentos_cgr_archivos')->insert([
            'descuento_cgr_id' => $descuento->id,
            'numero_cuota' => $cuota,
            'tipo' => $tipo,
            'grupo_archivo' => (string) \Illuminate\Support\Str::uuid(),
            'path' => "descuentos-cgr/pruebas/{$tipo}-{$descuento->id}-{$cuota}.pdf",
            'nombre_original' => 'documento.pdf',
            'tamano' => 100,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function textoCertificado(string $contenido): string
    {
        $temporal = tempnam(sys_get_temp_dir(), 'cgr_xml_');
        file_put_contents($temporal, $contenido);
        $zip = new \ZipArchive;
        try {
            $this->assertTrue($zip->open($temporal));

            $documento = new \DOMDocument;
            $documento->loadXML((string) $zip->getFromName('word/document.xml'));

            return $documento->textContent;
        } finally {
            $zip->close();
            @unlink($temporal);
        }
    }
}
