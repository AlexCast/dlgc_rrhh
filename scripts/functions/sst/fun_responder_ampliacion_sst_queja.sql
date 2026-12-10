DELIMITER //

CREATE OR REPLACE FUNCTION fun_responder_ampliacion_sst_queja(
    wid_queja INT,
    wid_usuario VARCHAR(20),
    wampliacion_respuesta TEXT
) RETURNS VARCHAR(255)
BEGIN
    DECLARE v_estado VARCHAR(20);
    DECLARE v_not_found BOOLEAN DEFAULT FALSE;

    DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_not_found = TRUE;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION RETURN 'Ocurrió un error al responder la ampliación.';

    IF wid_queja IS NULL OR wid_queja <= 0 THEN
        RETURN 'El ID de la queja no es válido.';
    END IF;

    IF wid_usuario IS NULL OR wid_usuario = '' THEN
        RETURN 'El usuario es obligatorio.';
    END IF;

    IF wampliacion_respuesta IS NULL OR TRIM(wampliacion_respuesta) = '' THEN
        RETURN 'La respuesta a la ampliación es obligatoria.';
    END IF;

    SELECT estado
    INTO v_estado
    FROM t_sst_buzon_quejas
    WHERE id_queja = wid_queja
      AND id_usuario = wid_usuario
      AND fec_delete IS NULL
    LIMIT 1;

    IF v_not_found THEN
        RETURN 'No se encontró la queja.';
    END IF;

    IF v_estado <> 'AMPLIACION_SOLICITADA' THEN
        RETURN 'La queja no está a la espera de ampliación de información.';
    END IF;

    UPDATE t_sst_buzon_quejas
    SET ampliacion_respuesta = TRIM(wampliacion_respuesta),
        fec_ampliacion_respuesta = CURRENT_TIMESTAMP,
        estado = 'EN_REVISION'
    WHERE id_queja = wid_queja
      AND id_usuario = wid_usuario
      AND estado = 'AMPLIACION_SOLICITADA';

    RETURN 'Respuesta a la ampliación enviada correctamente.';
END //

DELIMITER ;
