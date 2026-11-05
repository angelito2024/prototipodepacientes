-- ============================================================
--  33 · El pago al profesional deja rastro en los dos lados
-- ============================================================
--  1. DESHACER UN PAGO TIENE QUE DESHACERLO ENTERO
--
--     Al pagarle a un profesional se anota un gasto en Finanzas, y está
--     bien: esa plata salió del centro. Pero el gasto se guardaba suelto,
--     sin decir de qué pago venía, así que al deshacer el pago —que se
--     hace cuando se registró por error, y por error se registra— la
--     pantalla avisaba: «el gasto anotado en Finanzas NO se borra:
--     revísalo si hace falta».
--
--     Eso es pedirle a una persona que se acuerde de entrar a otra
--     pestaña, encontrar el gasto correcto entre los del mes y borrarlo
--     a mano. Si no lo hace —y lo normal es no hacerlo— el centro queda
--     con un gasto que nunca ocurrió, el margen del mes sale más bajo de
--     lo que fue, y nadie lo descubre hasta que cuadra caja y le faltan
--     doscientos soles que nunca salieron.
--
--     `liquidacion_uid` ata el gasto al pago que lo generó. Deshacer el
--     pago borra su gasto, y solo ese.
--
--  2. EL NÚMERO DEL RECIBO
--
--     La constancia de pago salía numerada con un pedazo del
--     identificador interno: «N° P-4F2A9C». Eso no es un número de
--     recibo — no se puede dictar por teléfono, no dice de qué año es,
--     y dos recibos seguidos no se parecen en nada, así que nadie nota
--     si falta uno.
--
--     Los recibos usan el MISMO surtidor que los códigos de atención
--     (tabla `correlativos`, migración 30), con su propio ámbito. Por
--     eso aquella se hizo genérica: `ambito` + `periodo`. No hace falta
--     tabla nueva, solo una fila más.
--
--  Repetible: se puede cargar dos veces sin romper nada.
-- ============================================================

USE centro_psicologico;

-- ---------- 1. El gasto sabe de qué pago salió ----------
--  La columna va NULL a propósito: los gastos que no vienen de un pago a
--  profesional —el alquiler, la luz, los materiales— no tienen ninguna
--  liquidación que apuntar, y son la mayoría.
SET @hay := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'gastos' AND COLUMN_NAME = 'liquidacion_uid'
);
SET @sql := IF(@hay = 0,
  'ALTER TABLE gastos
     ADD COLUMN liquidacion_uid VARCHAR(32) NULL AFTER profesional_id,
     ADD INDEX ix_gastos_liquidacion (liquidacion_uid)',
  'SELECT ''gastos.liquidacion_uid ya existe''');
PREPARE p FROM @sql; EXECUTE p; DEALLOCATE PREPARE p;


-- ---------- 2. El surtidor de recibos ----------
--  No se crea nada: `correlativos` ya existe desde la migración 30 y es
--  genérica. Esto solo deja sembrado el ámbito para que el primer recibo
--  salga R-AAAA-00001 y no haya que tratar el caso «todavía no hay
--  ninguno» en el código.
--
--  El año es el del PAGO. Un recibo es de cuando se entregó la plata,
--  no de cuándo se atendió: por eso el ámbito se separa del de las
--  atenciones, que sí se numeran por el año en que ocurrieron.
--  Va con INSERT IGNORE y no con WHERE NOT EXISTS a propósito: comparar
--  un literal contra la columna choca de collation (la tabla es
--  utf8mb4_unicode_ci y el literal llega 0900_ai_ci) y la migración
--  revienta. La clave primaria (ambito, periodo) ya dice que no puede
--  haber dos, así que IGNORE hace exactamente lo que se quiere y sin
--  comparar texto.
INSERT IGNORE INTO correlativos (ambito, periodo, ultimo)
VALUES ('recibo_prof', CAST(YEAR(CURDATE()) AS CHAR), 0);


-- ---------- Comprobación ----------
SELECT 'gastos.liquidacion_uid' AS que,
       COUNT(*) AS existe
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE()
   AND TABLE_NAME = 'gastos' AND COLUMN_NAME = 'liquidacion_uid';

--  Los surtidores que hay, sin filtrar por texto por lo mismo de arriba.
SELECT ambito, periodo, ultimo FROM correlativos ORDER BY ambito, periodo;
