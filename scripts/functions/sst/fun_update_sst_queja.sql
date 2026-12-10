DELIMITER //

CREATE OR REPLACE FUNCTION fun_update_sst_queja(
    wid_queja INT,
    wid_usuario VARCHAR(20) COLLATE utf8mb4_unicode_ci,
    wtipo_peticion VARCHAR(30),
    wasunto VARCHAR(150),
    wdescripcion TEXT,
    wfirma_electronica BOOLEAN,
    whechos_sujeto TEXT,
    whechos_tiempo TEXT,
    whechos_modo TEXT,
    whechos_lugar TEXT,
    whechos_detalles TEXT,
    whas_evidence BOOLEAN,
    wpruebas_descripcion TEXT,
    wsugerencia_prevencion TEXT,
    wsugerencia_correccion TEXT
) RETURNS VARCHAR(255)
BEGIN
    DECLARE v_tipo VARCHAR(30);
    DECLARE v_estado VARCHAR(30);
    DECLARE v_fec_insert DATETIME;
    DECLARE v_not_found BOOLEAN DEFAULT FALSE;

    DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_not_found = TRUE;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION RETURN 'El tipo de petición no es válido o ocurrió un error al actualizar.';

    IF wid_queja IS NULL OR wid_queja <= 0 THEN
        RETURN 'El ID de la queja no es válido.';
    END IF;

    IF wid_usuario IS NULL OR wid_usuario = '' THEN
        RETURN 'El usuario es obligatorio.';
    END IF;

    IF wtipo_peticion IS NULL OR UPPER(TRIM(wtipo_peticion)) NOT IN ('QUEJA', 'SUGERENCIA', 'RECLAMO', 'DENUNCIA') THEN
        RETURN 'El tipo de petición no es válido.';
    END IF;

    SET v_tipo = UPPER(TRIM(wtipo_peticion));

    IF wasunto IS NULL OR LENGTH(TRIM(wasunto)) < 5 THEN
        RETURN 'El asunto debe tener al menos 5 caracteres.';
    END IF;

    IF v_tipo IN ('QUEJA', 'SUGERENCIA') AND COALESCE(wfirma_electronica, FALSE) = FALSE THEN
        RETURN 'Debes confirmar la firma/autoría del formato antes de enviarlo.';
    END IF;

    IF v_tipo = 'QUEJA' THEN
        IF whechos_sujeto IS NULL OR TRIM(whechos_sujeto) = '' THEN
            RETURN 'Queja: indica el sujeto de los hechos.';
        END IF;
        IF whechos_tiempo IS NULL OR TRIM(whechos_tiempo) = '' THEN
            RETURN 'Queja: indica el tiempo de los hechos.';
        END IF;
        IF whechos_modo IS NULL OR TRIM(whechos_modo) = '' THEN
            RETURN 'Queja: indica el modo de los hechos.';
        END IF;
        IF whechos_lugar IS NULL OR TRIM(whechos_lugar) = '' THEN
            RETURN 'Queja: indica el lugar de los hechos.';
        END IF;
        IF COALESCE(whas_evidence, FALSE) = TRUE AND (wpruebas_descripcion IS NULL OR TRIM(wpruebas_descripcion) = '') THEN
            RETURN 'Queja: relaciona las pruebas aportadas.';
        END IF;
    ELSEIF v_tipo = 'SUGERENCIA' THEN
        IF (wsugerencia_prevencion IS NULL OR TRIM(wsugerencia_prevencion) = '')
           AND (wsugerencia_correccion IS NULL OR TRIM(wsugerencia_correccion) = '') THEN
            RETURN 'Sugerencia: completa al menos 2.1 Prevención o 2.2 Corrección.';
        END IF;
    ELSE
        IF wdescripcion IS NULL OR LENGTH(TRIM(wdescripcion)) < 10 THEN
            RETURN 'La descripción debe tener al menos 10 caracteres.';
        END IF;
    END IF;

    SELECT estado, fec_insert
    INTO v_estado, v_fec_insert
    FROM t_sst_buzon_quejas
    WHERE id_queja = wid_queja
      AND id_usuario = wid_usuario
      AND fec_delete IS NULL
    LIMIT 1;

    IF v_not_found THEN
        RETURN 'No se encontró la queja para actualizar.';
    END IF;

    IF v_estado NOT IN ('RECIBIDA') THEN
        RETURN 'Solo se puede editar una queja que esté RECIBIDA.';
    END IF;

    -- Validación de intervalo adaptada a MariaDB.
    IF CURRENT_TIMESTAMP > DATE_ADD(v_fec_insert, INTERVAL 5 MINUTE) THEN
        RETURN 'El tiempo para editar la queja ha vencido (5 minutos).';
    END IF;

    UPDATE t_sst_buzon_quejas
    SET tipo_peticion = v_tipo,
        asunto = TRIM(wasunto),
        descripcion = CASE WHEN v_tipo IN ('RECLAMO', 'DENUNCIA') THEN TRIM(wdescripcion) ELSE NULL END,
        firma_electronica = COALESCE(wfirma_electronica, FALSE),
        hechos_sujeto = CASE WHEN v_tipo = 'QUEJA' THEN TRIM(whechos_sujeto) ELSE NULL END,
        hechos_tiempo = CASE WHEN v_tipo = 'QUEJA' THEN TRIM(whechos_tiempo) ELSE NULL END,
        hechos_modo = CASE WHEN v_tipo = 'QUEJA' THEN TRIM(whechos_modo) ELSE NULL END,
        hechos_lugar = CASE WHEN v_tipo = 'QUEJA' THEN TRIM(whechos_lugar) ELSE NULL END,
        hechos_detalles = CASE WHEN v_tipo = 'QUEJA' THEN NULLIF(TRIM(whechos_detalles), '') ELSE NULL END,
        has_evidence = CASE WHEN v_tipo = 'QUEJA' THEN COALESCE(whas_evidence, FALSE) ELSE FALSE END,
        pruebas_descripcion = CASE WHEN v_tipo = 'QUEJA' AND COALESCE(whas_evidence, FALSE) = TRUE THEN TRIM(wpruebas_descripcion) ELSE NULL END,
        sugerencia_prevencion = CASE WHEN v_tipo = 'SUGERENCIA' THEN NULLIF(TRIM(wsugerencia_prevencion), '') ELSE NULL END,
        sugerencia_correccion = CASE WHEN v_tipo = 'SUGERENCIA' THEN NULLIF(TRIM(wsugerencia_correccion), '') ELSE NULL END
    WHERE id_queja = wid_queja
      AND id_usuario = wid_usuario
      AND estado = 'RECIBIDA';

    RETURN 'Queja / sugerencia actualizada correctamente.';
END //

DELIMITER ;