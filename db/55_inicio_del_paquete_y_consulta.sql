-- =====================================================================
--  55 · DESDE CUÁNDO CUENTA EL PAQUETE, Y QUÉ PASA CON LA CONSULTA
--
--  La primera consulta se cobra aparte (por ejemplo S/ 50). Después el
--  paciente toma un paquete de 10, y hay dos casos que el sistema no
--  distinguía:
--    · la consulta se pagó aparte → 1 consulta + 10 sesiones = 11
--      atenciones; el paquete empieza DESPUÉS de la consulta.
--    · se decidió en la consulta → la consulta es la 1ª de las 10 y lo
--      que pagó por ella abona al paquete.
--  Lo decide la psicóloga al armar el plan y queda escrito aquí:
--  `inicio` es la fecha desde la que cuenta el paquete (la regla de
--  `cortesDePaquete()`: lo de ese día en adelante es del paquete) y
--  `consulta_aparte` dice cuál de los dos casos fue, para leerlo después.
--  Se puede correr dos veces. Solo en la base del centro.
-- =====================================================================
SET @t := 'planes_sugeridos';

SET @c := 'inicio';
SET @q := IF((SELECT COUNT(*) FROM information_schema.columns
               WHERE table_schema = DATABASE() AND table_name = @t AND column_name = @c) = 0,
  'ALTER TABLE planes_sugeridos ADD COLUMN inicio DATE NULL AFTER precio',
  'SELECT 1');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;

SET @c := 'consulta_aparte';
SET @q := IF((SELECT COUNT(*) FROM information_schema.columns
               WHERE table_schema = DATABASE() AND table_name = @t AND column_name = @c) = 0,
  'ALTER TABLE planes_sugeridos ADD COLUMN consulta_aparte TINYINT(1) NULL AFTER inicio',
  'SELECT 1');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;

-- ---------- Comprobación (debe decir 2) ----------
SELECT COUNT(*) AS columnas_nuevas FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'planes_sugeridos'
   AND column_name IN ('inicio','consulta_aparte');
