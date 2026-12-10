-- =====================================================================
-- Corrige el ancho de t_sst_buzon_quejas.estado.
--
-- El estado 'AMPLIACION_SOLICITADA' mide 21 caracteres, pero la columna
-- se creó como VARCHAR(20). Con STRICT_TRANS_TABLES el UPDATE falla con
-- "Data too long for column 'estado'" y fun_solicitar_ampliacion_sst_queja
-- lo enmascara como "Ocurrió un error al solicitar la ampliación."
--
-- Idempotente: se puede reaplicar sin riesgo. El CHECK de estado
-- (chk_sst_buzon_quejas_estado) es de nivel de tabla y se conserva.
-- =====================================================================

ALTER TABLE t_sst_buzon_quejas
    MODIFY COLUMN estado VARCHAR(30) NOT NULL DEFAULT 'RECIBIDA';
