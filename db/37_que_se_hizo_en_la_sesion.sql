-- ============================================================
--  37 · Qué se hizo en la sesión, además de lo que se escribió
-- ============================================================
--  La nota SOAP cuenta lo que pasó —qué trajo el paciente, qué se
--  observó, qué se concluyó, qué se planea—, y eso es el registro
--  clínico. Pero en una sesión pasan además cosas concretas que después
--  hay que poder buscar: se aplicó una prueba, se le entregó material,
--  se dejó una tarea para la casa, se derivó a otro profesional.
--
--  Hoy eso o no se anota, o se anota suelto dentro del texto del plan.
--  Buscar «¿a quién le apliqué el C.A.R.S. este año?» leyendo párrafos
--  no es buscar: es releer la historia entera.
--
--  Va en JSON y no en columnas sueltas a propósito: la lista de cosas
--  que pueden pasar en una sesión crece —mañana será «se coordinó con
--  el colegio» o «se citó al apoderado»— y cada una no merece una
--  migración. Lo que sí es fijo son las cuatro de ahora.
--
--  Repetible: se puede cargar dos veces sin romper nada.
-- ============================================================

USE centro_psicologico;

SET @hay := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'hc_evoluciones' AND COLUMN_NAME = 'actividades'
);
SET @sql := IF(@hay = 0,
  'ALTER TABLE hc_evoluciones ADD COLUMN actividades JSON NULL AFTER plan',
  'SELECT ''hc_evoluciones.actividades ya existe''');
PREPARE p FROM @sql; EXECUTE p; DEALLOCATE PREPARE p;


-- ---------- Comprobación ----------
SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE()
   AND TABLE_NAME = 'hc_evoluciones'
   AND COLUMN_NAME IN ('cita_id', 'plan', 'actividades')
 ORDER BY ORDINAL_POSITION;
