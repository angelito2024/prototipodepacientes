-- =====================================================================
--  43 · La profesional ve solo lo suyo
--
--  Luis: "el profesional solo lo que corresponde, nada más; el
--  administrador sí todo". Al entrar con la cuenta de una psicóloga
--  aparecían Talleres y charlas (con lo acordado y lo cobrado de cada
--  taller) y Generar reportes (con «Cómo va el centro» y las atenciones
--  de cada colega). Ninguna de las dos es trabajo de una profesional.
--
--  Se quitan del PERFIL. Si alguna vez una profesional sí dicta talleres,
--  se le agrega el permiso a ella sola desde Accesos (ajuste por persona,
--  migración 41), sin volver a dárselo a todas.
--
--  Se puede repetir sin peligro. Solo la base del centro: la personal no
--  tiene perfiles de profesional.
-- =====================================================================

USE centro_psicologico;

DELETE rp
  FROM rol_permisos rp
  JOIN roles r    ON r.id = rp.rol_id
  JOIN permisos p ON p.id = rp.permiso_id
 WHERE r.clave = 'profesional'
   AND p.clave IN ('talleres.editar', 'reportes.ver');
