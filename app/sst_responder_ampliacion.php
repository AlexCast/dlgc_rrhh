<?php
declare(strict_types=1);

/**
 * Endpoint para que el empleado responda una ampliación de información solicitada
 * por el Comité de Convivencia sobre una queja/sugerencia propia.
 */

require_once __DIR__ . '/session_bootstrap.php';
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/helpers/InputSanitizer.php';
require_once __DIR__ . '/helpers/Mailer.php';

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

$ampliacionRespuesta = InputSanitizer::boundedPlainText($_POST['ampliacion_respuesta'] ?? '', 4000);
if ($ampliacionRespuesta === null) {
    responderJson(false, 'La respuesta contiene caracteres no permitidos o supera los 4000 caracteres.', 400);
}
if ($ampliacionRespuesta === '') {
    responderJson(false, 'La respuesta a la ampliación es obligatoria.', 400);
}

try {
    $sentencia = $conexion->prepare('SELECT fun_responder_ampliacion_sst_queja(?, ?, ?);');
    $sentencia->execute([$idQueja, $idUsuario, $ampliacionRespuesta]);

    $resultado = (string) $sentencia->fetchColumn();

    if (stripos($resultado, 'correctamente') === false) {
        responderJson(false, $resultado, 400);
    }

    notificarRespuestaAmpliacion($conexion, $idQueja);

    responderJson(true, $resultado);
} catch (PDOException $e) {
    error_log('Error en sst_responder_ampliacion: ' . $e->getMessage());
    responderJson(false, 'Ocurrió un error al responder la ampliación.', 500);
}

/**
 * Notifica por correo a los encargados del módulo 26 que el empleado
 * respondió la ampliación de información. No debe tumbar la respuesta.
 */
function notificarRespuestaAmpliacion(PDO $conexion, int $idQueja): void
{
    try {
        $sentencia = $conexion->prepare(
            "SELECT CONCAT_WS(' ', u.primer_nombre, NULLIF(u.segundo_nombre, ''), u.primer_apellido, NULLIF(u.segundo_apellido, '')) AS nombre_usuario,
                    q.tipo_peticion, q.asunto, q.ampliacion_respuesta
             FROM t_sst_buzon_quejas q
             INNER JOIN t_usuarios u ON u.id_usuario = q.id_usuario
             WHERE q.id_queja = ?
               AND q.fec_delete IS NULL"
        );
        $sentencia->execute([$idQueja]);
        $fila = $sentencia->fetch(PDO::FETCH_ASSOC);

        if ($fila === false) {
            return;
        }

        $sentenciaEncargados = $conexion->prepare(
            "SELECT DISTINCT u.id_usuario, u.correo
             FROM t_usuarios u
             INNER JOIN t_roles_operaciones ro ON ro.id_rol = u.id_rol AND ro.fec_delete IS NULL
             INNER JOIN t_operaciones o ON o.id_operacion = ro.id_operacion AND o.fec_delete IS NULL
             WHERE o.id_modulo = 26
               AND u.fec_delete IS NULL
             UNION
             SELECT DISTINCT u.id_usuario, u.correo
             FROM t_usuarios u
             INNER JOIN t_usuarios_operaciones uo ON uo.id_usuario = u.id_usuario AND uo.fec_delete IS NULL
             INNER JOIN t_operaciones o ON o.id_operacion = uo.id_operacion AND o.fec_delete IS NULL
             WHERE o.id_modulo = 26
               AND u.fec_delete IS NULL"
        );
        $sentenciaEncargados->execute();
        $encargados = $sentenciaEncargados->fetchAll(PDO::FETCH_OBJ);

        if (empty($encargados)) {
            return;
        }

        $tipo       = ucfirst(strtolower((string) $fila['tipo_peticion']));
        $nombre     = (string) ($fila['nombre_usuario'] ?? 'El empleado');
        $asunto     = (string) $fila['asunto'];
        $respuesta  = trim((string) ($fila['ampliacion_respuesta'] ?? ''));

        $mailer  = new Mailer();
        $subject = "El empleado respondió la ampliación en el Buzón SST (#{$idQueja})";

        $nombreHtml    = htmlspecialchars($nombre, ENT_QUOTES, 'UTF-8');
        $tipoHtml      = htmlspecialchars($tipo, ENT_QUOTES, 'UTF-8');
        $asuntoHtml    = htmlspecialchars($asunto, ENT_QUOTES, 'UTF-8');
        $respuestaHtml = nl2br(htmlspecialchars($respuesta, ENT_QUOTES, 'UTF-8'));

        $body = sprintf(
            '<!DOCTYPE html>
            <html lang="es">
            <head>
                <meta charset="UTF-8">
                <meta name="viewport" content="width=device-width, initial-scale=1.0">
                <title>Respuesta de ampliación en el Buzón SST</title>
            </head>
            <body style="margin: 0; padding: 0; background-color: #ececec; font-family: Inter, system-ui, -apple-system, sans-serif; color: #0D130F;">
                <div style="width: 100%%; padding: 40px 16px;">
                    <div style="max-width: 480px; margin: 0 auto; background-color: #ffffff; border-radius: 24px; border: 2px solid #3ba86a; box-shadow: 0 12px 30px rgba(59, 168, 106, 0.12); overflow: hidden;">
                        <div style="background-color: #3ba86a; padding: 24px; text-align: center;">
                            <h1 style="color: #ffffff; margin: 0; font-size: 1.25rem; font-weight: 700;">Portal DLGC RRHH</h1>
                        </div>
                        <div style="padding: 32px;">
                            <p style="margin: 0 0 16px; line-height: 1.6; font-size: 0.95rem; color: #0D130F;"><strong style="color: #0D130F;">%s</strong> respondió la ampliación de información solicitada.</p>

                            <div style="background-color: #f8faf9; border-radius: 12px; padding: 20px; margin: 24px 0; border: 1px solid #e5e7eb;">
                                <p style="margin: 0 0 12px; line-height: 1.5; font-size: 0.95rem; color: #0D130F;"><strong style="color: #0D130F;">Solicitud:</strong> #%d</p>
                                <p style="margin: 0 0 12px; line-height: 1.5; font-size: 0.95rem; color: #0D130F;"><strong style="color: #0D130F;">Tipo de petición:</strong> %s</p>
                                <p style="margin: 0 0 12px; line-height: 1.5; font-size: 0.95rem; color: #0D130F;"><strong style="color: #0D130F;">Asunto:</strong> %s</p>
                                <p style="margin: 0 0 4px; line-height: 1.5; font-size: 0.95rem; color: #0D130F;"><strong style="color: #0D130F;">Respuesta del empleado:</strong></p>
                                <p style="margin: 0; line-height: 1.6; font-size: 0.95rem; color: #0D130F;">%s</p>
                            </div>

                            <div style="text-align: center; margin: 24px 0;">
                                <a href="https://lagrancacharreria.tech" style="display: inline-block; background-color: #3ba86a; color: #ffffff !important; text-decoration: none; padding: 14px 28px; border-radius: 12px; font-weight: 600; font-size: 1rem;">Ir al módulo SST</a>
                            </div>

                            <p style="margin: 0; line-height: 1.6; font-size: 0.85rem; color: #6b7280;">Ingresa al módulo de Administración SST para continuar con la gestión.</p>
                        </div>
                        <div style="text-align: center; padding: 16px 32px; font-size: 0.8rem; color: #6b7280; border-top: 1px solid #e5e7eb;">
                            &copy; Distribuciones La Gran Cacharrería. Todos los derechos reservados.
                        </div>
                    </div>
                </div>
            </body>
            </html>',
            $nombreHtml,
            $idQueja,
            $tipoHtml,
            $asuntoHtml,
            $respuestaHtml
        );

        $altBody = "Portal DLGC RRHH\n\n"
                 . "{$nombre} respondió la ampliación de información de la solicitud #{$idQueja}.\n\n"
                 . "Tipo de petición: {$tipo}\n"
                 . "Asunto: {$asunto}\n"
                 . "Respuesta del empleado:\n{$respuesta}\n\n"
                 . "Ingresa al módulo de Administración SST para continuar con la gestión.\n\n"
                 . "Distribuciones La Gran Cacharrería";

        foreach ($encargados as $encargado) {
            $mailer->send($encargado->correo, $encargado->id_usuario, $subject, $body, $altBody);
        }
    } catch (Throwable $e) {
        error_log('sst_responder_ampliacion: no se pudo notificar a los encargados: ' . $e->getMessage());
    }
}
