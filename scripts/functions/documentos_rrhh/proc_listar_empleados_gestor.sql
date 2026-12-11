DELIMITER //

CREATE OR REPLACE PROCEDURE proc_listar_empleados_gestor()
BEGIN
    SELECT
        e.id_usuario,
        COALESCE(
            NULLIF(
                CONCAT_WS(
                    ' ',
                    NULLIF(TRIM(u.primer_nombre), ''),
                    NULLIF(TRIM(u.segundo_nombre), ''),
                    NULLIF(TRIM(u.primer_apellido), ''),
                    NULLIF(TRIM(u.segundo_apellido), '')
                ),
                ''
            ),
            e.id_usuario
        ) AS nombre_empleado
    FROM t_empleados e
    INNER JOIN t_usuarios u
        ON u.id_usuario = e.id_usuario
       AND u.fec_delete IS NULL
    WHERE e.fec_delete IS NULL
    ORDER BY nombre_empleado, e.id_usuario;
END //

DELIMITER ;
