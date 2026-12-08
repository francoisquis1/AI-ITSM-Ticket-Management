-- 003: seguridad y uso: límites de peticiones, sesiones, feedback del usuario e historial de cada ticket.

-- Límite de peticiones (ventana fija) y bloqueo de login
CREATE TABLE IF NOT EXISTS rate_limit (
  clave       VARCHAR(160) PRIMARY KEY,
  ventana     BIGINT UNSIGNED NOT NULL,
  contador    INT UNSIGNED NOT NULL DEFAULT 0,
  actualizado DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_rl_act (actualizado)
) ENGINE=InnoDB;

-- Sesiones de usuario (SESSION_DRIVER=db): sobreviven a reinicios y a varias instancias
CREATE TABLE IF NOT EXISTS sesiones (
  id          VARCHAR(128) PRIMARY KEY,
  datos       MEDIUMBLOB NOT NULL,
  actualizado BIGINT UNSIGNED NOT NULL,
  INDEX idx_ses_act (actualizado)
) ENGINE=InnoDB;

-- Valoración de las respuestas del asistente (pulgar arriba / abajo)
CREATE TABLE IF NOT EXISTS feedback (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  creado_en      DATETIME DEFAULT CURRENT_TIMESTAMP,
  usuario        VARCHAR(150) NULL,
  valor          TINYINT NOT NULL,            -- 1 = útil, -1 = no útil
  caso           VARCHAR(80) NULL,
  ticket_codigo  VARCHAR(20) NULL,
  mensaje        VARCHAR(400) NULL,           -- respuesta valorada (recortada)
  comentario     VARCHAR(500) NULL,
  INDEX idx_fb_valor (valor, creado_en)
) ENGINE=InnoDB;

-- Línea de tiempo de cada ticket: creación y cambios de estado
CREATE TABLE IF NOT EXISTS ticket_eventos (
  id               INT AUTO_INCREMENT PRIMARY KEY,
  creado_en        DATETIME DEFAULT CURRENT_TIMESTAMP,
  ticket_codigo    VARCHAR(20) NOT NULL,
  tipo             VARCHAR(20) NOT NULL,      -- creado | estado | nota
  estado_anterior  VARCHAR(20) NULL,
  estado_nuevo     VARCHAR(20) NULL,
  usuario          VARCHAR(150) NULL,
  nota             VARCHAR(500) NULL,
  INDEX idx_ev_ticket (ticket_codigo, creado_en),
  INDEX idx_ev_tipo (tipo, estado_nuevo, creado_en)
) ENGINE=InnoDB;
