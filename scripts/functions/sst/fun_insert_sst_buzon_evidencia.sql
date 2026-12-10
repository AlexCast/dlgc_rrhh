DELIMITER //

CREATE OR REPLACE FUNCTION fun_insert_sst_buzon_evidencia(
    wid_queja INT,
    wproveedor VARCHAR(20),
    wstorage_key VARCHAR(255),
    wurl_publica VARCHAR(500),
    wnombre_original VARCHAR(255),
    wmime_type VARCHAR(100),
    wtamano_bytes INT
) RETURNS VARCHAR(255)
BEGIN
    DECLARE EXIT HANDLER FOR SQLSTATE '23000' RETURN 'No existe la queja indicada.';
    DECLARE EXIT HANDLER FOR SQLEXCEPTION RETURN 'El tipo de archivo o tamaño no cumple las reglas permitidas, u ocurrió un error.';

    IF wid_queja IS NULL OR wid_queja <= 0 THEN
        RETURN 'El ID de la queja no es válido.';
    END IF;

    IF wstorage_key IS NULL OR TRIM(wstorage_key) = '' THEN
        RETURN 'La referencia del archivo (storage_key) es obligatoria.';
    END IF;

    INSERT INTO t_sst_buzon_evidencias (
        id_queja,
        proveedor,
        storage_key,
        url_publica,
        nombre_original,
        mime_type,
        tamano_bytes
    )
    VALUES (
        wid_queja,
        COALESCE(UPPER(TRIM(wproveedor)), 'R2'),
        TRIM(wstorage_key),
        wurl_publica,
        wnombre_original,
        wmime_type,
        wtamano_bytes
    );

    RETURN 'Evidencia registrada correctamente.';
END //

DELIMITER ;
