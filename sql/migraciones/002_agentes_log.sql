-- 002: registro de lo que decidió cada agente de IA (sirve para afinar prompts y para el panel del analista).
CREATE TABLE IF NOT EXISTS agentes_log (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  creado_en      DATETIME DEFAULT CURRENT_TIMESTAMP,
  ticket_codigo  VARCHAR(20) NULL,
  usuario        VARCHAR(150) NULL,
  agente         VARCHAR(30) NOT NULL,
  modelo         VARCHAR(60) NULL,
  ok             BOOLEAN NOT NULL DEFAULT TRUE,
  ms             INT UNSIGNED NULL,
  salida         TEXT NULL,
  INDEX idx_ticket (ticket_codigo),
  INDEX idx_agente (agente, creado_en)
) ENGINE=InnoDB;
