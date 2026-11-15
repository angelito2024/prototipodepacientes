-- ============================================================
--  38 · El paciente que está en otro país
-- ============================================================
--  La agenda del centro está en hora de Lima y así tiene que seguir: el
--  consultorio, la psicóloga y el resto de las citas viven en esa hora.
--  Pero un paciente en el extranjero recibe el recordatorio y lee «su
--  cita es a las 19:00» pensando en SU reloj, no en el de Lima.
--
--  El error no se descubre hasta que uno de los dos se conecta y el otro
--  no está. Y la cuenta de cabeza falla: a un paciente en Rusia se le
--  calculó «unas 6 horas» y son **8**; además España son 6 en invierno y
--  7 en verano, porque cambian la hora y Perú no.
--
--  Por eso se guarda la ZONA, no un número de horas: la zona sabe de
--  cambios de horario y el número no. Y se guarda la zona IANA
--  ('Europe/Moscow') y no el país, porque Rusia tiene once husos y
--  Estados Unidos seis: decir «Estados Unidos» no alcanza para saber qué
--  hora es allá.
--
--  Vacío quiere decir «está en Perú», que es el caso de casi todos.
--
--  Repetible: se puede cargar dos veces sin romper nada.
-- ============================================================

USE centro_psicologico;

SET @hay := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'pacientes' AND COLUMN_NAME = 'zona_horaria'
);
SET @sql := IF(@hay = 0,
  'ALTER TABLE pacientes
     ADD COLUMN zona_horaria VARCHAR(64) NULL AFTER modalidad_default',
  'SELECT ''pacientes.zona_horaria ya existe''');
PREPARE p FROM @sql; EXECUTE p; DEALLOCATE PREPARE p;


-- ---------- Comprobación ----------
SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE()
   AND TABLE_NAME = 'pacientes' AND COLUMN_NAME = 'zona_horaria';
