-- ============================================================
--  36 · Un paquete puede quedar en espera
-- ============================================================
--  Un paciente deja de venir y deja de contestar. No se le dio de alta
--  —no terminó el tratamiento— pero tampoco se le puede dar por perdido:
--  pagó por adelantado sesiones que no recibió, y puede volver en dos
--  meses.
--
--  Hasta ahora solo había dos salidas, y ninguna servía:
--
--    · Dejarlo ACTIVO: sigue figurando entre los que están en
--      tratamiento, sale en las alertas de seguimiento todas las semanas,
--      y el consultorio cuenta con sesiones que nadie va a usar.
--    · CERRARLO: obliga a decidir hoy qué pasa con lo que pagó, cuando
--      la respuesta honesta es «todavía no se sabe». Y un paquete
--      cerrado por abandono es difícil de reabrir si la persona vuelve.
--
--  «En espera» es la tercera salida: el paquete sigue existiendo con su
--  dinero y sus sesiones intactas, pero deja de reclamar atención. No es
--  un cierre: es reconocer que la relación está pausada.
--
--  Lo que NO hace: no toca el dinero. Lo que la persona pagó de más
--  sigue siendo suyo y lo que debe se le sigue debiendo. Esa decisión se
--  toma al cerrar, no al pausar.
--
--  Repetible: se puede cargar dos veces sin romper nada.
-- ============================================================

USE centro_psicologico;

-- ---------- 1. El estado nuevo ----------
--  Va al final del ENUM a propósito: MySQL guarda el índice, así que
--  meterlo en medio recolocaría los valores de las filas existentes.
SET @ya := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'paciente_paquetes'
     AND COLUMN_NAME = 'estado'
     AND COLUMN_TYPE LIKE '%En espera%'
);
SET @sql := IF(@ya = 0,
  'ALTER TABLE paciente_paquetes
     MODIFY COLUMN estado ENUM(''Activo'',''Cerrado'',''Anulado'',''En espera'')
     NOT NULL DEFAULT ''Activo''',
  'SELECT ''el estado En espera ya existe''');
PREPARE p FROM @sql; EXECUTE p; DEALLOCATE PREPARE p;


-- ---------- 2. Desde cuándo, y por qué ----------
--  Sin la fecha no se puede saber si lleva tres semanas o siete meses,
--  que es justo lo que decide si todavía tiene sentido esperar.
SET @hay := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'paciente_paquetes' AND COLUMN_NAME = 'en_espera_desde'
);
SET @sql := IF(@hay = 0,
  'ALTER TABLE paciente_paquetes
     ADD COLUMN en_espera_desde DATE NULL AFTER fecha_cierre,
     ADD COLUMN en_espera_nota VARCHAR(255) NULL AFTER en_espera_desde',
  'SELECT ''en_espera_desde ya existe''');
PREPARE p FROM @sql; EXECUTE p; DEALLOCATE PREPARE p;


-- ---------- Comprobación ----------
SELECT COLUMN_TYPE AS estados_posibles
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE()
   AND TABLE_NAME = 'paciente_paquetes' AND COLUMN_NAME = 'estado';

SELECT COLUMN_NAME, COLUMN_TYPE
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE()
   AND TABLE_NAME = 'paciente_paquetes'
   AND COLUMN_NAME IN ('en_espera_desde', 'en_espera_nota');
