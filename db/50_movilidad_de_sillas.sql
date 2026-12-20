-- =====================================================================
--  50 · CUÁNTO COBRAR POR LLEVAR LAS SILLAS
--
--  La movilidad se ponía a ojo. Con el punto de partida (dónde están las
--  sillas) y la ubicación del cliente se mide la distancia por calles, y
--  con la tarifa del centro sale un monto sugerido, siempre editable.
--
--  movilidad_base y movilidad_km nacen vacías a propósito: cuánto cuesta
--  salir y cuánto el kilómetro lo sabe el centro, no el programa.
--
--  Se puede correr dos veces. Va solo en la base del centro.
-- =====================================================================
SET @hay := (SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'alquiler_sillas_config' AND column_name = 'origen_texto');
SET @sql := IF(@hay = 0, 'ALTER TABLE alquiler_sillas_config
  ADD COLUMN origen_texto   VARCHAR(500)  NULL COMMENT ''De donde salen las sillas; vacio = la direccion del centro'',
  ADD COLUMN origen_lat     DECIMAL(10,7) NULL,
  ADD COLUMN origen_lng     DECIMAL(10,7) NULL,
  ADD COLUMN movilidad_base DECIMAL(8,2)  NULL COMMENT ''Lo que se cobra solo por salir'',
  ADD COLUMN movilidad_km   DECIMAL(8,2)  NULL COMMENT ''Por cada km entre el local y el cliente; cubre llevar y recoger''', 'DO 0');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;
