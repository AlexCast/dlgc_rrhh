<?php

declare(strict_types=1);

$moduleId = 24;
$requiredAction = 'actualizar';
require_once __DIR__ . '/../../app/src_guard.php';
require_once __DIR__ . '/../../app/conexion.php';
require_once __DIR__ . '/../../app/helpers/HtmlSanitizer.php';
require_once __DIR__ . '/../../app/helpers/PdfBranding.php';
require_once __DIR__ . '/../../vendor/autoload.php';

use Dompdf\Dompdf;
use Dompdf\Options;

date_default_timezone_set('America/Bogota');

$idComunicado = filter_var($_GET['id_comunicado'] ?? null, FILTER_VALIDATE_INT);
if ($idComunicado === false || $idComunicado === null || $idComunicado <= 0) {
    http_response_code(400);
    exit('Identificador de comunicado inválido.');
}

$sentencia = $conexion->prepare(
    'SELECT titulo, contenido, categoria, usr_insert, fec_insert
     FROM t_comunicados
     WHERE id_comunicado = ? AND fec_delete IS NULL
     LIMIT 1'
);
$sentencia->execute([$idComunicado]);
$comunicado = $sentencia->fetch(PDO::FETCH_ASSOC);

if ($comunicado === false) {
    http_response_code(404);
    exit('No se encontró el comunicado solicitado.');
}

function quitarEmojisParaPdf(string $texto): string
{
    $patron = '/(?:[#*0-9]\x{FE0F}?\x{20E3}|[\p{Extended_Pictographic}\p{Regional_Indicator}\x{1F3FB}-\x{1F3FF}\x{FE0E}\x{FE0F}\x{200D}\x{20E3}\x{E0020}-\x{E007F}])/u';
    $textoSinEmojis = preg_replace($patron, '', $texto);

    if ($textoSinEmojis === null) {
        throw new RuntimeException('No se pudieron filtrar los emojis del comunicado.');
    }

    return $textoSinEmojis;
}

$escapar = static function (?string $valor): string {
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
};
$fecha = date_create((string) $comunicado['fec_insert']);
$fechaPublicacion = $fecha !== false
    ? $fecha->format('d/m/Y H:i:s')
    : (string) $comunicado['fec_insert'];
$titulo = quitarEmojisParaPdf((string) $comunicado['titulo']);
$contenido = quitarEmojisParaPdf(HtmlSanitizer::clean((string) $comunicado['contenido']));
$sentenciaExportador = $conexion->prepare(
    'SELECT primer_nombre, primer_apellido
     FROM t_usuarios
     WHERE id_usuario = ? AND fec_delete IS NULL
     LIMIT 1'
);
$sentenciaExportador->execute([(string) $_SESSION['user_id']]);
$exportador = $sentenciaExportador->fetch(PDO::FETCH_ASSOC);
$usuarioExportador = $exportador !== false
    ? trim((string) $exportador['primer_nombre'] . ' ' . (string) $exportador['primer_apellido'])
    : '';
if ($usuarioExportador === '') {
    $usuarioExportador = 'Usuario';
}
$fechaExportacion = date('d/m/Y H:i');
$categoria = (string) $comunicado['categoria'];
$clasesCategoria = [
    'GENERAL' => 'tag-general',
    'URGENTE' => 'tag-urgent',
    'EVENTO' => 'tag-event',
    'INFORMACION' => 'tag-info',
    'INSTITUCIONAL' => 'tag-institutional',
];
$claseCategoria = $clasesCategoria[$categoria] ?? 'tag-general';

$html = '<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <style>
        @page { margin: 42px 48px; }
        body { font-family: Helvetica, Arial, sans-serif; color: #17211a; font-size: 12px; line-height: 1.6; }
        .cabecera { width: 100%; border-bottom: 1px solid #3ba86a; padding-bottom: 14px; margin-bottom: 24px; }
        .cabecera td { vertical-align: middle; }
        .cabecera-titulo { width: 62%; }
        .cabecera-meta { width: 24%; text-align: right; padding-left: 10px; }
        .cabecera-logo { width: 14%; text-align: right; }
        .logo { width: 48px; height: auto; }
        .marca { color: #3ba86a; font-size: 10px; font-weight: bold; letter-spacing: 1px; }
        h1 { font-size: 22px; line-height: 1.25; margin: 0; }
        .metadatos { color: #59645d; font-size: 11px; line-height: 1.5; margin: 0; }
        .comunicado-tag { display: inline-block; padding: 4px 10px; border-radius: 999px; font-family: Helvetica, Arial, sans-serif; font-size: 11px; font-weight: bold; line-height: 1.2; margin-bottom: 5px; }
        .tag-general { background: rgba(59, 168, 106, 0.12); color: #3ba86a; }
        .tag-urgent { background: rgba(220, 38, 38, 0.12); color: #dc2626; }
        .tag-event { background: rgba(124, 58, 237, 0.12); color: #7c3aed; }
        .tag-info { background: rgba(2, 132, 199, 0.12); color: #0284c7; }
        .tag-institutional { background: rgba(217, 119, 6, 0.12); color: #d97706; }
        .contenido { margin-top: 24px; font-size: 14px; line-height: 1.7; overflow-wrap: break-word; }
        .contenido h2 { font-size: 17px; line-height: 1.35; }
        .contenido h3 { font-size: 15px; line-height: 1.4; }
        .contenido p { margin: 0 0 12px; }
        .contenido ul, .contenido ol { margin: 8px 0 12px; padding-left: 24px; }
        .contenido blockquote { border-left: 3px solid #3ba86a; color: #59645d; margin: 12px 0; padding-left: 12px; }
        .exportacion { color: #7a847d; font-size: 9px; margin-top: 30px; }
        .portal-oficial { color: #7a847d; font-size: 9px; margin: 2px 0 0; }
        .portal-oficial a { color: #3ba86a; text-decoration: underline; }
    </style>
</head>
<body>
    <table class="cabecera">
        <tr>
            <td class="cabecera-titulo">
                <div class="marca">COMUNICADO OFICIAL</div>
                <h1>' . $escapar($titulo) . '</h1>
            </td>
            <td class="cabecera-meta">
                <strong class="comunicado-tag ' . $claseCategoria . '" style="font-family: Helvetica, Arial, sans-serif; font-weight: bold;">' . $escapar($categoria) . '</strong>
                <p class="metadatos fecha-publicacion">Publicado el ' . $escapar($fechaPublicacion)
                    . ' por ' . $escapar((string) $comunicado['usr_insert']) . '</p>
            </td>
            <td class="cabecera-logo">' . pdf_logo_html('logo') . '</td>
        </tr>
    </table>
    <div class="contenido">' . $contenido . '</div>
    <div class="exportacion">Exportado ' . $escapar($fechaExportacion) . ' por ' . $escapar($usuarioExportador) . '</div>
    <p class="portal-oficial">Este comunicado se ha emitido en el portal oficial DLGC:
        <a href="https://lagrancacharreria.tech">lagrancacharreria.tech</a>
    </p>
</body>
</html>';

$opciones = new Options();
$opciones->set('isRemoteEnabled', false);
$dompdf = new Dompdf($opciones);
$dompdf->loadHtml($html, 'UTF-8');
$dompdf->setPaper('A4', 'portrait');
$dompdf->render();
$nombreArchivo = preg_replace('/[\x00-\x1F\x7F<>:"\/\\\\|?*]+/u', ' ', $titulo);
if ($nombreArchivo === null) {
    throw new RuntimeException('No se pudo preparar el nombre del archivo PDF.');
}
$nombreArchivo = preg_replace('/\s+/u', ' ', $nombreArchivo);
if ($nombreArchivo === null) {
    throw new RuntimeException('No se pudo preparar el nombre del archivo PDF.');
}
$nombreArchivo = mb_substr(trim($nombreArchivo, " .\t\n\r\0\x0B"), 0, 120, 'UTF-8');
$nombreArchivo = trim($nombreArchivo, " .\t\n\r\0\x0B");
if ($nombreArchivo === '') {
    $nombreArchivo = 'comunicado_' . $idComunicado;
} elseif (preg_match('/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])$/i', $nombreArchivo) === 1) {
    $nombreArchivo = 'comunicado_' . $nombreArchivo;
}
$dompdf->stream($nombreArchivo . '_portal_dlgc.pdf', ['Attachment' => true]);
exit;
