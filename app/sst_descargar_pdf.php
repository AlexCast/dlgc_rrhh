<?php
declare(strict_types=1);

/**
 * Genera un PDF individual (formato FRCCL-SST, estilo corporativo) de una
 * queja / sugerencia / reclamo / denuncia del Buzón SST.
 *
 * Acceso: el empleado dueño de la solicitud o un usuario con acceso al
 * módulo 26 (Comité / Administración SST). Solo se muestran las secciones
 * que tienen contenido, según el tipo de petición.
 *
 * Uso: /app/sst_descargar_pdf.php?id_queja=<id>
 */

require_once __DIR__ . '/session_bootstrap.php';
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/helpers/InputSanitizer.php';
require_once __DIR__ . '/helpers/PdfBranding.php';
require_once __DIR__ . '/../vendor/autoload.php';

use Dompdf\Dompdf;
use Dompdf\Options;

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    die('Método no permitido.');
}

$idQueja = InputSanitizer::intValue($_GET['id_queja'] ?? null, 1);
if ($idQueja === null) {
    http_response_code(400);
    die('Identificador de queja no válido.');
}

$idUsuario = $_SESSION['id_usuario'] ?? null;

try {
    $sentencia = $conexion->prepare(
        "SELECT
            q.id_queja,
            q.id_usuario,
            q.nombre_completo,
            q.correo,
            q.dependencia,
            q.cargo,
            q.fec_diligenciamiento,
            q.firma_electronica,
            q.tipo_peticion,
            q.asunto,
            q.descripcion,
            q.hechos_sujeto,
            q.hechos_tiempo,
            q.hechos_modo,
            q.hechos_lugar,
            q.hechos_detalles,
            q.has_evidence,
            q.pruebas_descripcion,
            q.sugerencia_prevencion,
            q.sugerencia_correccion,
            q.estado,
            q.respuesta,
            q.fec_respuesta,
            q.ampliacion_solicitada,
            q.ampliacion_motivo,
            q.ampliacion_respuesta,
            q.fec_ampliacion,
            q.fec_ampliacion_respuesta,
            q.fec_insert
         FROM t_sst_buzon_quejas q
         WHERE q.id_queja = ?
           AND q.fec_delete IS NULL"
    );
    $sentencia->execute([$idQueja]);
    $queja = $sentencia->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('sst_descargar_pdf: error al leer la queja: ' . $e->getMessage());
    http_response_code(500);
    die('Ocurrió un error al generar el PDF.');
}

if ($queja === false) {
    http_response_code(404);
    die('Queja no encontrada.');
}

// Control de acceso: dueño o Comité (módulo 26).
$esDueno = ($queja['id_usuario'] ?? null) === $idUsuario;
$esComite = has_module_access(26);
if (!$esDueno && !$esComite) {
    http_response_code(403);
    die('No tienes permiso para descargar este documento.');
}

// Evidencias asociadas (solo nombres de archivo para el listado).
$evidencias = [];
try {
    $sentenciaEv = $conexion->prepare(
        'SELECT nombre_original, mime_type, tamano_bytes
           FROM t_sst_buzon_evidencias
          WHERE id_queja = ?
            AND fec_delete IS NULL
          ORDER BY id_evidencia ASC'
    );
    $sentenciaEv->execute([$idQueja]);
    $evidencias = $sentenciaEv->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('sst_descargar_pdf: error al leer evidencias: ' . $e->getMessage());
}

/**
 * Escapa y formatea un texto para el HTML del PDF.
 */
function pdf_esc(string $valor): string
{
    return htmlspecialchars($valor, ENT_QUOTES, 'UTF-8');
}

function pdf_br(?string $valor): string
{
    $valor = trim((string) $valor);
    if ($valor === '') {
        return '';
    }
    return nl2br(htmlspecialchars($valor, ENT_QUOTES, 'UTF-8'));
}

function pdf_fecha(?string $fecha): string
{
    if ($fecha === null || trim($fecha) === '' || strtotime($fecha) === false) {
        return '';
    }
    return date('d/m/Y H:i', strtotime($fecha));
}

function pdf_numero_fecha(?string $fecha): string
{
    if ($fecha === null || trim($fecha) === '' || strtotime($fecha) === false) {
        return '';
    }
    return date('d/m/Y', strtotime($fecha));
}

$tipo = (string) $queja['tipo_peticion'];
$estado = (string) $queja['estado'];
$tipoLegible = ucfirst(strtolower(str_replace('_', ' ', $tipo)));

// Textos explicativos del formato FRCCL-SST (contexto de cada pregunta).
$hintEncabezado = 'El presente formato debe ser diligenciado por el trabajador de manera individual. No se aceptan solicitudes anónimas. La información registrada es confidencial y se utiliza exclusivamente para el trámite ante el Comité de Convivencia Laboral.';
$hintHechos = 'Describa las circunstancias de los hechos: sujeto (quién o quiénes), tiempo (cuándo), modo (cómo), lugar (dónde) y detalles pertinentes que motivan la queja.';
$hintPruebas = 'Indique y relacione las pruebas que se aportan para sustentar la queja (documentos, testigos, grabaciones, correos, etc.).';
$hintPrevencion = 'Sugerencias orientadas a actividades de prevención del acoso laboral (capacitación, divulgación, sensibilización, etc.).';
$hintCorreccion = 'Sugerencias orientadas a actividades de corrección (manera de presentar quejas, procesos y/o procedimientos de atención, etc.).';
$hintDescripcion = 'Describa de forma clara y completa su solicitud, incluyendo los detalles que considere pertinentes.';

// --- Secciones condicionales (solo contenido con datos) ---

// Encabezado (tabla 2 columnas).
$celdasEncabezado = '';
$encabezado = [
    'Nombre'                  => pdf_esc((string) ($queja['nombre_completo'] ?? '')),
    'Documento'               => pdf_esc((string) ($queja['id_usuario'] ?? '')),
    'Dependencia'             => pdf_esc((string) ($queja['dependencia'] ?? '')),
    'Cargo'                   => pdf_esc((string) ($queja['cargo'] ?? '')),
    'Correo'                  => pdf_esc((string) ($queja['correo'] ?? '')),
    'Fecha de diligenciamiento' => pdf_fecha((string) ($queja['fec_diligenciamiento'] ?? '')),
    'Firma electrónica'       => ((bool) ($queja['firma_electronica'] ?? false)) ? 'Sí' : 'No',
];
foreach ($encabezado as $label => $valor) {
    if (trim((string) $valor) === '') {
        continue;
    }
    $celdasEncabezado .= '<tr><td class="lbl">' . pdf_esc($label) . '</td><td class="val">' . $valor . '</td></tr>';
}

// Contenido según tipo.
$contenidoHtml = '';
if ($tipo === 'QUEJA') {
    $filasHechos = '';
    $hechos = [
        'Sujeto'  => (string) ($queja['hechos_sujeto'] ?? ''),
        'Tiempo'  => (string) ($queja['hechos_tiempo'] ?? ''),
        'Modo'    => (string) ($queja['hechos_modo'] ?? ''),
        'Lugar'   => (string) ($queja['hechos_lugar'] ?? ''),
    ];
    foreach ($hechos as $label => $texto) {
        if (trim($texto) !== '') {
            $filasHechos .= '<tr><td class="lbl">' . pdf_esc($label) . '</td><td class="val">' . pdf_br($texto) . '</td></tr>';
        }
    }
    if (trim((string) ($queja['hechos_detalles'] ?? '')) !== '') {
        $filasHechos .= '<tr><td class="lbl">Detalles</td><td class="val">' . pdf_br((string) $queja['hechos_detalles']) . '</td></tr>';
    }

    $contenidoHtml .= '<h3>1. Relación de los hechos</h3>';
    $contenidoHtml .= '<p class="hint">' . pdf_esc($hintHechos) . '</p>';
    $contenidoHtml .= '<table class="facts">' . $filasHechos . '</table>';

    if ((bool) ($queja['has_evidence'] ?? false)) {
        $contenidoHtml .= '<h3>Pruebas aportadas</h3>';
        $contenidoHtml .= '<p class="hint">' . pdf_esc($hintPruebas) . '</p>';
        if (trim((string) ($queja['pruebas_descripcion'] ?? '')) !== '') {
            $contenidoHtml .= '<p class="lead">' . pdf_br((string) $queja['pruebas_descripcion']) . '</p>';
        }
        if (!empty($evidencias)) {
            $contenidoHtml .= '<ul class="files">';
            foreach ($evidencias as $ev) {
                $contenidoHtml .= '<li>' . pdf_esc((string) $ev['nombre_original']) . '</li>';
            }
            $contenidoHtml .= '</ul>';
        }
    }
} elseif ($tipo === 'SUGERENCIA') {
    $contenidoHtml .= '<h3>2. Sugerencias</h3>';
    if (trim((string) ($queja['sugerencia_prevencion'] ?? '')) !== '') {
        $contenidoHtml .= '<h4>2.1 Prevención</h4>';
        $contenidoHtml .= '<p class="hint">' . pdf_esc($hintPrevencion) . '</p>';
        $contenidoHtml .= '<p>' . pdf_br((string) $queja['sugerencia_prevencion']) . '</p>';
    }
    if (trim((string) ($queja['sugerencia_correccion'] ?? '')) !== '') {
        $contenidoHtml .= '<h4>2.2 Corrección</h4>';
        $contenidoHtml .= '<p class="hint">' . pdf_esc($hintCorreccion) . '</p>';
        $contenidoHtml .= '<p>' . pdf_br((string) $queja['sugerencia_correccion']) . '</p>';
    }
} else {
    if (trim((string) ($queja['descripcion'] ?? '')) !== '') {
        $contenidoHtml .= '<h3>Descripción</h3>';
        $contenidoHtml .= '<p class="hint">' . pdf_esc($hintDescripcion) . '</p>';
        $contenidoHtml .= '<p>' . pdf_br((string) $queja['descripcion']) . '</p>';
    }
}

// Gestión del Comité (solo lo que tenga datos).
$gestionHtml = '';
if ((bool) ($queja['ampliacion_solicitada'] ?? false)) {
    $gestionHtml .= '<h3>Ampliación de información</h3>';
    if (trim((string) ($queja['ampliacion_motivo'] ?? '')) !== '') {
        $gestionHtml .= '<p><strong>Solicitada el ' . pdf_esc(pdf_fecha((string) ($queja['fec_ampliacion'] ?? ''))) . ':</strong> ' . pdf_br((string) $queja['ampliacion_motivo']) . '</p>';
    }
    if (trim((string) ($queja['ampliacion_respuesta'] ?? '')) !== '') {
        $gestionHtml .= '<p><strong>Respuesta del empleado:</strong> ' . pdf_br((string) $queja['ampliacion_respuesta']) . '</p>';
    }
}
if (trim((string) ($queja['respuesta'] ?? '')) !== '') {
    $gestionHtml .= '<h3>Respuesta del encargado</h3>';
    $gestionHtml .= '<p>' . pdf_br((string) $queja['respuesta']) . '</p>';
}

$logo = pdf_logo_data_uri();
$logoHtml = ($logo !== null)
    ? '<div class="logo-wrap"><img src="' . $logo . '" alt="DLGC" class="logo"></div>'
    : '';

$html = '<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<style>
    * { box-sizing: border-box; }
    body {
        font-family: "DejaVu Sans", Arial, sans-serif;
        color: #0d130f;
        font-size: 11px;
        margin: 0;
        padding: 0;
    }
    .band {
        background: #3ba86a;
        color: #ffffff;
        padding: 20px 28px;
        border-radius: 0 0 18px 18px;
        overflow: hidden;
    }
    .band .logo-wrap {
        float: right;
        background: #ffffff;
        border-radius: 12px;
        padding: 8px 12px;
        margin-left: 14px;
    }
    .band .logo { height: 46px; display: block; }
    .band h1 { font-size: 17px; margin: 0 0 4px; }
    .band .sub { font-size: 11px; opacity: 0.95; margin: 0; }
    .band .code { font-size: 9px; opacity: 0.85; margin-top: 6px; letter-spacing: 0.5px; }
    .meta {
        margin: 14px 24px 0;
        padding: 10px 14px;
        background: #eefaf2;
        border: 1px solid #cdeed9;
        border-radius: 10px;
    }
    .meta .ticket { font-weight: 700; color: #2f8f57; }
    .content { padding: 18px 28px 10px; }
    h2 {
        font-size: 13px;
        color: #2f8f57;
        margin: 18px 0 8px;
        padding-bottom: 4px;
        border-bottom: 1px solid #e5e7eb;
    }
    h3 { font-size: 12px; color: #0d130f; margin: 16px 0 8px; }
    h4 { font-size: 11px; color: #2563eb; margin: 10px 0 4px; }
    p { line-height: 1.5; margin: 0 0 8px; }
    p.lead { color: #4b5563; }
    .note {
        background: #f0f7f3;
        border: 1px solid #d7ebdf;
        border-radius: 8px;
        padding: 8px 12px;
        color: #2f4f3d;
        font-size: 9px;
        margin: 0 0 10px;
        line-height: 1.5;
    }
    .hint {
        color: #6b7280;
        font-size: 9px;
        font-style: italic;
        margin: 0 0 8px;
        line-height: 1.5;
    }
    table { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
    table.grid td {
        border: 1px solid #e5e7eb;
        padding: 7px 10px;
        vertical-align: top;
    }
    table.grid td.lbl {
        width: 26%;
        background: #f5f8f6;
        font-weight: 700;
        color: #2f8f57;
        text-transform: uppercase;
        font-size: 8.5px;
        letter-spacing: 0.4px;
    }
    table.grid td.val { color: #0d130f; }
    table.facts td { border: 1px solid #e5e7eb; padding: 7px 10px; vertical-align: top; }
    table.facts td.lbl {
        width: 22%;
        background: #f5f8f6;
        font-weight: 700;
        color: #2f8f57;
        text-transform: uppercase;
        font-size: 8.5px;
        letter-spacing: 0.4px;
    }
    ul.files { margin: 4px 0 8px 18px; padding: 0; }
    ul.files li { margin-bottom: 3px; }
    .footer {
        margin: 10px 24px 0;
        padding: 10px 14px;
        border-top: 1px solid #e5e7eb;
        font-size: 8.5px;
        color: #6b7280;
    }
    .footer .firma { color: #2f8f57; font-weight: 700; }
</style>
</head>
<body>
    <div class="band">
        ' . $logoHtml . '
        <h1>Comité de Convivencia Laboral</h1>
        <p class="sub">Buzón de quejas y sugerencias — Formato FRCCL-SST</p>
        <p class="code">Código: FRCCL-SST &nbsp;·&nbsp; Versión 0 &nbsp;·&nbsp; ' . pdf_esc($tipoLegible) . '</p>
    </div>

    <div class="meta">
        <span class="ticket">Radicado #' . (int) $queja['id_queja'] . '</span>
        &nbsp;·&nbsp; ' . pdf_esc($estado) . '
        &nbsp;·&nbsp; Radicada el ' . pdf_esc(pdf_fecha((string) ($queja['fec_insert'] ?? ''))) . '
    </div>

    <div class="content">
        <p class="note">' . pdf_esc($hintEncabezado) . '</p>

        <h2>Datos del solicitante</h2>
        <table class="grid">' . $celdasEncabezado . '</table>

        <h2>' . pdf_esc($tipoLegible) . ' — ' . pdf_esc((string) $queja['asunto']) . '</h2>
        ' . $contenidoHtml . '

        ' . ($gestionHtml !== '' ? '<h2>Gestión del Comité</h2>' . $gestionHtml : '') . '
    </div>

    <div class="footer">
        Documento generado desde el portal <span class="firma">DLGC RRHH</span> — Distribuciones La Gran Cacharrería.
        Este documento es una constancia del registro en el Buzón SST.
    </div>
</body>
</html>';

try {
    $options = new Options();
    $options->set('isRemoteEnabled', false);
    $options->set('isHtml5ParserEnabled', true);
    $dompdf = new Dompdf($options);
    $dompdf->loadHtml($html, 'UTF-8');
    $dompdf->setPaper('A4', 'portrait');
    $dompdf->render();

    $nombreArchivo = sprintf('solicitud_sst_%d.pdf', $idQueja);
    $dompdf->stream($nombreArchivo, ['Attachment' => true]);
    exit;
} catch (Throwable $e) {
    error_log('sst_descargar_pdf: ' . $e->getMessage());
    http_response_code(500);
    die('No fue posible generar el PDF.');
}
