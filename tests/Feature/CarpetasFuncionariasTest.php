<?php

namespace Tests\Feature;

use App\Models\CarpetaFuncionaria;
use App\Models\FuncionarioApiIntegration;
use App\Support\SlepUiRegistry;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\IsolatedSecurityTestCase;

class CarpetasFuncionariasTest extends IsolatedSecurityTestCase
{
    private const CONSULTA = '/api/v1/padron/vinculos/consultar';
    private const CREAR = '/api/v1/carpetas-funcionarias';
    private const WEB = '/carpetas-funcionarias';
    private const RUT = '990000018';
    private const RUN_SIN_AGOSTO = '990000026';
    private const PERIODO = ['anio' => 2026, 'mes' => 8];
    private const MIGRACION = '2026_12_04_090000_create_carpetas_funcionarias';
    private const MIGRACION_DOCUMENTOS = '2026_12_04_120000_create_carpetas_funcionarias_documentos';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-04 12:00:00', 'America/Santiago'));
        Schema::table('users', fn (Blueprint $table) => $table->unsignedBigInteger('establecimiento_id')->nullable());
        Schema::table('permissions', fn (Blueprint $table) => $table->timestamps());
        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
        $this->catalogo();
    }

    private function catalogo(): void
    {
        Schema::create('establecimientos', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('rbd');
            $table->string('nombre_establecimiento');
        });
        DB::table('establecimientos')->insert([
            ['id' => 1, 'rbd' => 99991, 'nombre_establecimiento' => 'Escuela sintética Uno'],
            ['id' => 2, 'rbd' => 99992, 'nombre_establecimiento' => 'Escuela sintética Dos'],
            ['id' => 3, 'rbd' => 99993, 'nombre_establecimiento' => 'Escuela sintética Tres'],
        ]);
        Schema::create('funcionarios_ac_autorizados', function (Blueprint $table): void {
            $table->string('rut_normalizado');
            $table->string('estado_autorizacion')->default('activo');
            $table->date('fecha_inicio_autorizacion')->nullable();
            $table->date('fecha_fin_autorizacion')->nullable();
        });
        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });
        foreach ([
            '2026_01_29_000001_create_reemplazos_personal_table',
            '2026_03_25_210000_add_vigencia_and_bienios_to_reemplazos_personal_table',
            '2026_10_22_220000_create_funcionario_consulta_api',
            '2026_10_22_221000_index_rut_for_funcionario_consulta',
            self::MIGRACION,
            self::MIGRACION_DOCUMENTOS,
        ] as $file) {
            (require database_path('migrations/'.$file.'.php'))->up();
        }
    }

    private function contrato(array $attributes = []): void
    {
        DB::table('reemplazos_personal')->insert($attributes + self::PERIODO + [
            'rut' => self::RUT,
            'nombre' => 'Persona sintética',
            'establecimiento_id' => 1,
            'rbd' => 99991,
            'vigente' => true,
            'row_hash' => hash('sha256', Str::random(20)),
        ]);
    }

    private function token(string $ability, int $days = 1, int $limit = 30): string
    {
        $integration = FuncionarioApiIntegration::create([
            'name' => 'Integración sintética '.Str::random(8), 'enabled' => true, 'requests_per_minute' => $limit,
        ]);

        return $integration->createToken('sintético', [$ability], now()->addDays($days))->plainTextToken;
    }

    private function api(string $uri, array $data, ?string $token = null)
    {
        Auth::forgetGuards();

        return $this->postJson($uri, $data, $token ? ['Authorization' => 'Bearer '.$token] : []);
    }

    public function test_consulta_ambas_fuentes_y_crea_expediente_de_administracion_central(): void
    {
        DB::table('funcionarios_ac_autorizados')->insert(['rut_normalizado' => '99.000.002-6']);
        $this->contrato(['rut' => '99.000.001-8']);
        $this->contrato(['rut' => '99000001-8', 'establecimiento_id' => 2, 'rbd' => 99992]);
        $this->contrato(['establecimiento_id' => 3, 'rbd' => 99993, 'mes' => 9]);
        $token = $this->token(FuncionarioApiIntegration::CONSULTAR_VINCULOS);
        $datos = self::PERIODO + [
            'ruts' => [self::RUT, self::RUN_SIN_AGOSTO], 'incluir_fuentes' => true,
        ];
        $this->api(self::CONSULTA, $datos, $token)->assertOk()
            ->assertJsonPath('resultados.0.estado', 'encontrado')
            ->assertJsonPath('resultados.0.fuentes.reemplazos_personal', true)
            ->assertJsonPath('resultados.1.fuentes.funcionarios_ac_autorizados', true)
            ->assertJsonPath('resultados.1.fuentes.autorizacion_ac_vigente', true)
            ->assertJsonPath('resultados.1.fuentes.reemplazos_personal', false)
            ->assertJsonPath('resultados.1.estado', 'encontrado')
            ->assertJsonPath('resultados.1.vinculos', []);

        $this->api(self::CONSULTA, array_replace($datos, ['incluir_fuentes' => false]), $token)
            ->assertOk()
            ->assertJsonMissingPath('resultados.0.fuentes')
            ->assertJsonPath('resultados.1.estado', 'sin_coincidencia');

        $alta = $this->token(FuncionarioApiIntegration::CREAR_CARPETAS);
        $id = $this->api(self::CREAR, self::PERIODO + ['rut' => self::RUN_SIN_AGOSTO], $alta)
            ->assertCreated()->assertJsonPath('vinculos', [])->json('id');
        DB::table('funcionarios_ac_autorizados')->insert(['rut_normalizado' => self::RUT]);
        $this->api(self::CONSULTA, $datos, $token)->assertOk()
            ->assertJsonPath('resultados.0.estado', 'revision_requerida')
            ->assertJsonPath('resultados.0.motivo', 'dependencia_ac_en_revision')
            ->assertJsonPath('resultados.0.fuentes.funcionarios_ac_autorizados', true)
            ->assertJsonPath('resultados.0.fuentes.reemplazos_personal', true)
            ->assertJsonCount(2, 'resultados.0.vinculos')
            ->assertJsonPath('resultados.0.vinculos.0.rbd', 99991)
            ->assertJsonPath('resultados.0.vinculos.1.rbd', 99992)
            ->assertJsonPath('resultados.1.carpeta_id', $id);
    }

    public function test_consulta_ac_incluye_ambos_extremos_de_hoy_segun_fecha_de_chile(): void
    {
        $zonaAnterior = date_default_timezone_get();
        date_default_timezone_set('UTC');
        try {
            $this->travelTo(Carbon::parse('2026-12-05 01:30:00', 'UTC'));
            $this->assertSame('2026-12-05', now()->toDateString());
            DB::table('funcionarios_ac_autorizados')->insert([
                ['rut_normalizado' => self::RUT, 'fecha_inicio_autorizacion' => '2026-12-04', 'fecha_fin_autorizacion' => null],
                ['rut_normalizado' => self::RUN_SIN_AGOSTO, 'fecha_inicio_autorizacion' => null, 'fecha_fin_autorizacion' => '2026-12-04'],
            ]);

            $this->api(self::CONSULTA, self::PERIODO + [
                'ruts' => [self::RUT, self::RUN_SIN_AGOSTO], 'incluir_fuentes' => true,
            ], $this->token(FuncionarioApiIntegration::CONSULTAR_VINCULOS))
                ->assertOk()
                ->assertJsonPath('resultados.0.estado', 'encontrado')
                ->assertJsonPath('resultados.0.fuentes.autorizacion_ac_vigente', true)
                ->assertJsonPath('resultados.1.estado', 'encontrado')
                ->assertJsonPath('resultados.1.fuentes.autorizacion_ac_vigente', true);
        } finally {
            date_default_timezone_set($zonaAnterior);
        }
    }

    #[DataProvider('autorizacionesNoVigentes')]
    public function test_consulta_excluye_autorizaciones_no_vigentes(array $autorizacion): void
    {
        $this->contrato();
        DB::table('funcionarios_ac_autorizados')->insert([
            ['rut_normalizado' => self::RUT] + $autorizacion,
            ['rut_normalizado' => self::RUN_SIN_AGOSTO] + $autorizacion,
        ]);
        $this->api(self::CONSULTA, self::PERIODO + [
            'ruts' => [self::RUT, self::RUN_SIN_AGOSTO], 'incluir_fuentes' => true,
        ], $this->token(FuncionarioApiIntegration::CONSULTAR_VINCULOS))
            ->assertOk()
            ->assertJsonPath('resultados.0.estado', 'encontrado')
            ->assertJsonPath('resultados.0.vinculos.0.rbd', 99991)
            ->assertJsonPath('resultados.0.fuentes', [
                'funcionarios_ac_autorizados' => false, 'autorizacion_ac_vigente' => false, 'reemplazos_personal' => true,
            ])
            ->assertJsonPath('resultados.0.motivo', null)
            ->assertJsonPath('resultados.1.estado', 'sin_coincidencia')
            ->assertJsonPath('resultados.1.vinculos', [])
            ->assertJsonPath('resultados.1.fuentes', [
                'funcionarios_ac_autorizados' => false, 'autorizacion_ac_vigente' => false, 'reemplazos_personal' => false,
            ])
            ->assertJsonPath('resultados.1.motivo', null);
    }

    public static function autorizacionesNoVigentes(): array
    {
        return [
            'inactiva sin fechas' => [['estado_autorizacion' => 'inactivo']],
            'inicio futuro' => [['fecha_inicio_autorizacion' => '2026-12-05']],
            'término vencido' => [['fecha_fin_autorizacion' => '2026-12-03']],
        ];
    }

    public function test_importacion_asocia_el_archivo_y_permite_abrirlo_solo_con_acceso_vigente(): void
    {
        Storage::fake('local');
        $this->contrato();
        $this->contrato(['establecimiento_id' => 2, 'rbd' => 99992]);
        $alta = $this->token(FuncionarioApiIntegration::CREAR_CARPETAS);
        $id = $this->api(self::CREAR, self::PERIODO + ['rut' => self::RUT], $alta)->assertCreated()->json('id');
        $uri = self::CREAR.'/'.$id.'/documentos';
        $token = $this->token(FuncionarioApiIntegration::IMPORTAR_DOCUMENTOS);
        $subir = function (string $token, array $cambios = []) use ($uri) {
            Auth::forgetGuards();
            return $this->post($uri, $cambios + [
                'drive_id' => 'unidad-sintetica', 'item_id' => 'item-1',
                'ruta_relativa' => 'Certificados/ejemplo.pdf', 'programa' => '02', 'rbd' => 99991,
                'archivo' => UploadedFile::fake()->createWithContent('ejemplo.pdf', 'archivo sintético'),
            ], ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']);
        };

        $subir($alta)->assertForbidden();
        $subir($token, ['rbd' => 99993])->assertUnprocessable()->assertJsonPath('estado', 'rbd_sin_vinculo');
        $subir($token, ['ruta_relativa' => '../ejemplo.pdf'])->assertUnprocessable()->assertJsonPath('estado', 'ruta_invalida');
        $archivo = $subir($token)->assertCreated()
            ->assertJsonPath('estado', 'copiado')->assertJsonPath('carpeta_id', $id)->json('id');
        $carpeta = CarpetaFuncionaria::findOrFail($id);
        $registro = $carpeta->documentos()->sole();
        $this->assertSame($registro->id, $archivo);
        $this->assertSame($id, $registro->carpeta_id);
        $disco = Storage::disk('local');
        $ruta = $registro->rutaAlmacenamiento($carpeta);
        $disco->assertExists($ruta);
        $this->assertSame('archivo sintético', $disco->get($ruta));

        $subir($token)->assertOk()->assertJsonPath('id', $archivo)
            ->assertJsonPath('estado', 'ya_importado')->assertJsonPath('carpeta_id', $id);
        $disco->delete($ruta);
        $subir($token)->assertOk()->assertJsonPath('id', $archivo)
            ->assertJsonPath('estado', 'ya_importado')->assertJsonPath('carpeta_id', $id);
        $disco->assertExists($ruta);
        $this->assertDatabaseCount('carpetas_funcionarias_documentos', 1);
        $this->assertCount(1, $disco->allFiles($carpeta->directorioDocumentos()));
        Storage::disk('public')->assertMissing($ruta);

        DB::table('roles')->insert(['id' => 4, 'name' => 'funcionario_estab', 'guard_name' => 'web']);
        $central = $this->testUser(1, 3);
        $establecimiento = $this->testUser(2, 4);
        $establecimiento->update(['establecimiento_id' => 1]);
        $otroRbd = $this->testUser(3, 4);
        $otroRbd->update(['establecimiento_id' => 2]);
        $detalle = self::WEB.'/'.$id;
        $descarga = $detalle.'/documentos/'.$archivo;

        $this->actingAs($central, 'web')->followingRedirects()->post(self::WEB, ['rut' => self::RUT])
            ->assertOk()->assertSeeText('ejemplo.pdf')->assertSeeText('Ruta Certificados/ejemplo.pdf')
            ->assertSeeText('04/12/2026')->assertSee($descarga);
        $this->get($descarga)->assertDownload('ejemplo.pdf');
        $this->actingAs($establecimiento, 'web')->get($detalle)->assertOk()->assertSee($descarga);
        $this->get($descarga)->assertDownload('ejemplo.pdf');
        $this->actingAs($otroRbd, 'web')->get($detalle)->assertOk()->assertDontSeeText('ejemplo.pdf');
        $this->get($descarga)->assertNotFound();

        $disco->delete($ruta);
        $this->actingAs($establecimiento, 'web')->get($detalle)->assertOk()
            ->assertSeeText('Archivo no disponible')->assertSeeText('ejemplo.pdf')->assertDontSee($descarga);
        $this->get($descarga)->assertNotFound();
    }

    public function test_consulta_agosto_agrupa_contratos_por_establecimiento_y_marca_run_sin_coincidencia(): void
    {
        $this->contrato(['rut' => '99.000.001-8', 'vigente' => false]);
        $this->contrato();
        $this->contrato(['establecimiento_id' => 2, 'rbd' => 99992]);
        $this->contrato(['establecimiento_id' => 3, 'rbd' => 99993, 'mes' => 9]);
        $this->contrato(['rut' => self::RUN_SIN_AGOSTO, 'anio' => 2025]);
        $token = $this->token(FuncionarioApiIntegration::CONSULTAR_VINCULOS);

        $this->api(self::CONSULTA, self::PERIODO + ['ruts' => ['99.000.001-8', self::RUT, self::RUN_SIN_AGOSTO]], $token)
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(self::PERIODO + ['resultados' => [
                ['rut' => self::RUT, 'estado' => 'encontrado', 'vinculos' => [
                    ['establecimiento_id' => 1, 'rbd' => 99991, 'rbd_padron' => [99991], 'observaciones' => []],
                    ['establecimiento_id' => 2, 'rbd' => 99992, 'rbd_padron' => [99992], 'observaciones' => []],
                ]],
                ['rut' => self::RUN_SIN_AGOSTO, 'estado' => 'sin_coincidencia', 'vinculos' => []],
            ]]);
        $audit = DB::table('funcionario_consulta_audits')->sole();
        $this->assertSame('padron_vinculos:completado', $audit->outcome);
        $this->assertNull($audit->rut_fingerprint);
        $this->assertStringNotContainsString(self::RUT, json_encode($audit));
        $this->assertStringNotContainsString($token, json_encode($audit));
    }

    public function test_consulta_identifica_rbd_ausente_inconsistente_y_vinculo_huerfano(): void
    {
        $this->contrato();
        $this->contrato(['rbd' => 0]);
        $this->contrato(['rbd' => 99992]);
        $this->contrato(['establecimiento_id' => null]);
        $token = $this->token(FuncionarioApiIntegration::CONSULTAR_VINCULOS);
        $response = $this->api(self::CONSULTA, self::PERIODO + ['ruts' => [self::RUT]], $token)->assertOk();
        $this->assertSame('revision_requerida', $response->json('resultados.0.estado'));
        $vinculos = collect($response->json('resultados.0.vinculos'));
        $this->assertCount(2, $vinculos);
        $this->assertSame(['rbd_ausente', 'rbd_inconsistente'], $vinculos->firstWhere('establecimiento_id', 1)['observaciones']);
        $this->assertSame(['establecimiento_no_identificado'], $vinculos->firstWhere('establecimiento_id', null)['observaciones']);
    }

    public function test_rechaza_periodo_distinto_run_invalido_y_mas_de_cien_run(): void
    {
        $token = $this->token(FuncionarioApiIntegration::CONSULTAR_VINCULOS);
        foreach ([
            ['anio' => 2026, 'mes' => 9, 'ruts' => [self::RUT]],
            self::PERIODO + ['ruts' => array_fill(0, 101, self::RUT)],
            self::PERIODO + ['ruts' => ['una_clave' => self::RUT]],
            self::PERIODO + ['ruts' => []],
        ] as $invalid) {
            $this->api(self::CONSULTA, $invalid, $token)->assertUnprocessable()->assertJsonPath('error', 'solicitud_invalida');
        }
        $this->api(self::CONSULTA, self::PERIODO + ['ruts' => [self::RUT, '990000019', ['rut' => self::RUT]]], $token)
            ->assertUnprocessable()->assertJsonPath('indices_invalidos', [1, 2])->assertDontSee('990000019');
        $crear = $this->token(FuncionarioApiIntegration::CREAR_CARPETAS);
        $this->api(self::CREAR, self::PERIODO + ['rut' => '990000019'], $crear)->assertUnprocessable();
        $this->api(self::CREAR, ['anio' => 2025, 'mes' => 8, 'rut' => self::RUT], $crear)->assertUnprocessable();
        $this->assertDatabaseCount('carpetas_funcionarias', 0);
    }

    public function test_exige_capacidades_explicitas_vencimiento_y_limita_por_integracion(): void
    {
        $datos = self::PERIODO + ['ruts' => [self::RUT]];
        $consulta = $this->token(FuncionarioApiIntegration::CONSULTAR_VINCULOS, limit: 1);
        $crear = $this->token(FuncionarioApiIntegration::CREAR_CARPETAS);
        $this->api(self::CONSULTA, $datos)->assertUnauthorized();
        $this->api(self::CONSULTA, $datos, $crear)->assertForbidden();
        $this->api(self::CREAR, self::PERIODO + ['rut' => self::RUT], $consulta)->assertForbidden();
        $this->api(self::CONSULTA, $datos, $this->token('*'))->assertForbidden();
        $this->api(self::CONSULTA, $datos, $this->token(FuncionarioApiIntegration::ABILITY))->assertForbidden();
        $this->api(self::CONSULTA, $datos, $this->token(FuncionarioApiIntegration::CONSULTAR_VINCULOS, -1))->assertUnauthorized();
        $this->api(self::CONSULTA, $datos, $consulta)->assertOk();
        $this->api(self::CONSULTA, $datos, $consulta)->assertTooManyRequests()->assertHeader('Retry-After');
    }

    public function test_creacion_vuelve_a_consultar_y_requiere_revision_sin_escrituras(): void
    {
        $token = $this->token(FuncionarioApiIntegration::CREAR_CARPETAS);
        $datos = self::PERIODO + ['rut' => self::RUT, 'establecimiento_id' => 2, 'vinculos' => [['establecimiento_id' => 2]]];
        $this->api(self::CREAR, $datos, $token)->assertUnprocessable()
            ->assertJsonPath('estado', 'revision_requerida')->assertJsonPath('motivo', 'sin_coincidencia');
        $this->contrato();
        $this->contrato(['establecimiento_id' => 2, 'rbd' => 99991]);
        $this->api(self::CREAR, $datos, $token)->assertUnprocessable()
            ->assertJsonPath('motivo', 'vinculos_inconsistentes')->assertJsonMissingPath('id');
        $this->assertDatabaseCount('carpetas_funcionarias', 0);
        $this->assertDatabaseCount('carpeta_funcionaria_vinculos', 0);
    }

    public function test_crea_una_carpeta_vacia_y_reutiliza_su_identificador(): void
    {
        $this->contrato();
        $this->contrato();
        $this->contrato(['establecimiento_id' => 2, 'rbd' => 99992]);
        $token = $this->token(FuncionarioApiIntegration::CREAR_CARPETAS);
        $datos = self::PERIODO + ['rut' => self::RUT, 'establecimiento_id' => 3];
        $id = $this->api(self::CREAR, $datos, $token)->assertCreated()->assertJsonPath('estado', 'creada')
            ->assertJsonCount(2, 'vinculos')->json('id');
        $this->assertTrue(Str::isUuid($id));
        $this->api(self::CREAR, [...$datos, 'rut' => '99.000.001-8'], $token)->assertOk()
            ->assertJsonPath('estado', 'reutilizada')->assertJsonPath('id', $id);
        $this->assertDatabaseCount('carpetas_funcionarias', 1);
        $this->assertDatabaseCount('carpeta_funcionaria_vinculos', 2);
        $carpeta = CarpetaFuncionaria::findOrFail($id);
        $this->assertSame('carpetas-funcionarias/'.$id, $carpeta->directorioDocumentos());
        $this->assertSame([], Storage::disk(CarpetaFuncionaria::DISCO_DOCUMENTOS)->allFiles());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_reintento_incorpora_correcciones_validas_de_agosto_sin_cambiar_id(): void
    {
        $this->contrato();
        $token = $this->token(FuncionarioApiIntegration::CREAR_CARPETAS);
        $datos = self::PERIODO + ['rut' => self::RUT];
        $id = $this->api(self::CREAR, $datos, $token)->assertCreated()->json('id');

        DB::table('reemplazos_personal')->update(['establecimiento_id' => 2]);
        $this->api(self::CREAR, $datos, $token)->assertUnprocessable()->assertJsonPath('estado', 'revision_requerida');
        $this->assertDatabaseHas('carpeta_funcionaria_vinculos', ['carpeta_id' => $id, 'establecimiento_id' => 1]);

        DB::table('reemplazos_personal')->update(['rbd' => 99992]);
        $this->api(self::CREAR, $datos, $token)->assertOk()->assertJsonPath('id', $id)
            ->assertJsonPath('vinculos', [['establecimiento_id' => 2, 'rbd' => 99992]]);
        $this->assertDatabaseCount('carpeta_funcionaria_vinculos', 1);
    }

    public function test_administrador_puede_emitir_y_renovar_token_con_capacidad_del_piloto(): void
    {
        $admin = $this->testUser(1, 3);
        $uri = '/admin/integraciones-funcionarios';
        $this->actingAs($admin, 'web')->post($uri, [
            'name' => 'Sistema sintético con permiso de carpetas', 'requests_per_minute' => 30, 'token_days' => 7,
            'ability' => FuncionarioApiIntegration::CREAR_CARPETAS,
        ])->assertOk()->assertViewIs('admin.funcionarios-api.token');
        $integration = FuncionarioApiIntegration::sole();
        $this->assertSame([FuncionarioApiIntegration::CREAR_CARPETAS], $integration->tokens()->sole()->abilities);
        $this->post($uri.'/'.$integration->id.'/token', ['token_days' => 7])->assertOk();
        $this->assertSame([FuncionarioApiIntegration::CREAR_CARPETAS], $integration->tokens()->sole()->abilities);
    }

    public function test_alcance_web_se_evalua_con_padron_vigente_y_no_con_evidencia_de_agosto(): void
    {
        $this->contrato();
        $id = $this->api(self::CREAR, self::PERIODO + ['rut' => self::RUT], $this->token(FuncionarioApiIntegration::CREAR_CARPETAS))
            ->assertCreated()->json('id');

        DB::table('roles')->insert([
            ['id' => 4, 'name' => 'funcionario_estab', 'guard_name' => 'web'],
            ['id' => 5, 'name' => 'coordinador_gdp', 'guard_name' => 'web'],
        ]);
        $central = $this->testUser(1, 5);
        $escuelaAnterior = $this->testUser(2, 4);
        $escuelaAnterior->update(['establecimiento_id' => 1]);
        $escuelaVigente = $this->testUser(3, 4);
        $escuelaVigente->update(['establecimiento_id' => 2]);
        $sinEscuela = $this->testUser(4, 4);

        $this->contrato(['mes' => 12, 'rut' => self::RUN_SIN_AGOSTO]);
        $this->contrato(['mes' => 12, 'establecimiento_id' => 2, 'rbd' => 99992, 'fecha_termino' => '2026-12-04']);
        $detail = self::WEB.'/'.$id;
        $this->actingAs($escuelaAnterior, 'web')->get($detail.'?establecimiento_id=2')->assertNotFound();
        $this->get(self::WEB.'?establecimiento_id=2')->assertOk()->assertDontSee($detail);
        $this->actingAs($sinEscuela, 'web')->get($detail)->assertForbidden();
        $this->actingAs($escuelaVigente, 'web')->get(self::WEB)->assertOk()->assertSee($detail);
        $this->get($detail)->assertOk()->assertSee('La carpeta todavía no contiene documentos.')
            ->assertDontSee('Escuela sintética Uno');
        $this->post(self::WEB, ['rut' => self::RUT])->assertForbidden();
        $this->actingAs($central, 'web')->get($detail)->assertOk()->assertSee('Escuela sintética Uno');
        $this->post(self::WEB, ['rut' => self::RUT])->assertRedirect($detail);
        $this->assertContains('carpetas-funcionarias.index', collect(SlepUiRegistry::menuGroups($central, 'coordinador_gdp'))->flatten(1)->pluck('route'));
        Storage::fake('local');
        $carpeta = CarpetaFuncionaria::findOrFail($id);
        $documentos = [];
        foreach (['Central.pdf' => null, 'OtraEscuela.pdf' => 99991, 'MiEscuela.pdf' => 99992] as $ruta => $rbd) {
            $documento = $carpeta->documentos()->create([
                'id' => (string) Str::uuid(), 'ruta_relativa' => $ruta, 'rbd' => $rbd,
                'origen_hash' => hash('sha256', $ruta), 'sha256' => hash('sha256', 'archivo'), 'bytes' => 7,
            ]);
            Storage::disk('local')->put($documento->rutaAlmacenamiento($carpeta), 'archivo');
            $documentos[$ruta] = $detail.'/documentos/'.$documento->id;
        }
        $this->get($detail)->assertOk()->assertSee('Central.pdf')->assertSee('OtraEscuela.pdf');
        $this->actingAs($escuelaVigente, 'web')->get($detail)->assertOk()->assertSee('MiEscuela.pdf')
            ->assertDontSee('Central.pdf')->assertDontSee('OtraEscuela.pdf');
        $this->get($documentos['MiEscuela.pdf'])->assertOk()->assertDownload('MiEscuela.pdf');
        $this->get($documentos['Central.pdf'])->assertNotFound();
        $this->get($documentos['OtraEscuela.pdf'])->assertNotFound();
        $this->travel(1)->day();
        $this->actingAs($escuelaVigente, 'web')->get($detail)->assertNotFound();
    }

    public function test_fallo_de_base_no_divulga_run_ni_token_en_log_o_respuesta(): void
    {
        $token = $this->token(FuncionarioApiIntegration::CREAR_CARPETAS);
        Schema::drop('reemplazos_personal');
        $this->api(self::CREAR, self::PERIODO + ['rut' => self::RUT], $token)
            ->assertServiceUnavailable()->assertDontSee(self::RUT)->assertDontSee($token);
        Log::shouldNotHaveReceived('error');
        $this->assertDatabaseHas('funcionario_consulta_audits', ['outcome' => 'carpeta_crear:http_503', 'rut_fingerprint' => null]);
    }

    public function test_formulario_abre_carpeta_de_administracion_central_sin_vinculos_de_agosto(): void
    {
        DB::table('funcionarios_ac_autorizados')->insert([
            'rut_normalizado' => self::RUN_SIN_AGOSTO,
            'fecha_inicio_autorizacion' => '2026-12-04',
            'fecha_fin_autorizacion' => '2026-12-04',
        ]);
        $this->actingAs($this->testUser(1, 3), 'web');
        $this->get(self::WEB)->assertOk()->assertSee('autorizaciones vigentes de Administración Central');

        $respuesta = $this->post(self::WEB, ['rut' => '99.000.002-6']);
        $carpeta = CarpetaFuncionaria::sole();
        $respuesta->assertRedirect(self::WEB.'/'.$carpeta->id)->assertSessionHas('success', 'Carpeta creada.');
        $this->post(self::WEB, ['rut' => self::RUN_SIN_AGOSTO])
            ->assertRedirect(self::WEB.'/'.$carpeta->id)->assertSessionHas('success', 'Se abrió la carpeta existente.');
        $this->assertDatabaseCount('carpetas_funcionarias', 1);
        $this->assertDatabaseCount('carpeta_funcionaria_vinculos', 0);
    }

    public function test_formulario_indica_que_no_se_encuentra_registro_sin_coincidencias_vigentes(): void
    {
        $this->actingAs($this->testUser(1, 3), 'web');
        $datos = ['rut' => self::RUN_SIN_AGOSTO];
        $aviso = 'No se encuentra registro para el RUN ingresado.';

        $this->followingRedirects()->post(self::WEB, $datos)->assertOk()->assertSee($aviso);
        DB::table('funcionarios_ac_autorizados')->insert([
            'rut_normalizado' => self::RUN_SIN_AGOSTO, 'fecha_fin_autorizacion' => '2026-12-03',
        ]);
        $this->post(self::WEB, $datos)->assertRedirect(self::WEB)->assertSessionHasErrors(['rut' => $aviso]);
        $this->assertDatabaseCount('carpetas_funcionarias', 0);
    }

    public function test_formulario_distingue_el_cruce_de_ambas_fuentes_de_un_registro_faltante(): void
    {
        $this->contrato();
        DB::table('funcionarios_ac_autorizados')->insert(['rut_normalizado' => self::RUT]);
        $this->actingAs($this->testUser(1, 3), 'web')->post(self::WEB, ['rut' => self::RUT])
            ->assertRedirect(self::WEB)
            ->assertSessionHasErrors(['rut' => 'Revisión requerida. Comprueba la autorización de Administración Central y los vínculos de agosto de 2026.']);
        $this->assertDatabaseCount('carpetas_funcionarias', 0);
    }

    public function test_migracion_recupera_indice_y_clave_foranea_sin_perder_vinculos(): void
    {
        $id = (string) Str::uuid();
        DB::table('carpetas_funcionarias')->insert(['id' => $id, 'rut_normalizado' => self::RUT]);
        DB::table('carpeta_funcionaria_vinculos')->insert(self::PERIODO + [
            'carpeta_id' => $id, 'establecimiento_id' => 1, 'rbd' => 99991,
        ]);
        Schema::table('carpeta_funcionaria_vinculos', fn (Blueprint $table) => $table->dropForeign(['establecimiento_id']));
        Schema::table('carpeta_funcionaria_vinculos', fn (Blueprint $table) => $table->dropIndex('cfv_est_idx'));
        $this->comprobarReanudacionMigracion();
        $this->assertDatabaseHas('carpetas_funcionarias', ['id' => $id]);
        $this->assertDatabaseHas('carpeta_funcionaria_vinculos', ['carpeta_id' => $id, 'establecimiento_id' => 1]);
    }

    public function test_migracion_documentos_recupera_restricciones_y_conserva_registros(): void
    {
        $port = (int) getenv('SGA_CARPETAS_TEST_MYSQL_PORT');
        if ($port !== 0) {
            $this->prepararMysqlSintetico($port, []);
        }

        $carpeta = CarpetaFuncionaria::create(['id' => (string) Str::uuid(), 'rut_normalizado' => self::RUT]);
        $documento = $carpeta->documentos()->create([
            'id' => (string) Str::uuid(), 'ruta_relativa' => 'Certificados/ejemplo.pdf',
            'origen_hash' => hash('sha256', 'origen sintético'), 'sha256' => hash('sha256', 'archivo'), 'bytes' => 7,
        ]);
        $tabla = 'carpetas_funcionarias_documentos';
        $clave = DB::getDriverName() === 'sqlite' ? ['carpeta_id'] : 'cfdocs_carpeta_fk';
        Schema::table($tabla, fn (Blueprint $table) => $table->dropForeign($clave));
        Schema::table($tabla, fn (Blueprint $table) => $table->dropUnique('cfdocs_version_uq'));

        $migration = require database_path('migrations/'.self::MIGRACION_DOCUMENTOS.'.php');
        $migration->up();
        $migration->up();

        $this->assertTrue(Schema::hasIndex($tabla, 'cfdocs_version_uq', 'unique'));
        $this->assertSame(['carpeta_id'], collect(Schema::getForeignKeys($tabla))->sole()['columns']);
        $this->assertDatabaseHas($tabla, ['id' => $documento->id, 'carpeta_id' => $carpeta->id]);
    }

    private function comprobarReanudacionMigracion(): void
    {
        $migration = require database_path('migrations/'.self::MIGRACION.'.php');
        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasIndex('carpetas_funcionarias', 'cf_rut_uk', 'unique'));
        $this->assertTrue(Schema::hasIndex('carpeta_funcionaria_vinculos', 'cfv_periodo_uk', 'unique'));
        $this->assertTrue(Schema::hasIndex('carpeta_funcionaria_vinculos', 'cfv_est_idx'));
        $this->assertCount(2, Schema::getForeignKeys('carpeta_funcionaria_vinculos'));
    }

    public function test_dos_peticiones_simultaneas_crean_una_sola_carpeta_con_sus_vinculos(): void
    {
        $directory = sys_get_temp_dir().'/sga-carpetas-'.Str::uuid();
        mkdir($directory);
        $processes = [];
        $port = (int) getenv('SGA_CARPETAS_TEST_MYSQL_PORT');
        $env = [
            'APP_ENV' => 'testing',
            'APP_CONFIG_CACHE' => $directory.'/config-inexistente.php',
            'APP_KEY' => config('app.key'),
            'CACHE_STORE' => 'array',
            'LOG_CHANNEL' => 'null',
            'DB_URL' => 'null',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $directory.'/carpetas.sqlite',
        ];

        try {
            if ($port !== 0) {
                $env = $this->prepararMysqlSintetico($port, $env);
            }
            $this->contrato();
            $this->contrato(['establecimiento_id' => 2, 'rbd' => 99992]);
            $token = $this->token(FuncionarioApiIntegration::CREAR_CARPETAS);
            if ($port === 0) {
                DB::statement('VACUUM INTO ?', [$env['DB_DATABASE']]);
            }
            $payload = json_encode([
                'datos' => self::PERIODO + ['rut' => self::RUT], 'token' => $token, 'fecha' => now()->toIso8601String(),
            ], JSON_THROW_ON_ERROR);
            foreach ([1, 2] as $worker) {
                $process = new Process([
                    PHP_BINARY, base_path('tests/Support/carpeta_concurrent_request.php'), $directory, (string) $worker,
                ], base_path(), $env, $payload, 30);
                $process->start();
                $processes[] = $process;
            }

            $resultados = array_map(function (Process $process): array {
                $this->assertSame(0, $process->wait(), $process->getErrorOutput());
                $this->assertJson($process->getOutput(), $process->getOutput().$process->getErrorOutput());

                return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }, $processes);
            $this->assertEqualsCanonicalizing([200, 201], array_column($resultados, 'status'), json_encode($resultados));
            $ids = array_column($resultados, 'id');
            $this->assertTrue(Str::isUuid($ids[0]));
            $this->assertSame($ids[0], $ids[1]);
            $this->assertSame([2, 2], array_column($resultados, 'vinculos'));

            $conexion = DB::connection();
            if ($port === 0) {
                config(['database.connections.carpetas_sqlite' => [
                    'driver' => 'sqlite', 'database' => $env['DB_DATABASE'], 'foreign_key_constraints' => true,
                ]]);
                $conexion = DB::connection('carpetas_sqlite');
            }
            $this->assertSame(1, $conexion->table('carpetas_funcionarias')->count());
            $this->assertSame(2, $conexion->table('carpeta_funcionaria_vinculos')->count());
            $this->assertSame(2, $conexion->table('funcionario_consulta_audits')->count());
        } finally {
            foreach ($processes as $process) {
                $process->stop(0);
            }
            DB::disconnect('carpetas_sqlite');
            foreach (glob($directory.'/*') as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    private function prepararMysqlSintetico(int $port, array $env): array
    {
        $this->assertGreaterThanOrEqual(49152, $port, 'Usa una instancia MySQL temporal local en un puerto alto.');
        $database = 'sga_carpetas_prueba_'.str_replace('-', '', (string) Str::uuid());
        $pdo = new \PDO('mysql:host=127.0.0.1;port='.$port, 'root', '');
        $pdo->exec('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        config(['database.connections.carpetas_mysql' => [
            'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => $port,
            'database' => $database, 'username' => 'root', 'password' => '',
            'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '', 'strict' => true,
        ]]);
        DB::setDefaultConnection('carpetas_mysql');
        Schema::swap(DB::connection()->getSchemaBuilder());
        Schema::create('users', fn (Blueprint $table) => $table->id());
        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
        });
        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        $this->catalogo();
        Schema::table('carpeta_funcionaria_vinculos', fn (Blueprint $table) => $table->dropForeign('cfv_est_fk'));
        Schema::table('carpeta_funcionaria_vinculos', fn (Blueprint $table) => $table->dropIndex('cfv_est_idx'));
        $this->comprobarReanudacionMigracion();
        foreach (['carpetas_funcionarias', 'carpeta_funcionaria_vinculos', 'carpetas_funcionarias_documentos'] as $table) {
            $ddl = (array) DB::selectOne('SHOW CREATE TABLE '.$table);
            preg_match_all('/(?:CONSTRAINT|KEY) `([^`]+)`/', $ddl['Create Table'], $matches);
            $this->assertNotEmpty($matches[1]);
            foreach ($matches[1] as $identifier) {
                $this->assertLessThanOrEqual(64, strlen($identifier));
                $this->assertStringStartsWith('cf', $identifier);
            }
        }

        return array_replace($env, [
            'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => (string) $port,
            'DB_USERNAME' => 'root', 'DB_PASSWORD' => '', 'DB_DATABASE' => $database, 'DB_SOCKET' => '',
        ]);
    }
}
