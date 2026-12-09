-- ============================================================
--  46 · La profesional sugiere el plan, administración lo activa
-- ============================================================
--  Después de la primera consulta la psicóloga es la que sabe qué
--  necesita el paciente: cinco sesiones de evaluación, un paquete de
--  diez de terapia, sesiones sueltas cada quince días. Pero el precio,
--  la forma de pago y el cobro son de administración — con una sola
--  persona daba igual, con cuatro psicólogas cada una cobraría a su
--  manera y nadie sabría qué se pactó con quién.
--
--  Por eso el plan pasa por dos manos: la profesional lo **sugiere**
--  (qué, cuántas sesiones, con qué frecuencia, sin precio) y queda en
--  «Planes por activar»; administración lo busca por su código o por el
--  DNI del paciente, le pone precio y forma de pago, y lo **activa** con
--  el mismo camino de siempre para abrir un paquete. No hay un segundo
--  camino paralelo para crear paquetes: el que activa usa el de siempre.
--
--  El código (PQ-2026-00001) sale del surtidor de siempre
--  (`correlativos`, ámbito `plan`). La letra no choca con ninguna otra
--  serie: A atenciones, R recibos, L liquidaciones.
--
--  Repetible: se puede cargar dos veces sin romper nada.
-- ============================================================

USE centro_psicologico;

CREATE TABLE IF NOT EXISTS planes_sugeridos (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  uid             VARCHAR(64)  NOT NULL,
  codigo          VARCHAR(20)  NOT NULL,

  paciente_id     BIGINT UNSIGNED NOT NULL,
  profesional_id  BIGINT UNSIGNED NULL,

  -- Paquete: un número cerrado de sesiones a un precio por el todo.
  -- Sesiones: se paga cada una al venir; `sesiones` es entonces una
  -- estimación de cuántas harán falta, no un compromiso de compra.
  tipo            ENUM('Paquete','Sesiones') NOT NULL DEFAULT 'Paquete',
  sesiones        SMALLINT UNSIGNED NULL,
  concepto        VARCHAR(150) NOT NULL,
  frecuencia      VARCHAR(60)  NULL,
  nota            TEXT         NULL,

  -- De qué atención salió la sugerencia (normalmente la primera
  -- consulta). Uid y no FK: la cita puede darse de baja y la sugerencia
  -- tiene que seguir diciendo de dónde vino.
  cita_uid        VARCHAR(64)  NULL,

  estado          ENUM('Pendiente','Activado','Descartado') NOT NULL DEFAULT 'Pendiente',
  sugerido_por    BIGINT UNSIGNED NULL,
  sugerido_en     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  resuelto_por    BIGINT UNSIGNED NULL,
  resuelto_en     DATETIME     NULL,
  nota_respuesta  VARCHAR(500) NULL,

  -- Un solo plan pendiente por paciente. Dos sugerencias vivas para la
  -- misma persona obligarían a administración a adivinar cuál vale; si
  -- la profesional cambia de idea, corrige la que ya está. La columna
  -- solo tiene valor mientras está pendiente —en un UNIQUE los NULL no
  -- chocan—, así que un plan activado o descartado no impide sugerir el
  -- siguiente. Es el mismo candado de `solicitudes_baja`.
  pendiente_clave BIGINT UNSIGNED
    GENERATED ALWAYS AS (IF(estado = 'Pendiente', paciente_id, NULL)) STORED,

  PRIMARY KEY (id),
  UNIQUE KEY uk_plan_uid (uid),
  UNIQUE KEY uk_plan_codigo (codigo),
  UNIQUE KEY uk_plan_pendiente (pendiente_clave),
  KEY ix_plan_bandeja (estado, sugerido_en),
  CONSTRAINT ck_plan_sesiones CHECK (sesiones IS NULL OR sesiones BETWEEN 1 AND 200),
  CONSTRAINT fk_plan_paciente    FOREIGN KEY (paciente_id)    REFERENCES personas (id),
  CONSTRAINT fk_plan_profesional FOREIGN KEY (profesional_id) REFERENCES personas (id) ON DELETE SET NULL,
  CONSTRAINT fk_plan_sugiere     FOREIGN KEY (sugerido_por)   REFERENCES usuarios (id) ON DELETE SET NULL,
  CONSTRAINT fk_plan_resuelve    FOREIGN KEY (resuelto_por)   REFERENCES usuarios (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------- El permiso de activar ----------
--
-- Solo administración. Luis puede dárselo a una profesional de
-- confianza desde su ventana de acceso (ajuste por persona, migración
-- 41), pero el cobro sigue siendo de administración: activar pone el
-- plan en marcha, no registra pagos.
INSERT IGNORE INTO permisos (clave, modulo)
VALUES ('planes.activar', 'pagos');

INSERT IGNORE INTO rol_permisos (rol_id, permiso_id)
SELECT r.id, p.id
  FROM roles r
  JOIN permisos p ON p.clave = 'planes.activar'
 WHERE r.clave = 'admin';


-- ---------- Comprobación ----------
SELECT (SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'planes_sugeridos') AS columnas;

SELECT r.clave AS rol, p.clave AS permiso
  FROM rol_permisos rp
  JOIN roles r    ON r.id = rp.rol_id
  JOIN permisos p ON p.id = rp.permiso_id
 WHERE p.clave = 'planes.activar';
