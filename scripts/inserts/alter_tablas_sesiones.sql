-- ============================================================
-- alter_tablas_sesiones.sql
-- Añade soporte a "una sola sesión activa por cuenta" sobre una
-- base EXISTENTE, sin reconstruir el modelo completo.
--
-- Contenido:
--   A) Tabla t_sesiones (CREATE TABLE IF NOT EXISTS).
--   B) Triggers de auditoría para t_sesiones (INSERT/UPDATE).
--
-- Requisito: la función fun_audit_actor() debe existir (la crea
-- scripts/triggers/auditorias.sql). Si no existe, ejecuta antes:
--   mariadb -u USUARIO -p NOMBRE_BD < scripts/triggers/auditorias.sql
--
-- Ejecutar con:
--   mariadb -u USUARIO -p NOMBRE_BD < scripts/inserts/alter_tablas_sesiones.sql
-- ============================================================

CREATE TABLE IF NOT EXISTS t_sesiones (
    id_sesion     INT AUTO_INCREMENT,
    id_usuario    VARCHAR(20) NOT NULL UNIQUE,
    session_token CHAR(64) NOT NULL,
    usr_insert    VARCHAR(255),
    fec_insert    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    usr_update    VARCHAR(255),
    fec_update    DATETIME,
    usr_delete    VARCHAR(255),
    fec_delete    DATETIME,
    PRIMARY KEY (id_sesion),
    FOREIGN KEY (id_usuario) REFERENCES t_usuarios(id_usuario)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

DELIMITER //

CREATE OR REPLACE TRIGGER tri_audit_sesiones_ins
BEFORE INSERT ON t_sesiones
FOR EACH ROW
BEGIN
    SET NEW.usr_insert = fun_audit_actor();
    SET NEW.fec_insert = CURRENT_TIMESTAMP;
END//

CREATE OR REPLACE TRIGGER tri_audit_sesiones_upd
BEFORE UPDATE ON t_sesiones
FOR EACH ROW
BEGIN
    SET NEW.usr_update = fun_audit_actor();
    SET NEW.fec_update = CURRENT_TIMESTAMP;
END//

DELIMITER ;
