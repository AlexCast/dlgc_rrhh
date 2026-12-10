DELIMITER //

CREATE OR REPLACE FUNCTION fun_solicitar_ampliacion_sst_queja(
    wid_queja INT,
    wid_encargado VARCHAR(20),
    wampliacion_motivo TEXT
) RETURNS VARCHAR(255)
BEGIN
    DECLARE v_estado VARCHAR(20);
    DECLARE v_not_found BOOLEAN DEFAULT FALSE;

    DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_not_found = TRUE;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION RETURN 'Ocurrió un error al solicitar la ampliación.';

    IF wid_queja IS NULL OR wid_queja <= 0 THEN
        RETURN 'El ID de la queja no es válido.';
    END IF;

    IF wid_encargado IS NULL OR wid_encargado = '' THEN
        RETURN 'El encargado es obligatorio.';
    END IF;

    IF wampliacion_motivo IS NULL OR TRIM(wampliacion_motivo) = '' THEN
        RETURN 'El motivo de la ampliación es obligatorio.';
    END IF;

    SELECT estado
    INTO v_estado
    FROM t_sst_buzon_quejas
    WHERE id_queja = wid_queja
      AND fec_delete IS NULL
    LIMIT 1;

    IF v_not_found THEN
        RETURN 'No se encontró la queja.';
    END IF;

    IF v_estado IN ('CERRADA', 'CANCELADO_USUARIO', 'CANCELADO_ENCARGADO') THEN
        RETURN 'No se puede solicitar ampliación de una queja cerrada o cancelada.';
    END IF;

    UPDATE t_sst_buzon_quejas
    SET estado = 'AMPLIACION_SOLICITADA',
        ampliacion_solicitada = TRUE,
        ampliacion_motivo = TRIM(wampliacion_motivo),
        ampliacion_respuesta = NULL,
        fec_ampliacion = CURRENT_TIMESTAMP,
        fec_ampliacion_respuesta = NULL,
        id_encargado = wid_encargado
    WHERE id_queja = wid_queja;

    RETURN 'Ampliación de información solicitada correctamente.';
END //

DELIMITER ;
