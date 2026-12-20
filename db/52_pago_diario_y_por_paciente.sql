-- =====================================================================
--  52 · A LA PROFESIONAL SE LE PAGA TAMBIEN POR DIA O POR PACIENTE
--
--  A semanal, quincenal, mensual y a convenir se suman «Diario» (al
--  cerrar el dia) y «Por paciente» (al terminar cada atencion). Van al
--  final del ENUM para no mover los valores que ya estan guardados.
--  Se puede correr dos veces.
-- =====================================================================
ALTER TABLE profesionales
  MODIFY frecuencia_pago ENUM('Semanal','Quincenal','Mensual','A convenir','Diario','Por paciente')
  NOT NULL DEFAULT 'Mensual';
