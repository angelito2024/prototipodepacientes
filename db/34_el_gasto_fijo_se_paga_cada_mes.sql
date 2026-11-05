-- ============================================================
--  34 · El gasto fijo se paga todos los meses, y queda constancia
-- ============================================================
--  El alquiler, la luz, el internet y el teléfono se pagan sí o sí,
--  todos los meses. La pantalla los mostraba como una lista de montos
--  con una fecha al lado, y esa fecha era la del día que alguien los
--  registró: los cuatro decían «2026-09», en noviembre. No porque nadie
--  los haya pagado —se pagaron—, sino porque **no había dónde anotarlo**.
--
--  Eso deja dos preguntas sin respuesta, que son justo las que se hacen:
--  ¿ya pagué el alquiler de este mes? y ¿cuánto salió de verdad la luz
--  en octubre? La segunda importa más de lo que parece: un gasto fijo
--  tiene monto fijo en el papel, pero la luz de enero no es la de julio,
--  y si el sistema siempre resta el mismo número, el margen de cada mes
--  es una estimación disfrazada de dato.
--
--  `gasto_pagos` guarda un pago por gasto y por mes, con su fecha y su
--  monto real. La clave única (gasto_uid, periodo) es el candado: el
--  mismo mes no se puede pagar dos veces, y eso lo impide la base, no la
--  pantalla — esconder el botón no detiene a quien llame a la API.
--
--  `dia_vencimiento` es el día del mes en que toca pagarlo. Sale de la
--  fecha que cada gasto ya tenía, así que nadie tiene que volver a
--  escribirla.
--
--  Repetible: se puede cargar dos veces sin romper nada.
-- ============================================================

USE centro_psicologico;

-- ---------- 1. Qué día del mes vence ----------
SET @hay := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'gastos' AND COLUMN_NAME = 'dia_vencimiento'
);
SET @sql := IF(@hay = 0,
  'ALTER TABLE gastos ADD COLUMN dia_vencimiento TINYINT UNSIGNED NULL AFTER es_recurrente',
  'SELECT ''gastos.dia_vencimiento ya existe''');
PREPARE p FROM @sql; EXECUTE p; DEALLOCATE PREPARE p;


-- ---------- 2. Un pago por mes ----------
--  Se apunta al `uid` y no al `id` porque el panel trabaja con uid: es el
--  identificador que viaja en las dos direcciones. ON DELETE CASCADE
--  porque un pago de un gasto que ya no existe no se puede ni leer.
CREATE TABLE IF NOT EXISTS gasto_pagos (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  gasto_uid       VARCHAR(32)     NOT NULL,
  periodo         CHAR(7)         NOT NULL,   -- 2026-11
  fecha_pago      DATE            NOT NULL,
  monto           DECIMAL(12,2)   NOT NULL,
  nota            VARCHAR(255)        NULL,
  registrado_por  BIGINT UNSIGNED     NULL,
  creado_en       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  -- El candado: el mismo mes no se paga dos veces.
  UNIQUE KEY uk_gasto_periodo (gasto_uid, periodo),
  KEY ix_gasto_pagos_periodo (periodo),
  CONSTRAINT fk_gasto_pagos_gasto
    FOREIGN KEY (gasto_uid) REFERENCES gastos (uid) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------- 3. El día de vencimiento, de lo que ya había ----------
--  Cada gasto fijo ya traía una fecha; su día es el que venía usando.
UPDATE gastos
   SET dia_vencimiento = DAY(fecha_pago)
 WHERE es_recurrente = 1
   AND dia_vencimiento IS NULL
   AND fecha_pago IS NOT NULL;


-- ---------- 4. Lo ya pagado no se pierde ----------
--  La fecha que cada gasto fijo tenía registrada es la de un pago real
--  —alguien la escribió porque lo pagó—, así que ese mes queda como
--  pagado. Si no se sembrara, al abrir la pantalla los cuatro gastos
--  aparecerían debiendo todos los meses desde que existen, y lo primero
--  que haría cualquiera es volver a pagarlos.
INSERT IGNORE INTO gasto_pagos (gasto_uid, periodo, fecha_pago, monto, nota)
SELECT g.uid,
       DATE_FORMAT(g.fecha_pago, '%Y-%m'),
       g.fecha_pago,
       g.monto,
       'Registrado antes de que se llevaran los pagos por mes'
  FROM gastos g
 WHERE g.es_recurrente = 1
   AND g.anulado_en IS NULL
   AND g.fecha_pago IS NOT NULL;


-- ---------- Comprobación ----------
SELECT 'gastos.dia_vencimiento' AS que, COUNT(*) AS n
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE()
   AND TABLE_NAME = 'gastos' AND COLUMN_NAME = 'dia_vencimiento'
UNION ALL
SELECT 'tabla gasto_pagos', COUNT(*)
  FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gasto_pagos'
UNION ALL
SELECT 'pagos sembrados', COUNT(*) FROM gasto_pagos;

SELECT g.nombre, g.monto, g.dia_vencimiento, p.periodo, p.fecha_pago
  FROM gastos g
  LEFT JOIN gasto_pagos p ON p.gasto_uid = g.uid
 WHERE g.es_recurrente = 1 AND g.anulado_en IS NULL
 ORDER BY g.dia_vencimiento;
