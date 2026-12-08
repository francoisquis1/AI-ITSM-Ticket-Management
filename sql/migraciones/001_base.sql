-- 001: tablas base de la mesa de ayuda (tickets, contador y conversaciones).
-- Idempotente: se puede ejecutar sobre una base que ya las tiene.

CREATE TABLE IF NOT EXISTS contador_tickets (
  tipo            VARCHAR(5) PRIMARY KEY,
  ultimo_numero   BIGINT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB;

INSERT INTO contador_tickets (tipo, ultimo_numero) VALUES ('INC', 0), ('WO', 0)
  ON DUPLICATE KEY UPDATE tipo = tipo;

CREATE TABLE IF NOT EXISTS incidencias (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  codigo          VARCHAR(20) UNIQUE NOT NULL,
  area            VARCHAR(150),
  mes             VARCHAR(20),
  dia             TINYINT,
  estado          ENUM('Abierto','Asignado','En progreso','Resuelto','Derivado') NOT NULL DEFAULT 'Abierto',
  descripcion     TEXT,
  prioridad       TINYINT,
  usuario         VARCHAR(150),
  origen          VARCHAR(50) DEFAULT 'Formulario',
  creado_en       DATETIME DEFAULT CURRENT_TIMESTAMP,
  actualizado_en  DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS requerimientos (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  codigo          VARCHAR(20) UNIQUE NOT NULL,
  fecha_hora      DATETIME,
  tipo            VARCHAR(50) DEFAULT 'Orden de trabajo',
  categoria       VARCHAR(200),
  detalle         TEXT,
  estado          ENUM('Abierto','Asignado','En progreso','Resuelto','Derivado') NOT NULL DEFAULT 'Abierto',
  prioridad       VARCHAR(20),
  servicio        VARCHAR(200),
  asignado_a      VARCHAR(150),
  usuario         VARCHAR(150),
  origen          VARCHAR(50) DEFAULT 'Formulario',
  creado_en       DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS conversaciones_ia (
  id               INT AUTO_INCREMENT PRIMARY KEY,
  ticket_codigo    VARCHAR(20),
  mensaje_usuario  TEXT,
  respuesta_ia     TEXT,
  encontrado_en_kb BOOLEAN DEFAULT FALSE,
  derivado_n1      BOOLEAN DEFAULT FALSE,
  creado_en        DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
