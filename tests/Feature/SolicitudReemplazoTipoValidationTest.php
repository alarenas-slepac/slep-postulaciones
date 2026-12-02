<?php

namespace Tests\Feature;

use App\Http\Middleware\CoordinarEscrituraPadron;
use App\Http\Middleware\EnsureModuleAccess;
use App\Mail\SolicitudReemplazoCreada;
use App\Models\AreaDesempeno;
use App\Models\Establecimiento;
use App\Models\ReemplazoPersonal;
use App\Models\SolicitudReemplazo;
use App\Support\TipoReemplazo;
use App\Services\WhatsApp\ReemplazoWhatsAppNotifier;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\IsolatedSecurityTestCase;

class SolicitudReemplazoTipoValidationTest extends IsolatedSecurityTestCase
{
    private ReemplazoPersonal $titular;
    private AreaDesempeno $area;

    protected function setUp(): void
    {
        parent::setUp();
        // La base, el almacenamiento y el correo son de pruebas. Se ejercitan
        // las rutas y el controlador sin el catálogo de módulos ni el lock del padrón.
        $this->withoutMiddleware([EnsureModuleAccess::class, CoordinarEscrituraPadron::class]);
        Mail::fake();

        Schema::create('establecimientos', function (Blueprint $table) {
            $table->id();
            $table->integer('rbd');
            $table->string('nombre_establecimiento');
            $table->boolean('sala_cuna')->default(false);
            $table->timestamps();
        });
        Schema::create('areas_desempeno', function (Blueprint $table) {
            $table->id();
            $table->string('estamento');
            $table->string('nombre');
            $table->string('slug');
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });
        Schema::create('postulant_profiles', fn (Blueprint $table) => $table->id());
        Schema::create('orden_trabajo_correlativos', function (Blueprint $table): void {
            $table->id();
            $table->string('origen', 16);
            $table->unsignedBigInteger('origen_id');
        });
        foreach ([
            '2026_01_29_000001_create_reemplazos_personal_table.php',
            '2026_01_29_192443_create_solicitudes_reemplazo_tables.php',
            '2026_02_05_155127_add_workflow_fields_to_solicitudes_reemplazo_table.php',
            '2026_04_08_210000_add_horas_aula_y_declaracion_to_solicitudes_reemplazo.php',
            '2026_04_09_010000_add_horario_titular_pdf_to_solicitudes_reemplazo.php',
            '2026_05_27_200000_add_reglas_minimas_to_reemplazos_tables.php',
            '2026_12_02_140000_add_solicitado_total_to_solicitud_reemplazo_jornadas.php',
        ] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }
        Schema::create('reemplazos_personal_bloqueos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('reemplazo_personal_id');
            $table->boolean('activo');
        });
        Schema::create('permiso_sin_goce_excepciones', function (Blueprint $table) {
            $table->id();
            $table->string('rut_normalizado');
            $table->boolean('activo');
        });

        $establecimiento = Establecimiento::create([
            'rbd' => 99999, 'nombre_establecimiento' => 'Establecimiento de prueba',
        ]);
        $this->titular = ReemplazoPersonal::create([
            'establecimiento_id' => $establecimiento->id, 'rbd' => 99999,
            'rut' => '99000000-K', 'nombre' => 'Titular de prueba',
            'estatuto' => 'AAEE', 'tipocontrato' => 'PLANTA',
            'anio' => 2026, 'mes' => 10, 'financiamiento' => 'SUBV GRAL',
            'jornada' => 44, 'jornada_basica' => 44, 'jornada_media' => 0,
            'row_hash' => hash('sha256', 'titular-de-prueba'),
        ]);
        $this->area = AreaDesempeno::create([
            'estamento' => 'asistente', 'nombre' => 'Área de prueba', 'slug' => 'area_prueba',
        ]);
        $user = $this->testUser();
        $user->setRelation('establecimiento', $establecimiento);
        $this->actingAs($user);
    }

    public function test_it_creates_a_request_with_the_complete_mutualidad_option(): void
    {
        $this->post(route('funcionario.solicitudes-reemplazo.store'), $this->payload(TipoReemplazo::REPOSO_MUTUALIDAD))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('funcionario.solicitudes-reemplazo.index'));

        $solicitud = SolicitudReemplazo::sole();
        $this->assertSame(TipoReemplazo::REPOSO_MUTUALIDAD, $solicitud->tipo_reemplazo);
        $this->assertSame('pendiente_uatp', $solicitud->estado);
        $this->assertTrue($solicitud->declaracion_responsabilidad_aceptada);
        $this->assertSame('44.00', $solicitud->jornadas->sole()->reemplazo_total);
        Storage::disk('local')->assertExists([$solicitud->oficio_pdf_path, $solicitud->respaldo_pdf_path]);
        Mail::assertSent(SolicitudReemplazoCreada::class);
    }

    public function test_omite_reservas_de_ot_al_numerar_solicitudes_sin_perder_la_serie_anual(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-10-06'));
        $this->existingRequest(TipoReemplazo::REPOSO_MUTUALIDAD, 18)->update(['estado' => 'rechazada_uatp']);
        DB::table('orden_trabajo_correlativos')->insert([
            ['id' => 19, 'origen' => 'prorroga', 'origen_id' => 1],
            ['id' => 20, 'origen' => 'reemplazo', 'origen_id' => 2],
            ['id' => 22, 'origen' => 'prorroga', 'origen_id' => 3],
        ]);
        $this->post(route('funcionario.solicitudes-reemplazo.store'), $this->payload(TipoReemplazo::REPOSO_MUTUALIDAD))
            ->assertRedirect(route('funcionario.solicitudes-reemplazo.index'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('solicitudes_reemplazo', [
            'anio' => 2026, 'correlativo' => 21, 'numero_solicitud' => '00021-2026', 'estado' => 'pendiente_uatp',
        ]);
    }

    public function test_creation_prepares_whatsapp_after_request_and_hours_inside_transaction(): void
    {
        $this->mock(ReemplazoWhatsAppNotifier::class, function ($mock): void {
            $mock->shouldReceive('notify')->once()->withArgs(fn ($solicitud, $event) =>
                $event === 'created' && $solicitud->estado === 'pendiente_uatp'
                && $solicitud->jornadas()->exists() && DB::transactionLevel() > 0);
        });
        $this->post(route('funcionario.solicitudes-reemplazo.store'), $this->payload(TipoReemplazo::REPOSO_MUTUALIDAD))
            ->assertRedirect()->assertSessionHasNoErrors();
        Mail::assertSent(SolicitudReemplazoCreada::class);
    }

    public function test_el_selector_avisa_del_cruce_y_solo_deshabilita_si_supera_44_horas(): void
    {
        $this->withoutExceptionHandling();
        $postulanteId = $this->postulanteConReemplazoAceptado();
        DB::table('roles')->insert(['name' => 'funcionario', 'guard_name' => 'web']);
        Schema::create('document_types', function (Blueprint $table): void {
            $table->id();
            $table->string('label');
            $table->integer('sort_order');
        });
        Schema::create('user_documents', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('document_type_id');
            $table->string('path')->nullable();
            $table->string('status')->nullable();
        });
        $filtros = ['term' => 'Cuenta', 'area_desempeno_id' => $this->area->id, 'estamento' => 'asistente',
            'fecha_inicio' => '06/10/2026', 'fecha_termino' => '15/10/2026'];
        $ruta = 'funcionario.solicitudes-reemplazo.ajax.postulantes';

        $this->getJson(route($ruta, $filtros + ['horas_reemplazo' => 14]))->assertOk()
            ->assertJsonPath('results.0.children.0.id', $postulanteId)
            ->assertJsonPath('results.0.children.0.disponibilidad.aviso', 'En reemplazo activo hasta el 06/10/2026.')
            ->assertJsonPath('results.0.children.0.disabled', false);
        $this->getJson(route($ruta, $filtros + ['horas_reemplazo' => 15]))->assertOk()
            ->assertJsonPath('results.0.children.0.disponibilidad.bloqueo', 'La suma supera el máximo de 44 horas: 30 h vigentes + 15 h solicitadas = 45 h.')
            ->assertJsonPath('results.0.children.0.disabled', true);

        $filtros['fecha_inicio'] = '07/10/2026';
        $this->getJson(route($ruta, $filtros + ['horas_reemplazo' => 44]))->assertOk()
            ->assertJsonPath('results.0.children.0.disponibilidad.aviso', null)
            ->assertJsonPath('results.0.children.0.disabled', false);
    }

    public function test_crear_propuesta_comprueba_las_horas_que_se_guardaran(): void
    {
        $postulanteId = $this->postulanteConReemplazoAceptado();
        $ruta = route('funcionario.solicitudes-reemplazo.store');
        $payload = array_replace($this->payload(TipoReemplazo::REPOSO_MUTUALIDAD), [
            'propone_reemplazo' => '1', 'continuidad' => '0', 'postulant_profile_id' => $postulanteId,
            'jornadas' => ['SUBV_GRAL' => ['media' => 0]],
        ]);

        // En el ingreso original, el campo omitido toma las 44 horas del titular.
        $this->postJson($ruta, $payload)->assertUnprocessable()->assertJsonValidationErrors('postulant_profile_id')
            ->assertJsonPath('errors.postulant_profile_id.0', 'En reemplazo activo hasta el 06/10/2026. La suma supera el máximo de 44 horas: 30 h vigentes + 44 h solicitadas = 74 h.');
        $this->assertDatabaseCount('solicitudes_reemplazo', 1);
        $this->assertSame([], Storage::disk('local')->allFiles());

        $payload['jornadas']['SUBV_GRAL']['basica'] = 14;
        $this->post($ruta, $payload)->assertSessionHasNoErrors()->assertRedirect(route('funcionario.solicitudes-reemplazo.index'));
        $jornada = SolicitudReemplazo::whereEstado('pendiente_uatp')->sole()->jornadas()->sole();
        $this->assertSame('14.00', $jornada->reemplazo_total);
        $this->assertSame('14.00', $jornada->solicitado_total);
    }

    public function test_recalcula_la_propuesta_existente_y_bloquea_la_edicion_si_aumenta_la_jornada(): void
    {
        $postulanteId = $this->postulanteConReemplazoAceptado();
        $solicitud = $this->existingRequest(TipoReemplazo::ENFERMEDAD_ACCIDENTE_COMUN, 2);
        $solicitud->update(['postulant_profile_id' => $postulanteId, 'propone_reemplazo' => true]);
        $filtros = ['reemplazo_personal_id' => $this->titular->id, 'postulant_profile_id' => $postulanteId,
            'fecha_inicio' => '06/10/2026', 'fecha_termino' => '15/10/2026', 'solicitud_id' => $solicitud->id];
        $ruta = 'funcionario.solicitudes-reemplazo.ajax.regla-minima';

        $this->getJson(route($ruta, $filtros + ['horas_reemplazo' => 15]))->assertOk()
            ->assertJsonPath('disponibilidad_postulante.aviso', 'En reemplazo activo hasta el 06/10/2026.')
            ->assertJsonPath('disponibilidad_postulante.bloqueo', 'La suma supera el máximo de 44 horas: 30 h vigentes + 15 h solicitadas = 45 h.');

        $payload = array_replace($this->payload(TipoReemplazo::ENFERMEDAD_ACCIDENTE_COMUN, false), [
            'propone_reemplazo' => '1', 'continuidad' => '0', 'postulant_profile_id' => $postulanteId,
            'jornadas' => ['SUBV_GRAL' => ['basica' => 15, 'media' => 0]],
        ]);
        $this->putJson(route('funcionario.solicitudes-reemplazo.update', $solicitud), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('postulant_profile_id');
        $this->assertFalse($solicitud->jornadas()->exists());
        $this->getJson(route($ruta, $filtros + ['horas_reemplazo' => 14]))->assertOk()
            ->assertJsonPath('disponibilidad_postulante.bloqueo', null);
    }

    #[DataProvider('correctionStages')]
    public function test_correction_notifies_return_stage_once_and_keeps_existing_uatp_approval(string $stage, string $state, string $event): void
    {
        Schema::table('roles', fn (Blueprint $table) => $table->timestamps());
        foreach (['2026_04_08_223000_add_plani_validation_workflow_to_solicitudes_reemplazo.php',
            '2026_07_06_130000_add_devolucion_historial_to_solicitudes_reemplazo.php'] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }
        $solicitud = $this->existingRequest(TipoReemplazo::ENFERMEDAD_ACCIDENTE_COMUN);
        $solicitud->update(['estado' => $state, 'retornar_a_etapa' => $stage,
            'justificacion_tecnica_uatp' => 'Aprobación UATP histórica de prueba']);
        $this->mock(ReemplazoWhatsAppNotifier::class, function ($mock) use ($event): void {
            $mock->shouldReceive('notify')->once()->withArgs(fn ($record, $actualEvent) =>
                $actualEvent === $event && DB::transactionLevel() > 0);
        });
        $payload = $this->payload(TipoReemplazo::ENFERMEDAD_ACCIDENTE_COMUN, false) + ['action' => 'reenviar'];
        $this->put(route('funcionario.solicitudes-reemplazo.update', $solicitud), $payload)
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($stage === 'plani' ? 'pendiente_validacion' : 'pendiente_uatp', $solicitud->fresh()->estado);
        if ($stage === 'plani') {
            $this->assertSame('Aprobación UATP histórica de prueba', $solicitud->fresh()->justificacion_tecnica_uatp);
        } else {
            // Un segundo submit en pendiente UATP no genera otro aviso de corrección.
            $this->put(route('funcionario.solicitudes-reemplazo.update', $solicitud), $payload)
                ->assertRedirect()->assertSessionHasNoErrors();
        }
    }

    public static function correctionStages(): array
    {
        return [['uatp', 'rechazada_uatp', 'corregida_uatp'], ['plani', 'rechazada_plani', 'corregida_plani']];
    }

    public function test_it_updates_a_request_to_mutualidad_without_changing_its_documents(): void
    {
        $solicitud = $this->existingRequest(TipoReemplazo::ENFERMEDAD_ACCIDENTE_COMUN);
        $this->put(route('funcionario.solicitudes-reemplazo.update', $solicitud), $this->payload(TipoReemplazo::REPOSO_MUTUALIDAD, false))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('funcionario.solicitudes-reemplazo.index'));

        $this->assertSame(TipoReemplazo::REPOSO_MUTUALIDAD, $solicitud->fresh()->tipo_reemplazo);
        $this->assertSame('historico/oficio.pdf', $solicitud->fresh()->oficio_pdf_path);
        $this->assertDatabaseCount('solicitudes_reemplazo', 1);
    }

    public function test_the_historical_deportista_option_with_a_comma_remains_editable(): void
    {
        $tipo = 'Permiso especial para deportistas (Art 74, Ley 19.712)';
        $solicitud = $this->existingRequest($tipo);
        $this->put(route('funcionario.solicitudes-reemplazo.update', $solicitud), $this->payload($tipo, false))
            ->assertSessionHasNoErrors();
        $this->assertSame($tipo, $solicitud->fresh()->tipo_reemplazo);
    }

    public function test_deportista_remains_unavailable_for_new_requests(): void
    {
        $this->post(route('funcionario.solicitudes-reemplazo.store'), $this->payload('Permiso especial para deportistas (Art 74, Ley 19.712)'))
            ->assertSessionHasErrors(['tipo_reemplazo' => 'El tipo de reemplazo seleccionado no se encuentra disponible para nuevas solicitudes.']);
        $this->assertDatabaseCount('solicitudes_reemplazo', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        Mail::assertNothingSent();
    }

    #[DataProvider('invalidOptions')]
    public function test_option_fragments_and_unknown_values_are_rejected_on_create_and_update(string $tipo): void
    {
        $this->post(route('funcionario.solicitudes-reemplazo.store'), $this->payload($tipo))
            ->assertSessionHasErrors(['tipo_reemplazo' => 'El tipo de reemplazo seleccionado no es válido. Seleccione una opción de la lista.']);
        $this->assertDatabaseCount('solicitudes_reemplazo', 0);

        $solicitud = $this->existingRequest(TipoReemplazo::ENFERMEDAD_ACCIDENTE_COMUN);
        $this->put(route('funcionario.solicitudes-reemplazo.update', $solicitud), $this->payload($tipo, false))
            ->assertSessionHasErrors(['tipo_reemplazo' => 'El tipo de reemplazo seleccionado no es válido. Seleccione una opción de la lista.']);
        $this->assertSame(TipoReemplazo::ENFERMEDAD_ACCIDENTE_COMUN, $solicitud->fresh()->tipo_reemplazo);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public static function invalidOptions(): array
    {
        return [
            'fragmento mutualidad' => ['Reposo Mutualidad (ACHS'],
            'fragmento interno' => [' MUTUAL'],
            'opción inexistente' => ['Tipo inexistente'],
        ];
    }

    #[DataProvider('historicalOptions')]
    public function test_historical_license_names_are_still_normalized_on_creation(string $historical, string $expected): void
    {
        $this->post(route('funcionario.solicitudes-reemplazo.store'), $this->payload($historical))
            ->assertSessionHasNoErrors();
        $this->assertSame($expected, SolicitudReemplazo::sole()->tipo_reemplazo);
    }

    public static function historicalOptions(): array
    {
        return [
            'general' => [TipoReemplazo::LICENCIA_MEDICA_GENERAL_ANTERIOR, TipoReemplazo::ENFERMEDAD_ACCIDENTE_COMUN],
            'maternal' => [TipoReemplazo::LICENCIA_MEDICA_MATERNAL_ANTERIOR, TipoReemplazo::LICENCIA_MATERNAL],
        ];
    }

    #[DataProvider('allOptions')]
    public function test_each_catalog_option_can_be_created_or_returns_its_expected_restriction(string $tipo): void
    {
        $response = $this->post(route('funcionario.solicitudes-reemplazo.store'), $this->teacherPayload($tipo));
        if (in_array($tipo, TipoReemplazo::opcionesDeshabilitadasParaNuevasSolicitudes(), true)) {
            $response->assertSessionHasErrors(['tipo_reemplazo' => 'El tipo de reemplazo seleccionado no se encuentra disponible para nuevas solicitudes.']);
            $this->assertDatabaseCount('solicitudes_reemplazo', 0);
            $this->assertSame([], Storage::disk('local')->allFiles());
            Mail::assertNothingSent();

            return;
        }

        $response->assertSessionHasNoErrors()->assertRedirect(route('funcionario.solicitudes-reemplazo.index'));
        $solicitud = SolicitudReemplazo::sole();
        $this->assertSame($tipo, $solicitud->tipo_reemplazo);
        $this->assertSame(33.0, (float) $solicitud->jornadas->sum('reemplazo_total'));
        Storage::disk('local')->assertExists([
            $solicitud->oficio_pdf_path, $solicitud->respaldo_pdf_path, $solicitud->horario_titular_pdf_path,
        ]);
        Mail::assertSent(SolicitudReemplazoCreada::class);
    }

    #[DataProvider('allOptions')]
    public function test_each_catalog_option_remains_editable_in_an_existing_request(string $tipo): void
    {
        $payload = $this->teacherPayload($tipo, false);
        $solicitud = $this->existingRequest($tipo);
        $solicitud->update(['horario_titular_pdf_path' => 'historico/horario.pdf']);

        $this->put(route('funcionario.solicitudes-reemplazo.update', $solicitud), $payload)
            ->assertSessionHasNoErrors()->assertRedirect(route('funcionario.solicitudes-reemplazo.index'));
        $this->assertSame($tipo, $solicitud->fresh()->tipo_reemplazo);
        $this->assertSame('historico/horario.pdf', $solicitud->fresh()->horario_titular_pdf_path);
    }

    public static function allOptions(): array
    {
        $cases = [];
        foreach (TipoReemplazo::opciones() as $tipo) {
            $cases[$tipo] = [$tipo];
        }

        return $cases;
    }

    public function test_the_teacher_scenario_saves_dates_hours_and_all_three_documents(): void
    {
        $this->post(route('funcionario.solicitudes-reemplazo.store'), $this->teacherPayload(TipoReemplazo::REPOSO_MUTUALIDAD))
            ->assertSessionHasNoErrors()->assertRedirect(route('funcionario.solicitudes-reemplazo.index'));
        $solicitud = SolicitudReemplazo::sole();
        $this->assertSame('2026-10-06', $solicitud->fecha_inicio->toDateString());
        $this->assertSame('2026-10-29', $solicitud->fecha_termino->toDateString());
        $this->assertFalse($solicitud->propone_reemplazo);
        $this->assertSame(33.0, $solicitud->horas_aula_cronologicas_titular);
        $this->assertSame(29.0, $solicitud->horas_aula_pedagogicas_titular);
        $this->assertSame(33.0, $solicitud->horas_aula_cronologicas_reemplazo);
        $this->assertSame(29.0, $solicitud->horas_aula_pedagogicas_reemplazo);
        $this->assertSame(40.0, (float) $solicitud->jornadas->sum('titular_total'));
        $this->assertSame(33.0, (float) $solicitud->jornadas->sum('reemplazo_total'));
        $this->assertCount(3, $solicitud->jornadas);
        $this->assertTrue($solicitud->declaracion_responsabilidad_aceptada);
        Storage::disk('local')->assertExists([
            $solicitud->oficio_pdf_path, $solicitud->respaldo_pdf_path, $solicitud->horario_titular_pdf_path,
        ]);
    }

    public function test_permiso_sin_goce_still_requires_gdp_authorization(): void
    {
        $payload = $this->teacherPayload('Permiso sin goce de sueldo');
        DB::table('permiso_sin_goce_excepciones')->update(['activo' => false]);
        $this->post(route('funcionario.solicitudes-reemplazo.store'), $payload)
            ->assertSessionHasErrors(['tipo_reemplazo' => 'Permiso sin goce de sueldo sólo está habilitado para titulares docentes autorizados por GDP.']);
        $this->assertDatabaseCount('solicitudes_reemplazo', 0);
    }

    public function test_teacher_requests_still_require_a_pdf_schedule(): void
    {
        $payload = $this->teacherPayload(TipoReemplazo::REPOSO_MUTUALIDAD);
        unset($payload['horario_titular_pdf']);
        $this->post(route('funcionario.solicitudes-reemplazo.store'), $payload)
            ->assertSessionHasErrors('horario_titular_pdf');
        $this->assertDatabaseCount('solicitudes_reemplazo', 0);
    }

    #[DataProvider('invalidDocuments')]
    public function test_each_document_still_requires_pdf_format_and_a_maximum_of_ten_mb(string $field, bool $oversized): void
    {
        $payload = $this->teacherPayload(TipoReemplazo::REPOSO_MUTUALIDAD);
        $payload[$field] = $oversized
            ? UploadedFile::fake()->create('documento.pdf', 10241, 'application/pdf')
            : UploadedFile::fake()->createWithContent('documento.txt', 'Archivo de texto de prueba');
        $this->post(route('funcionario.solicitudes-reemplazo.store'), $payload)->assertSessionHasErrors($field);
        $this->assertDatabaseCount('solicitudes_reemplazo', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        Mail::assertNothingSent();
    }

    public static function invalidDocuments(): array
    {
        $cases = [];
        foreach (['oficio_pdf', 'respaldo_pdf', 'horario_titular_pdf'] as $field) {
            $cases[$field.' formato inválido'] = [$field, false];
            $cases[$field.' supera 10 MB'] = [$field, true];
        }

        return $cases;
    }

    protected function teacherPayload(string $tipo, bool $files = true): array
    {
        $this->titular->update([
            'estatuto' => 'DOCENTE', 'financiamiento' => 'SUB.GENERAL', 'jornada' => 34, 'jornada_basica' => 34,
        ]);
        foreach (['PIE' => 2, 'SEP' => 4] as $financiamiento => $horas) {
            $line = $this->titular->replicate();
            $line->fill([
                'financiamiento' => $financiamiento, 'jornada' => $horas, 'jornada_basica' => $horas,
                'row_hash' => hash('sha256', 'titular-de-prueba-'.$financiamiento),
            ])->save();
        }
        $this->area->update(['estamento' => 'docente', 'nombre' => 'Educación Física y Salud']);
        if ($tipo === 'Permiso sin goce de sueldo') {
            DB::table('permiso_sin_goce_excepciones')->insert(['rut_normalizado' => '99000000K', 'activo' => true]);
        }
        $payload = array_merge($this->payload($tipo, $files), [
            'fecha_termino' => '29/10/2026', 'tipo_reemplazo_otro' => 'Caso de prueba',
            'horas_aula_cronologicas_titular' => 33, 'horas_aula_pedagogicas_titular' => 29,
            'horas_aula_cronologicas_reemplazo' => 33, 'horas_aula_pedagogicas_reemplazo' => 29,
            'jornadas' => [
                'SUB_GENERAL' => ['basica' => 33, 'media' => 0],
                'PIE' => ['basica' => 0, 'media' => 0],
                'SEP' => ['basica' => 0, 'media' => 0],
            ],
        ]);
        if ($files) {
            $payload['horario_titular_pdf'] = UploadedFile::fake()->createWithContent('horario.pdf', "%PDF-1.4\nDocumento de prueba\n%%EOF");
        }

        return $payload;
    }

    private function payload(string $tipo, bool $files = true): array
    {
        $payload = [
            'contacto_fono' => '000000000', 'reemplazo_personal_id' => $this->titular->id,
            'area_desempeno_id' => $this->area->id, 'tipo_reemplazo' => $tipo,
            'fecha_inicio' => '06/10/2026', 'fecha_termino' => '15/10/2026',
            'propone_reemplazo' => '0', 'declaracion_responsabilidad_aceptada' => '1',
            'jornadas' => ['SUBV_GRAL' => ['basica' => 44, 'media' => 0]],
        ];
        if ($files) {
            $payload['oficio_pdf'] = UploadedFile::fake()->createWithContent('oficio.pdf', "%PDF-1.4\nDocumento de prueba\n%%EOF");
            $payload['respaldo_pdf'] = UploadedFile::fake()->createWithContent('respaldo.pdf', "%PDF-1.4\nDocumento de prueba\n%%EOF");
        }
        return $payload;
    }

    private function postulanteConReemplazoAceptado(): int
    {
        (require database_path('migrations/2026_02_25_220000_add_orden_trabajo_fields_to_solicitudes_reemplazo_table.php'))->up();
        Schema::table('postulant_profiles', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('area_desempeno_id');
            foreach (['estamento', 'cargos_funcion', 'genero', 'nivel_estudios', 'mencion'] as $column) {
                $table->string($column)->nullable();
            }
        });
        $postulanteId = DB::table('postulant_profiles')->insertGetId([
            'user_id' => $this->testUser(2)->id, 'area_desempeno_id' => $this->area->id, 'estamento' => 'asistente',
        ]);
        $anterior = $this->existingRequest(TipoReemplazo::ENFERMEDAD_ACCIDENTE_COMUN);
        $anterior->update(['estado' => 'aceptada', 'postulant_profile_id' => $postulanteId,
            'fecha_inicio' => '2026-10-01', 'fecha_inicio_trabajo' => '2026-10-02', 'fecha_termino' => '2026-10-06']);
        $anterior->jornadas()->create(['financiamiento' => 'SUBV GRAL', 'reemplazo_total' => 30]);

        return $postulanteId;
    }

    private function existingRequest(string $tipo, int $correlativo = 1): SolicitudReemplazo
    {
        return SolicitudReemplazo::create([
            'establecimiento_id' => $this->titular->establecimiento_id,
            'reemplazo_personal_id' => $this->titular->id, 'area_desempeno_id' => $this->area->id,
            'anio' => 2026, 'correlativo' => $correlativo, 'numero_solicitud' => sprintf('%05d-2026', $correlativo),
            'contacto_nombre' => 'Contacto de prueba', 'contacto_fono' => '000000000',
            'contacto_email' => 'contacto@example.test', 'tipo_reemplazo' => $tipo,
            'fecha_inicio' => '2026-10-06', 'fecha_termino' => '2026-10-15',
            'estado' => 'pendiente_uatp', 'oficio_pdf_path' => 'historico/oficio.pdf',
            'respaldo_pdf_path' => 'historico/respaldo.pdf',
        ]);
    }
}
