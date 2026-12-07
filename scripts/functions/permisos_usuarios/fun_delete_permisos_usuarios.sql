DELIMITER //

CREATE OR REPLACE FUNCTION fun_delete_permisos_usuarios(
    wid_usuario VARCHAR(20),
    wid_operacion INT
) RETURNS BOOLEAN
BEGIN
    DECLARE EXIT HANDLER FOR SQLEXCEPTION RETURN FALSE;

    IF wid_usuario IS NULL OR TRIM(wid_usuario) = '' THEN
        RETURN FALSE;
    END IF;

    IF wid_operacion IS NULL OR wid_operacion <= 0 THEN
        RETURN FALSE;
    END IF;

    -- Borrado físico: no se conserva historial de permisos eliminados.
    DELETE FROM t_usuarios_operaciones
     WHERE id_usuario = TRIM(wid_usuario)
       AND id_operacion = wid_operacion;

    IF ROW_COUNT() > 0 THEN
        RETURN TRUE;
    END IF;

    RETURN FALSE;
END //

DELIMITER ;
