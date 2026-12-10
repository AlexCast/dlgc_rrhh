DELIMITER //

CREATE OR REPLACE PROCEDURE proc_listar_sst_queja_evidencias(
    IN wid_queja INT
)
BEGIN
    SELECT
        id_evidencia,
        id_queja,
        proveedor,
        storage_key,
        nombre_original,
        mime_type,
        tamano_bytes,
        fec_insert
    FROM t_sst_buzon_evidencias
    WHERE id_queja = wid_queja
      AND fec_delete IS NULL
    ORDER BY id_evidencia ASC;
END //

DELIMITER ;
