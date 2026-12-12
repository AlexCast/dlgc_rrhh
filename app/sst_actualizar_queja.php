<?php
declare(strict_types=1);

/**
 * Endpoint para actualizar una queja/sugerencia propia dentro de los 5 minutos
 * posteriores a su radicación. Solo edita campos de texto; los adjuntos son
 * inmutables tras el envío.
 */

require_once __DIR__ . '/session_bootstrap.php';
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/helpers/InputSanitizer.php';

header('Content-Type: application/json; charset=utf-8');

function responderJson(bool $success, string $message, int $httpCode = 200): void
{
    http_response_code($httpCode);
    echo json_encode(['success' => $success, 'message' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responderJson(false, 'Método no permitido.', 405);
}

if (!csrf_validate(false)) {
    responderJson(false, 'Token de seguridad inválido o ausente. Recarga la página e inténtalo de nuevo.', 403);
}

if (!has_module_access(25)) {
    responderJson(false, 'No tienes acceso al módulo SST.', 403);
}

$idUsuario = $_SESSION['id_usuario'] ?? null;
if (!is_string($idUsuario) || trim($idUsuario) === '') {
    responderJson(false, 'Sesión inválida.', 401);
}

$idQueja = filter_input(INPUT_POST, 'id_queja', FILTER_VALIDATE_INT);
if (!$idQueja || $idQueja <= 0) {
    responderJson(false, 'El ID de la queja no es válido.', 400);
}

$tiposPermitidos = ['QUEJA', 'SUGERENCIA', 'RECLAMO', 'DENUNCIA'];

$tipoPeticion = strtoupper(trim((string) ($_POST['tipo_peticion'] ?? '')));
if (!in_array($tipoPeticion, $tiposPermitidos, true)) {
    responderJson(false, 'El tipo de petición no es válido.', 400);
}

$limitesTexto = [
    'asunto' => 150,
    'descripcion' => 4000,
    'hechos_sujeto' => 2000,
    'hechos_tiempo' => 2000,
    'hechos_modo' => 2000,
    'hechos_lugar' => 2000,
    'hechos_detalles' => 2000,
    'pruebas_descripcion' => 3000,
    'sugerencia_prevencion' => 3000,
    'sugerencia_correccion' => 3000,
];
$camposTexto = [];
foreach ($limitesTexto as $campo => $maximo) {
    $valor = InputSanitizer::boundedPlainText($_POST[$campo] ?? '', $maximo);
    if ($valor === null) {
        responderJson(false, 'Uno o más campos de texto contienen caracteres no permitidos o superan su longitud máxima.', 400);
    }
    $camposTexto[$campo] = $valor;
}

$asunto = $camposTexto['asunto'];
if ($asunto === '' || mb_strlen($asunto) < 5) {
    responderJson(false, 'El asunto debe tener al menos 5 caracteres.', 400);
}

$firmaElectronica = ((((string) ($_POST['firma_electronica'] ?? '')) === '1') || filter_var($_POST['firma_electronica'] ?? null, FILTER_VALIDATE_BOOL));
if (in_array($tipoPeticion, ['QUEJA', 'SUGERENCIA'], true) && !$firmaElectronica) {
    responderJson(false, 'Debes confirmar la firma/autoría del formato antes de enviarlo.', 400);
}

$descripcion           = $camposTexto['descripcion'];
$hechosSujeto          = $camposTexto['hechos_sujeto'];
$hechosTiempo          = $camposTexto['hechos_tiempo'];
$hechosModo            = $camposTexto['hechos_modo'];
$hechosLugar           = $camposTexto['hechos_lugar'];
$hechosDetalles        = $camposTexto['hechos_detalles'];
$hasEvidence           = ((((string) ($_POST['has_evidence'] ?? '')) === '1') || filter_var($_POST['has_evidence'] ?? null, FILTER_VALIDATE_BOOL));
$pruebasDescripcion    = $camposTexto['pruebas_descripcion'];
$sugerenciaPrevencion  = $camposTexto['sugerencia_prevencion'];
$sugerenciaCorreccion  = $camposTexto['sugerencia_correccion'];

if ($tipoPeticion === 'QUEJA') {
    if ($hechosSujeto === '' || $hechosTiempo === '' || $hechosModo === '' || $hechosLugar === '') {
        responderJson(false, 'Queja: completa la relación de los hechos (sujeto, tiempo, modo y lugar).', 400);
    }
    if ($hasEvidence && $pruebasDescripcion === '') {
        responderJson(false, 'Queja: relaciona las pruebas aportadas.', 400);
    }
    if (!$hasEvidence) {
        $pruebasDescripcion = '';
    }
} elseif ($tipoPeticion === 'SUGERENCIA') {
    if ($sugerenciaPrevencion === '' && $sugerenciaCorreccion === '') {
        responderJson(false, 'Sugerencia: completa al menos 2.1 Prevención o 2.2 Corrección.', 400);
    }
    $hasEvidence = false;
    $pruebasDescripcion = '';
} else {
    if ($descripcion === '' || mb_strlen($descripcion) < 10) {
        responderJson(false, 'La descripción debe tener al menos 10 caracteres.', 400);
    }
    $hasEvidence = false;
    $pruebasDescripcion = '';
}

try {
    $sentencia = $conexion->prepare(
        'SELECT fun_update_sst_queja(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?);'
    );
    $sentencia->execute([
        $idQueja,
        $idUsuario,
        $tipoPeticion,
        $asunto,
        $descripcion !== '' ? $descripcion : null,
        $firmaElectronica ? 1 : 0,
        $hechosSujeto !== '' ? $hechosSujeto : null,
        $hechosTiempo !== '' ? $hechosTiempo : null,
        $hechosModo !== '' ? $hechosModo : null,
        $hechosLugar !== '' ? $hechosLugar : null,
        $hechosDetalles !== '' ? $hechosDetalles : null,
        $hasEvidence ? 1 : 0,
        $pruebasDescripcion !== '' ? $pruebasDescripcion : null,
        $sugerenciaPrevencion !== '' ? $sugerenciaPrevencion : null,
        $sugerenciaCorreccion !== '' ? $sugerenciaCorreccion : null,
    ]);

    $resultado = (string) $sentencia->fetchColumn();

    if (stripos($resultado, 'correctamente') === false) {
        responderJson(false, $resultado, 400);
    }

    responderJson(true, $resultado);
} catch (PDOException $e) {
    error_log('Error en sst_actualizar_queja: ' . $e->getMessage());
    responderJson(false, 'Ocurrió un error al actualizar la solicitud.', 500);
}