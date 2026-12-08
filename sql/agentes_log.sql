-- ============================================================
-- Registro de lo que decidió cada agente de IA (opcional pero MUY útil para afinar prompts).
-- Si la tabla no existe, el sistema funciona igual (el error solo queda en el error_log de PHP).
-- Ejecutar con un usuario con permisos: mysql -u root -p mesa_ayuda < sql/agentes_log.sql
-- ============================================================
USE mesa_ayuda;

CREATE TABLE IF NOT EXISTS agentes_log (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  creado_en      DATETIME DEFAULT CURRENT_TIMESTAMP,
  ticket_codigo  VARCHAR(20) NULL,       -- se llena solo en la respuesta que crea el ticket
  usuario        VARCHAR(150) NULL,
  agente         VARCHAR(30) NOT NULL,   -- triage | matcher | extractor | conversador | descartes | redactor | revisor
  modelo         VARCHAR(60) NULL,
  ok             BOOLEAN NOT NULL DEFAULT TRUE,
  ms             INT UNSIGNED NULL,      -- cuánto tardó
  salida         TEXT NULL,              -- JSON que devolvió el agente (o el error si falló)
  INDEX idx_ticket (ticket_codigo),
  INDEX idx_agente (agente, creado_en)
) ENGINE=InnoDB;

GRANT SELECT, INSERT ON mesa_ayuda.agentes_log TO 'mesa_user'@'localhost';
