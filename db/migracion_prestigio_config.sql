-- ============================================================
-- MIGRACIÓN: reglas del sistema de prestigio editables desde el panel
-- Crea prestigio_configuracion con los valores por defecto de las reglas.
-- Requiere haber ejecutado antes db/migracion_prestigio.sql.
-- Es segura de repetir: CREATE TABLE IF NOT EXISTS e INSERT IGNORE.
-- ANTES DE EJECUTAR: exportar un respaldo de la base en phpMyAdmin.
-- ============================================================
CREATE TABLE IF NOT EXISTS prestigio_configuracion (
  clave       VARCHAR(40)  NOT NULL,
  valor       INT          NOT NULL,
  descripcion VARCHAR(200) NOT NULL DEFAULT '',
  PRIMARY KEY (clave)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO prestigio_configuracion (clave, valor, descripcion) VALUES
  ('tope_superior',          1000, 'Puntaje máximo: al llegar aquí, el puntaje ya no sube'),
  ('bloqueo_umbral',         -300, 'Puntaje en el que se cobra la multa y se bloquea la cuenta'),
  ('restauracion_tras_pago',  -250, 'Puntaje al que sube el estudiante al pagar la multa de prestigio'),
  ('puntos_a_tiempo',          50, 'Puntos por devolver a tiempo'),
  ('retraso_1_3',             -25, 'Puntos por 1 a 3 días de retraso (después del día de gracia)'),
  ('retraso_4_14',            -75, 'Puntos por 4 a 14 días de retraso'),
  ('retraso_15',             -150, 'Puntos por 15 días o más de retraso (además de multa y bloqueo)'),
  ('dano',                    -50, 'Puntos por devolver el libro en estado Malo'),
  ('perdido',                -150, 'Puntos por libro perdido (además de bloqueo)'),
  ('racha_cada',                5, 'Cada cuántas devoluciones seguidas a tiempo se da bonificación'),
  ('racha_bono',               25, 'Puntos de bonificación por racha'),
  ('dias_gracia',               1, 'Días de gracia antes de contar retraso'),
  ('monto_multa_prestigio',    50, 'Monto en Bs de la multa al llegar al bloqueo'),
  ('umbral_oro',              600, 'Desde este puntaje: nivel Oro'),
  ('umbral_plata',            200, 'Desde este puntaje: nivel Plata'),
  ('umbral_bronce',             0, 'Desde este puntaje: nivel Bronce'),
  ('umbral_restringido',     -150, 'Desde este puntaje (y bajo 0): nivel En observación; por debajo, Restringido'),
  ('plazo_oro',                14, 'Días de préstamo para nivel Oro'),
  ('plazo_plata',              10, 'Días de préstamo para nivel Plata'),
  ('plazo_bronce',              7, 'Días de préstamo para nivel Bronce'),
  ('plazo_observacion',         5, 'Días de préstamo para nivel En observación'),
  ('plazo_restringido',         3, 'Días de préstamo para nivel Restringido'),
  ('max_libros_observacion',    2, 'Libros a la vez en nivel En observación'),
  ('max_libros_restringido',    1, 'Libros a la vez en nivel Restringido (sin reservas)');
