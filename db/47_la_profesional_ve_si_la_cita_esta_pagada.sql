-- ============================================================
--  47 · La profesional ve si cada cita está pagada (sin montos)
-- ============================================================
--  La psicóloga no ve los pagos —son de administración—, pero sí
--  necesita saber, cita por cita, si el paciente ya pagó: «primero se
--  paga y después se atiende». Su panel no tiene con qué calcularlo, así
--  que lo calcula el panel de quien ve los pagos (`estadoCobroDeCita`,
--  la única cuenta que el centro da por buena) y lo publica aquí junto
--  con las deudas (db/42). A ella le llega solo sí o no: verde o rojo,
--  nunca el monto ni el saldo.
--
--  Una fila por cita pagada; lo que no está, no está pagado. La
--  publicación reemplaza la foto entera, como `paciente_deuda`.
--
--  Repetible: se puede cargar dos veces sin romper nada.
-- ============================================================

USE centro_psicologico;

CREATE TABLE IF NOT EXISTS cita_pagada (
  cita_id        BIGINT UNSIGNED NOT NULL,
  calculado_en   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (cita_id),
  CONSTRAINT fk_cpagada_cita FOREIGN KEY (cita_id)
    REFERENCES citas (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SELECT COUNT(*) AS tabla_lista FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cita_pagada';
