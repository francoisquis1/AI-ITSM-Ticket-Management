# Mesa de Ayuda v21 — todo lo implementado

La v21 suma, sobre el pipeline de agentes de la v20, **respuestas más detalladas, más validaciones, un front con más funciones y un diseño listo para Azure**.

## A. Agentes de IA (heredado de v20, ampliado)
| Agente | Función |
|---|---|
| `triage` | ¿Es TI? urgencia (baja/media/alta/crítica), riesgo de seguridad, ¿cancela? |
| `matcher` | Caso del catálogo con confianza, ambigüedad (pregunta antes de adivinar) y casos descartados |
| `extractor` | Datos del ticket, **verificados contra lo que el usuario escribió** (lo inventado se descarta) |
| `conversador` | Redacta el mensaje; ahora con directivas más ricas (empatía, por qué pregunta, cuántos pasos) |
| `descartes` | Qué se probó, causas descartadas, punto de falla, hipótesis |
| `redactor` | Descripción del incidente para el analista |
| `revisor` | QA: datos inventados, incoherencias, prioridad |
Todos con failover de clave y modelo, ejecución en paralelo, respaldo sin IA si fallan y registro en `agentes_log`.

## B. Respuestas más detalladas (nuevo)
* **Cabecera del caso**: "Identifiqué tu caso: Impresora · no imprime (soporte N2). Son 6 pasos, ~8 minutos…".
* **"✅ Paso N completado"** al avanzar en el guion + barra de progreso en el front.
* **Resumen para confirmar** antes de crear el ticket: problema, categoría, afectado, contacto, equipo/IP, urgencia, prioridad, tiempo de respuesta y **calidad del registro (%)** con sugerencias de qué agregar.
* **Mensaje final detallado**: ticket, prioridad, estado, quién lo atiende, qué reportaste, contacto, pruebas realizadas (✔/✘ por paso), tiempo de respuesta, qué sigue y dónde verlo.
* **Un solo tiempo de respuesta**: si el caso del catálogo trae "tiempo estimado: …" manda ese; si no, el SLA por prioridad (4 h / 8 h / 24 h, configurable).
* **Ticket más rico**: descripción redactada + diagnóstico (pruebas, causas descartadas, causa probable, sugerencia) + casos de la base descartados. El **mensaje de error literal** y el **detalle que agrega el usuario** quedan siempre en el ticket (garantía del servidor, no de la IA).
* Prioridad: parte de la del caso y solo sube (urgencia real, seguridad, revisor); ticket resuelto = Baja. **Los tickets de registro nacen "Resuelto"** (como decía tu plantilla) y no ensucian la cola del analista.

## C. Validaciones (nuevo)
| Dónde | Qué valida |
|---|---|
| Mensaje del chat | Vacío, largo máximo (2000), solo símbolos, caracteres repetidos, caracteres de control/invisibles, normalización Unicode; marca intentos de manipular al modelo |
| Datos del ticket | Celular (9 dígitos que empiezan con 9, +51, anexo 3–6, fijo), correo (formato, dominio corporativo, bloquea correos temporales), sede (lista permitida + "¿quisiste decir…?"), IP, hostname, N° inventario/serie, nombre (letras, Title Case), código |
| Formulario | Mismas reglas en el cliente y el servidor (el servidor manda); errores por campo |
| Confirmación | Paso obligatorio de resumen: confirmar / corregir / agregar detalle / cancelar (`CONFIRMAR_ANTES_DE_CREAR`) |
| IA | Cada dato extraído debe aparecer en lo escrito; la descripción del redactor y la corrección del revisor también se verifican |
| Historial / estado | `caso_activo` y `borrador` con lista blanca; el historial se sanea |
| Anti-duplicados | Se consulta **antes** de gastar llamadas de IA |
| Seguridad | CSRF (origen + token), límites por minuto/día, bloqueo de login por usuario e IP, roles, sesión con caducidad, sin sesiones para anónimos, cookie Secure/HttpOnly/Strict |

## D. Front (nuevo)
**Asistente**: respuesta en streaming con etapas ("Entendiendo tu consulta…", "Redactando el ticket…") · botones de temas frecuentes tomados de la base de conocimiento · respuestas rápidas (Sí/No/Derivar/Salir, Confirmar/Corregir…) · barra de progreso del guion · alerta de prioridad alta/crítica · **formulario de datos** con validación y detalles opcionales · tarjeta del ticket creado (prioridad, SLA, calidad, copiar número) · valoración 👍/👎 y copiar por mensaje · contador de caracteres · Enter/Shift+Enter, atajo "/" · dictado por voz · aviso sin conexión y botón Reintentar · **la conversación sobrevive a recargar** · nueva conversación · descargar conversación · modo oscuro · diseño móvil (el chat es una hoja desplegable) · accesibilidad (aria-live, foco, reduced-motion).
**Mis solicitudes**: datos reales (antes eran de ejemplo) con prioridad, estado y tiempo de respuesta/vencido, detalle en ventana, actualización automática. **Estadísticas reales** (tickets del mes, % cerrado sin analista, mis abiertos/vencidos, % de respuestas útiles).
**Panel del analista**: filtros (estado, prioridad, nivel, SLA vencido), búsqueda, orden, contadores, **cambio de estado con nota**, **"Razonamiento de la IA"** por ticket (agentes + línea de tiempo), exportar **CSV**, auto-actualización, eliminar con auditoría.
**Login**: mostrar contraseña, mensajes de bloqueo, modo Microsoft.

## E. Backend / API (nuevo)
`sesion` (roles, CSRF, bloqueo, Entra ID) · `seguridad` · `validaciones` · `ui` · `mis_tickets` · `temas` · `estadisticas` · `feedback` · `actualizar_ticket` · `ticket_ia` · `salud` · `tickets_analista` (SLA, CSV) · `eliminar_ticket` (solo analista, auditado). Migraciones versionadas (`sql/migraciones/*.sql` + `scripts/migrar.php`): tablas `rate_limit`, `sesiones`, `feedback`, `ticket_eventos`, `agentes_log` e índices.

## F. Azure (nuevo)
`Dockerfile` + Apache (CSP estricta, HSTS, archivos internos fuera de la web) · `config.php` por variables de entorno (sin credenciales en el código) · MySQL con TLS verificado · sesiones en base de datos · migraciones automáticas al arrancar · `infra/main.bicep` (App Service, MySQL Flexible, ACR, Key Vault con identidad administrada, Log Analytics, red privada opcional, Entra ID opcional) · `infra/desplegar.sh` · `.github/workflows/azure.yml` (CI/CD con OIDC) · guía `AZURE.md`.

## G. Cómo correrlo
**Local (sin Azure)**: copia `config.local.example.php` → `config.local.php` y rellénalo; crea la base y corre `php scripts/migrar.php`; luego `php -S localhost:8000 -t .` y abre `http://localhost:8000/public/login.html` (en desarrollo, `admin` entra como analista, como antes).
**Pruebas**: `php tests/probar_agentes.php` (56) y `php tests/probar_validaciones.php` (66).
**Azure**: ver `AZURE.md`.

## H. Qué cambia respecto a tu versión anterior (revisa antes de actualizar)
1. `config.php` se reescribió: tus credenciales deben ir en `config.local.php` (local) o en variables de entorno (Azure).
2. En **producción** no hay contraseña por defecto: define `CLAVE_USUARIO` y `CLAVE_ANALISTA` (distintas). El panel del analista y el borrado ya no están abiertos a cualquier usuario.
3. Hay que ejecutar las migraciones (`php scripts/migrar.php`) para las tablas nuevas; sin ellas la app funciona pero sin límites de uso/feedback/historial (`/api/salud.php` lo marca "degradado").
4. Los tickets de registro (resueltos con la guía) quedan en estado **Resuelto**; desactívalo con `TICKET_RESUELTO_QUEDA_RESUELTO=0`.
5. Tras reunir los datos hay un paso de confirmación; desactívalo con `CONFIRMAR_ANTES_DE_CREAR=0`.
6. El front ya no usa scripts ni estilos en línea (requisito de la CSP).
