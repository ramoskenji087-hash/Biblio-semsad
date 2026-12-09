-- ============================================================
-- MIGRACIÓN: sistema de prestigio de estudiantes
-- ============================================================
-- Qué agrega (solo agrega, no modifica ni borra nada existente):
--   1. usuario.prestigio        -> puntaje del estudiante (empieza en 0)
--   2. reglaprestamo.prestigio_minimo -> requisito de prestigio por regla (0 = sin requisito)
--   3. tabla movimiento_prestigio     -> historial de cada cambio de puntos
--
-- NO inserta reglas nuevas: eso se hará en un PR posterior, cuando la lógica
-- de prestigio ya esté implementada. Así el sistema actual sigue igual.
--
-- ANTES DE EJECUTAR: exportar un respaldo de bibliosemsad_db en phpMyAdmin.
-- ============================================================

ALTER TABLE usuario
  ADD COLUMN IF NOT EXISTS prestigio INT NOT NULL DEFAULT 0;

ALTER TABLE reglaprestamo
  ADD COLUMN IF NOT EXISTS prestigio_minimo INT NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS movimiento_prestigio (
  id_movimiento    INT(11)      NOT NULL AUTO_INCREMENT,
  id_usuario       INT(11)      NOT NULL,
  id_prestamo      INT(11)      DEFAULT NULL,
  tipo             VARCHAR(30)  NOT NULL,
  puntos           INT          NOT NULL,
  saldo_resultante INT          NOT NULL,
  motivo           VARCHAR(255) DEFAULT NULL,
  fecha            DATETIME     NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (id_movimiento),
  UNIQUE KEY uk_prestamo_tipo (id_prestamo, tipo),
  KEY idx_mov_usuario (id_usuario),
  CONSTRAINT fk_mov_usuario  FOREIGN KEY (id_usuario)  REFERENCES usuario (id_usuario)   ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_mov_prestamo FOREIGN KEY (id_prestamo) REFERENCES prestamo (id_prestamo) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
