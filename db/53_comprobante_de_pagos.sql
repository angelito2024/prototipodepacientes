-- =====================================================================
--  53 · CADA PAGO CON SU COMPROBANTE
--
--  El pago se registraba, pero el papel que se le entregó al paciente
--  —el recibo de este sistema o la boleta/factura electrónica de SUNAT—
--  no quedaba en ninguna parte. Ahora cada pago puede llevar el archivo,
--  de qué tipo es y su número (B001-00123). Mientras no tenga nada, la
--  pantalla lo marca «Comprobante pendiente».
--  Se puede correr dos veces: cada columna se agrega solo si falta.
-- =====================================================================
SET @t := 'pagos';

SET @c := 'comprobante_archivo_id';
SET @q := IF((SELECT COUNT(*) FROM information_schema.columns
               WHERE table_schema = DATABASE() AND table_name = @t AND column_name = @c) = 0,
  'ALTER TABLE pagos ADD COLUMN comprobante_archivo_id BIGINT UNSIGNED NULL AFTER numero_recibo',
  'SELECT 1');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;

SET @c := 'comprobante_tipo';
SET @q := IF((SELECT COUNT(*) FROM information_schema.columns
               WHERE table_schema = DATABASE() AND table_name = @t AND column_name = @c) = 0,
  'ALTER TABLE pagos ADD COLUMN comprobante_tipo VARCHAR(30) NULL AFTER comprobante_archivo_id',
  'SELECT 1');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;

SET @c := 'comprobante_numero';
SET @q := IF((SELECT COUNT(*) FROM information_schema.columns
               WHERE table_schema = DATABASE() AND table_name = @t AND column_name = @c) = 0,
  'ALTER TABLE pagos ADD COLUMN comprobante_numero VARCHAR(40) NULL AFTER comprobante_tipo',
  'SELECT 1');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;
