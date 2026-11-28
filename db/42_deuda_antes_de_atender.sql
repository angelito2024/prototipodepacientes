-- =====================================================================
--  42 · Primero se paga y después se atiende — y si no, un código
--
--  Luis: "los pagos son primero y las atenciones a continuación". Si un
--  paciente debe sesiones que ya recibió, la profesional no debería
--  cerrarle otra atención sin que administración lo sepa y lo autorice.
--
--  El problema es quién sabe si debe. La profesional NO recibe los pagos
--  —y está bien que no los reciba—, así que su panel no puede calcularlo:
--  le saldría que todos deben el paquete entero. El cálculo correcto es
--  `patientBalance()` en el panel, y solo lo puede hacer quien ve los
--  pagos. Por eso:
--
--    · `paciente_deuda`: cada vez que administración o caja abre el panel
--      o registra un pago, su panel publica la deuda de cada paciente.
--      Lleva la fecha del cálculo, para que se vea si es de hoy o vieja.
--      Deuda = lo que ya RECIBIÓ y no pagó. No el paquete entero: un
--      paquete pagado en cuotas no es una deuda mientras vaya cubriendo
--      lo atendido.
--
--    · `autorizacion_atencion`: el código que da administración para
--      atender igual. Seis dígitos, solo su hash en la base, vale hasta
--      el final del día, para UN paciente y UNA atención. Queda anotado
--      quién lo dio, quién lo usó y en qué cita, que es la constancia de
--      que se atendió con deuda a sabiendas.
--
--  El candado vive en `Citas::guardar()`: sin código, la atención no se
--  guarda aunque se llame a la API a mano.
--
--  Ejecutar después de 01..41. Se puede repetir sin peligro.
-- =====================================================================

USE centro_psicologico;

CREATE TABLE IF NOT EXISTS paciente_deuda (
  persona_id     BIGINT UNSIGNED NOT NULL,
  deuda          DECIMAL(12,2)   NOT NULL DEFAULT 0 COMMENT 'Lo atendido que no pagó',
  saldo          DECIMAL(12,2)   NOT NULL DEFAULT 0 COMMENT 'Lo que falta del paquete entero',
  calculado_en   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  calculado_por  BIGINT UNSIGNED NULL,
  PRIMARY KEY (persona_id),
  CONSTRAINT fk_pdeuda_persona FOREIGN KEY (persona_id)
    REFERENCES personas (id) ON DELETE CASCADE,
  CONSTRAINT fk_pdeuda_usuario FOREIGN KEY (calculado_por)
    REFERENCES usuarios (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS autorizacion_atencion (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  paciente_id   BIGINT UNSIGNED NOT NULL,
  codigo_hash   CHAR(64)        NOT NULL,
  deuda         DECIMAL(12,2)   NULL COMMENT 'Lo que debía cuando se autorizó',
  motivo        VARCHAR(255)    NULL,
  creado_por    BIGINT UNSIGNED NULL,
  creado_en     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expira_en     DATETIME        NOT NULL,
  usado_en      DATETIME        NULL,
  usado_por     BIGINT UNSIGNED NULL,
  cita_uid      VARCHAR(32)     NULL,
  PRIMARY KEY (id),
  KEY ix_aut_paciente (paciente_id, usado_en),
  KEY ix_aut_cita (cita_uid),
  CONSTRAINT fk_aut_paciente FOREIGN KEY (paciente_id)
    REFERENCES personas (id) ON DELETE CASCADE,
  CONSTRAINT fk_aut_creado_por FOREIGN KEY (creado_por)
    REFERENCES usuarios (id) ON DELETE SET NULL,
  CONSTRAINT fk_aut_usado_por FOREIGN KEY (usado_por)
    REFERENCES usuarios (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- La profesional registra a sus pacientes. El servidor ya la limita a
-- los suyos y no la deja tocar paquetes ni pagos (Pacientes::guardar).
INSERT INTO rol_permisos (rol_id, permiso_id)
SELECT r.id, p.id FROM roles r JOIN permisos p ON p.clave = 'pacientes.editar'
 WHERE r.clave = 'profesional'
   AND NOT EXISTS (SELECT 1 FROM rol_permisos x WHERE x.rol_id = r.id AND x.permiso_id = p.id);
