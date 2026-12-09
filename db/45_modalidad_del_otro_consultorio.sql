-- =====================================================================
--  45 · La atención en otro consultorio dice si es presencial, virtual
--       o a domicilio
--
--  Luis: «no indica si es presencial o virtual o a domicilio». Para la
--  agenda no da igual: una sesión virtual se puede tomar desde la casa
--  justo después de otra, y una presencial o a domicilio exige llegar.
--  El aviso de Alertas («mañana tienes que ir a…») solo sirve si dice
--  adónde: por eso va también el lugar, que es el enlace si es virtual
--  o la dirección si es a domicilio.
--
--  Sin tildes en el ENUM a propósito (ver CLAUDE.md). Se puede repetir.
--  Cargar con:  mysql --default-character-set=utf8mb4 -uroot < este.sql
-- =====================================================================

USE centro_psicologico;

SET @hay := (SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = 'centro_psicologico'
                AND TABLE_NAME = 'atenciones_externas' AND COLUMN_NAME = 'modalidad');
SET @sql := IF(@hay = 0,
  'ALTER TABLE atenciones_externas
     ADD COLUMN modalidad ENUM(''Presencial'',''Virtual'',''Domicilio'') NOT NULL DEFAULT ''Presencial'' AFTER duracion_min,
     ADD COLUMN lugar VARCHAR(500) NULL COMMENT ''Enlace si es virtual, direccion si es a domicilio'' AFTER modalidad',
  'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
