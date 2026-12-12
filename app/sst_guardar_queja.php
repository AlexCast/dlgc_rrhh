<?php
declare(strict_types=1);

/**
 * Endpoint para radicar una queja/sugerencia del Buzón SST (formato FRCCL-SST).
 * Recibe POST multipart (adjuntos de prueba), valida CSRF + módulo 25, congela la
 * instantánea del empleado (nombre, correo, dependencia y cargo), sube las evidencias
 * a Cloudflare R2 y persiste todo de forma transaccional con limpieza compensatoria
 * para no dejar registros ni objetos huérfanos.
 */

require_once __DIR__ . '/session_bootstrap.php';
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/helpers/InputSanitizer.php';
require_once __DIR__ . '/helpers/Mailer.php';
require_once __DIR__ . '/helpers/FileStorage/EvidenceValidator.php';
require_once __DIR__ . '/helpers/FileStorage/StorageFactory.php';
require_once __DIR__ . '/helpers/FileCompressor.php';

header('Content-Type: application/json; charset=utf-8');

function responderJson(bool $success, string $message, int $httpCode = 200, array $extra = []): void
{
    http_response_code($httpCode);
    echo json_encode(array_merge(['success' => $success, 'message' => $message], $extra), JSON_UNESCAPED_UNICODE);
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

// --- Recepción y normalización de campos ---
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

$firmaElectronica = ((($_POST['firma_electronica'] ?? '') === '1') || filter_var($_POST['firma_electronica'] ?? null, FILTER_VALIDATE_BOOL));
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

// --- Instantánea del empleado autenticado (contrato vigente) ---
try {
    $sentenciaEmpleado = $conexion->prepare(
        "SELECT
            CONCAT_WS(' ', u.primer_nombre, NULLIF(u.segundo_nombre, ''), u.primer_apellido, NULLIF(u.segundo_apellido, '')) AS nombre_completo,
            u.correo,
            a.nombre_area AS dependencia,
            c.puesto AS cargo
         FROM t_usuarios u
         LEFT JOIN t_contratos_empleados c
                ON c.id_usuario = u.id_usuario
               AND c.fecha_fin_puesto IS NULL
               AND c.fec_delete IS NULL
         LEFT JOIN t_areas a
                ON a.id_area = c.id_area
         WHERE u.id_usuario = ?
           AND u.fec_delete IS NULL"
    );
    $sentenciaEmpleado->execute([$idUsuario]);
    $empleado = $sentenciaEmpleado->fetch(PDO::FETCH_ASSOC);

    if ($empleado === false || empty($empleado['nombre_completo']) || empty($empleado['correo'])) {
        responderJson(false, 'No se pudo cargar tu información de empleado. Contacta a RRHH.', 404);
    }
    if (empty($empleado['dependencia']) || empty($empleado['cargo'])) {
        responderJson(false, 'No tienes un contrato vigente con dependencia y cargo asignados. Contacta a RRHH.', 400);
    }
} catch (PDOException $e) {
    error_log('sst_guardar_queja: error cargando empleado: ' . $e->getMessage());
    responderJson(false, 'Error del servidor al cargar tu información.', 500);
}

// --- Evidencias (solo Queja) ---
$archivosEvidencia = $_FILES['evidencias'] ?? null;
$cantidadArchivos = is_array($archivosEvidencia['name'] ?? null) ? count($archivosEvidencia['name']) : 0;

if ($tipoPeticion !== 'QUEJA') {
    $cantidadArchivos = 0;
}

if (!$hasEvidence && $cantidadArchivos > 0) {
    responderJson(false, 'Adjuntaste archivos pero no marcaste la casilla de pruebas. Revisa e inténtalo de nuevo.', 400);
}

$archivosSubidos = [];
$proveedorStorage = 'NULL';

$conexion->beginTransaction();

try {
    if ($cantidadArchivos > 0) {
        $storage = StorageFactory::create();
        $proveedorStorage = $storage->getProviderName();

        for ($i = 0; $i < $cantidadArchivos; $i++) {
            $archivo = [
                'name'     => $archivosEvidencia['name'][$i],
                'type'     => $archivosEvidencia['type'][$i],
                'tmp_name' => $archivosEvidencia['tmp_name'][$i],
                'error'    => $archivosEvidencia['error'][$i],
                'size'     => $archivosEvidencia['size'][$i],
            ];

            if (($archivo['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                continue;
            }

            $erroresArchivo = EvidenceValidator::validate($archivo);
            if (!empty($erroresArchivo)) {
                throw new RuntimeException(implode(' ', $erroresArchivo));
            }

            $mimeType = EvidenceValidator::detectMimeType($archivo['tmp_name']);

            $tmpComprimido = tempnam(sys_get_temp_dir(), 'sst_evid_');
            if ($tmpComprimido === false) {
                throw new RuntimeException('No se pudo preparar el archivo para su subida.');
            }

            try {
                $comp = FileCompressor::compress($archivo['tmp_name'], $tmpComprimido, $mimeType);
                $extension = $comp['extension'] !== ''
                    ? $comp['extension']
                    : pathinfo((string) $archivo['name'], PATHINFO_EXTENSION);
                $storageKey = 'sst/convivencia/' . date('Y/m') . '/' . $idUsuario . '_' . bin2hex(random_bytes(16)) . '.' . strtolower((string) $extension);
                $resultado = $storage->upload($tmpComprimido, $storageKey, $comp['mime']);
                $tamanoFinal = (int) filesize($tmpComprimido);
            } catch (Throwable $e) {
                @unlink($tmpComprimido);
                throw new RuntimeException('No se pudo procesar el archivo adjunto.', 0, $e);
            }
            @unlink($tmpComprimido);

            $archivosSubidos[] = [
                'storage_key'     => $resultado['storage_key'],
                'url_publica'     => $resultado['url_publica'] ?? null,
                'nombre_original' => (string) $archivo['name'],
                'mime_type'       => $comp['mime'],
                'tamano_bytes'    => $tamanoFinal,
            ];
        }
    }

    // --- Creación de la queja (la función devuelve mensaje; el id se lee con lastInsertId) ---
    $sentenciaCrear = $conexion->prepare(
        'SELECT fun_insert_sst_queja(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?);'
    );
    $sentenciaCrear->execute([
        $idUsuario,
        $tipoPeticion,
        $asunto,
        $descripcion !== '' ? $descripcion : null,
        $empleado['nombre_completo'],
        $empleado['correo'],
        $empleado['dependencia'],
        $empleado['cargo'],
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

    $resultado = (string) $sentenciaCrear->fetchColumn();
    $resultado = trim($resultado);

    // La función devuelve el id_queja (numérico) en caso de éxito, o un
    // mensaje de error legible en caso contrario.
    if ($resultado === '' || !ctype_digit($resultado) || (int) $resultado <= 0) {
        throw new RuntimeException($resultado !== '' ? $resultado : 'No se pudo obtener el ID de la solicitud creada.');
    }

    $idQueja = (int) $resultado;

    // --- Metadatos de evidencias ya subidas ---
    if (!empty($archivosSubidos)) {
        $sentenciaEvidencia = $conexion->prepare('SELECT fun_insert_sst_buzon_evidencia(?, ?, ?, ?, ?, ?, ?);');
        foreach ($archivosSubidos as $evidencia) {
            $sentenciaEvidencia->execute([
                $idQueja,
                $proveedorStorage,
                $evidencia['storage_key'],
                $evidencia['url_publica'],
                $evidencia['nombre_original'],
                $evidencia['mime_type'],
                $evidencia['tamano_bytes'],
            ]);
            $resEvidencia = (string) $sentenciaEvidencia->fetchColumn();
            if (stripos($resEvidencia, 'correctamente') === false) {
                throw new RuntimeException($resEvidencia);
            }
        }
    }

    $conexion->commit();
} catch (Throwable $e) {
    if ($conexion->inTransaction()) {
        $conexion->rollBack();
    }
    // Limpieza compensatoria: eliminar de R2 los objetos ya subidos en este intento.
    if (!empty($archivosSubidos)) {
        try {
            $storageCleanup = StorageFactory::create();
            foreach ($archivosSubidos as $evidencia) {
                $storageCleanup->delete($evidencia['storage_key']);
            }
        } catch (Throwable $cleanupError) {
            error_log('sst_guardar_queja: limpieza R2 falló: ' . $cleanupError->getMessage());
        }
    }
    error_log('sst_guardar_queja: ' . $e->getMessage());
    $mensaje = ($e instanceof RuntimeException)
        ? $e->getMessage()
        : 'No se pudo completar la solicitud. Inténtalo de nuevo.';
    responderJson(false, $mensaje, 400);
}

// --- Notificación a encargados SST (módulo 26). No debe tumbar la respuesta. ---
try {
    $resumen = resumenPeticion(
        $tipoPeticion,
        $descripcion,
        $hechosSujeto,
        $hechosTiempo,
        $hechosModo,
        $hechosLugar,
        $hechosDetalles,
        $sugerenciaPrevencion,
        $sugerenciaCorreccion,
        $pruebasDescripcion
    );
    notificarEncargadosSst($conexion, $idUsuario, $tipoPeticion, $asunto, $resumen);
} catch (Throwable $e) {
    error_log('sst_guardar_queja: error notificando: ' . $e->getMessage());
}

responderJson(true, 'Queja / sugerencia enviada correctamente.', 200, ['id_queja' => $idQueja]);

/**
 * Construye un resumen en texto plano de la petición para el correo.
 */
function resumenPeticion(
    string $tipo,
    string $descripcion,
    string $sujeto,
    string $tiempo,
    string $modo,
    string $lugar,
    string $detalles,
    string $prevencion,
    string $correccion,
    string $pruebas
): string {
    if ($tipo === 'QUEJA') {
        $partes = [];
        if ($sujeto !== '')   { $partes[] = 'Sujeto: ' . $sujeto; }
        if ($tiempo !== '')   { $partes[] = 'Tiempo: ' . $tiempo; }
        if ($modo !== '')     { $partes[] = 'Modo: ' . $modo; }
        if ($lugar !== '')    { $partes[] = 'Lugar: ' . $lugar; }
        if ($detalles !== '') { $partes[] = 'Detalles: ' . $detalles; }
        if ($pruebas !== '')  { $partes[] = 'Pruebas: ' . $pruebas; }
        return implode("\n", $partes);
    }

    if ($tipo === 'SUGERENCIA') {
        $partes = [];
        if ($prevencion !== '') { $partes[] = '2.1 Prevención: ' . $prevencion; }
        if ($correccion !== '') { $partes[] = '2.2 Corrección: ' . $correccion; }
        return implode("\n", $partes);
    }

    return $descripcion;
}

/**
 * Notifica por correo a todos los encargados del módulo 26 (Administración SST).
 */
function notificarEncargadosSst(PDO $conexion, string $idUsuario, string $tipoPeticion, string $asunto, string $resumen): void
{
    try {
        $sentenciaUsuario = $conexion->prepare(
            "SELECT primer_nombre, segundo_nombre, primer_apellido, segundo_apellido
             FROM t_usuarios
             WHERE id_usuario = ?
               AND fec_delete IS NULL"
        );
        $sentenciaUsuario->execute([$idUsuario]);
        $usuario = $sentenciaUsuario->fetch(PDO::FETCH_OBJ);

        $nombreUsuario = $usuario
            ? trim(($usuario->primer_nombre ?? '') . ' ' . ($usuario->segundo_nombre ?? '') . ' ' . ($usuario->primer_apellido ?? '') . ' ' . ($usuario->segundo_apellido ?? ''))
            : $idUsuario;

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
            error_log('sst_guardar_queja: No hay encargados SST configurados para notificar.');
            return;
        }

        $mailer = new Mailer();
        $subject = 'Nueva ' . ucfirst(strtolower($tipoPeticion)) . ' en el Buzón SST';

        $tipoPeticionHtml = htmlspecialchars(ucfirst(strtolower($tipoPeticion)));
        $nombreUsuarioHtml = htmlspecialchars($nombreUsuario);
        $idUsuarioHtml = htmlspecialchars($idUsuario);
        $asuntoHtml = htmlspecialchars($asunto);
        $resumenHtml = nl2br(htmlspecialchars($resumen));

        $body = sprintf(
            '<!DOCTYPE html>
            <html lang="es">
            <head>
                <meta charset="UTF-8">
                <meta name="viewport" content="width=device-width, initial-scale=1.0">
                <title>Nueva solicitud en el Buzón SST</title>
            </head>
            <body style="margin: 0; padding: 0; background-color: #ececec; font-family: Inter, system-ui, -apple-system, sans-serif; color: #0D130F;">
                <div style="width: 100%%; padding: 40px 16px;">
                    <div style="max-width: 480px; margin: 0 auto; background-color: #ffffff; border-radius: 24px; border: 2px solid #3ba86a; box-shadow: 0 12px 30px rgba(59, 168, 106, 0.12); overflow: hidden;">
                        <div style="background-color: #3ba86a; padding: 24px; text-align: center;">
                            <h1 style="color: #ffffff; margin: 0; font-size: 1.25rem; font-weight: 700;">Portal DLGC RRHH</h1>
                        </div>
                        <div style="padding: 32px;">
                            <p style="margin: 0 0 16px; line-height: 1.6; font-size: 0.95rem; color: #0D130F;">Hola <strong style="color: #0D130F;">Equipo de SST</strong>,</p>
                            <p style="margin: 0 0 16px; line-height: 1.6; font-size: 0.95rem; color: #0D130F;">Se ha recibido una nueva solicitud en el <strong style="color: #0D130F;">Buzón SST</strong>:</p>

                            <div style="background-color: #f8faf9; border-radius: 12px; padding: 20px; margin: 24px 0; border: 1px solid #e5e7eb;">
                                <p style="margin: 0 0 12px; line-height: 1.5; font-size: 0.95rem; color: #0D130F;"><strong style="color: #0D130F;">Tipo de petición:</strong> %s</p>
                                <p style="margin: 0 0 12px; line-height: 1.5; font-size: 0.95rem; color: #0D130F;"><strong style="color: #0D130F;">Enviada por:</strong> %s (%s)</p>
                                <p style="margin: 0 0 12px; line-height: 1.5; font-size: 0.95rem; color: #0D130F;"><strong style="color: #0D130F;">Asunto:</strong> %s</p>
                                <p style="margin: 0 0 4px; line-height: 1.5; font-size: 0.95rem; color: #0D130F;"><strong style="color: #0D130F;">Detalle:</strong></p>
                                <p style="margin: 0; line-height: 1.6; font-size: 0.95rem; color: #0D130F;">%s</p>
                            </div>

                            <div style="text-align: center; margin: 24px 0;">
                                <a href="https://lagrancacharreria.tech" style="display: inline-block; background-color: #3ba86a; color: #ffffff !important; text-decoration: none; padding: 14px 28px; border-radius: 12px; font-weight: 600; font-size: 1rem;">Ir al módulo SST</a>
                            </div>

                            <p style="margin: 0; line-height: 1.6; font-size: 0.85rem; color: #6b7280;">Ingresa al módulo de Administración SST para gestionar la solicitud.</p>
                        </div>
                        <div style="text-align: center; padding: 16px 32px; font-size: 0.8rem; color: #6b7280; border-top: 1px solid #e5e7eb;">
                            &copy; Distribuciones La Gran Cacharrería. Todos los derechos reservados.
                        </div>
                    </div>
                </div>
            </body>
            </html>',
            $tipoPeticionHtml,
            $nombreUsuarioHtml,
            $idUsuarioHtml,
            $asuntoHtml,
            $resumenHtml
        );

        $altBody = "Portal DLGC RRHH\n\n"
                 . "Hola Equipo de SST,\n\n"
                 . "Se ha recibido una nueva solicitud en el Buzón SST.\n\n"
                 . "Tipo de petición: " . ucfirst(strtolower($tipoPeticion)) . "\n"
                 . "Enviada por: {$nombreUsuario} ({$idUsuario})\n"
                 . "Asunto: {$asunto}\n"
                 . "Detalle:\n{$resumen}\n\n"
                 . "Ingresa al módulo de Administración SST para gestionar la solicitud.\n\n"
                 . "Distribuciones La Gran Cacharrería";

        foreach ($encargados as $encargado) {
            $ok = $mailer->send($encargado->correo, $encargado->id_usuario, $subject, $body, $altBody);
            if (!$ok) {
                error_log('sst_guardar_queja: No se pudo notificar a ' . $encargado->correo);
            }
        }
    } catch (Throwable $e) {
        error_log('sst_guardar_queja error notificando: ' . $e->getMessage());
    }
}