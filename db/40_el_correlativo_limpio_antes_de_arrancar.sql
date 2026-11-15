-- ============================================================
--  40 · El correlativo limpio, antes de arrancar
-- ============================================================
--  Los códigos de atención se rellenaron cuando la columna se creó, y
--  quedaron **fuera de orden**: 74 de los 84 no corresponden a la
--  posición que les toca por fecha. A-2026-00001 no es la primera
--  atención del centro, sino una cualquiera. Y los recibos de pago
--  estaban todos vacíos: los 37 pagos sin número, porque el numerador se
--  programó después de que esos pagos ya estuvieran cargados.
--
--  Esto se arregla AHORA y no después porque **nada de esto ha salido
--  todavía**: ningún paciente tiene en la mano un papel con uno de estos
--  números. Renumerar es gratis hoy y es imposible mañana — un
--  comprobante entregado con un número fija ese número para siempre, y
--  cambiarlo pondría el mismo papel sobre dos atenciones distintas.
--
--  Dos criterios, los dos de CLAUDE.md:
--
--  * El orden es el de **cuándo ocurrió**, no el de cuándo se cargó. El
--    correlativo se lee como la historia del centro: la primera atención
--    es la del 5 de agosto, aunque se haya escrito en el sistema en
--    octubre.
--  * El año es el **del hecho**: el de la atención para el código, el del
--    pago para el recibo. Una sesión de 2025 cargada hoy sigue siendo
--    A-2025-…, y un recibo es de cuando se entregó la plata.
--
--  Las dos columnas tienen índice único (`uq_cita_codigo`,
--  `uq_pago_recibo`), así que renumerar en una sola pasada choca contra
--  valores que todavía no se han movido. Por eso va en dos: primero a un
--  valor temporal único por fila, después al definitivo.
--
--  Repetible: se puede cargar dos veces. La segunda vez vuelve a dejar
--  exactamente los mismos números, porque el orden no depende de los
--  valores viejos sino de las fechas.
-- ============================================================

USE centro_psicologico;

-- ---------- 1. Los códigos de atención ----------
--
-- Solo las atenciones que ya tienen código y las completadas: una cita
-- cancelada no es una prestación y no debe gastarse un número, que es la
-- regla de siempre. Las que hoy tienen código son todas completadas, así
-- que el conjunto no cambia; el criterio queda escrito igual para cuando
-- se vuelva a correr.

-- Paso 1: a un valor temporal, para que el único no estorbe.
UPDATE citas
   SET codigo_atencion = CONCAT('TMP-', id)
 WHERE eliminado_en IS NULL
   AND codigo_atencion IS NOT NULL;

-- Paso 2: el definitivo, por año de la atención y en orden de fecha.
SET @anio := '';
SET @n := 0;

UPDATE citas c
  JOIN (
    SELECT id,
           CONCAT('A-', YEAR(inicio), '-',
                  LPAD(ROW_NUMBER() OVER (PARTITION BY YEAR(inicio)
                                          ORDER BY inicio, id), 5, '0')) AS codigo
      FROM citas
     WHERE eliminado_en IS NULL
       AND codigo_atencion IS NOT NULL
  ) t ON t.id = c.id
   SET c.codigo_atencion = t.codigo;


-- ---------- 2. Los números de recibo ----------
--
-- Van a TODOS los pagos vivos, incluidos los 37 que estaban sin número:
-- un pago sin comprobante numerado no se puede buscar ni acreditar, y
-- este es el único momento en que se les puede poner uno sin mentir
-- sobre un papel ya entregado.
--
-- Los anulados quedan fuera a propósito: un pago anulado es un hecho que
-- se registró mal, y gastarle un número dejaría un hueco en la serie que
-- después hay que explicar.

UPDATE pagos
   SET numero_recibo = CONCAT('TMP-', id)
 WHERE anulado_en IS NULL;

UPDATE pagos p
  JOIN (
    SELECT id,
           CONCAT('R-', YEAR(fecha), '-',
                  LPAD(ROW_NUMBER() OVER (PARTITION BY YEAR(fecha)
                                          ORDER BY fecha, hora, id), 5, '0')) AS recibo
      FROM pagos
     WHERE anulado_en IS NULL
  ) t ON t.id = p.id
   SET p.numero_recibo = t.recibo;


-- ---------- 3. El surtidor sigue desde donde quedó ----------
--
-- Si el contador no se mueve, la próxima atención sacaría un número ya
-- usado y el INSERT reventaría contra el índice único. Se pone en el
-- máximo realmente asignado, por ámbito y por año.

INSERT INTO correlativos (ambito, periodo, ultimo)
SELECT 'atencion', CAST(YEAR(inicio) AS CHAR),
       MAX(CAST(SUBSTRING(codigo_atencion, 8) AS UNSIGNED))
  FROM citas
 WHERE eliminado_en IS NULL AND codigo_atencion LIKE 'A-%'
 GROUP BY CAST(YEAR(inicio) AS CHAR)
    ON DUPLICATE KEY UPDATE ultimo = VALUES(ultimo);

INSERT INTO correlativos (ambito, periodo, ultimo)
SELECT 'recibo', CAST(YEAR(fecha) AS CHAR),
       MAX(CAST(SUBSTRING(numero_recibo, 8) AS UNSIGNED))
  FROM pagos
 WHERE anulado_en IS NULL AND numero_recibo LIKE 'R-%'
 GROUP BY CAST(YEAR(fecha) AS CHAR)
    ON DUPLICATE KEY UPDATE ultimo = VALUES(ultimo);


-- ---------- Comprobación ----------
SELECT 'atenciones numeradas' AS que, COUNT(*) AS cuantas,
       MIN(codigo_atencion) AS primera, MAX(codigo_atencion) AS ultima
  FROM citas WHERE eliminado_en IS NULL AND codigo_atencion IS NOT NULL
UNION ALL
SELECT 'recibos numerados', COUNT(*), MIN(numero_recibo), MAX(numero_recibo)
  FROM pagos WHERE anulado_en IS NULL AND numero_recibo IS NOT NULL;

-- ¿Quedó alguno fuera de orden? Tiene que decir 0.
SELECT COUNT(*) AS atenciones_fuera_de_orden FROM (
  SELECT ROW_NUMBER() OVER (PARTITION BY YEAR(inicio) ORDER BY inicio, id) AS porFecha,
         CAST(SUBSTRING(codigo_atencion, 8) AS UNSIGNED) AS porCodigo
    FROM citas WHERE eliminado_en IS NULL AND codigo_atencion IS NOT NULL
) t WHERE porFecha <> porCodigo;

-- ¿Quedó algún temporal sin reemplazar? Tiene que decir 0.
SELECT (SELECT COUNT(*) FROM citas WHERE codigo_atencion LIKE 'TMP-%') AS citas_tmp,
       (SELECT COUNT(*) FROM pagos WHERE numero_recibo LIKE 'TMP-%') AS pagos_tmp;

SELECT ambito, periodo, ultimo FROM correlativos ORDER BY ambito, periodo;


-- ============================================================
--  4. La constancia de liquidación pasa a su propia serie
-- ============================================================
--  Hasta acá la liquidación a un profesional y el recibo de un paciente
--  compartían la letra R. Con los pagos numerados R-2026-00001..37, la
--  siguiente liquidación habría pedido R-2026-00002 —su contador estaba
--  en 1— y ese número ya existe en `pagos.numero_recibo`, que tiene
--  índice único: el guardado habría reventado.
--
--  Son dos documentos distintos, así que son dos series. L de
--  liquidación. La única que existe se renumera: salió a la psicóloga,
--  no a un paciente, y sigue siendo un papel interno.

UPDATE profesionales
   SET liquidaciones_json = JSON_SET(
         liquidaciones_json, '$[0].numero',
         CONCAT('L-',
                SUBSTRING(JSON_UNQUOTE(JSON_EXTRACT(liquidaciones_json, '$[0].fecha')), 1, 4),
                '-00001'))
 WHERE liquidaciones_json IS NOT NULL
   AND JSON_LENGTH(liquidaciones_json) = 1
   AND JSON_UNQUOTE(JSON_EXTRACT(liquidaciones_json, '$[0].numero')) LIKE 'R-%';

-- El contador de la serie nueva arranca donde quedó el viejo, así la
-- próxima liquidación saca L-2026-00002 y no repite la que ya existe.
-- El SELECT se materializa en una subconsulta con alias: leer y escribir
-- la misma tabla en un INSERT ... SELECT deja `ultimo` ambiguo entre la
-- fila que se lee y la que se actualiza (error 1052).
INSERT INTO correlativos (ambito, periodo, ultimo)
SELECT 'liquidacion', v.periodo, v.ultimo
  FROM (SELECT periodo, ultimo FROM correlativos WHERE ambito = 'recibo_prof') v
    ON DUPLICATE KEY UPDATE ultimo = GREATEST(correlativos.ultimo, v.ultimo);

SELECT JSON_UNQUOTE(JSON_EXTRACT(liquidaciones_json, '$[0].numero')) AS constancia_de_liquidacion
  FROM profesionales WHERE liquidaciones_json IS NOT NULL;
SELECT ambito, periodo, ultimo FROM correlativos ORDER BY ambito, periodo;
