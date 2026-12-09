-- =====================================================================
--  44 · La agenda del otro consultorio
--
--  Carmen atiende también en otro centro (Consultorio Psicológico
--  Integral Creciendo Juntos). Sus horas allá no existían para este
--  sistema, así que nada impedía agendarle aquí una sesión a la misma
--  hora en que está atendiendo allá: el cruce se descubría el día de
--  la cita, con un paciente esperando en cada lado.
--
--  Esas atenciones van en una tabla APARTE y no como pacientes del
--  centro, a propósito:
--    · no son pacientes de MAGUSA: no tienen historia clínica aquí, ni
--      paquete, ni deuda con el centro, y no deben aparecer en sus
--      listas, alertas, mensajes ni reportes;
--    · lo que le pagan allá es plata suya, no del centro: si entrara en
--      `pagos` inflaría los ingresos de MAGUSA con dinero que nunca pasó
--      por su caja;
--    · se guarda lo mínimo —documento, nombre, fecha, hora y el pago—,
--      porque son datos de otro centro y aquí solo sirven para que su
--      agenda no se cruce y para que ella lleve su control.
--
--  Cada fila es de UNA profesional (`profesional_id`): solo ella la ve
--  entera. A quien administra el centro le llega como «hora ocupada en
--  otro consultorio», sin el nombre del paciente ni lo que pagó.
--
--  Solo la base del centro: la personal no tiene agenda.
--  Se puede repetir sin peligro.
--  Cargar con:  mysql --default-character-set=utf8mb4 -uroot < este.sql
-- =====================================================================

USE centro_psicologico;

CREATE TABLE IF NOT EXISTS atenciones_externas (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  uid             VARCHAR(32)  NOT NULL,
  profesional_id  BIGINT UNSIGNED NOT NULL
                  COMMENT 'La persona de la profesional: solo ella la ve entera',
  consultorio     VARCHAR(150) NOT NULL
                  COMMENT 'Dónde atiende: Creciendo Juntos, u otro que se agregue',
  documento       VARCHAR(20)  NULL,
  nombre          VARCHAR(200) NOT NULL,
  inicio          DATETIME     NOT NULL,
  duracion_min    SMALLINT UNSIGNED NOT NULL DEFAULT 60,
  fin             DATETIME GENERATED ALWAYS AS (inicio + INTERVAL duracion_min MINUTE) STORED,
  estado          ENUM('Programada','Atendida','Cancelada') NOT NULL DEFAULT 'Programada'
                  COMMENT 'Cancelada libera la hora',
  monto_pagado    DECIMAL(10,2) NULL
                  COMMENT 'Lo que el paciente le pagó a ella. Nulo = no registró pago',
  fecha_pago      DATE         NULL,
  observacion     VARCHAR(500) NULL
                  COMMENT 'A qué cuenta se lo pasó, o lo que ella quiera anotar',
  creado_en       TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actualizado_en  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  eliminado_en    DATETIME     NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ext_uid (uid),
  KEY ix_ext_prof_inicio (profesional_id, inicio),
  CONSTRAINT fk_ext_profesional FOREIGN KEY (profesional_id) REFERENCES personas (id),
  CONSTRAINT chk_ext_monto CHECK (monto_pagado IS NULL OR monto_pagado >= 0),
  CONSTRAINT chk_ext_duracion CHECK (duracion_min BETWEEN 10 AND 480)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
