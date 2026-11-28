-- =====================================================================
--  41 · Los permisos se ajustan por persona, y la profesional
--       actualiza su propia ficha
--
--  1. Permisos por persona.
--     Hasta ahora lo que alguien podía hacer salía solo de su perfil
--     (Profesional, Caja, Recepción…). Para darle a UNA psicóloga algo
--     que las demás no tienen —ver los pagos, por ejemplo— había que
--     inventar un perfil nuevo para una sola persona, y quitarle algo a
--     una sola obligaba a lo mismo.
--
--     `usuario_permisos` guarda los ajustes de cada cuenta sobre lo que
--     trae su perfil: `concedido = 1` se lo agrega, `concedido = 0` se
--     lo quita. Lo que la persona puede hacer de verdad es
--
--         (lo de sus perfiles ∪ lo agregado) − lo quitado
--
--     y eso lo calcula `Auth::perfil()`, en el servidor. El perfil sigue
--     siendo la base: cambiar el perfil «Profesional» le llega a todas,
--     y el ajuste de cada una se mantiene encima.
--
--  2. El enlace para que la profesional complete su ficha.
--     Igual que el del practicante (migración 22): clave larga, en la
--     base solo su hash, vence, y queda anotado si se abrió. Sirve UNA
--     vez: al enviarlo se cierra, y si después hay que corregir algo se
--     genera otro. Lo que llena entra derecho a SU ficha; no toca lo que
--     se le paga ni su perfil de acceso, que son acuerdos con el centro.
--
--  OJO, las dos bases: `Auth::perfil()` lee `usuario_permisos`, y el
--  panel personal usa el mismo src/. Esa tabla (solo esa: la del enlace
--  apunta a `personas`, que allá no existe) se creó también en
--  `finanzas_personales`. Si se rehace esa base, volver a crearla.
--
--  Ejecutar después de 01..40. Se puede repetir sin peligro.
--  Cargar con --default-character-set=utf8mb4.
-- =====================================================================

USE centro_psicologico;

CREATE TABLE IF NOT EXISTS usuario_permisos (
  usuario_id  BIGINT UNSIGNED NOT NULL,
  permiso_id  SMALLINT UNSIGNED NOT NULL,
  concedido   TINYINT(1)      NOT NULL COMMENT '1 = se le agrega, 0 = se le quita',
  puesto_por  BIGINT UNSIGNED NULL,
  puesto_en   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (usuario_id, permiso_id),
  CONSTRAINT fk_uperm_usuario FOREIGN KEY (usuario_id)
    REFERENCES usuarios (id) ON DELETE CASCADE,
  CONSTRAINT fk_uperm_permiso FOREIGN KEY (permiso_id)
    REFERENCES permisos (id) ON DELETE CASCADE,
  CONSTRAINT fk_uperm_puesto_por FOREIGN KEY (puesto_por)
    REFERENCES usuarios (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS profesional_enlace (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  uid           VARCHAR(40)     NOT NULL,
  token_hash    CHAR(64)        NOT NULL,
  persona_id    BIGINT UNSIGNED NOT NULL,
  mensaje       TEXT            NULL,
  creado_en     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expira_en     DATETIME        NULL,
  abierto_en    DATETIME        NULL,
  n_aperturas   INT UNSIGNED    NOT NULL DEFAULT 0,
  usado_en      DATETIME        NULL,
  -- Lo que mandó, tal cual: si algo quedó raro en la ficha, acá se ve
  -- qué escribió ella y cuándo.
  enviado_json  JSON            NULL,
  anulado_en    DATETIME        NULL,
  creado_por    BIGINT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_penl_uid   (uid),
  UNIQUE KEY uq_penl_token (token_hash),
  KEY ix_penl_persona (persona_id),
  CONSTRAINT fk_penl_persona FOREIGN KEY (persona_id)
    REFERENCES personas (id) ON DELETE CASCADE,
  CONSTRAINT fk_penl_creado_por FOREIGN KEY (creado_por)
    REFERENCES usuarios (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
