DELIMITER //

CREATE OR REPLACE PROCEDURE proc_listar_sst_quejas_usuario(
    IN wid_usuario VARCHAR(20)
)
BEGIN
    SELECT
        q.id_queja,
        q.id_usuario,
        q.nombre_completo,
        q.correo,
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
        (q.estado = 'RECIBIDA' AND CURRENT_TIMESTAMP <= DATE_ADD(q.fec_insert, INTERVAL 5 MINUTE)) AS puede_editar,
        q.usr_insert,
        q.fec_insert
    FROM t_sst_buzon_quejas q
    WHERE q.id_usuario = wid_usuario
      AND q.fec_delete IS NULL
    ORDER BY q.fec_insert DESC;
END //

DELIMITER ;