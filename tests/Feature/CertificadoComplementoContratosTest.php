<?php

namespace Tests\Feature;

use App\Jobs\ProcesarCertificadoImportacion;
use App\Models\CertificadoImportacion;
use App\Services\Certificados\CertificadoVigenciaLaboralService;
use App\Services\Certificados\ContratoHistoricoImportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Support\IsolatedSecurityTestCase;

class CertificadoComplementoContratosTest extends IsolatedSecurityTestCase
{
    private CertificadoImportacion $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        (require database_path('migrations/2026_02_03_144224_create_modules_table.php'))->up();
        (require database_path('migrations/2026_02_03_144309_create_module_role_table.php'))->up();
        (require database_path('migrations/2026_04_30_210000_create_funcionarios_ac_autorizados_table.php'))->up();
        (require database_path('migrations/2026_07_30_220000_create_certificados_vigencia_module.php'))->up();
        (require database_path('migrations/2026_12_02_130000_add_complementos_to_certificado_importaciones.php'))->up();

        $this->base = $this->crearBase('original', true);
        $this->base->contratos()->create(app(ContratoHistoricoImportService::class)
            ->normalizarRegistroManual($this->contrato('01-01-2025', '31-12-2025')));
    }

    public function test_registro_manual_conserva_contratos_y_rechaza_duplicados_o_fechas_invalidas(): void
    {
        $this->actingAs($this->testUser(role: 3));
        $registro = route('certificados.importaciones.registro');
        $guardar = route('certificados.importaciones.registro.store');
        $this->get(route('certificados.importaciones.index'))->assertOk()
            ->assertSee('Registrar contrato')->assertSee('Carga masiva de contratos');
        $this->get($registro)->assertOk()->assertSee('Guardar contrato');

        $contrato = $this->contrato('01-01-2026', 'Indefinido');
        $this->from($registro)->post($guardar, array_replace($contrato, ['fecha_finiquito' => '31-02-2026']))
            ->assertSessionHasErrors('fecha_finiquito');
        $this->post($guardar, $contrato)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('certificado_importaciones', [
            'base_destino_id' => $this->base->id, 'subido_por' => auth()->id(), 'filas_incorporadas' => 1,
            'nombre_archivo' => 'Registro manual', 'es_vigente' => false,
        ]);
        $resultado = app(CertificadoVigenciaLaboralService::class)
            ->resolver($contrato['rut'], CarbonImmutable::parse('2026-12-02'));
        $this->assertCount(2, $resultado['historial_contratos']);

        $this->from($registro)->post($guardar, $contrato)->assertSessionHasErrors('base');
        $this->assertSame(2, $this->base->contratos()->count());
        $this->assertTrue($this->base->fresh()->es_vigente);
    }

    public function test_migracion_reanuda_si_solo_se_creo_la_primera_columna(): void
    {
        $this->base->update(['base_destino_id' => 9]);
        Schema::table('certificado_importaciones', fn (Blueprint $table) => $table->dropColumn('filas_incorporadas'));
        (require database_path('migrations/2026_12_02_130000_add_complementos_to_certificado_importaciones.php'))->up();
        $this->assertTrue(Schema::hasColumn('certificado_importaciones', 'filas_incorporadas'));
        $this->assertSame(9, $this->base->fresh()->base_destino_id);
    }

    public function test_carga_masiva_procesa_y_anexa_solo_filas_nuevas_con_confirmacion_idempotente(): void
    {
        $this->actingAs($this->testUser(role: 3));
        Queue::fake();
        $this->get(route('certificados.importaciones.carga-masiva'))->assertOk()->assertSee('original.xlsx');

        $this->post(route('certificados.importaciones.carga-masiva.store'), [
            'base_destino_id' => $this->base->id,
            'excel' => $this->archivo([
                $this->contrato('01-01-2025', '31-12-2025'),
                $this->contrato('01-01-2026', 'Indefinido'),
                $this->contrato('01-01-2026', 'Indefinido'),
                $this->contrato('01-01-2026', '31-02-2026'),
            ]),
        ])->assertSessionHasNoErrors()->assertRedirect();

        $carga = CertificadoImportacion::where('base_destino_id', $this->base->id)->sole();
        Queue::assertPushed(ProcesarCertificadoImportacion::class,
            fn ($job) => $job->importacionId === $carga->id);
        $this->assertSame('pendiente', $carga->estado);
        $this->post(route('certificados.importaciones.incorporar', $carga))->assertUnprocessable();
        (new ProcesarCertificadoImportacion($carga->id))->handle(app(ContratoHistoricoImportService::class));
        $this->assertSame(1, $this->base->contratos()->count());
        $this->assertDatabaseHas('certificado_importaciones', [
            'id' => $carga->id, 'estado' => 'procesado_con_observaciones',
            'filas_validas' => 2, 'filas_omitidas' => 1, 'filas_duplicadas' => 1,
        ]);

        $this->get(route('certificados.importaciones.show', $carga))->assertOk()
            ->assertSee('Incorporar a la base vigente')->assertDontSee('Activar esta base');
        $this->post(route('certificados.importaciones.activar', $carga))->assertUnprocessable();
        foreach (range(1, 2) as $intento) {
            $this->post(route('certificados.importaciones.incorporar', $carga))->assertRedirect();
        }
        $this->assertSame(1, $carga->fresh()->filas_incorporadas);
        $this->assertSame(2, $this->base->contratos()->count());
        $this->assertTrue($this->base->fresh()->es_vigente);
    }

    public function test_limita_incorporaciones_a_la_base_vigente_y_a_roles_operadores(): void
    {
        $this->actingAs($this->testUser(role: 3));
        $otraBase = $this->crearBase('actualizacion');
        $carga = $this->crearBase('complemento');
        $carga->update(['base_destino_id' => $this->base->id]);

        $this->post(route('certificados.importaciones.activar', $otraBase))->assertRedirect();
        $this->post(route('certificados.importaciones.incorporar', $carga))->assertSessionHasErrors('base');
        $this->post(route('certificados.importaciones.registro.store'), $this->contrato('01-01-2026', 'Indefinido'))
            ->assertSessionHasErrors('base');
        $this->assertFalse($this->base->fresh()->es_vigente);
        $this->assertSame(1, $this->base->contratos()->count());
        $this->assertSame(0, $otraBase->contratos()->count());

        $this->actingAs($this->testUser(id: 2, role: 2));
        $this->get(route('certificados.importaciones.registro'))->assertForbidden();
        $this->post(route('certificados.importaciones.incorporar', $carga))->assertForbidden();
    }

    private function crearBase(string $nombre, bool $vigente = false): CertificadoImportacion
    {
        return CertificadoImportacion::query()->create([
            'nombre_archivo' => "{$nombre}.xlsx", 'ruta_archivo' => "{$nombre}.xlsx", 'hash_archivo' => hash('sha256', $nombre),
            'estado' => 'procesado', 'es_vigente' => $vigente, 'activado_at' => $vigente ? now() : null,
        ]);
    }

    private function contrato(string $inicio, string $termino): array
    {
        return [
            'base_destino_id' => $this->base->id, 'rut' => '12.345.678-5', 'nombre' => 'Persona de prueba',
            'establecimiento' => 'Establecimiento de prueba', 'comuna' => 'Comuna de prueba',
            'fecha_ingreso' => $inicio, 'fecha_finiquito' => $termino, 'calidad_juridica' => 'Contrata',
            'regimen_juridico' => 'Estatuto docente',
        ];
    }

    private function archivo(array $contratos): UploadedFile
    {
        $hoja = new Spreadsheet;
        $filas = [['Rut', 'Nombre', 'Establecimiento', 'Comuna', 'Fec.Ing.', 'Fec.Finiq.', 'Calidad Jurídica', 'Régimen Jurídico']];
        foreach ($contratos as $contrato) {
            unset($contrato['base_destino_id']);
            $filas[] = array_values($contrato);
        }
        $hoja->getActiveSheet()->fromArray($filas);
        $ruta = Storage::disk('local')->path('prueba.xlsx');
        (new Xlsx($hoja))->save($ruta);
        $hoja->disconnectWorksheets();

        return new UploadedFile($ruta, 'prueba.xlsx', test: true);
    }
}
