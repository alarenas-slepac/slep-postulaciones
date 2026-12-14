<?php

namespace Tests\Feature;

use App\Models\SolicitudReemplazo;
use App\Models\SolicitudReemplazoModificacionTermino;
use App\Models\SolicitudReemplazoObservacion;
use App\Services\OrdenTrabajoPdfService;
use App\Services\ResolucionDocenteDocxService;
use App\Support\TipoReemplazo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ViewErrorBag;
use Tests\Support\IsolatedSecurityTestCase;

class SolicitudReemplazoReduccionLicenciaTest extends IsolatedSecurityTestCase
{
    private $actor;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('modules', function (Blueprint $table) { $table->id(); $table->string('key'); });
        Schema::table('users', fn (Blueprint $table) => $table->unsignedBigInteger('establecimiento_id')->nullable());
        Schema::create('establecimientos', function (Blueprint $table) {
            $table->id(); $table->unsignedInteger('rbd'); $table->string('nombre_establecimiento');
        });
        Schema::create('postulant_profiles', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('user_id');
        });
        foreach (['solicitud_reemplazo_jornadas', 'solicitud_reemplazo_autorizaciones_docentes', 'solicitud_reemplazo_deudas_pension'] as $nombre) {
            Schema::create($nombre, function (Blueprint $table) {
                $table->id(); $table->unsignedBigInteger('solicitud_reemplazo_id');
            });
        }
        Schema::create('reemplazos_personal', function (Blueprint $table) { $table->id(); $table->string('estatuto'); });
        Schema::create('solicitudes_reemplazo', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('reemplazo_personal_id'); $table->string('numero_solicitud')->default('PRUEBA');
            $table->string('tipo_reemplazo'); $table->string('estado'); $table->date('fecha_inicio'); $table->date('fecha_termino');
            $table->date('fecha_inicio_trabajo')->nullable(); $table->unsignedBigInteger('establecimiento_id')->nullable();
            $table->unsignedBigInteger('postulant_profile_id')->nullable(); $table->string('contrato_trabajo_docx_path')->nullable();
            $table->unsignedBigInteger('contrato_trabajo_postulant_profile_id')->nullable();
            $table->boolean('contrato_trabajo_is_final')->default(false);
            $table->date('contrato_trabajo_fecha_inicio_trabajo')->nullable();
            $table->string('contrato_trabajo_firmado_pdf_path')->nullable();
            foreach (['orden_trabajo_creada', 'contrato_trabajo_subido', 'contrato_trabajo_firmado_subido',
                'contrato_trabajo_firmado_enviado', 'resolucion_docente_generada', 'resolucion_docente_firmada_subida',
                'resolucion_docente_notificada'] as $evento) {
                $table->unsignedBigInteger($evento.'_por_user_id')->nullable();
                $table->timestamp($evento.'_at')->nullable();
            }
            $table->string('aaee_categoria')->nullable();
            $table->boolean('finiquito_pagado')->default(false);
            $table->boolean('propone_reemplazo')->default(false);
            $table->unsignedBigInteger('derivada_a_user_id')->nullable(); $table->unsignedBigInteger('cerrado_por_user_id')->nullable(); $table->timestamp('cerrado_at')->nullable();
            $table->string('orden_trabajo_pdf_path')->nullable();
            $table->json('orden_trabajo_firmante')->nullable();
            $table->string('resolucion_docente_docx_path')->nullable(); $table->string('resolucion_docente_firmada_pdf_path')->nullable(); $table->timestamps();
        });
        Schema::create('solicitudes_reemplazo_observaciones', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('solicitud_reemplazo_id'); $table->string('etapa'); $table->string('accion');
            $table->string('estado_origen'); $table->string('estado_destino'); $table->text('motivo'); $table->text('observacion'); $table->unsignedBigInteger('user_id'); $table->timestamps();
        });
        (require database_path('migrations/2026_09_23_130000_create_solicitud_reemplazo_modificaciones_termino_table.php'))->up();
        (require database_path('migrations/2026_11_02_100000_add_respaldo_licencia_to_modificaciones_termino.php'))->up();
        DB::table('reemplazos_personal')->insert(['id' => 1, 'estatuto' => 'DOCENTE']);
        DB::table('roles')->insert([
            ['id' => 10, 'name' => 'coordinador_gdp', 'guard_name' => 'web'],
            ['id' => 11, 'name' => 'funcionario_slep', 'guard_name' => 'web'],
            ['id' => 12, 'name' => 'coordinador_uatp', 'guard_name' => 'web'],
            ['id' => 13, 'name' => 'funcionario_estab', 'guard_name' => 'web'],
        ]);
        $this->actor = $this->testUser(1, 3);
        $this->actingAs($this->actor)->withSession(['active_role' => 'admin']);
    }

    private function solicitud(array $extra = []): SolicitudReemplazo
    {
        $id = DB::table('solicitudes_reemplazo')->insertGetId(array_replace(['reemplazo_personal_id' => 1,
            'tipo_reemplazo' => TipoReemplazo::ENFERMEDAD_ACCIDENTE_COMUN, 'estado' => 'cerrado',
            'fecha_inicio' => '2026-11-01', 'fecha_termino' => '2026-11-30', 'cerrado_por_user_id' => $this->actor->id,
            'cerrado_at' => now(), 'orden_trabajo_pdf_path' => 'reemplazos/prueba/ot-anterior.pdf',
            'orden_trabajo_creada_at' => now(), 'resolucion_docente_docx_path' => 'reemplazos/prueba/resolucion-anterior.docx'], $extra));
        return SolicitudReemplazo::findOrFail($id);
    }

    private function datos(array $extra = []): array
    {
        return array_replace(['causal_modificacion_termino' => SolicitudReemplazoModificacionTermino::REDUCCION_LICENCIA_REPOSO,
            'fecha_termino_nueva' => '2026-11-15', 'motivo_modificacion_termino' => 'Reducción de período documentada en respaldo de prueba.'], $extra);
    }

    private function pdf(string $name = 'respaldo.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\n%%EOF");
    }

    private function reabrir(SolicitudReemplazo $solicitud, array $datos)
    {
        return $this->from('/solicitud-prueba')->post(route('gestion.solicitudes-reemplazo.reabrir-modificar-termino', $solicitud), $datos);
    }

    public function test_adelanto_conserva_el_periodo_original_y_el_motivo_es_interno(): void
    {
        $this->withoutVite();
        $reemplazante = $this->testUser(2);
        $perfil = DB::table('postulant_profiles')->insertGetId(['user_id' => $reemplazante->id]);
        $escuela = DB::table('establecimientos')->insertGetId(['rbd' => 99999, 'nombre_establecimiento' => 'Escuela de prueba']);
        $s = $this->solicitudDerivada(['establecimiento_id' => $escuela, 'postulant_profile_id' => $perfil]);
        $url = route('gestion.solicitudes-reemplazo.termino-anticipado', $s);
        $datos = ['fecha_termino_anticipado' => '2026-11-20', 'motivo_termino_anticipado' => 'Primer ajuste de prueba'];
        $this->patch($url, $datos)->assertSessionHasNoErrors();
        $datos = ['fecha_termino_anticipado' => '2026-11-15', 'motivo_termino_anticipado' => 'Segundo ajuste de prueba'];
        $this->patch($url, $datos)->assertSessionHasNoErrors();

        $s->refresh();
        $this->assertSame('2026-11-15', $s->fecha_termino->toDateString());
        $this->assertSame('derivada_slep', $s->estado);
        $historial = $s->modificacionesTermino->sortBy('id')->values();
        $this->assertCount(2, $historial);
        $this->assertSame('2026-11-30', $historial[0]->fecha_termino_anterior->toDateString());
        $this->assertSame('2026-11-20', $historial[1]->fecha_termino_anterior->toDateString());
        $this->assertSame('2026-11-15', $historial[1]->fecha_termino_nueva->toDateString());
        $this->assertSame('derivada_slep', $historial[1]->estado_origen);
        $this->assertSame($this->actor->id, $historial[1]->reabierta_por_user_id);
        $this->assertNotNull($historial[1]->finalizada_at);

        $detalleGestion = route('gestion.solicitudes-reemplazo.show', $s);
        $this->actingAs($reemplazante)->withSession(['active_role' => 'postulante']);
        $this->get(route('postulant.reemplazos.show', $s))->assertOk()->assertSee('15-11-2026')
            ->assertDontSee('30-11-2026')->assertDontSee($datos['motivo_termino_anticipado']);
        $this->get($detalleGestion)->assertForbidden();

        $funcionario = $this->testUser(3, 13);
        $funcionario->forceFill(['establecimiento_id' => $escuela])->save();
        $this->actingAs($funcionario)->withSession(['active_role' => 'funcionario_estab']);
        $this->get($detalleGestion)->assertOk()->assertSee('Término original 30/11/2026')
            ->assertSee($datos['motivo_termino_anticipado'])->assertDontSee('Adelantar fecha de término');
        $this->patchJson($url, $datos)->assertForbidden();

        $externo = $this->testUser(4, 13);
        $externo->forceFill(['establecimiento_id' => $escuela + 1])->save();
        $this->actingAs($externo)->withSession(['active_role' => 'funcionario_estab']);
        $this->get($detalleGestion)->assertForbidden();
    }

    public function test_adelanto_valida_fechas_motivo_estado_documentos_y_asignacion(): void
    {
        $this->withoutVite();
        $s = $this->solicitudDerivada(['fecha_inicio_trabajo' => '2026-11-03', 'propone_reemplazo' => true]);
        $url = route('gestion.solicitudes-reemplazo.termino-anticipado', $s);
        $datos = ['fecha_termino_anticipado' => '2026-11-03', 'motivo_termino_anticipado' => 'Ajuste de prueba'];
        foreach (['2026-11-02', '2026-11-30', '2026-12-01'] as $fecha) {
            $this->patchJson($url, array_replace($datos, ['fecha_termino_anticipado' => $fecha]))
                ->assertUnprocessable()->assertJsonValidationErrors('fecha_termino_anticipado');
        }
        $this->patchJson($url, ['fecha_termino_anticipado' => '2026-11-15'])
            ->assertUnprocessable()->assertJsonValidationErrors('motivo_termino_anticipado');
        foreach ([['estado' => 'aceptada'], ['orden_trabajo_pdf_path' => 'prueba.pdf'], ['contrato_trabajo_docx_path' => 'prueba.docx']] as $bloqueo) {
            $this->patchJson(route('gestion.solicitudes-reemplazo.termino-anticipado', $this->solicitudDerivada($bloqueo)), $datos)->assertForbidden();
        }

        $slep = $this->testUser(2, 11);
        $this->actingAs($slep)->withSession(['active_role' => 'funcionario_slep']);
        $this->patchJson($url, $datos)->assertForbidden();
        $this->assertDatabaseCount('solicitudes_reemplazo_modificaciones_termino', 0);
        $s->forceFill(['derivada_a_user_id' => $slep->id])->save();
        $this->get(route('gestion.solicitudes-reemplazo.show', $s))->assertOk()
            ->assertSee('Adelantar fecha de término')->assertSee($url)
            ->assertSee('min="2026-11-03"', false)->assertSee('max="2026-11-29"', false);
        $this->patch($url, $datos)->assertSessionHasNoErrors();
        $this->assertSame('2026-11-03', $s->fresh()->fecha_termino->toDateString());
    }

    private function solicitudDerivada(array $extra = []): SolicitudReemplazo
    {
        return $this->solicitud($extra + [
            'estado' => 'derivada_slep', 'cerrado_at' => null, 'cerrado_por_user_id' => null,
            'orden_trabajo_pdf_path' => null, 'orden_trabajo_creada_at' => null, 'resolucion_docente_docx_path' => null,
        ]);
    }

    private function reiniciar(SolicitudReemplazo $solicitud, array $opciones = [])
    {
        return $this->from('/solicitud-prueba')->post(route('gestion.solicitudes-reemplazo.slep.retornar-derivada', $solicitud), $opciones + [
            'retorno_derivada_slep_motivo' => 'Corrección del período de prueba.',
            'confirmar_reinicio_derivada_slep' => '1',
        ]);
    }

    public function test_reinicio_recupera_el_termino_previo_al_primer_adelanto_y_registra_ambas_fechas(): void
    {
        $this->withoutVite();
        $gdp = $this->testUser(2, 10);
        $this->actingAs($gdp)->withSession(['active_role' => 'coordinador_gdp']);
        $s = $this->solicitudDerivada(['derivada_a_user_id' => $gdp->id, 'propone_reemplazo' => true]);
        foreach (['2026-11-25', '2026-11-20'] as $termino) {
            $this->patch(route('gestion.solicitudes-reemplazo.termino-anticipado', $s), [
                'fecha_termino_anticipado' => $termino, 'motivo_termino_anticipado' => 'Adelanto de prueba',
            ])->assertSessionHasNoErrors();
        }
        $s->refresh()->forceFill(['estado' => 'cerrada', 'fecha_inicio_trabajo' => '2026-11-02',
            'orden_trabajo_pdf_path' => 'prueba/orden.pdf', 'contrato_trabajo_docx_path' => 'prueba/contrato.docx'])->save();
        Storage::disk('local')->put('prueba/orden.pdf', 'Orden');
        Storage::disk('local')->put('prueba/contrato.docx', 'Contrato');
        $detalle = route('gestion.solicitudes-reemplazo.show', $s);
        $this->get($detalle)->assertOk()->assertSee('Restaurar la fecha de término original (30/11/2026)')
            ->assertSee('término vigente del 20/11/2026')->assertSee('name="restaurar_fecha_termino_original"', false)
            ->assertDontSee('name="restaurar_fecha_termino_original" checked', false);

        $this->reiniciar($s, ['restaurar_fecha_termino_original' => '1', 'fecha_termino' => '2027-12-31'])
            ->assertRedirect($detalle)->assertSessionHasNoErrors()
            ->assertSessionHas('status', fn ($mensaje) => str_contains($mensaje, '30/11/2026'));
        $s->refresh();
        $this->assertSame('derivada_slep', $s->estado);
        $this->assertSame('2026-11-30', $s->fecha_termino->toDateString());
        $this->assertSame($gdp->id, $s->derivada_a_user_id);
        $this->assertNull($s->fecha_inicio_trabajo);
        $this->assertNull($s->orden_trabajo_pdf_path);
        $this->assertNull($s->contrato_trabajo_docx_path);
        Storage::disk('local')->assertMissing(['prueba/orden.pdf', 'prueba/contrato.docx']);
        $this->assertCount(3, $s->modificacionesTermino);
        $restauracion = $s->modificacionesTermino->sortByDesc('id')->first();
        $this->assertSame(SolicitudReemplazoModificacionTermino::RESTAURACION_REINICIO_SLEP, $restauracion->causal);
        $this->assertSame('2026-11-20', $restauracion->fecha_termino_anterior->toDateString());
        $this->assertSame('2026-11-30', $restauracion->fecha_termino_nueva->toDateString());
        $this->assertSame($gdp->id, $restauracion->reabierta_por_user_id);
        $this->assertNotNull($restauracion->finalizada_at);
        $this->assertStringContainsString('20/11/2026 a 30/11/2026', $s->observacionesFlujo->first()->observacion);

        $s->forceFill(['estado' => 'aceptada'])->save();
        $this->get($detalle)->assertOk()->assertSee($restauracion->causal_label)
            ->assertDontSee('name="restaurar_fecha_termino_original"', false);
        $this->reiniciar($s, ['restaurar_fecha_termino_original' => 1])->assertSessionHasErrors('restaurar_fecha_termino_original');
        $this->assertSame('aceptada', $s->fresh()->estado);
    }

    public function test_reapertura_posterior_a_un_adelanto_recupera_la_fecha_inicial_de_la_solicitud(): void
    {
        $s = $this->solicitudDerivada();
        $this->patch(route('gestion.solicitudes-reemplazo.termino-anticipado', $s), [
            'fecha_termino_anticipado' => '2026-11-22', 'motivo_termino_anticipado' => 'Primer adelanto de prueba',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $s->refresh()->forceFill(['estado' => 'aceptada'])->save();
        $this->reabrir($s, $this->datos(['causal_modificacion_termino' => 'renuncia_voluntaria',
            'carta_renuncia_pdf' => $this->pdf('carta.pdf'), 'resolucion_renuncia_pdf' => $this->pdf('resolucion.pdf')]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('2026-11-15', $s->refresh()->fecha_termino->toDateString());
        $this->reiniciar($s, ['restaurar_fecha_termino_original' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('2026-11-30', $s->refresh()->fecha_termino->toDateString());
        $this->assertCount(3, $s->modificacionesTermino);
        $this->assertCount(2, Storage::disk('local')->allFiles());
    }

    public function test_restaurar_tras_reapertura_cierra_pendientes_y_conserva_los_respaldos(): void
    {
        $this->withoutVite();
        $s = $this->solicitud(['propone_reemplazo' => true, 'resolucion_docente_firmada_pdf_path' => 'prueba/firmada.pdf',
            'resolucion_docente_notificada_at' => now()]);
        $disco = Storage::disk('local');
        $disco->put($s->orden_trabajo_pdf_path, 'Orden anterior');
        $disco->put($s->resolucion_docente_firmada_pdf_path, 'Resolución anterior');
        $this->reabrir($s, $this->datos(['respaldo_licencia_pdf' => $this->pdf()]))->assertSessionHasNoErrors();
        $apertura = $s->modificacionesTermino()->firstOrFail();
        $this->assertNull($apertura->finalizada_at);
        $this->get(route('gestion.solicitudes-reemplazo.show', $s))->assertOk()
            ->assertSee('Restaurar la fecha de término original (30/11/2026)');

        $this->reiniciar($s, ['restaurar_fecha_termino_original' => '1'])->assertSessionHasNoErrors();
        $s->refresh();
        $this->assertSame('2026-11-30', $s->fecha_termino->toDateString());
        $this->assertNull($s->resolucion_docente_firmada_pdf_path);
        $this->assertNull($s->resolucion_docente_notificada_at);
        $this->assertNotNull($apertura->refresh()->finalizada_at);
        $this->assertNull($apertura->orden_trabajo_regenerada_at);
        $this->assertNull($apertura->resolucion_docente_regenerada_at);
        $disco->assertExists([$apertura->respaldo_licencia_path, $apertura->orden_trabajo_anterior_path,
            $apertura->resolucion_docente_firmada_anterior_path]);
        $this->get(route('gestion.solicitudes-reemplazo.show', $s))->assertOk()
            ->assertDontSee('Modificación de término en curso')->assertSee('Adelantar fecha de término');
    }

    public function test_documentos_emitidos_tras_restaurar_no_sobrescriben_los_de_la_reapertura(): void
    {
        $s = $this->solicitud(['numero_solicitud' => '00001-2026',
            'orden_trabajo_firmante' => json_encode(['nombre' => 'Firmante de prueba', 'cargo' => 'Prueba', 'archivo' => null])]);
        $ordenes = app(OrdenTrabajoPdfService::class);
        $resoluciones = app(ResolucionDocenteDocxService::class);
        $orden = $ordenes->generateAndStore($s);
        $resolucion = $resoluciones->generateAndStore($s);
        $s->forceFill(['orden_trabajo_pdf_path' => $orden, 'resolucion_docente_docx_path' => $resolucion])->save();
        $this->reabrir($s, $this->datos(['respaldo_licencia_pdf' => $this->pdf()]))->assertSessionHasNoErrors();
        $this->reiniciar($s, ['restaurar_fecha_termino_original' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $s->refresh()->forceFill(['estado' => 'aceptada'])->save();
        $otraOrden = $ordenes->generateAndStore($s);
        $otraResolucion = $resoluciones->generateAndStore($s);
        $this->assertNotSame($orden, $otraOrden);
        $this->assertNotSame($resolucion, $otraResolucion);
        Storage::disk('local')->assertExists([$orden, $resolucion, $otraOrden, $otraResolucion]);
    }

    public function test_fallo_del_reinicio_revierte_la_restauracion_y_conserva_los_documentos(): void
    {
        $s = $this->solicitud(['contrato_trabajo_docx_path' => 'prueba/contrato.docx']);
        Storage::disk('local')->put($s->contrato_trabajo_docx_path, 'Contrato');
        $this->reabrir($s, $this->datos(['respaldo_licencia_pdf' => $this->pdf()]))->assertSessionHasNoErrors();
        SolicitudReemplazoObservacion::creating(fn () => throw new \RuntimeException('Fallo de prueba'));
        $this->withoutExceptionHandling();
        try {
            $this->reiniciar($s, ['restaurar_fecha_termino_original' => '1']);
            $this->fail('Debió fallar la auditoría del reinicio.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Fallo de prueba', $error->getMessage());
        } finally {
            SolicitudReemplazoObservacion::flushEventListeners();
        }
        $this->assertSame('aceptada', $s->refresh()->estado);
        $this->assertSame('2026-11-15', $s->fecha_termino->toDateString());
        $this->assertCount(1, $s->modificacionesTermino);
        $this->assertNull($s->modificacionesTermino->first()->finalizada_at);
        Storage::disk('local')->assertExists($s->contrato_trabajo_docx_path);
    }

    public function test_reinicio_sin_marcar_conserva_la_fecha_reducida_y_el_historial(): void
    {
        $s = $this->solicitud(['orden_trabajo_pdf_path' => null, 'resolucion_docente_docx_path' => null]);
        $this->reabrir($s, $this->datos(['respaldo_licencia_pdf' => $this->pdf()]))->assertSessionHasNoErrors();
        $this->reiniciar($s)->assertSessionHasNoErrors();
        $this->assertSame('derivada_slep', $s->refresh()->estado);
        $this->assertSame('2026-11-15', $s->fecha_termino->toDateString());
        $this->assertCount(1, $s->modificacionesTermino);
    }

    public function test_reinicio_rechaza_restauracion_sin_historial_o_con_fecha_inconsistente(): void
    {
        $this->withoutVite();
        $s = $this->solicitud();
        $opcion = ['restaurar_fecha_termino_original' => '1'];
        $this->get(route('gestion.solicitudes-reemplazo.show', $s))->assertOk()
            ->assertDontSee('name="restaurar_fecha_termino_original"', false);
        $this->reiniciar($s, $opcion)->assertSessionHasErrors('restaurar_fecha_termino_original');
        $this->assertSame('cerrado', $s->fresh()->estado);
        $this->reabrir($s, $this->datos(['respaldo_licencia_pdf' => $this->pdf()]))->assertSessionHasNoErrors();
        $s->refresh()->forceFill(['fecha_termino' => '2026-11-16'])->save();
        $this->reiniciar($s, $opcion)->assertSessionHasErrors('restaurar_fecha_termino_original');
        $this->assertSame('aceptada', $s->fresh()->estado);
        $this->assertNull($s->modificacionesTermino()->firstOrFail()->finalizada_at);
        $this->assertDatabaseMissing('solicitudes_reemplazo_observaciones', ['accion' => 'retorno_derivada_slep']);
    }

    public function test_restaurar_respeta_permisos_confirmacion_y_bloqueo_por_finiquito(): void
    {
        $this->withoutVite();
        $s = $this->solicitud(['propone_reemplazo' => true]);
        $this->reabrir($s, $this->datos(['respaldo_licencia_pdf' => $this->pdf()]))->assertSessionHasNoErrors();
        $opcion = ['restaurar_fecha_termino_original' => '1'];
        $this->reiniciar($s, $opcion + ['confirmar_reinicio_derivada_slep' => '0'])->assertSessionHasErrors('confirmar_reinicio_derivada_slep');
        $this->reiniciar($s, ['restaurar_fecha_termino_original' => '2026-11-30'])->assertSessionHasErrors('restaurar_fecha_termino_original');
        $s->refresh()->forceFill(['finiquito_pagado' => true])->save();
        $this->get(route('gestion.solicitudes-reemplazo.show', $s))->assertOk()
            ->assertDontSee('name="restaurar_fecha_termino_original"', false);
        $this->reiniciar($s, $opcion)->assertSessionHasErrors('retorno_derivada_slep_motivo');
        $s->forceFill(['finiquito_pagado' => false])->save();
        $this->actingAs($this->testUser(2, 11))->withSession(['active_role' => 'funcionario_slep']);
        $this->reiniciar($s, $opcion)->assertForbidden();
        $this->assertSame('aceptada', $s->refresh()->estado);
        $this->assertSame('2026-11-15', $s->fecha_termino->toDateString());
        $this->assertCount(1, $s->modificacionesTermino);
    }

    public function test_nueva_causal_exige_solo_respaldo_y_conserva_documentos_y_auditoria(): void
    {
        foreach ([TipoReemplazo::ENFERMEDAD_ACCIDENTE_COMUN, TipoReemplazo::LICENCIA_MATERNAL, TipoReemplazo::REPOSO_MUTUALIDAD] as $tipo) {
            $solicitud = $this->solicitud(['tipo_reemplazo' => $tipo]);
            $this->reabrir($solicitud, $this->datos(['respaldo_licencia_pdf' => $this->pdf()]))->assertRedirect('/solicitud-prueba')->assertSessionHasNoErrors();
            $actual = $solicitud->fresh();
            $this->assertSame('aceptada', $actual->estado); $this->assertSame('2026-11-15', $actual->fecha_termino->toDateString());
            $this->assertNull($actual->cerrado_at); $this->assertNull($actual->cerrado_por_user_id);
            $modificacion = $actual->modificacionesTermino()->firstOrFail();
            $this->assertSame(SolicitudReemplazoModificacionTermino::REDUCCION_LICENCIA_REPOSO, $modificacion->causal);
            $this->assertNull($modificacion->carta_renuncia_path); $this->assertNull($modificacion->resolucion_renuncia_path);
            $this->assertSame('2026-11-30', $modificacion->fecha_termino_anterior->toDateString());
            $this->assertSame($actual->orden_trabajo_pdf_path, $modificacion->orden_trabajo_anterior_path);
            $this->assertSame($actual->resolucion_docente_docx_path, $modificacion->resolucion_docente_docx_anterior_path);
            $this->assertTrue($modificacion->orden_trabajo_requiere_regeneracion); $this->assertTrue($modificacion->resolucion_docente_requiere_regeneracion);
            Storage::disk('local')->assertExists($modificacion->respaldo_licencia_path); Storage::disk('public')->assertMissing($modificacion->respaldo_licencia_path);
            $this->assertDatabaseHas('solicitudes_reemplazo_observaciones', ['solicitud_reemplazo_id' => $solicitud->id, 'accion' => 'reapertura_modificacion_termino', 'user_id' => $this->actor->id]);
        }
    }

    public function test_servidor_rechaza_respaldo_ausente_formato_y_tamano_incorrectos(): void
    {
        $s = $this->solicitud();
        $this->reabrir($s, $this->datos())->assertSessionHasErrors('respaldo_licencia_pdf')->assertSessionDoesntHaveErrors(['carta_renuncia_pdf', 'resolucion_renuncia_pdf']);
        $this->reabrir($s, $this->datos(['respaldo_licencia_pdf' => UploadedFile::fake()->image('imagen.png')]))->assertSessionHasErrors('respaldo_licencia_pdf');
        $this->reabrir($s, $this->datos(['respaldo_licencia_pdf' => UploadedFile::fake()->create('grande.pdf', 10241, 'application/pdf')]))->assertSessionHasErrors('respaldo_licencia_pdf');
        $this->assertSame('2026-11-30', $s->fresh()->fecha_termino->toDateString()); $this->assertDatabaseCount('solicitudes_reemplazo_modificaciones_termino', 0);
    }

    public function test_nueva_causal_ignora_documentos_de_renuncia_incluso_si_se_envian(): void
    {
        $s = $this->solicitud();
        $this->reabrir($s, $this->datos(['respaldo_licencia_pdf' => $this->pdf(), 'carta_renuncia_pdf' => UploadedFile::fake()->image('carta.png'),
            'resolucion_renuncia_pdf' => UploadedFile::fake()->create('resolucion.txt', 1, 'text/plain')]))->assertSessionHasNoErrors();
        $m = $s->modificacionesTermino()->firstOrFail();
        $this->assertNull($m->carta_renuncia_path); $this->assertNull($m->resolucion_renuncia_path);
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_causales_anteriores_conservan_sus_requisitos(): void
    {
        $s = $this->solicitud();
        $renuncia = $this->datos(['causal_modificacion_termino' => 'renuncia_voluntaria']);
        $this->reabrir($s, $renuncia)->assertSessionHasErrors(['carta_renuncia_pdf', 'resolucion_renuncia_pdf'])->assertSessionDoesntHaveErrors('respaldo_licencia_pdf');
        $this->reabrir($s, $renuncia + ['carta_renuncia_pdf' => $this->pdf('carta.pdf'), 'resolucion_renuncia_pdf' => $this->pdf('resolucion.pdf')])->assertSessionHasNoErrors();
        $this->assertNull($s->modificacionesTermino()->firstOrFail()->respaldo_licencia_path);
        $mutual = $this->solicitud(['tipo_reemplazo' => TipoReemplazo::REPOSO_MUTUALIDAD, 'orden_trabajo_pdf_path' => null, 'resolucion_docente_docx_path' => null]);
        $this->reabrir($mutual, $this->datos(['causal_modificacion_termino' => 'reduccion_reposo_mutualidad']))->assertSessionHasNoErrors();
        $this->assertNotNull($mutual->modificacionesTermino()->firstOrFail()->finalizada_at);
        $otro = $this->solicitud();
        $this->reabrir($otro, $this->datos(['causal_modificacion_termino' => 'reduccion_reposo_mutualidad']))->assertSessionHasErrors('causal_modificacion_termino');
    }

    public function test_se_conservan_limites_de_fechas_y_estado(): void
    {
        $s = $this->solicitud();
        foreach (['2026-10-31', '2026-11-30', '2026-12-01'] as $fecha) {
            $this->reabrir($s, $this->datos(['fecha_termino_nueva' => $fecha, 'respaldo_licencia_pdf' => $this->pdf()]))->assertSessionHasErrors('fecha_termino_nueva');
        }
        $pendiente = $this->solicitud(['estado' => 'pendiente_uatp']);
        $this->postJson(route('gestion.solicitudes-reemplazo.reabrir-modificar-termino', $pendiente), $this->datos())->assertForbidden();
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_permisos_y_derivacion_de_funcionario_slep_se_conservan(): void
    {
        $s = $this->solicitud(); $gdp = $this->testUser(2, 10);
        $this->actingAs($gdp)->withSession(['active_role' => 'coordinador_gdp']);
        $this->reabrir($s, $this->datos(['respaldo_licencia_pdf' => $this->pdf()]))->assertSessionHasNoErrors();
        $slep = $this->testUser(3, 11); $s2 = $this->solicitud(); $this->actingAs($slep)->withSession(['active_role' => 'funcionario_slep']);
        $this->postJson(route('gestion.solicitudes-reemplazo.reabrir-modificar-termino', $s2), $this->datos())->assertForbidden();
        $s2->forceFill(['derivada_a_user_id' => $slep->id])->save();
        $this->reabrir($s2, $this->datos(['respaldo_licencia_pdf' => $this->pdf()]))->assertSessionHasNoErrors();
        $uatp = $this->testUser(4, 12); $this->actingAs($uatp)->withSession(['active_role' => 'coordinador_uatp']);
        $this->postJson(route('gestion.solicitudes-reemplazo.reabrir-modificar-termino', $this->solicitud()), $this->datos())->assertForbidden();
    }

    public function test_descarga_respeta_solicitud_y_archivo_privado(): void
    {
        $s = $this->solicitud(); $this->reabrir($s, $this->datos(['respaldo_licencia_pdf' => $this->pdf()]));
        $m = $s->modificacionesTermino()->firstOrFail();
        $this->get(route('gestion.solicitudes-reemplazo.modificacion-termino.documento', [$s, $m, 'respaldo_licencia']))->assertOk()->assertHeader('Content-Disposition', 'inline; filename="RESPALDO_LICENCIA.pdf"');
        $this->getJson(route('gestion.solicitudes-reemplazo.modificacion-termino.documento', [$this->solicitud(), $m, 'respaldo_licencia']))->assertNotFound();
        $this->getJson(route('gestion.solicitudes-reemplazo.modificacion-termino.documento', [$s, $m, 'campo_arbitrario']))->assertNotFound();
        $this->assertSame('Término anticipado por reducción de licencia médica o reposo mutualidad', $m->causal_label);
    }

    public function test_fallo_de_auditoria_revierte_periodo_y_documento_nuevo(): void
    {
        $s = $this->solicitud(); Storage::disk('local')->put($s->orden_trabajo_pdf_path, 'Documento anterior de prueba');
        SolicitudReemplazoObservacion::creating(fn () => throw new \RuntimeException('Auditoría de prueba'));
        $this->withoutExceptionHandling();
        try { $this->reabrir($s, $this->datos(['respaldo_licencia_pdf' => $this->pdf()])); $this->fail('Debió fallar la auditoría'); }
        catch (\RuntimeException $error) { $this->assertSame('Auditoría de prueba', $error->getMessage()); }
        finally { SolicitudReemplazoObservacion::flushEventListeners(); }
        $this->assertDatabaseCount('solicitudes_reemplazo_modificaciones_termino', 0);
        $this->assertSame('2026-11-30', $s->fresh()->fecha_termino->toDateString());
        $this->assertSame([$s->orden_trabajo_pdf_path], Storage::disk('local')->allFiles());
    }

    public function test_formulario_presenta_nueva_causal_y_conserva_valores_tras_error(): void
    {
        $s = $this->solicitud(['tipo_reemplazo' => TipoReemplazo::REPOSO_MUTUALIDAD]);
        View::share('errors', new ViewErrorBag);
        app(\Illuminate\Foundation\Vite::class)->useHotFile(Storage::disk('local')->path('sin-hot'));
        $html = view('gestion.solicitudes-reemplazo.partials._reapertura-termino', compact('s'))->render();
        $this->assertStringContainsString('Término anticipado por reducción de licencia médica o reposo mutualidad', $html);
        $this->assertStringContainsString('Respaldo Licencia (PDF)', $html); $this->assertStringContainsString('reduccion_reposo_mutualidad', $html);
        $this->withSession(['_old_input' => $this->datos(['motivo_modificacion_termino' => 'Motivo conservado'])]);
        $this->app['request']->setLaravelSession($this->app['session']->driver());
        $html = view('gestion.solicitudes-reemplazo.partials._reapertura-termino', compact('s'))->render();
        $this->assertStringContainsString('Motivo conservado', $html); $this->assertStringContainsString('value="reduccion_licencia_reposo" selected', $html);
        if (getenv('REAPERTURA_UI_PREVIEW')) {
            $dir = base_path('.codex_work/reapertura-termino'); if (!is_dir($dir)) mkdir($dir, 0777, true);
            $assets = app(\Illuminate\Foundation\Vite::class)(['resources/scss/app.scss', 'resources/js/reemplazo-modificacion-termino.js']);
            file_put_contents($dir.'/fixture.html', '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'.$assets.'</head><body class="p-3">'.$html.'</body></html>');
        }
    }
}
