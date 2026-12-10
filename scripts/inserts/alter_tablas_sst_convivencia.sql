-- =====================================================================
-- Migración del Buzón SST al formato FRCCL-SST (Comité de Convivencia
-- Laboral, Versión 0).
--
-- Se ejecuta UNA sola vez sobre una base de datos existente. NO es
-- idempotente: si se vuelve a ejecutar fallará con "Duplicate column".
-- Orden de despliegue en producción:
--   1. Este archivo (ALTER + UPDATE + nueva tabla).
--   2. scripts/triggers/sst_convivencia.sql (triggers de validación).
--   3. scripts/triggers/auditorias.sql (recrear triggers de auditoría;
--      incluye los nuevos tri_audit_sst_buzon_evidencias_*).
--   4. rebuild_functions.ps1 (recrea funciones/procedimientos).
-- =====================================================================

-- ---------------------------------------------------------------------
-- 1. Columnas del encabezado FRCCL-SST + campos discriminados Queja /
--    Sugerencia + gestión de ampliación del Comité.
--    Se agregan al final de la tabla para no alterar el orden existente.
-- ---------------------------------------------------------------------
ALTER TABLE t_sst_buzon_quejas
    ADD COLUMN nombre_completo           VARCHAR(150) NOT NULL DEFAULT '',
    ADD COLUMN correo                    VARCHAR(40)  NOT NULL DEFAULT '',
    ADD COLUMN dependencia               VARCHAR(30)  NOT NULL DEFAULT '',
    ADD COLUMN cargo                     VARCHAR(50)  NOT NULL DEFAULT '',
    ADD COLUMN fec_diligenciamiento      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ADD COLUMN firma_electronica         BOOLEAN      NOT NULL DEFAULT FALSE,
    ADD COLUMN hechos_sujeto             TEXT NULL,
    ADD COLUMN hechos_tiempo             TEXT NULL,
    ADD COLUMN hechos_modo               TEXT NULL,
    ADD COLUMN hechos_lugar              TEXT NULL,
    ADD COLUMN hechos_detalles           TEXT NULL,
    ADD COLUMN has_evidence              BOOLEAN      NOT NULL DEFAULT FALSE,
    ADD COLUMN pruebas_descripcion       TEXT NULL,
    ADD COLUMN sugerencia_prevencion     TEXT NULL,
    ADD COLUMN sugerencia_correccion     TEXT NULL,
    ADD COLUMN ampliacion_solicitada     BOOLEAN      NOT NULL DEFAULT FALSE,
    ADD COLUMN ampliacion_motivo         TEXT NULL,
    ADD COLUMN ampliacion_respuesta      TEXT NULL,
    ADD COLUMN fec_ampliacion            DATETIME NULL,
    ADD COLUMN fec_ampliacion_respuesta  DATETIME NULL;

-- La descripción solo se usa en Reclamo/Denuncia; en Queja/Sugerencia queda NULL.
ALTER TABLE t_sst_buzon_quejas
    MODIFY COLUMN descripcion TEXT NULL;

-- ---------------------------------------------------------------------
-- 2. Eliminar el CHECK anterior de 'estado'. En MariaDB los CHECK inline
--    no se reemplazan con MODIFY COLUMN, así que se descubre su nombre y
--    se elimina explícitamente antes de migrar los valores.
-- ---------------------------------------------------------------------
SET @sst_chk = (
    SELECT CONSTRAINT_NAME
    FROM information_schema.CHECK_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 't_sst_buzon_quejas'
      AND CHECK_CLAUSE LIKE '%estado%'
    LIMIT 1
);
SET @sst_chk_sql = IF(@sst_chk IS NULL, 'SELECT 1',
    CONCAT('ALTER TABLE `t_sst_buzon_quejas` DROP CONSTRAINT `', @sst_chk, '`'));
PREPARE sst_chk_stmt FROM @sst_chk_sql;
EXECUTE sst_chk_stmt;
DEALLOCATE PREPARE sst_chk_stmt;

-- ---------------------------------------------------------------------
-- 3. Mapeo de estados legacy a los estados oficiales del formato.
--    Las cancelaciones se conservan tal cual. Se hace ANTES de agregar
--    el nuevo CHECK para que la validación de datos existentes pase.
-- ---------------------------------------------------------------------
UPDATE t_sst_buzon_quejas SET estado = 'RECIBIDA'     WHERE estado = 'PENDIENTE';
UPDATE t_sst_buzon_quejas SET estado = 'EN_REVISION'  WHERE estado = 'EN PROCESO';
UPDATE t_sst_buzon_quejas SET estado = 'CERRADA'      WHERE estado = 'RESUELTO';

-- ---------------------------------------------------------------------
-- 4. Nuevo CHECK de estado (4 oficiales + cancelaciones conservadas) y
--    nuevo valor por defecto.
-- ---------------------------------------------------------------------
ALTER TABLE t_sst_buzon_quejas
    MODIFY COLUMN estado VARCHAR(20) NOT NULL DEFAULT 'RECIBIDA',
    ADD CONSTRAINT chk_sst_buzon_quejas_estado
        CHECK (estado IN ('RECIBIDA', 'EN_REVISION', 'AMPLIACION_SOLICITADA', 'CERRADA', 'CANCELADO_USUARIO', 'CANCELADO_ENCARGADO'));

-- ---------------------------------------------------------------------
-- 5. Backfill de la instantánea del encabezado para filas existentes.
-- ---------------------------------------------------------------------
UPDATE t_sst_buzon_quejas q
LEFT JOIN t_usuarios u
       ON u.id_usuario = q.id_usuario
LEFT JOIN t_contratos_empleados c
       ON c.id_usuario = q.id_usuario
      AND c.fecha_fin_puesto IS NULL
      AND c.fec_delete IS NULL
LEFT JOIN t_areas a
       ON a.id_area = c.id_area
   SET q.nombre_completo = CONCAT_WS(' ',
            u.primer_nombre,
            NULLIF(u.segundo_nombre, ''),
            u.primer_apellido,
            NULLIF(u.segundo_apellido, '')),
       q.correo = COALESCE(u.correo, ''),
       q.dependencia = COALESCE(a.nombre_area, ''),
       q.cargo = COALESCE(c.puesto, ''),
       q.fec_diligenciamiento = COALESCE(q.fec_insert, CURRENT_TIMESTAMP);

-- ---------------------------------------------------------------------
-- 6. Tabla hija 1:N para los archivos de prueba subidos a Cloudflare R2.
--    Espejo de t_permisos_evidencias, con FK al buzón.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS t_sst_buzon_evidencias (
    id_evidencia    INT AUTO_INCREMENT,
    id_queja        INT NOT NULL,
    proveedor       VARCHAR(20)  NOT NULL DEFAULT 'R2' CHECK (proveedor IN ('R2', 'NULL')),
    storage_key     VARCHAR(255) NOT NULL,
    url_publica     VARCHAR(500),
    nombre_original VARCHAR(255) NOT NULL,
    mime_type       VARCHAR(100) NOT NULL CHECK (mime_type IN ('image/jpeg', 'image/png', 'image/webp', 'application/pdf')),
    tamano_bytes    INT NOT NULL CHECK (tamano_bytes > 0 AND tamano_bytes <= 10485760),
    usr_insert      VARCHAR(255) NOT NULL,
    fec_insert      DATETIME NOT NULL,
    usr_update      VARCHAR(255),
    fec_update      DATETIME,
    usr_delete      VARCHAR(255),
    fec_delete      DATETIME,
    PRIMARY KEY (id_evidencia),
    FOREIGN KEY (id_queja) REFERENCES t_sst_buzon_quejas(id_queja)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE INDEX idx_sst_buzon_evidencias_queja ON t_sst_buzon_evidencias(id_queja);
