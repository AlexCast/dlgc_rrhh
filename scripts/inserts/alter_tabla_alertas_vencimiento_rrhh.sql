CREATE TABLE IF NOT EXISTS t_alertas_vencimiento_rrhh (
    id_alerta          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tipo_evento        ENUM('CONTRATO', 'EGRESO') NOT NULL,
    id_referencia      VARCHAR(20) NOT NULL,
    id_destinatario    VARCHAR(20) NOT NULL,
    fecha_objetivo     DATE NOT NULL,
    dias_anticipacion  TINYINT UNSIGNED NOT NULL,
    estado             ENUM('PENDIENTE', 'ENVIADO', 'CANCELADO', 'VENCIDO') NOT NULL DEFAULT 'PENDIENTE',
    intentos           SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    ultimo_error       VARCHAR(1000),
    fec_ultimo_intento DATETIME,
    fec_envio          DATETIME,
    fec_insert         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    fec_update         DATETIME,
    PRIMARY KEY (id_alerta),
    UNIQUE KEY uq_alerta_vencimiento_destinatario (
        tipo_evento,
        id_referencia,
        id_destinatario,
        fecha_objetivo,
        dias_anticipacion
    ),
    KEY idx_alerta_vencimiento_estado_fecha (estado, fecha_objetivo),
    CONSTRAINT chk_alerta_vencimiento_anticipacion CHECK (dias_anticipacion IN (0, 1, 3)),
    CONSTRAINT fk_alerta_vencimiento_destinatario
        FOREIGN KEY (id_destinatario) REFERENCES t_usuarios(id_usuario)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
