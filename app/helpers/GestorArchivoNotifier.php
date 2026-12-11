<?php
declare(strict_types=1);

require_once __DIR__ . '/Mailer.php';
require_once __DIR__ . '/PortalEmailTemplate.php';

final class GestorArchivoNotifier
{
    private const APP_URL_FALLBACK = 'https://lagrancacharreria.tech';

    public static function notificarPendiente(PDO $conexion, int $idDocumento, string $storageKey, string $idCargador): void
    {
        try {
            $sentencia = $conexion->prepare(
                "SELECT
                    d.titulo,
                    d.id_usuario,
                    t.nombre AS tipo_documento,
                    v.nombre_original,
                    COALESCE(
                        NULLIF(CONCAT_WS(' ', NULLIF(TRIM(prop.primer_nombre), ''), NULLIF(TRIM(prop.segundo_nombre), ''), NULLIF(TRIM(prop.primer_apellido), ''), NULLIF(TRIM(prop.segundo_apellido), '')), ''),
                        d.id_usuario
                    ) AS nombre_empleado,
                    COALESCE(
                        NULLIF(CONCAT_WS(' ', NULLIF(TRIM(cargador.primer_nombre), ''), NULLIF(TRIM(cargador.segundo_nombre), ''), NULLIF(TRIM(cargador.primer_apellido), ''), NULLIF(TRIM(cargador.segundo_apellido), '')), ''),
                        cargador.username,
                        ?
                    ) AS nombre_cargador
                 FROM t_documentos_versiones v
                 INNER JOIN t_documentos_rrhh d
                    ON d.id_documento = v.id_documento
                   AND d.fec_delete IS NULL
                 INNER JOIN t_tipos_documento_rrhh t
                    ON t.id_tipo_documento = d.id_tipo_documento
                 INNER JOIN t_usuarios prop
                    ON prop.id_usuario = d.id_usuario
                   AND prop.fec_delete IS NULL
                 LEFT JOIN t_usuarios cargador
                    ON cargador.id_usuario = ?
                   AND cargador.fec_delete IS NULL
                 WHERE v.id_documento = ?
                   AND v.storage_key = ?
                   AND v.estado_aprobacion = 'PENDIENTE'
                   AND v.fec_delete IS NULL
                 LIMIT 1"
            );
            $sentencia->execute([$idCargador, $idCargador, $idDocumento, $storageKey]);
            $documento = $sentencia->fetch(PDO::FETCH_ASSOC);
            $sentencia->closeCursor();

            if ($documento === false) {
                error_log('GestorArchivoNotifier: no se encontró el archivo pendiente para notificar.');
                return;
            }

            $aprobadores = self::obtenerAprobadores($conexion);
            if ($aprobadores === []) {
                error_log('GestorArchivoNotifier: no hay aprobadores del módulo 30 con correo verificado.');
                return;
            }

            $detalles = [
                'Cargado por' => (string) $documento['nombre_cargador'],
                'Empleado' => (string) $documento['nombre_empleado'],
                'Tipo de documento' => (string) $documento['tipo_documento'],
                'Título' => (string) $documento['titulo'],
                'Archivo' => (string) $documento['nombre_original'],
            ];
            $asunto = 'Documento pendiente de aprobación: ' . (string) $documento['titulo'];
            $introduccion = 'Se cargó un archivo nuevo y está pendiente de tu aprobación.';
            $gestorUrl = self::appUrl('/templates/gestor_archivos.php');
            $saludo = 'Equipo de Gestión Documental';
            $cuerpo = PortalEmailTemplate::renderHtml(
                'Notificación de documentos',
                $saludo,
                $introduccion,
                $detalles,
                $gestorUrl,
                'Revisar en el Gestor'
            );
            $textoPlano = PortalEmailTemplate::renderText($saludo, $introduccion, $detalles, $gestorUrl);
            $destinatarios = array_map(
                static function (array $aprobador): array {
                    return [
                        'email' => (string) $aprobador['correo'],
                        'name' => self::nombreCompleto($aprobador, (string) $aprobador['id_usuario']),
                    ];
                },
                $aprobadores
            );

            $enviados = (new Mailer())->sendBulk($destinatarios, $asunto, $cuerpo, $textoPlano);
            if ($enviados !== count($destinatarios)) {
                error_log('GestorArchivoNotifier: no se pudo enviar el aviso de pendiente a todos los aprobadores.');
            }
        } catch (Throwable $e) {
            error_log('GestorArchivoNotifier: error notificando archivo pendiente: ' . $e->getMessage());
        }
    }

    public static function notificarResolucion(
        PDO $conexion,
        int $idVersion,
        string $estado,
        string $idRevisor,
        string $motivo = ''
    ): void {
        if (!in_array($estado, ['APROBADO', 'RECHAZADO'], true)) {
            error_log('GestorArchivoNotifier: estado de resolución no válido.');
            return;
        }

        try {
            $sentencia = $conexion->prepare(
                "SELECT
                    v.numero_version,
                    v.nombre_original,
                    d.titulo,
                    t.nombre AS tipo_documento,
                    u.correo,
                    COALESCE(
                        NULLIF(CONCAT_WS(' ', NULLIF(TRIM(u.primer_nombre), ''), NULLIF(TRIM(u.segundo_nombre), ''), NULLIF(TRIM(u.primer_apellido), ''), NULLIF(TRIM(u.segundo_apellido), '')), ''),
                        u.username
                    ) AS nombre_empleado,
                    COALESCE(
                        NULLIF(CONCAT_WS(' ', NULLIF(TRIM(revisor.primer_nombre), ''), NULLIF(TRIM(revisor.segundo_nombre), ''), NULLIF(TRIM(revisor.primer_apellido), ''), NULLIF(TRIM(revisor.segundo_apellido), '')), ''),
                        revisor.username,
                        ?
                    ) AS nombre_revisor
                 FROM t_documentos_versiones v
                 INNER JOIN t_documentos_rrhh d
                    ON d.id_documento = v.id_documento
                   AND d.fec_delete IS NULL
                 LEFT JOIN t_tipos_documento_rrhh t
                    ON t.id_tipo_documento = d.id_tipo_documento
                 INNER JOIN t_usuarios u
                    ON u.id_usuario = d.id_usuario
                   AND u.fec_delete IS NULL
                   AND u.correo_verificado = 1
                 LEFT JOIN t_usuarios revisor
                    ON revisor.id_usuario = ?
                   AND revisor.fec_delete IS NULL
                 WHERE v.id_version = ?
                 LIMIT 1"
            );
            $sentencia->execute([$idRevisor, $idRevisor, $idVersion]);
            $documento = $sentencia->fetch(PDO::FETCH_ASSOC);
            $sentencia->closeCursor();

            if ($documento === false || trim((string) ($documento['correo'] ?? '')) === '') {
                error_log('GestorArchivoNotifier: no se encontró el destinatario de la resolución.');
                return;
            }

            $estadoTexto = $estado === 'APROBADO' ? 'aprobado' : 'rechazado';
            $detalles = [
                'Tipo de documento' => (string) ($documento['tipo_documento'] ?? 'Documento'),
                'Título' => (string) $documento['titulo'],
                'Archivo' => (string) $documento['nombre_original'],
                'Revisado por' => (string) $documento['nombre_revisor'],
            ];
            if ($estado === 'APROBADO' && $documento['numero_version'] !== null) {
                $detalles['Versión'] = (string) $documento['numero_version'];
            }
            if ($estado === 'RECHAZADO' && trim($motivo) !== '') {
                $detalles['Motivo'] = $motivo;
            }

            $asunto = 'Tu documento fue ' . $estadoTexto . ': ' . (string) $documento['titulo'];
            $introduccion = 'Tu archivo fue ' . $estadoTexto . ' por ' . (string) $documento['nombre_revisor'] . '.';
            $cuerpo = PortalEmailTemplate::renderHtml(
                'Notificación de documentos',
                (string) $documento['nombre_empleado'],
                $introduccion,
                $detalles,
                self::appUrl('/templates/documentacion.php'),
                'Ir a Documentación'
            );
            $textoPlano = PortalEmailTemplate::renderText(
                (string) $documento['nombre_empleado'],
                $introduccion,
                $detalles,
                self::appUrl('/templates/documentacion.php')
            );

            if (!(new Mailer())->send(
                (string) $documento['correo'],
                (string) $documento['nombre_empleado'],
                $asunto,
                $cuerpo,
                $textoPlano
            )) {
                error_log('GestorArchivoNotifier: no se pudo enviar el aviso de resolución al empleado.');
            }
        } catch (Throwable $e) {
            error_log('GestorArchivoNotifier: error notificando resolución: ' . $e->getMessage());
        }
    }

    private static function obtenerAprobadores(PDO $conexion): array
    {
        $sentencia = $conexion->prepare(
            "SELECT DISTINCT
                u.id_usuario,
                u.correo,
                u.username,
                u.primer_nombre,
                u.segundo_nombre,
                u.primer_apellido,
                u.segundo_apellido
             FROM t_usuarios u
             WHERE u.fec_delete IS NULL
               AND u.correo_verificado = 1
               AND COALESCE(TRIM(u.correo), '') <> ''
               AND (
                    EXISTS (
                        SELECT 1
                        FROM t_roles_operaciones ro
                        INNER JOIN t_operaciones o
                            ON o.id_operacion = ro.id_operacion
                           AND o.fec_delete IS NULL
                        INNER JOIN t_modulos m
                            ON m.id_modulo = o.id_modulo
                           AND m.fec_delete IS NULL
                        WHERE ro.id_rol = u.id_rol
                          AND ro.fec_delete IS NULL
                          AND m.id_modulo = 30
                          AND (
                                UPPER(o.nombre_operacion) IN ('ACTUALIZAR', 'EDITAR', 'MODIFICAR')
                                OR UPPER(o.nombre_operacion) LIKE 'ACTUALIZAR%'
                                OR UPPER(o.nombre_operacion) LIKE 'EDITAR%'
                                OR UPPER(o.nombre_operacion) LIKE 'MODIFICAR%'
                          )
                    )
                    OR EXISTS (
                        SELECT 1
                        FROM t_usuarios_operaciones uo
                        INNER JOIN t_operaciones o
                            ON o.id_operacion = uo.id_operacion
                           AND o.fec_delete IS NULL
                        INNER JOIN t_modulos m
                            ON m.id_modulo = o.id_modulo
                           AND m.fec_delete IS NULL
                        WHERE uo.id_usuario = u.id_usuario
                          AND uo.fec_delete IS NULL
                          AND m.id_modulo = 30
                          AND (
                                UPPER(o.nombre_operacion) IN ('ACTUALIZAR', 'EDITAR', 'MODIFICAR')
                                OR UPPER(o.nombre_operacion) LIKE 'ACTUALIZAR%'
                                OR UPPER(o.nombre_operacion) LIKE 'EDITAR%'
                                OR UPPER(o.nombre_operacion) LIKE 'MODIFICAR%'
                          )
                    )
               )"
        );
        $sentencia->execute();
        $aprobadores = $sentencia->fetchAll(PDO::FETCH_ASSOC);
        $sentencia->closeCursor();
        return $aprobadores;
    }

    private static function nombreCompleto(array $usuario, string $fallback): string
    {
        $nombre = trim(implode(' ', array_filter([
            (string) ($usuario['primer_nombre'] ?? ''),
            (string) ($usuario['segundo_nombre'] ?? ''),
            (string) ($usuario['primer_apellido'] ?? ''),
            (string) ($usuario['segundo_apellido'] ?? ''),
        ], static function (string $parte): bool {
            return trim($parte) !== '';
        })));

        return $nombre !== '' ? $nombre : (string) ($usuario['username'] ?? $fallback);
    }

    private static function appUrl(string $path): string
    {
        $baseUrl = getenv('APP_URL');
        if ($baseUrl === false || trim($baseUrl) === '') {
            $baseUrl = self::APP_URL_FALLBACK;
        }

        return rtrim(trim($baseUrl), '/') . $path;
    }
}
