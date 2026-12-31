-- Pruebas laborales que el evaluado responde por enlace (30/12/2026).
--
-- Los evaluados de una empresa no son pacientes: viven en el documento
-- `evaluacionesLaborales` de coleccion_json. Lo que responden NO va ahí,
-- a propósito: el panel guarda ese documento entero, y una pantalla
-- abierta desde antes pisaría lo que el evaluado acaba de enviar. Por eso
-- cada enlace y su respuesta tienen su propia fila.
--
-- Del enlace se guarda solo el sha256 de la clave: la clave completa la
-- tiene únicamente quien recibió el mensaje.
--
-- Se puede cargar dos veces sin problema.

CREATE TABLE IF NOT EXISTS laboral_enlaces (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  token_hash    CHAR(64)     NOT NULL,
  evaluado_uid  VARCHAR(40)  NOT NULL,
  prueba        VARCHAR(120) NOT NULL,
  tipo          VARCHAR(30)  NOT NULL,
  creado_por    INT UNSIGNED NULL,
  creado_en     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  vence_en      DATETIME     NOT NULL,
  anulado_en    DATETIME     NULL,
  abierto_en    DATETIME     NULL,
  aperturas     INT UNSIGNED NOT NULL DEFAULT 0,
  enviado_en    DATETIME     NULL,
  segundos      INT UNSIGNED NULL,
  respuestas    LONGTEXT     NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_laboral_token (token_hash),
  KEY ix_laboral_evaluado (evaluado_uid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
