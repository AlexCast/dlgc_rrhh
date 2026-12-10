-- ============================================================
-- MIGRACIÓN: Aprobación de permisos/vacaciones con un solo nivel
-- (RRHH). El jefe directo pasa a ser únicamente informativo.
--
-- Contiene, en un único script listo para producción:
--   1. ALTER de t_solicitudes_permisos (id_jefe_responsable nullable).
--   2. DROP + CREATE de los dos procedimientos almacenados del flujo.
--   3. Limpieza RBAC: retira la operación 33 (ACTUALIZAR del módulo 3)
--      del rol EMPLEADO, que solo se usaba para aprobar como jefe.
--
-- Ejecutar con el cliente de MariaDB, por ejemplo:
--   mysql --host=<HOST> --port=<PORT> --user=<USER> --database=<DB> \
--         --default-character-set=utf8mb4 < alter_permisos_aprobacion_unica.sql
--
-- Es idempotente: puede ejecutarse más de una vez sin efectos colaterales.
-- Las filas históricas de nivel 'JEFE' en t_permisos_aprobaciones se
-- conservan para no perder trazabilidad; el nuevo flujo no las usa.
-- ============================================================

-- ------------------------------------------------------------
-- 1. Estructura
-- ------------------------------------------------------------
ALTER TABLE t_solicitudes_permisos
    MODIFY id_jefe_responsable VARCHAR(20) NULL;

-- ------------------------------------------------------------
-- 2. Procedimientos almacenados
-- ------------------------------------------------------------
DROP PROCEDURE IF EXISTS proc_insert_solicitudes_permisos;
DROP PROCEDURE IF EXISTS proc_resolver_permisos_aprobaciones;

DELIMITER //

CREATE OR REPLACE PROCEDURE proc_insert_solicitudes_permisos(
    IN wid_empleado VARCHAR(20),
    IN wid_jefe_responsable VARCHAR(20),
    IN wes_por_horas BOOLEAN,
    IN wfecha_inicio DATE,
    IN wfecha_fin DATE,
    IN wtipos_permiso JSON,
    IN wdetalles_motivo JSON,
    IN whora_inicio TIME,
    IN whora_fin TIME,
    IN wmetodo_descuento VARCHAR(20)
)
proc_main: BEGIN
    DECLARE vid_permiso INT;
    DECLARE vactor VARCHAR(255);
    DECLARE i INT DEFAULT 0;
    DECLARE num_motivos INT;

    -- Manejador para llaves foráneas inexistentes
    DECLARE EXIT HANDLER FOR SQLSTATE '23000'
    BEGIN
        SELECT FALSE AS exito, 'No existe el empleado, jefe o tipo de permiso indicado.' AS mensaje, NULL AS id_permiso;
    END;

    -- Manejador para violaciones de validaciones (CHECK) y errores generales
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        SELECT FALSE AS exito, 'Ocurrió un error al crear la solicitud de permiso (o no cumple reglas).' AS mensaje, NULL AS id_permiso;
    END;

    SET vactor = COALESCE(@app_current_user, CURRENT_USER());

    IF wid_empleado IS NULL OR wid_empleado = '' THEN
        SELECT FALSE AS exito, 'El ID del empleado es obligatorio.' AS mensaje, NULL AS id_permiso;
        LEAVE proc_main;
    END IF;

    IF wfecha_inicio IS NULL OR wfecha_fin IS NULL THEN
        SELECT FALSE AS exito, 'Las fechas de inicio y fin son obligatorias.' AS mensaje, NULL AS id_permiso;
        LEAVE proc_main;
    END IF;

    IF wfecha_fin < wfecha_inicio THEN
        SELECT FALSE AS exito, 'La fecha fin no puede ser menor que la fecha inicio.' AS mensaje, NULL AS id_permiso;
        LEAVE proc_main;
    END IF;

    IF COALESCE(wes_por_horas, FALSE) = TRUE THEN
        IF whora_inicio IS NULL OR whora_fin IS NULL OR whora_fin <= whora_inicio THEN
            SELECT FALSE AS exito, 'Para permisos por horas, hora_inicio y hora_fin deben ser válidas.' AS mensaje, NULL AS id_permiso;
            LEAVE proc_main;
        END IF;
    ELSE
        IF whora_inicio IS NOT NULL OR whora_fin IS NOT NULL THEN
            SELECT FALSE AS exito, 'Para permisos por días no se deben enviar horas.' AS mensaje, NULL AS id_permiso;
            LEAVE proc_main;
        END IF;
    END IF;

    -- Las vacaciones no requieren motivo: se identifican por metodo_descuento = 'VACACIONES'.
    -- Cualquier otra solicitud sí debe traer al menos un motivo.
    SET num_motivos = COALESCE(JSON_LENGTH(wtipos_permiso), 0);
    IF num_motivos = 0 AND UPPER(TRIM(COALESCE(wmetodo_descuento, ''))) <> 'VACACIONES' THEN
        SELECT FALSE AS exito, 'Debes seleccionar al menos un motivo.' AS mensaje, NULL AS id_permiso;
        LEAVE proc_main;
    END IF;

    INSERT INTO t_solicitudes_permisos (
        id_empleado, id_jefe_responsable, es_por_horas, fecha_inicio, fecha_fin,
        hora_inicio, hora_fin, estado, metodo_descuento, usr_insert, fec_insert
    )
    VALUES (
        wid_empleado, NULLIF(wid_jefe_responsable, ''), COALESCE(wes_por_horas, FALSE), wfecha_inicio, wfecha_fin,
        whora_inicio, whora_fin, 'PENDIENTE',
        CASE WHEN wmetodo_descuento IS NULL OR TRIM(wmetodo_descuento) = '' THEN NULL ELSE UPPER(TRIM(wmetodo_descuento)) END,
        vactor, CURRENT_TIMESTAMP
    );

    -- Recupera el ID del registro recién insertado de forma atómica en esta sesión
    SET vid_permiso = LAST_INSERT_ID();

    -- Itera sobre los arrays en formato JSON
    WHILE i < num_motivos DO
        INSERT INTO t_solicitudes_permisos_motivos (id_permiso, id_tipo_permiso, detalle_motivo, usr_insert, fec_insert)
        VALUES (
            vid_permiso,
            JSON_UNQUOTE(JSON_EXTRACT(wtipos_permiso, CONCAT('$[', i, ']'))),
            NULLIF(TRIM(JSON_UNQUOTE(JSON_EXTRACT(wdetalles_motivo, CONCAT('$[', i, ']')))), ''),
            vactor,
            CURRENT_TIMESTAMP
        );
        SET i = i + 1;
    END WHILE;

    -- El flujo de aprobación es de un solo nivel: RRHH. El jefe directo queda como dato informativo.
    INSERT INTO t_permisos_aprobaciones (id_permiso, nivel_aprobacion, id_aprobador, estado, usr_insert, fec_insert)
    VALUES
        (vid_permiso, 'RRHH', NULL, 'PENDIENTE', vactor, CURRENT_TIMESTAMP);

    SELECT TRUE AS exito, 'Solicitud de permiso creada correctamente.' AS mensaje, vid_permiso AS id_permiso;
END //

CREATE OR REPLACE PROCEDURE proc_resolver_permisos_aprobaciones(
    IN wid_permiso INT,
    IN wnivel_aprobacion VARCHAR(10),
    IN wid_actor VARCHAR(20),
    IN waccion VARCHAR(20),
    IN wobservacion VARCHAR(255),
    IN wmetodo_descuento VARCHAR(20)
)
proc_main: BEGIN
    -- Variables para la aprobación
    DECLARE v_id_aprobacion INT;
    DECLARE v_estado VARCHAR(20);
    DECLARE v_id_aprobador VARCHAR(20);

    -- Variables para estados y sesión
    DECLARE v_actor VARCHAR(255);
    DECLARE v_estado_final VARCHAR(20);

    -- Variables para la solicitud original
    DECLARE v_es_por_horas BOOLEAN;
    DECLARE v_fecha_inicio DATE;
    DECLARE v_fecha_fin DATE;
    DECLARE v_hora_inicio TIME;
    DECLARE v_hora_fin TIME;
    DECLARE v_id_empleado VARCHAR(20);

    -- Variables de cálculo de vacaciones
    DECLARE vdias_solicitados DECIMAL(10,2);
    DECLARE vsaldo DECIMAL(10,2);

    -- Control de cursor
    DECLARE v_not_found BOOLEAN DEFAULT FALSE;

    -- Manejador global de excepciones
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        SELECT FALSE AS exito, 'Ocurrió un error al resolver la aprobación.' AS mensaje, NULL AS nuevo_estado_solicitud;
    END;

    SET v_actor = COALESCE(@app_current_user, CURRENT_USER());
    SET wnivel_aprobacion = UPPER(TRIM(COALESCE(wnivel_aprobacion, '')));
    SET waccion = UPPER(TRIM(COALESCE(waccion, '')));

    IF wnivel_aprobacion <> 'RRHH' THEN
        SELECT FALSE AS exito, 'Nivel de aprobación no válido.' AS mensaje, NULL AS nuevo_estado_solicitud;
        LEAVE proc_main;
    END IF;

    IF waccion NOT IN ('APROBADO', 'RECHAZADO') THEN
        SELECT FALSE AS exito, 'La acción debe ser APROBADO o RECHAZADO.' AS mensaje, NULL AS nuevo_estado_solicitud;
        LEAVE proc_main;
    END IF;

    -- Bloque aislado para manejar el NOT FOUND del SELECT FOR UPDATE
    BEGIN
        DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_not_found = TRUE;
        SELECT id_aprobacion, estado, id_aprobador
        INTO v_id_aprobacion, v_estado, v_id_aprobador
        FROM t_permisos_aprobaciones
        WHERE id_permiso = wid_permiso
          AND nivel_aprobacion = wnivel_aprobacion
          AND fec_delete IS NULL
        FOR UPDATE;
    END;

    IF v_not_found THEN
        SELECT FALSE AS exito, 'No existe ese nivel de aprobación para la solicitud.' AS mensaje, NULL AS nuevo_estado_solicitud;
        LEAVE proc_main;
    END IF;

    IF v_estado <> 'PENDIENTE' THEN
        SELECT FALSE AS exito, 'Ese nivel de aprobación ya fue resuelto anteriormente.' AS mensaje, NULL AS nuevo_estado_solicitud;
        LEAVE proc_main;
    END IF;

    -- Lógica exclusiva de RRHH (único nivel de aprobación)
    IF waccion = 'APROBADO' THEN
        SET wmetodo_descuento = UPPER(TRIM(COALESCE(wmetodo_descuento, '')));
        IF wmetodo_descuento NOT IN ('DINERO', 'VACACIONES', 'NO') THEN
            SELECT FALSE AS exito, 'RRHH debe indicar si el permiso es remunerado (Dinero, Vacaciones o No).' AS mensaje, NULL AS nuevo_estado_solicitud;
            LEAVE proc_main;
        END IF;

        IF wmetodo_descuento = 'VACACIONES' THEN
            -- Extraer datos de la solicitud
            SELECT es_por_horas, fecha_inicio, fecha_fin, hora_inicio, hora_fin, id_empleado
            INTO v_es_por_horas, v_fecha_inicio, v_fecha_fin, v_hora_inicio, v_hora_fin, v_id_empleado
            FROM t_solicitudes_permisos
            WHERE id_permiso = wid_permiso;

            -- Cálculo de días solicitados
            IF v_es_por_horas THEN
                SET vdias_solicitados = TIME_TO_SEC(TIMEDIFF(v_hora_fin, v_hora_inicio)) / 3600 / 8;
            ELSE
                SET vdias_solicitados = fun_dias_habiles_rango(v_fecha_inicio, v_fecha_fin);
            END IF;

            -- Saldo disponible de vacaciones (helper escalar; proc_calcular_saldo_vacaciones
            -- devuelve un result set y no puede usarse como expresión escalar).
            SET vsaldo = fun_saldo_disponible_vacaciones(v_id_empleado);

            IF vsaldo IS NULL THEN
                SELECT FALSE AS exito, 'No se pudo calcular el saldo de vacaciones del empleado.' AS mensaje, NULL AS nuevo_estado_solicitud;
                LEAVE proc_main;
            END IF;

            IF vdias_solicitados > vsaldo THEN
                SELECT FALSE AS exito, CONCAT('Saldo de vacaciones insuficiente: disponible ', vsaldo, ' día(s), solicitado ', vdias_solicitados, '.') AS mensaje, NULL AS nuevo_estado_solicitud;
                LEAVE proc_main;
            END IF;
        END IF;

        UPDATE t_solicitudes_permisos
        SET metodo_descuento = CASE WHEN wmetodo_descuento = 'NO' THEN 'N/A' ELSE wmetodo_descuento END,
            usr_update = v_actor,
            fec_update = CURRENT_TIMESTAMP
        WHERE id_permiso = wid_permiso;
    END IF;

    -- Actualizar el estado de este nivel de aprobación
    UPDATE t_permisos_aprobaciones
    SET estado = waccion,
        id_aprobador = COALESCE(v_id_aprobador, wid_actor),
        observacion = wobservacion,
        fec_resolucion = CURRENT_TIMESTAMP,
        usr_update = v_actor,
        fec_update = CURRENT_TIMESTAMP
    WHERE id_aprobacion = v_id_aprobacion;

    -- El estado consolidado depende únicamente de la resolución de RRHH.
    SET v_estado_final = waccion;

    UPDATE t_solicitudes_permisos
    SET estado = v_estado_final,
        usr_update = v_actor,
        fec_update = CURRENT_TIMESTAMP
    WHERE id_permiso = wid_permiso;

    SELECT TRUE AS exito, 'Aprobación registrada correctamente.' AS mensaje, v_estado_final AS nuevo_estado_solicitud;
END //

DELIMITER ;

-- ------------------------------------------------------------
-- 3. Limpieza RBAC (recomendada)
-- Retira del rol EMPLEADO la operación 33 (ACTUALIZAR del módulo 3),
-- que solo se usaba para aprobar solicitudes como jefe directo.
-- ------------------------------------------------------------
UPDATE t_roles_operaciones
   SET fec_delete = CURRENT_TIMESTAMP,
       usr_delete = 'migracion_aprobacion_unica'
 WHERE id_rol = 2
   AND id_operacion = 33
   AND fec_delete IS NULL;

-- ------------------------------------------------------------
-- Verificación (opcional, ejecutar por separado):
--   SELECT COLUMN_NAME, IS_NULLABLE
--     FROM information_schema.COLUMNS
--    WHERE TABLE_SCHEMA = DATABASE()
--      AND TABLE_NAME = 't_solicitudes_permisos'
--      AND COLUMN_NAME = 'id_jefe_responsable';
--
--   SHOW CREATE PROCEDURE proc_insert_solicitudes_permisos;
--   SHOW CREATE PROCEDURE proc_resolver_permisos_aprobaciones;
-- ------------------------------------------------------------
