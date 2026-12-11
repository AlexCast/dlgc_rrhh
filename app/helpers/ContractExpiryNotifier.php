<?php

declare(strict_types=1);

require_once __DIR__ . '/Mailer.php';
require_once __DIR__ . '/PortalEmailTemplate.php';

final class ContractExpiryNotifier
{
    private const TIMEZONE = 'America/Bogota';
    private const MODULE_ID = 27;
    private const LOCK_NAME = 'dlgc_rrhh_contract_expiration_alerts';
    private const APP_URL_FALLBACK = 'https://lagrancacharreria.tech';
    private const REMINDER_DAYS = [3, 1, 0];

    private Mailer $mailer;

    public function __construct(
        private readonly PDO $conexion,
        ?Mailer $mailer = null
    ) {
        $this->mailer = $mailer ?? new Mailer();
    }

    /**
     * @return array{events:int,sent:int,failed:int,cancelled:int,expired:int,lock_skipped:bool}
     */
    public function run(?DateTimeImmutable $today = null): array
    {
        $timezone = new DateTimeZone(self::TIMEZONE);
        $today = ($today ?? new DateTimeImmutable('today', $timezone))
            ->setTimezone($timezone)
            ->setTime(0, 0);

        $lockStatement = $this->conexion->query(
            "SELECT GET_LOCK('" . self::LOCK_NAME . "', 0)"
        );
        $lockResult = $lockStatement->fetchColumn();
        $lockStatement->closeCursor();

        if ($lockResult === null) {
            throw new RuntimeException('No fue posible obtener el bloqueo del proceso de alertas.');
        }
        if ((int) $lockResult !== 1) {
            error_log('ContractExpiryNotifier: ya hay otra ejecución activa; esta ejecución se omite.');
            return [
                'events' => 0,
                'sent' => 0,
                'failed' => 0,
                'cancelled' => 0,
                'expired' => 0,
                'lock_skipped' => true,
            ];
        }

        try {
            return $this->runWithLock($today);
        } finally {
            $releaseStatement = $this->conexion->query(
                "SELECT RELEASE_LOCK('" . self::LOCK_NAME . "')"
            );
            $releaseResult = $releaseStatement->fetchColumn();
            $releaseStatement->closeCursor();
            if ((int) $releaseResult !== 1) {
                throw new RuntimeException('No fue posible liberar el bloqueo del proceso de alertas.');
            }
        }
    }

    public static function getReminderMilestone(
        string $fechaObjetivo,
        DateTimeImmutable $today
    ): ?int {
        $timezone = new DateTimeZone(self::TIMEZONE);
        $fecha = DateTimeImmutable::createFromFormat('!Y-m-d', $fechaObjetivo, $timezone);
        if ($fecha === false || $fecha->format('Y-m-d') !== $fechaObjetivo) {
            throw new InvalidArgumentException('La fecha objetivo debe tener formato YYYY-MM-DD.');
        }

        $daysRemaining = (int) $today
            ->setTimezone($timezone)
            ->setTime(0, 0)
            ->diff($fecha)
            ->format('%r%a');

        return in_array($daysRemaining, self::REMINDER_DAYS, true)
            ? $daysRemaining
            : null;
    }

    /**
     * @return array{events:int,sent:int,failed:int,cancelled:int,expired:int,lock_skipped:bool}
     */
    private function runWithLock(DateTimeImmutable $today): array
    {
        $todayText = $today->format('Y-m-d');
        $lastDateText = $today->modify('+3 days')->format('Y-m-d');
        $summary = [
            'events' => 0,
            'sent' => 0,
            'failed' => 0,
            'cancelled' => 0,
            'expired' => 0,
            'lock_skipped' => false,
        ];

        $expireStatement = $this->conexion->prepare(
            "UPDATE t_alertas_vencimiento_rrhh
             SET estado = 'VENCIDO',
                 ultimo_error = COALESCE(ultimo_error, 'La fecha objetivo pasó antes de poder enviar el aviso.'),
                 fec_update = CURRENT_TIMESTAMP
             WHERE estado = 'PENDIENTE'
               AND fecha_objetivo < ?"
        );
        $expireStatement->execute([$todayText]);
        $summary['expired'] = $expireStatement->rowCount();

        $events = $this->fetchActiveEvents($todayText, $lastDateText);
        $summary['events'] = count($events);
        $eventMap = [];
        foreach ($events as $event) {
            $key = self::eventKey(
                (string) $event['tipo_evento'],
                (string) $event['id_referencia'],
                (string) $event['fecha_objetivo']
            );
            $eventMap[$key] = $event;
        }

        $recipients = $this->fetchModuleRecipients();
        $pendingMilestones = [];
        foreach ($events as $event) {
            $milestone = self::getReminderMilestone((string) $event['fecha_objetivo'], $today);
            if ($milestone !== null) {
                $pendingMilestones[] = $event;
            }
        }

        if ($pendingMilestones !== [] && $recipients === []) {
            throw new RuntimeException(
                'Hay vencimientos para notificar, pero no existen usuarios activos con acceso al módulo 27 y correo verificado.'
            );
        }

        $insertStatement = $this->conexion->prepare(
            "INSERT INTO t_alertas_vencimiento_rrhh (
                tipo_evento,
                id_referencia,
                id_destinatario,
                fecha_objetivo,
                dias_anticipacion
             ) VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE id_alerta = id_alerta"
        );

        foreach ($pendingMilestones as $event) {
            $milestone = self::getReminderMilestone((string) $event['fecha_objetivo'], $today);
            if ($milestone === null) {
                continue;
            }

            foreach ($recipients as $recipient) {
                $insertStatement->execute([
                    $event['tipo_evento'],
                    $event['id_referencia'],
                    $recipient['id_usuario'],
                    $event['fecha_objetivo'],
                    $milestone,
                ]);
            }
        }

        $pendingStatement = $this->conexion->prepare(
            "SELECT id_alerta, tipo_evento, id_referencia, id_destinatario, fecha_objetivo
             FROM t_alertas_vencimiento_rrhh
             WHERE estado = 'PENDIENTE'
               AND fecha_objetivo BETWEEN ? AND ?
             ORDER BY id_alerta"
        );
        $pendingStatement->execute([$todayText, $lastDateText]);
        $pendingAlerts = $pendingStatement->fetchAll(PDO::FETCH_ASSOC);
        $pendingStatement->closeCursor();

        $recipientsById = [];
        foreach ($recipients as $recipient) {
            $recipientsById[(string) $recipient['id_usuario']] = $recipient;
        }

        foreach ($pendingAlerts as $alert) {
            $key = self::eventKey(
                (string) $alert['tipo_evento'],
                (string) $alert['id_referencia'],
                (string) $alert['fecha_objetivo']
            );
            $event = $eventMap[$key] ?? null;
            $recipient = $recipientsById[(string) $alert['id_destinatario']] ?? null;

            if ($event === null || $recipient === null) {
                $this->cancelAlert((int) $alert['id_alerta']);
                $summary['cancelled']++;
                continue;
            }

            $daysRemaining = self::daysUntil((string) $event['fecha_objetivo'], $today);
            [$subject, $htmlBody, $textBody] = $this->buildMessage($event, $recipient, $daysRemaining);

            if ($this->mailer->send(
                (string) $recipient['correo'],
                (string) $recipient['nombre'],
                $subject,
                $htmlBody,
                $textBody
            )) {
                $this->markAlertSent((int) $alert['id_alerta']);
                $summary['sent']++;
            } else {
                $this->markAlertFailed((int) $alert['id_alerta']);
                $summary['failed']++;
                error_log(
                    'ContractExpiryNotifier: fallo el envío del aviso ' . (int) $alert['id_alerta'] . '.'
                );
            }
        }

        return $summary;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchActiveEvents(string $firstDate, string $lastDate): array
    {
        $statement = $this->conexion->prepare(
            "SELECT
                'CONTRATO' AS tipo_evento,
                CAST(c.id_contrato AS CHAR) AS id_referencia,
                e.id_usuario,
                COALESCE(
                    NULLIF(CONCAT_WS(' ',
                        NULLIF(TRIM(u.primer_nombre), ''),
                        NULLIF(TRIM(u.segundo_nombre), ''),
                        NULLIF(TRIM(u.primer_apellido), ''),
                        NULLIF(TRIM(u.segundo_apellido), '')
                    ), ''),
                    u.username,
                    e.id_usuario
                ) AS nombre_empleado,
                e.fecha_ingreso,
                c.fecha_fin_puesto AS fecha_objetivo,
                c.fecha_inicio_puesto,
                c.puesto,
                a.nombre_area,
                c.tipo_contrato
             FROM t_contratos_empleados c
             INNER JOIN t_empleados e
                ON e.id_usuario = c.id_usuario
               AND e.fec_delete IS NULL
             INNER JOIN t_usuarios u
                ON u.id_usuario = e.id_usuario
               AND u.fec_delete IS NULL
             LEFT JOIN t_areas a
                ON a.id_area = c.id_area
               AND a.fec_delete IS NULL
             WHERE c.fec_delete IS NULL
               AND c.fecha_fin_puesto BETWEEN ? AND ?
               AND (e.fecha_egreso IS NULL OR e.fecha_egreso >= ?)

             UNION ALL

             SELECT
                'EGRESO' AS tipo_evento,
                e.id_usuario AS id_referencia,
                e.id_usuario,
                COALESCE(
                    NULLIF(CONCAT_WS(' ',
                        NULLIF(TRIM(u.primer_nombre), ''),
                        NULLIF(TRIM(u.segundo_nombre), ''),
                        NULLIF(TRIM(u.primer_apellido), ''),
                        NULLIF(TRIM(u.segundo_apellido), '')
                    ), ''),
                    u.username,
                    e.id_usuario
                ) AS nombre_empleado,
                e.fecha_ingreso,
                e.fecha_egreso AS fecha_objetivo,
                NULL AS fecha_inicio_puesto,
                NULL AS puesto,
                NULL AS nombre_area,
                NULL AS tipo_contrato
             FROM t_empleados e
             INNER JOIN t_usuarios u
                ON u.id_usuario = e.id_usuario
               AND u.fec_delete IS NULL
             WHERE e.fec_delete IS NULL
               AND e.fecha_egreso BETWEEN ? AND ?
             ORDER BY fecha_objetivo, nombre_empleado"
        );
        $statement->execute([$firstDate, $lastDate, $firstDate, $firstDate, $lastDate]);
        $events = $statement->fetchAll(PDO::FETCH_ASSOC);
        $statement->closeCursor();
        return $events;
    }

    /**
     * @return list<array{id_usuario:string,correo:string,nombre:string}>
     */
    private function fetchModuleRecipients(): array
    {
        $statement = $this->conexion->prepare(
            "SELECT DISTINCT
                u.id_usuario,
                u.correo,
                COALESCE(
                    NULLIF(CONCAT_WS(' ',
                        NULLIF(TRIM(u.primer_nombre), ''),
                        NULLIF(TRIM(u.segundo_nombre), ''),
                        NULLIF(TRIM(u.primer_apellido), ''),
                        NULLIF(TRIM(u.segundo_apellido), '')
                    ), ''),
                    u.username,
                    u.id_usuario
                ) AS nombre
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
                          AND m.id_modulo = ?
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
                          AND m.id_modulo = ?
                    )
               )
             ORDER BY nombre"
        );
        $statement->execute([self::MODULE_ID, self::MODULE_ID]);
        $recipients = $statement->fetchAll(PDO::FETCH_ASSOC);
        $statement->closeCursor();
        return $recipients;
    }

    /**
     * @param array<string, mixed> $event
     * @param array{id_usuario:string,correo:string,nombre:string} $recipient
     * @return array{string,string,string}
     */
    private function buildMessage(array $event, array $recipient, int $daysRemaining): array
    {
        $isContract = $event['tipo_evento'] === 'CONTRATO';
        $eventLabel = $isContract ? 'Finalización de contrato' : 'Fecha de egreso';
        $remainingText = $daysRemaining === 0
            ? 'Hoy'
            : $daysRemaining . ($daysRemaining === 1 ? ' día' : ' días');
        $date = self::formatDate((string) $event['fecha_objetivo']);
        $intro = $daysRemaining === 0
            ? 'La siguiente fecha de finalización es hoy. Por favor, revisa el caso en la bandeja de RRHH.'
            : 'Se aproxima una fecha de finalización. Por favor, revisa el caso en la bandeja de RRHH.';

        $details = [
            'Empleado' => (string) $event['nombre_empleado'],
            'Identificación' => (string) $event['id_usuario'],
            'Evento' => $eventLabel,
            'Fecha de finalización' => $date,
            'Tiempo restante' => $remainingText,
            'Fecha de ingreso' => self::formatDate((string) $event['fecha_ingreso']),
        ];

        foreach ([
            'Puesto' => 'puesto',
            'Área' => 'nombre_area',
            'Tipo de contrato' => 'tipo_contrato',
            'Inicio del contrato' => 'fecha_inicio_puesto',
        ] as $label => $field) {
            if (isset($event[$field]) && trim((string) $event[$field]) !== '') {
                $details[$label] = $field === 'fecha_inicio_puesto'
                    ? self::formatDate((string) $event[$field])
                    : (string) $event[$field];
            }
        }

        $subject = '[DLGC RRHH] ' . $eventLabel . ' ' . ($daysRemaining === 0 ? 'hoy' : 'en ' . $remainingText);
        $url = self::appUrl('/templates/bandeja_permisos.php');
        $htmlBody = PortalEmailTemplate::renderHtml(
            'Alerta de vencimiento de RRHH',
            (string) $recipient['nombre'],
            $intro,
            $details,
            $url,
            'Ir a la bandeja de RRHH'
        );
        $textBody = PortalEmailTemplate::renderText(
            (string) $recipient['nombre'],
            $intro,
            $details,
            $url
        );

        return [$subject, $htmlBody, $textBody];
    }

    private function markAlertSent(int $idAlerta): void
    {
        $statement = $this->conexion->prepare(
            "UPDATE t_alertas_vencimiento_rrhh
             SET estado = 'ENVIADO',
                 intentos = intentos + 1,
                 ultimo_error = NULL,
                 fec_ultimo_intento = CURRENT_TIMESTAMP,
                 fec_envio = CURRENT_TIMESTAMP,
                 fec_update = CURRENT_TIMESTAMP
             WHERE id_alerta = ?
               AND estado = 'PENDIENTE'"
        );
        $statement->execute([$idAlerta]);
    }

    private function markAlertFailed(int $idAlerta): void
    {
        $statement = $this->conexion->prepare(
            "UPDATE t_alertas_vencimiento_rrhh
             SET intentos = intentos + 1,
                 ultimo_error = 'El proveedor de correo no aceptó el mensaje.',
                 fec_ultimo_intento = CURRENT_TIMESTAMP,
                 fec_update = CURRENT_TIMESTAMP
             WHERE id_alerta = ?
               AND estado = 'PENDIENTE'"
        );
        $statement->execute([$idAlerta]);
    }

    private function cancelAlert(int $idAlerta): void
    {
        $statement = $this->conexion->prepare(
            "UPDATE t_alertas_vencimiento_rrhh
             SET estado = 'CANCELADO',
                 ultimo_error = 'El evento cambió o el destinatario ya no tiene acceso al módulo 27.',
                 fec_update = CURRENT_TIMESTAMP
             WHERE id_alerta = ?
               AND estado = 'PENDIENTE'"
        );
        $statement->execute([$idAlerta]);
    }

    private static function daysUntil(string $fechaObjetivo, DateTimeImmutable $today): int
    {
        $timezone = new DateTimeZone(self::TIMEZONE);
        $fecha = DateTimeImmutable::createFromFormat('!Y-m-d', $fechaObjetivo, $timezone);
        if ($fecha === false || $fecha->format('Y-m-d') !== $fechaObjetivo) {
            throw new InvalidArgumentException('La fecha objetivo debe tener formato YYYY-MM-DD.');
        }

        return (int) $today
            ->setTimezone($timezone)
            ->setTime(0, 0)
            ->diff($fecha)
            ->format('%r%a');
    }

    private static function formatDate(string $date): string
    {
        $timezone = new DateTimeZone(self::TIMEZONE);
        $value = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $timezone);
        if ($value === false || $value->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('La fecha recibida desde la base de datos no es válida.');
        }

        return $value->format('d/m/Y');
    }

    private static function eventKey(string $type, string $id, string $date): string
    {
        return json_encode([$type, $id, $date], JSON_THROW_ON_ERROR);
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
