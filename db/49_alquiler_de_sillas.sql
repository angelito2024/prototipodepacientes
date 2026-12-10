-- =====================================================================
--  49 · ALQUILER DE SILLAS
--
--  El centro alquila sus sillas para eventos. Es otro negocio, con la
--  misma razón social: la proforma y el recibo salen con el nombre, el
--  RUC y el logo del centro.
--
--  Lo que se guarda de cada pedido es lo que hace falta para cumplirlo:
--  quién lo pide (DNI, nombre, teléfono, correo), adónde se llevan
--  (distrito —casi siempre San Juan de Lurigancho—, dirección y la
--  ubicación de Google Maps, porque una dirección de SJL sin referencia
--  no se encuentra), cuántas, a cuánto cada una, si la movilidad se
--  cobra o va gratis, y de qué día a qué día están afuera.
--
--  El total se calcula en la base (cantidad × precio + movilidad) para
--  que la proforma, el recibo y las estadísticas no puedan decir tres
--  números distintos del mismo pedido.
--
--  Los pagos van en su propia tabla: lo normal es un adelanto para
--  separar y el saldo al entregar, y cada uno lleva su recibo y la foto
--  del comprobante que mandó el cliente.
--
--  Las sillas propias (70) son un dato, no una regla: si un día se pide
--  más de las que hay, el panel avisa cuántas faltan para conseguirlas,
--  no impide aceptar el pedido.
--
--  Solo la base del centro. Se puede repetir sin peligro.
--  Cargar con:  mysql --default-character-set=utf8mb4 -uroot < este.sql
-- =====================================================================

USE centro_psicologico;

CREATE TABLE IF NOT EXISTS alquiler_sillas (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  uid               VARCHAR(32)  NOT NULL,
  codigo            VARCHAR(20)  NULL
                    COMMENT 'AS-2026-00001: lo pone el servidor, va en la proforma',
  documento         VARCHAR(20)  NULL COMMENT 'DNI o RUC de quien pide',
  nombre            VARCHAR(200) NOT NULL,
  telefono          VARCHAR(30)  NULL,
  correo            VARCHAR(150) NULL,
  distrito          VARCHAR(100) NOT NULL DEFAULT 'San Juan de Lurigancho',
  direccion         VARCHAR(300) NULL,
  ubicacion         VARCHAR(500) NULL
                    COMMENT 'Enlace de Google Maps o coordenadas, para llegar sin perderse',
  cantidad          SMALLINT UNSIGNED NOT NULL,
  precio_unitario   DECIMAL(8,2) NOT NULL,
  entrega           ENUM('Llevamos','Recoge') NOT NULL DEFAULT 'Llevamos'
                    COMMENT 'Llevamos = el centro lleva y recoge; Recoge = el cliente viene por ellas',
  costo_movilidad   DECIMAL(8,2) NOT NULL DEFAULT 0
                    COMMENT '0 = llevado y recojo gratis',
  total             DECIMAL(10,2) GENERATED ALWAYS AS
                    (ROUND(cantidad * precio_unitario + costo_movilidad, 2)) STORED,
  fecha_entrega     DATE NOT NULL,
  hora_entrega      TIME NULL,
  fecha_recojo      DATE NOT NULL,
  hora_recojo       TIME NULL,
  estado            ENUM('Proforma','Confirmado','Entregado','Devuelto','Cancelado')
                    NOT NULL DEFAULT 'Proforma'
                    COMMENT 'Proforma = cotizado, todavía no separa sillas',
  motivo_cancelacion VARCHAR(300) NULL,
  observacion       VARCHAR(500) NULL,
  creado_por        BIGINT UNSIGNED NULL,
  creado_en         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actualizado_en    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  eliminado_en      DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_sillas_uid (uid),
  UNIQUE KEY uq_sillas_codigo (codigo),
  KEY ix_sillas_fechas (fecha_entrega, fecha_recojo),
  CONSTRAINT fk_sillas_usuario FOREIGN KEY (creado_por) REFERENCES usuarios (id),
  CONSTRAINT chk_sillas_cantidad CHECK (cantidad > 0),
  CONSTRAINT chk_sillas_precio CHECK (precio_unitario >= 0 AND costo_movilidad >= 0),
  CONSTRAINT chk_sillas_fechas CHECK (fecha_recojo >= fecha_entrega)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS alquiler_sillas_pagos (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  uid               VARCHAR(32)  NOT NULL,
  pedido_id         BIGINT UNSIGNED NOT NULL,
  fecha             DATE NOT NULL,
  monto             DECIMAL(10,2) NOT NULL,
  medio             VARCHAR(30)  NULL COMMENT 'Yape, Plin, Transferencia, Efectivo, Otro',
  operacion         VARCHAR(60)  NULL
                    COMMENT 'N° de operación del Yape, Plin o transferencia; en Otro, cuál fue',
  numero_recibo     VARCHAR(20)  NULL
                    COMMENT 'R-2026-…: la misma serie de recibos del centro, la pone el servidor',
  comprobante_archivo_id BIGINT UNSIGNED NULL
                    COMMENT 'La captura del Yape o de la transferencia que mandó el cliente',
  creado_en         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  eliminado_en      DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_sillas_pago_uid (uid),
  UNIQUE KEY uq_sillas_pago_recibo (numero_recibo),
  KEY ix_sillas_pago_fecha (fecha),
  CONSTRAINT fk_sillas_pago_pedido FOREIGN KEY (pedido_id) REFERENCES alquiler_sillas (id),
  CONSTRAINT fk_sillas_pago_archivo FOREIGN KEY (comprobante_archivo_id) REFERENCES archivos (id),
  CONSTRAINT chk_sillas_pago_monto CHECK (monto > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS alquiler_sillas_config (
  id                TINYINT UNSIGNED NOT NULL,
  sillas_propias    SMALLINT UNSIGNED NOT NULL DEFAULT 70,
  precio_sugerido   DECIMAL(8,2) NULL COMMENT 'Lo que se propone por silla al abrir un pedido',
  actualizado_en    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT chk_sillas_config_uno CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Para una base donde esta migración se cargó antes de que existiera la columna.
SET @hay := (SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'alquiler_sillas_pagos' AND column_name = 'operacion');
SET @sql := IF(@hay = 0, 'ALTER TABLE alquiler_sillas_pagos ADD COLUMN operacion VARCHAR(60) NULL AFTER medio', 'DO 0');
PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;

INSERT IGNORE INTO alquiler_sillas_config (id, sillas_propias) VALUES (1, 70);
INSERT IGNORE INTO coleccion_version (clave, version) VALUES ('alquilerSillas', 1);
