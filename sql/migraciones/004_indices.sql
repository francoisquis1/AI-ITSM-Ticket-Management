-- 004: índices para las consultas de "Mis solicitudes", el panel del analista y las estadísticas.
-- Si el índice ya existe, el ejecutor (scripts/migrar.php) lo ignora.
CREATE INDEX idx_inc_usuario ON incidencias (usuario, creado_en);
CREATE INDEX idx_inc_estado  ON incidencias (estado, creado_en);
CREATE INDEX idx_req_usuario ON requerimientos (usuario, creado_en);
CREATE INDEX idx_req_estado  ON requerimientos (estado, creado_en);
CREATE INDEX idx_conv_ticket ON conversaciones_ia (ticket_codigo);
