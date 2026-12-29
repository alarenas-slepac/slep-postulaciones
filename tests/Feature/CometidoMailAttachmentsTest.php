<?php

namespace Tests\Feature;

use App\Mail\CometidoFuncionarioNotificationMail;
use App\Models\CometidoFuncionario;
use App\Models\CometidoFuncionarioRendicion;
use App\Models\CometidoFuncionarioResolucionReembolso;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\IsolatedSecurityTestCase;

class CometidoMailAttachmentsTest extends IsolatedSecurityTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['filesystems.default' => 'local']);
        foreach (['cometido_funcionario_documentos', 'cometido_funcionario_documentos_generados',
            'cometido_funcionario_pasajes_aereos', 'cometidos_funcionarios_informes',
            'cometido_funcionario_rendiciones', 'cometido_funcionario_resoluciones_reembolso'] as $table) {
            Schema::create($table, function (Blueprint $t) use ($table) {
                $t->id();
                $t->unsignedBigInteger('cometido_funcionario_id');
                if ($table === 'cometido_funcionario_rendiciones') {
                    $t->json('documentos_respaldo')->nullable();
                    $t->string('documento_daf_path')->nullable();
                    $t->string('documento_cdp_reembolso_path')->nullable();
                } elseif ($table === 'cometido_funcionario_resoluciones_reembolso') {
                    $t->string('documento_resolucion_path')->nullable();
                    $t->string('documento_contable_path')->nullable();
                    $t->string('documento_pago_path')->nullable();
                }
                $t->timestamps();
            });
        }
    }

    private function buildMail(string $pack): CometidoFuncionarioNotificationMail
    {
        $cometido = (new CometidoFuncionario)->forceFill(['id' => 1]);
        return (new CometidoFuncionarioNotificationMail('Prueba', 'Aviso', 'Mensaje', $cometido, attachmentPack: $pack))->build();
    }

    public function test_expediente_adjunta_una_vez_los_respaldos_vigentes_del_cometido(): void
    {
        $disk = Storage::disk('public');
        $files = ['boleta.pdf', 'recibo.jpg', 'daf.pdf', 'cdp.pdf', 'resolucion.pdf', 'contable.pdf', 'pago.pdf'];
        foreach ([...$files, 'otro.pdf'] as $file) {
            $disk->put($file, 'Prueba');
        }
        Storage::disk('local')->put('privado.pdf', 'Otro documento');
        CometidoFuncionarioRendicion::create(['cometido_funcionario_id' => 1, 'documentos_respaldo' => ['otro.pdf']]);
        CometidoFuncionarioRendicion::create([
            'cometido_funcionario_id' => 1,
            'documentos_respaldo' => [
                ['archivo_path' => 'boleta.pdf', 'nombre_original' => 'Respaldos.pdf'],
                'recibo.jpg', ['ruta' => 'boleta.pdf'], 'ausente.pdf', 'privado.pdf', '../otro.pdf', null,
            ],
            'documento_daf_path' => 'daf.pdf', 'documento_cdp_reembolso_path' => 'cdp.pdf',
        ]);
        CometidoFuncionarioResolucionReembolso::create([
            'cometido_funcionario_id' => 1, 'documento_resolucion_path' => 'resolucion.pdf',
            'documento_contable_path' => 'contable.pdf', 'documento_pago_path' => 'pago.pdf',
        ]);
        CometidoFuncionarioResolucionReembolso::create(['cometido_funcionario_id' => 2, 'documento_pago_path' => 'otro.pdf']);
        $this->assertSame([], $this->buildMail('pasaje_reserva')->attachments);
        $attachments = $this->buildMail('expediente_completo')->attachments;
        $this->assertSame(array_map(fn ($file) => $disk->path($file), $files), array_column($attachments, 'file'));
        $this->assertStringEndsWith('respaldos.pdf', $attachments[0]['options']['as']);
    }

    public function test_admite_expedientes_sin_rendicion_y_respaldo_historico_individual(): void
    {
        $this->assertSame([], $this->buildMail('informe_cometido')->attachments);
        Storage::disk('public')->put('respaldo.pdf', 'Prueba');
        CometidoFuncionarioRendicion::create([
            'cometido_funcionario_id' => 1,
            'documentos_respaldo' => json_encode(['ruta' => 'respaldo.pdf']),
        ]);
        $this->assertCount(1, $this->buildMail('rendicion_lista')->attachments);
    }
}
