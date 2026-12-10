<?php

declare(strict_types=1);

/**
 * El Comité solicita ampliación de información sobre una queja/sugerencia.
 */

$moduleId = 26;
$requiredAction = 'actualizar';
require_once __DIR__ . '/../../app/src_guard.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_validate();
}

if (!isset($_POST['id_queja'], $_POST['ampliacion_motivo'])) {
    header('Location: listar_quejas.php?error=datos');
    exit();
}

$idQueja = (int) trim($_POST['id_queja']);
$ampliacionMotivo = trim((string) $_POST['ampliacion_motivo']);
$idEncargado = $_SESSION['id_usuario'] ?? null;

if ($idQueja <= 0 || $ampliacionMotivo === '' || !is_string($idEncargado) || trim($idEncargado) === '') {
    header('Location: listar_quejas.php?error=datos');
    exit();
}

require_once __DIR__ . '/../../app/conexion.php';
require_once __DIR__ . '/../../app/helpers/Mailer.php';

$sentencia = $conexion->prepare('SELECT fun_solicitar_ampliacion_sst_queja(?, ?, ?);');
$sentencia->execute([$idQueja, $idEncargado, $ampliacionMotivo]);
$resultado = (string) $sentencia->fetchColumn();

if (stripos($resultado, 'correctamente') !== false) {
    notificarAmpliacionSolicitada($conexion, $idQueja);
    header('Location: listar_quejas.php?success=' . urlencode('Ampliación solicitada correctamente.'));
    exit();
}

header('Location: listar_quejas.php?error=' . urlencode($resultado));
exit();

/**
 * Notifica por correo al empleado dueño de la queja que el Comité le
 * solicita ampliación de información. No debe tumbar la redirección.
 */
function notificarAmpliacionSolicitada(PDO $conexion, int $idQueja): void
{
    try {
        $sentencia = $conexion->prepare(
            "SELECT u.correo, u.primer_nombre, q.tipo_peticion, q.asunto, q.ampliacion_motivo
             FROM t_sst_buzon_quejas q
             INNER JOIN t_usuarios u ON u.id_usuario = q.id_usuario
             WHERE q.id_queja = ?
               AND q.fec_delete IS NULL"
        );
        $sentencia->execute([$idQueja]);
        $fila = $sentencia->fetch(PDO::FETCH_ASSOC);

        if ($fila === false || empty($fila['correo'])) {
            return;
        }

        $tipo   = ucfirst(strtolower((string) $fila['tipo_peticion']));
        $nombre = (string) $fila['primer_nombre'];
        $asunto = (string) $fila['asunto'];
        $motivo = trim((string) ($fila['ampliacion_motivo'] ?? ''));

        $mailer  = new Mailer();
        $subject = "Te solicitan ampliación de información en tu {$tipo} del Buzón SST";

        $nombreHtml  = htmlspecialchars($nombre, ENT_QUOTES, 'UTF-8');
        $tipoHtml    = htmlspecialchars($tipo, ENT_QUOTES, 'UTF-8');
        $asuntoHtml  = htmlspecialchars($asunto, ENT_QUOTES, 'UTF-8');
        $motivoHtml  = nl2br(htmlspecialchars($motivo, ENT_QUOTES, 'UTF-8'));

        $body = sprintf(
            '<!DOCTYPE html>
            <html lang="es">
            <head>
                <meta charset="UTF-8">
                <meta name="viewport" content="width=device-width, initial-scale=1.0">
                <title>Ampliación de información en el Buzón SST</title>
            </head>
            <body style="margin: 0; padding: 0; background-color: #ececec; font-family: Inter, system-ui, -apple-system, sans-serif; color: #0D130F;">
                <div style="width: 100%%; padding: 40px 16px;">
                    <div style="max-width: 480px; margin: 0 auto; background-color: #ffffff; border-radius: 24px; border: 2px solid #3ba86a; box-shadow: 0 12px 30px rgba(59, 168, 106, 0.12); overflow: hidden;">
                        <div style="background-color: #3ba86a; padding: 24px; text-align: center;">
                            <h1 style="color: #ffffff; margin: 0; font-size: 1.25rem; font-weight: 700;">Portal DLGC RRHH</h1>
                        </div>
                        <div style="padding: 32px;">
                            <p style="margin: 0 0 16px; line-height: 1.6; font-size: 0.95rem; color: #0D130F;">Hola <strong style="color: #0D130F;">%s</strong>,</p>
                            <p style="margin: 0 0 16px; line-height: 1.6; font-size: 0.95rem; color: #0D130F;">El <strong style="color: #0D130F;">Comité de Convivencia Laboral</strong> te solicita ampliar la información de tu solicitud en el Buzón SST.</p>

                            <div style="background-color: #f8faf9; border-radius: 12px; padding: 20px; margin: 24px 0; border: 1px solid #e5e7eb;">
                                <p style="margin: 0 0 12px; line-height: 1.5; font-size: 0.95rem; color: #0D130F;"><strong style="color: #0D130F;">Tipo de petición:</strong> %s</p>
                                <p style="margin: 0 0 12px; line-height: 1.5; font-size: 0.95rem; color: #0D130F;"><strong style="color: #0D130F;">Asunto:</strong> %s</p>
                                <p style="margin: 0 0 4px; line-height: 1.5; font-size: 0.95rem; color: #0D130F;"><strong style="color: #0D130F;">Información solicitada:</strong></p>
                                <p style="margin: 0; line-height: 1.6; font-size: 0.95rem; color: #0D130F;">%s</p>
                            </div>

                            <div style="text-align: center; margin: 24px 0;">
                                <a href="https://lagrancacharreria.tech" style="display: inline-block; background-color: #3ba86a; color: #ffffff !important; text-decoration: none; padding: 14px 28px; border-radius: 12px; font-weight: 600; font-size: 1rem;">Responder en el portal</a>
                            </div>

                            <p style="margin: 0; line-height: 1.6; font-size: 0.85rem; color: #6b7280;">Ingresa al portal DLGC RRHH, sección SST, para completar la información solicitada.</p>
                        </div>
                        <div style="text-align: center; padding: 16px 32px; font-size: 0.8rem; color: #6b7280; border-top: 1px solid #e5e7eb;">
                            &copy; Distribuciones La Gran Cacharrería. Todos los derechos reservados.
                        </div>
                    </div>
                </div>
            </body>
            </html>',
            $nombreHtml,
            $tipoHtml,
            $asuntoHtml,
            $motivoHtml
        );

        $altBody = "Portal DLGC RRHH\n\n"
                 . "Hola {$nombre},\n\n"
                 . "El Comité de Convivencia Laboral te solicita ampliar la información de tu {$tipo} en el Buzón SST.\n\n"
                 . "Asunto: {$asunto}\n"
                 . "Información solicitada:\n{$motivo}\n\n"
                 . "Ingresa al portal DLGC RRHH, sección SST, para responder.\n\n"
                 . "Distribuciones La Gran Cacharrería";

        $mailer->send($fila['correo'], $nombre, $subject, $body, $altBody);
    } catch (Throwable $e) {
        error_log('solicitar_ampliacion: no se pudo notificar al empleado: ' . $e->getMessage());
    }
}
