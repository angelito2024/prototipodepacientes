-- ============================================================
--  35 · La tarifa al profesional distingue presencial de virtual
-- ============================================================
--  Al profesional no se le paga lo mismo por una sesión presencial que
--  por una virtual: en la presencial pone el traslado y el consultorio
--  ocupa una hora de sala. La ficha de cada profesional ya lo distinguía
--  (pago_virtual y pago_presencial, que es de donde sale el cálculo de lo
--  que se le debe), pero la TARIFA del centro —la que dice cuánto paga el
--  centro por una sesión, antes de contratar a nadie— solo tenía un
--  precio. Así que decía «S/ 20 por sesión» mientras la ficha de la
--  psicóloga decía 18 en virtual, y las dos cifras convivían sin que
--  nadie supiera cuál era el acuerdo.
--
--  Esto NO cambia ningún cálculo: lo que se le debe a cada profesional
--  sigue saliendo de SU ficha, que es el acuerdo con esa persona. La
--  tarifa es el valor de referencia del centro, el que se propone al
--  contratar y con el que se compara después.
--
--  Repetible: se puede cargar dos veces sin romper nada.
-- ============================================================

USE centro_psicologico;

SET @hay := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'servicios' AND COLUMN_NAME = 'precio_presencial'
);
SET @sql := IF(@hay = 0,
  'ALTER TABLE servicios
     ADD COLUMN precio_presencial DECIMAL(12,2) NULL AFTER precio,
     ADD COLUMN precio_virtual    DECIMAL(12,2) NULL AFTER precio_presencial,
     ADD COLUMN precio_colegio    DECIMAL(12,2) NULL AFTER precio_virtual',
  'SELECT ''servicios.precio_presencial ya existe''');
PREPARE p FROM @sql; EXECUTE p; DEALLOCATE PREPARE p;


-- ---------- Comprobación ----------
SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'servicios'
   AND COLUMN_NAME IN ('precio', 'precio_presencial', 'precio_virtual', 'precio_colegio')
 ORDER BY ORDINAL_POSITION;
