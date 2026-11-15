-- ============================================================
--  39 · Eliminar se pide, y el administrador resuelve
-- ============================================================
--  Hasta hoy, quien podía escribir en una sección podía borrar en ella:
--  el botón Eliminar borraba y ahí terminaba la historia. Con una sola
--  persona usando el panel eso da igual —el dueño del centro responde
--  ante sí mismo—. Con una psicóloga y una recepcionista deja de dar
--  igual, y no por desconfianza: una cita borrada por error no avisa de
--  nada, y la que se da cuenta es la paciente que llega y no está
--  agendada.
--
--  El circuito real de un centro: el profesional pide la baja y **le
--  desaparece de su pantalla** —si siguiera viéndola pensaría que no se
--  hizo y volvería a apretar—, pero la decisión final la toma el
--  administrador, que es quien va a **llamar al profesional para
--  preguntarle qué pasó**. Por eso la solicitud guarda el motivo y la
--  pantalla del administrador muestra el **teléfono** de quien la pidió:
--  una bandeja que dice «alguien quiere borrar algo» y obliga a buscar
--  el número en otra pestaña no se usa.
--
--  La baja es lógica (`eliminado_en`), así que mientras la solicitud
--  está pendiente el dato NO se perdió: el administrador puede
--  devolverlo. Un borrado físico haría de cada error un daño definitivo
--  y convertiría esta bandeja en un trámite inútil.
--
--  Repetible: se puede cargar dos veces sin romper nada.
-- ============================================================

USE centro_psicologico;

CREATE TABLE IF NOT EXISTS solicitudes_baja (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  uid           VARCHAR(64)  NOT NULL,

  -- Qué se quiere dar de baja. Se guarda la colección y el uid de la
  -- fila, no una clave foránea: la bandeja sirve para citas, pagos,
  -- pacientes y lo que venga después, y una FK por tabla obligaría a
  -- una migración por cada cosa nueva que se pueda pedir borrar.
  coleccion     VARCHAR(40)  NOT NULL,
  fila_uid      VARCHAR(64)  NOT NULL,

  -- Cómo se lee. Se escribe al pedirla y no se recalcula: si la fila se
  -- borra de verdad después, el administrador tiene que seguir viendo de
  -- qué se trataba. Un identificador interno no se puede leer por
  -- teléfono, y esta bandeja se resuelve por teléfono.
  rotulo        VARCHAR(255) NOT NULL,
  motivo        TEXT         NULL,

  -- `usuarios.id` es BIGINT UNSIGNED: con INT la clave foránea no se
  -- puede crear (error 3780) y la migración revienta a mitad.
  pedida_por    BIGINT UNSIGNED NULL,
  pedida_en     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,

  estado        ENUM('pendiente','ejecutada','devuelta') NOT NULL DEFAULT 'pendiente',
  resuelta_por  BIGINT UNSIGNED NULL,
  resuelta_en   DATETIME     NULL,
  nota_respuesta TEXT        NULL,

  -- El candado de duplicados, hecho con una columna generada que SOLO
  -- tiene valor mientras la solicitud está pendiente. En un UNIQUE los
  -- NULL no chocan entre sí, así que esto impide dos pendientes de lo
  -- mismo —dos pantallas abiertas llenarían la bandeja y el
  -- administrador resolvería dos veces lo ya resuelto— y a la vez deja
  -- pedir de nuevo la baja de algo que se devolvió. Un UNIQUE sobre
  -- (coleccion, fila_uid, estado) parecía más simple y estaba mal:
  -- también habría permitido una sola devolución por fila.
  pendiente_clave VARCHAR(110)
    GENERATED ALWAYS AS (IF(estado = 'pendiente', CONCAT(coleccion, ':', fila_uid), NULL)) STORED,

  PRIMARY KEY (id),
  UNIQUE KEY uk_solicitud_uid (uid),
  UNIQUE KEY uk_pendiente (pendiente_clave),
  KEY ix_bandeja (estado, pedida_en),
  CONSTRAINT fk_baja_pide     FOREIGN KEY (pedida_por)   REFERENCES usuarios (id) ON DELETE SET NULL,
  CONSTRAINT fk_baja_resuelve FOREIGN KEY (resuelta_por) REFERENCES usuarios (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------- El permiso que distingue pedir de ejecutar ----------
--
-- `bajas.ejecutar` es lo que separa al administrador del resto. Quien no
-- lo tiene puede pedir la baja; quien lo tiene la confirma o la
-- devuelve. Se le da a `admin` y a nadie más: recepción agenda y cobra,
-- pero borrar la atención de un paciente es otra cosa.
--
-- `rol_permisos` liga por `permiso_id`, no por la clave, así que el
-- INSERT tiene que buscar el id recién sembrado.
INSERT IGNORE INTO permisos (clave, modulo)
VALUES ('bajas.ejecutar', 'sistema');

INSERT IGNORE INTO rol_permisos (rol_id, permiso_id)
SELECT r.id, p.id
  FROM roles r
  JOIN permisos p ON p.clave = 'bajas.ejecutar'
 WHERE r.clave = 'admin';


-- ---------- Comprobación ----------
SELECT (SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'solicitudes_baja') AS columnas,
       (SELECT COUNT(*) FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'solicitudes_baja'
           AND INDEX_NAME = 'uk_pendiente') AS candado_duplicados;

SELECT r.clave AS rol, p.clave AS permiso
  FROM rol_permisos rp
  JOIN roles r    ON r.id = rp.rol_id
  JOIN permisos p ON p.id = rp.permiso_id
 WHERE p.clave = 'bajas.ejecutar';
