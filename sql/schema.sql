-- ============================================================
-- Mesa de Ayuda - Esquema de base de datos
-- Motor sugerido: MariaDB 10.6+ (o MySQL 8+)
-- ============================================================

CREATE DATABASE IF NOT EXISTS mesa_ayuda
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

USE mesa_ayuda;

-- ------------------------------------------------------------
-- Contador para generar códigos secuenciales INC / WO
-- Formato: INC000000000001, WO000000000001 ... consecutivo
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS contador_tickets (
  tipo            VARCHAR(5) PRIMARY KEY,   -- 'INC' o 'WO'
  ultimo_numero   BIGINT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB;

INSERT INTO contador_tickets (tipo, ultimo_numero) VALUES ('INC', 0), ('WO', 0)
  ON DUPLICATE KEY UPDATE tipo = tipo;

-- ------------------------------------------------------------
-- Incidencias (INC)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS incidencias (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  codigo          VARCHAR(20) UNIQUE NOT NULL,     -- INC000000000001
  area            VARCHAR(150),                    -- GESTION DE ACCESOS, BACK OFFICE...
  mes             VARCHAR(20),
  dia             TINYINT,
  estado          ENUM('Abierto','Asignado','En progreso','Resuelto','Derivado')
                    NOT NULL DEFAULT 'Abierto',
  descripcion     TEXT,
  prioridad       TINYINT,                         -- 1,2,3...
  usuario         VARCHAR(150),
  origen          VARCHAR(50) DEFAULT 'Formulario', -- Formulario / Asistente IA
  creado_en       DATETIME DEFAULT CURRENT_TIMESTAMP,
  actualizado_en  DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- Requerimientos / Órdenes de trabajo (WO)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS requerimientos (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  codigo          VARCHAR(20) UNIQUE NOT NULL,     -- WO000000000001
  fecha_hora      DATETIME,
  tipo            VARCHAR(50) DEFAULT 'Orden de trabajo',
  categoria       VARCHAR(200),                    -- N1 / SEDE / CONSULTA / DIRECTORIO ACTIVO...
  detalle         TEXT,
  estado          ENUM('Abierto','Asignado','En progreso','Resuelto','Derivado')
                    NOT NULL DEFAULT 'Abierto',
  prioridad       VARCHAR(20),                     -- Baja / Media / Alta
  servicio        VARCHAR(200),
  asignado_a      VARCHAR(150),
  usuario         VARCHAR(150),
  origen          VARCHAR(50) DEFAULT 'Formulario',
  creado_en       DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- Historial de conversaciones con el asistente (Gemini)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS conversaciones_ia (
  id               INT AUTO_INCREMENT PRIMARY KEY,
  ticket_codigo    VARCHAR(20),
  mensaje_usuario  TEXT,
  respuesta_ia     TEXT,
  encontrado_en_kb BOOLEAN DEFAULT FALSE,
  derivado_n1      BOOLEAN DEFAULT FALSE,
  creado_en        DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
