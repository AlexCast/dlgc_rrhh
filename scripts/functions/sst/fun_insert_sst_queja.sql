DELIMITER //

CREATE OR REPLACE FUNCTION fun_insert_sst_queja(
    wid_usuario VARCHAR(20),
    wtipo_peticion VARCHAR(30),
    wasunto VARCHAR(150),
    wdescripcion TEXT,
    wnombre_completo VARCHAR(150),
    wcorreo VARCHAR(40),
    wdependencia VARCHAR(30),
    wcargo VARCHAR(50),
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
    DECLARE v_id BIGINT;

    -- Maneja violación de llave foránea (usuario no existe) y checks en MariaDB.
    DECLARE EXIT HANDLER FOR SQLEXCEPTION RETURN 'El usuario/petición no es válido o ocurrió un error al enviar.';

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

    IF wnombre_completo IS NULL OR TRIM(wnombre_completo) = '' THEN
        RETURN 'El nombre del empleado es obligatorio.';
    END IF;

    IF wcorreo IS NULL OR TRIM(wcorreo) = '' THEN
        RETURN 'El correo del empleado es obligatorio.';
    END IF;

    IF wdependencia IS NULL OR TRIM(wdependencia) = '' THEN
        RETURN 'La dependencia del empleado es obligatoria.';
    END IF;

    IF wcargo IS NULL OR TRIM(wcargo) = '' THEN
        RETURN 'El cargo del empleado es obligatorio.';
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

    INSERT INTO t_sst_buzon_quejas (
        id_usuario,
        nombre_completo,
        correo,
        dependencia,
        cargo,
        fec_diligenciamiento,
        firma_electronica,
        tipo_peticion,
        asunto,
        descripcion,
        hechos_sujeto,
        hechos_tiempo,
        hechos_modo,
        hechos_lugar,
        hechos_detalles,
        has_evidence,
        pruebas_descripcion,
        sugerencia_prevencion,
        sugerencia_correccion,
        estado
    )
    VALUES (
        wid_usuario,
        TRIM(wnombre_completo),
        TRIM(wcorreo),
        TRIM(wdependencia),
        TRIM(wcargo),
        CURRENT_TIMESTAMP,
        COALESCE(wfirma_electronica, FALSE),
        v_tipo,
        TRIM(wasunto),
        CASE WHEN v_tipo IN ('RECLAMO', 'DENUNCIA') THEN TRIM(wdescripcion) ELSE NULL END,
        CASE WHEN v_tipo = 'QUEJA' THEN TRIM(whechos_sujeto) ELSE NULL END,
        CASE WHEN v_tipo = 'QUEJA' THEN TRIM(whechos_tiempo) ELSE NULL END,
        CASE WHEN v_tipo = 'QUEJA' THEN TRIM(whechos_modo) ELSE NULL END,
        CASE WHEN v_tipo = 'QUEJA' THEN TRIM(whechos_lugar) ELSE NULL END,
        CASE WHEN v_tipo = 'QUEJA' THEN NULLIF(TRIM(whechos_detalles), '') ELSE NULL END,
        CASE WHEN v_tipo = 'QUEJA' THEN COALESCE(whas_evidence, FALSE) ELSE FALSE END,
        CASE WHEN v_tipo = 'QUEJA' AND COALESCE(whas_evidence, FALSE) = TRUE THEN TRIM(wpruebas_descripcion) ELSE NULL END,
        CASE WHEN v_tipo = 'SUGERENCIA' THEN NULLIF(TRIM(wsugerencia_prevencion), '') ELSE NULL END,
        CASE WHEN v_tipo = 'SUGERENCIA' THEN NULLIF(TRIM(wsugerencia_correccion), '') ELSE NULL END,
        'RECIBIDA'
    );

    -- Devuelve el id generado; el endpoint lo interpreta como éxito.
    SET v_id = LAST_INSERT_ID();
    RETURN CAST(v_id AS CHAR);
END //

DELIMITER ;