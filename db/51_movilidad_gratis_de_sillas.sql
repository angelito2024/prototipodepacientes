-- =====================================================================
--  51 · MOVILIDAD GRATIS HASTA CIERTOS KM
--
--  «Gratis» llama más clientes que un descuento. El gancho tiene borde:
--  hasta cuántos km y desde cuántas sillas. Parte del costo se recupera
--  en el precio por silla; pasado el límite se cobran solo los km extra.
--  Vacío = no hay movilidad gratis.
--
--  Se puede correr dos veces. Va solo en la base del centro, tras la 50.
-- =====================================================================
SET @hay := (SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'alquiler_sillas_config' AND column_name = 'movilidad_gratis_km');
SET @sql := IF(@hay = 0, 'ALTER TABLE alquiler_sillas_config
  ADD COLUMN movilidad_gratis_km     DECIMAL(5,1)      NULL COMMENT ''Gratis hasta esta distancia'',
  ADD COLUMN movilidad_gratis_sillas SMALLINT UNSIGNED NULL COMMENT ''Gratis desde esta cantidad de sillas''', 'DO 0');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;
