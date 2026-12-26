-- =====================================================================
--  54 · LA PSICÓLOGA ARMA EL PAQUETE Y COBRA A SUS PACIENTES
--
--  Hasta ahora la profesional solo sugería el plan —sin precio— y
--  administración ponía el precio, lo activaba y cobraba. Luis pidió
--  (26/12/2026) que ella lo arme completo, con precio, y que también
--  registre los pagos de SUS pacientes; el paquete igual no corre hasta
--  que administración lo apruebe.
--
--  · planes_sugeridos.precio     el precio que propone (paquete entero
--                                o por sesión, según el tipo).
--  · planes_sugeridos.titular_id el paciente dueño del paquete cuando el
--                                plan es «usa el paquete de otro» (la
--                                mamá que consume del paquete del hijo).
--  · tipo 'Compartido'           ese tercer caso.
--  · permiso pagos.propios       ve y registra los pagos solo de sus
--                                pacientes; lo recibe el perfil profesional.
--
--  Se puede correr dos veces. Va en la base del centro: los paquetes y
--  los pacientes no existen en la de finanzas personales.
-- =====================================================================
SET @t := 'planes_sugeridos';

SET @c := 'precio';
SET @q := IF((SELECT COUNT(*) FROM information_schema.columns
               WHERE table_schema = DATABASE() AND table_name = @t AND column_name = @c) = 0,
  'ALTER TABLE planes_sugeridos ADD COLUMN precio DECIMAL(10,2) NULL AFTER sesiones',
  'SELECT 1');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;

SET @c := 'titular_id';
SET @q := IF((SELECT COUNT(*) FROM information_schema.columns
               WHERE table_schema = DATABASE() AND table_name = @t AND column_name = @c) = 0,
  'ALTER TABLE planes_sugeridos ADD COLUMN titular_id BIGINT UNSIGNED NULL AFTER profesional_id',
  'SELECT 1');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;

-- El tercer tipo. Sin tildes, como todos los ENUM del sistema.
ALTER TABLE planes_sugeridos
  MODIFY tipo ENUM('Paquete','Sesiones','Compartido') NOT NULL DEFAULT 'Paquete';

INSERT IGNORE INTO permisos (clave, modulo) VALUES ('pagos.propios', 'finanzas');

INSERT IGNORE INTO rol_permisos (rol_id, permiso_id)
SELECT r.id, p.id
  FROM roles r
  JOIN permisos p ON p.clave = 'pagos.propios'
 WHERE r.clave = 'profesional';

-- ---------- Comprobación (debe decir 2, 1 y 1) ----------
SELECT (SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'planes_sugeridos'
           AND column_name IN ('precio','titular_id'))                     AS columnas_nuevas,
       (SELECT COUNT(*) FROM permisos WHERE clave = 'pagos.propios')        AS permiso,
       (SELECT COUNT(*) FROM rol_permisos rp JOIN roles r ON r.id = rp.rol_id
          JOIN permisos p ON p.id = rp.permiso_id
         WHERE r.clave = 'profesional' AND p.clave = 'pagos.propios')       AS dado_a_profesional;
