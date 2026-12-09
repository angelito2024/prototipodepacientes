-- ============================================================
--  48 · La cita dice quién la refirió, y lleva su observación
-- ============================================================
--  Un niño que llega mandado por el colegio del convenio, un adulto que
--  viene recomendado por otro paciente, una derivación de un médico: eso
--  dice de dónde sale el trabajo del centro, y sin anotarlo no hay forma
--  de saber qué convenio rinde y cuál no. «Referido por» va en su propia
--  columna —corta, para poder contarla en las estadísticas— y aparte una
--  observación libre para lo que no es de nadie más.
--
--  `referencia` NO sirve para esto: es la referencia de la dirección de
--  una atención a domicilio («portón azul, frente al parque»).
--
--  Repetible: se puede cargar dos veces sin romper nada.
-- ============================================================

USE centro_psicologico;

SET @hay := (SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'citas' AND COLUMN_NAME = 'referido_por');
SET @sql := IF(@hay = 0,
  'ALTER TABLE citas ADD COLUMN referido_por VARCHAR(150) NULL AFTER tipo_paciente,
                     ADD COLUMN observacion  VARCHAR(500) NULL AFTER referido_por',
  'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SELECT COUNT(*) AS columnas_nuevas FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'citas'
   AND COLUMN_NAME IN ('referido_por', 'observacion');
