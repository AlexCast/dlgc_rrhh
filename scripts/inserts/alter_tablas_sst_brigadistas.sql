-- =====================================================================
-- Añade 'BRIGADISTAS' como tercer tipo de comité en t_sst_comite_miembros.
--
-- Solo reemplaza el CHECK de tipo_comite (no agrega columnas ni tablas).
--
-- IMPORTANTE (MariaDB): el CHECK original está declarado a nivel de
-- columna, por lo que NO se puede eliminar con DROP CONSTRAINT
-- (error 1091). En MariaDB ese tipo de CHECK se reemplaza con
-- MODIFY COLUMN.
--
-- Aplicar sobre una base de datos existente ANTES de desplegar los cambios
-- PHP (si no, el CHECK seguirá rechazando el valor 'BRIGADISTAS').
-- =====================================================================

ALTER TABLE t_sst_comite_miembros
    MODIFY COLUMN tipo_comite VARCHAR(30) NOT NULL
        CHECK (tipo_comite IN ('COPASST', 'COMITE_CONVIVENCIA', 'BRIGADISTAS'));
