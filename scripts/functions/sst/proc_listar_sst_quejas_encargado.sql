DELIMITER //

CREATE OR REPLACE PROCEDURE proc_listar_sst_quejas_encargado(
    IN westado VARCHAR(30)
)
BEGIN
    SELECT
        q.id_queja,
        q.id_usuario,
        -- Snapshot congelado al radicar; se cae al nombre de la tabla como respaldo.
        COALESCE(NULLIF(TRIM(q.nombre_completo), ''),
                 CONCAT_WS(' ', u.primer_nombre, NULLIF(u.segundo_nombre, ''), u.primer_apellido, NULLIF(u.segundo_apellido, ''))) AS nombre_usuario,
        COALESCE(NULLIF(TRIM(q.correo), ''), u.correo) AS correo_usuario,
        q.dependencia,
        q.cargo,
        q.fec_diligenciamiento,
        q.firma_electronica,
        q.tipo_peticion,
        q.asunto,
        q.descripcion,
        q.hechos_sujeto,
        q.hechos_tiempo,
        q.hechos_modo,
        q.hechos_lugar,
        q.hechos_detalles,
        q.has_evidence,
        q.pruebas_descripcion,
        q.sugerencia_prevencion,
        q.sugerencia_correccion,
        q.estado,
        q.respuesta,
        q.id_encargado,
        q.fec_respuesta,
        q.cancelado_por,
        q.fec_cancelacion,
        q.ampliacion_solicitada,
        q.ampliacion_motivo,
        q.ampliacion_respuesta,
        q.fec_ampliacion,
        q.fec_ampliacion_respuesta,
        (SELECT COUNT(*)
           FROM t_sst_buzon_evidencias e
          WHERE e.id_queja = q.id_queja
            AND e.fec_delete IS NULL) AS cantidad_evidencias,
        q.usr_insert,
        q.fec_insert
    FROM t_sst_buzon_quejas q
    INNER JOIN t_usuarios u ON u.id_usuario = q.id_usuario
    WHERE q.fec_delete IS NULL
      AND q.estado NOT IN ('CANCELADO_USUARIO')
      AND (westado IS NULL OR TRIM(westado) = '' OR q.estado = UPPER(TRIM(westado)))
    ORDER BY q.fec_insert DESC;
END //

DELIMITER ;