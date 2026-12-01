<?php

namespace App\Support;

use App\Models\SolicitudReemplazo;
use Illuminate\Support\Str;

final class ClasificacionSolicitudReemplazo
{
    public static function esJunji(SolicitudReemplazo $solicitud): bool
    {
        return $solicitud->establecimiento?->sala_cuna
            || preg_match('/(?:junji|sala_cuna|\bvtf\b)/i', $solicitud->areaDesempeno?->slug ?? '')
            || $solicitud->jornadas->contains(fn ($jornada) => preg_match('/\b(?:JUNJI|VTF)\b/i', (string) $jornada->financiamiento));
    }

    public static function estamento(SolicitudReemplazo $solicitud): ?string
    {
        $tieneResolucionDocente = $solicitud->resolucion_docente_firmada_pdf_path || $solicitud->resolucion_docente_docx_path;
        $tieneContratoAaee = $solicitud->contrato_trabajo_docx_path || $solicitud->aaee_categoria;
        if ($tieneResolucionDocente !== $tieneContratoAaee) {
            return $tieneResolucionDocente ? 'docente' : 'aaee';
        }

        $estatuto = Str::upper(Str::ascii(trim((string) $solicitud->funcionarioTitular?->estatuto)));

        return match (true) {
            str_contains(str_replace('.', '', $estatuto), 'AAEE'), str_contains($estatuto, 'ASIST') => 'aaee',
            str_contains($estatuto, 'DOC'), in_array($estatuto, ['PROFESOR', 'PROFESORA'], true) => 'docente',
            default => null,
        };
    }

    public static function estamentoArea(SolicitudReemplazo $solicitud): ?string
    {
        return match ($solicitud->areaDesempeno?->estamento) {
            'docente' => 'docente',
            'asistente', 'aaee' => 'aaee',
            default => null,
        };
    }
}
