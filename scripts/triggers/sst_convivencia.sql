/*---------------------------------------------*/
/* VALIDACIÓN DEL BUZÓN SST (FRCCL-SST)         */
/* Refuerza la exclusión mutua Queja/Sugerencia */
/* y las reglas del formato a nivel de motor.   */
/*---------------------------------------------*/

DELIMITER //

DROP TRIGGER IF EXISTS tri_sst_buzon_quejas_validar_ins//
CREATE OR REPLACE TRIGGER tri_sst_buzon_quejas_validar_ins
BEFORE INSERT ON t_sst_buzon_quejas
FOR EACH ROW
BEGIN
    -- Encabezado del formato (instantánea) obligatorio en la radicación.
    IF COALESCE(TRIM(NEW.nombre_completo), '') = '' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El nombre del empleado es obligatorio.';
    END IF;
    IF COALESCE(TRIM(NEW.correo), '') = '' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El correo del empleado es obligatorio.';
    END IF;
    IF COALESCE(TRIM(NEW.dependencia), '') = '' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La dependencia del empleado es obligatoria.';
    END IF;
    IF COALESCE(TRIM(NEW.cargo), '') = '' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El cargo del empleado es obligatorio.';
    END IF;

    IF COALESCE(TRIM(NEW.asunto), '') = '' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El asunto es obligatorio.';
    END IF;

    IF NEW.estado NOT IN ('RECIBIDA', 'EN_REVISION', 'AMPLIACION_SOLICITADA', 'CERRADA', 'CANCELADO_USUARIO', 'CANCELADO_ENCARGADO') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El estado indicado no es válido.';
    END IF;

    IF NEW.tipo_peticion = 'QUEJA' THEN
        IF COALESCE(TRIM(NEW.hechos_sujeto), '') = ''
           OR COALESCE(TRIM(NEW.hechos_tiempo), '') = ''
           OR COALESCE(TRIM(NEW.hechos_modo), '') = ''
           OR COALESCE(TRIM(NEW.hechos_lugar), '') = '' THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Queja: los hechos (sujeto, tiempo, modo y lugar) son obligatorios.';
        END IF;
        IF NEW.sugerencia_prevencion IS NOT NULL OR NEW.sugerencia_correccion IS NOT NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Queja: los campos de sugerencia deben quedar vacíos.';
        END IF;
        IF NEW.has_evidence = 1 AND COALESCE(TRIM(NEW.pruebas_descripcion), '') = '' THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Queja: si indica pruebas, debe relacionarlas.';
        END IF;
        IF NEW.has_evidence = 0 AND NEW.pruebas_descripcion IS NOT NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Queja: si no hay pruebas, no debe describir ninguna.';
        END IF;
    ELSEIF NEW.tipo_peticion = 'SUGERENCIA' THEN
        IF COALESCE(TRIM(NEW.sugerencia_prevencion), '') = ''
           AND COALESCE(TRIM(NEW.sugerencia_correccion), '') = '' THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Sugerencia: complete 2.1 Prevención o 2.2 Corrección.';
        END IF;
        IF NEW.hechos_sujeto IS NOT NULL OR NEW.hechos_tiempo IS NOT NULL
           OR NEW.hechos_modo IS NOT NULL OR NEW.hechos_lugar IS NOT NULL
           OR NEW.hechos_detalles IS NOT NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Sugerencia: los campos de queja deben quedar vacíos.';
        END IF;
        IF NEW.has_evidence = 1 OR NEW.pruebas_descripcion IS NOT NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Sugerencia: no admite pruebas ni adjuntos.';
        END IF;
    ELSE
        -- RECLAMO / DENUNCIA (legado): solo asunto + descripcion.
        IF NEW.hechos_sujeto IS NOT NULL OR NEW.hechos_tiempo IS NOT NULL
           OR NEW.hechos_modo IS NOT NULL OR NEW.hechos_lugar IS NOT NULL
           OR NEW.hechos_detalles IS NOT NULL
           OR NEW.sugerencia_prevencion IS NOT NULL OR NEW.sugerencia_correccion IS NOT NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Reclamo/Denuncia: solo asunto y descripción.';
        END IF;
        IF NEW.has_evidence = 1 OR NEW.pruebas_descripcion IS NOT NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Reclamo/Denuncia: no admite pruebas ni adjuntos.';
        END IF;
    END IF;
END//

DROP TRIGGER IF EXISTS tri_sst_buzon_quejas_validar_upd//
CREATE OR REPLACE TRIGGER tri_sst_buzon_quejas_validar_upd
BEFORE UPDATE ON t_sst_buzon_quejas
FOR EACH ROW
BEGIN
    -- En actualizaciones solo se revalida la coherencia de campos discriminados.
    -- No se revalidan snapshot, firma ni campos obligatorios de los hechos para
    -- no bloquear filas legacy (con hechos/sugerencias en NULL) ni la gestión
    -- del Comité sobre registros previos a la migración.

    IF COALESCE(TRIM(NEW.asunto), '') = '' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El asunto es obligatorio.';
    END IF;

    IF NEW.estado NOT IN ('RECIBIDA', 'EN_REVISION', 'AMPLIACION_SOLICITADA', 'CERRADA', 'CANCELADO_USUARIO', 'CANCELADO_ENCARGADO') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El estado indicado no es válido.';
    END IF;

    IF NEW.tipo_peticion = 'QUEJA' THEN
        IF NEW.sugerencia_prevencion IS NOT NULL OR NEW.sugerencia_correccion IS NOT NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Queja: los campos de sugerencia deben quedar vacíos.';
        END IF;
        IF NEW.has_evidence = 0 AND NEW.pruebas_descripcion IS NOT NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Queja: si no hay pruebas, no debe describir ninguna.';
        END IF;
    ELSEIF NEW.tipo_peticion = 'SUGERENCIA' THEN
        IF NEW.hechos_sujeto IS NOT NULL OR NEW.hechos_tiempo IS NOT NULL
           OR NEW.hechos_modo IS NOT NULL OR NEW.hechos_lugar IS NOT NULL
           OR NEW.hechos_detalles IS NOT NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Sugerencia: los campos de queja deben quedar vacíos.';
        END IF;
        IF NEW.has_evidence = 1 OR NEW.pruebas_descripcion IS NOT NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Sugerencia: no admite pruebas ni adjuntos.';
        END IF;
    ELSE
        IF NEW.hechos_sujeto IS NOT NULL OR NEW.hechos_tiempo IS NOT NULL
           OR NEW.hechos_modo IS NOT NULL OR NEW.hechos_lugar IS NOT NULL
           OR NEW.hechos_detalles IS NOT NULL
           OR NEW.sugerencia_prevencion IS NOT NULL OR NEW.sugerencia_correccion IS NOT NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Reclamo/Denuncia: solo asunto y descripción.';
        END IF;
        IF NEW.has_evidence = 1 OR NEW.pruebas_descripcion IS NOT NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Reclamo/Denuncia: no admite pruebas ni adjuntos.';
        END IF;
    END IF;
END//

DELIMITER ;
