# Mesa de ayuda – pipeline de agentes

> Versión 21: lee también **`CAMBIOS_v21.md`** (todo lo implementado) y **`AZURE.md`** (despliegue en Azure). Este archivo explica la parte de agentes de IA.

Antes, **una sola llamada** a Gemini conversaba, clasificaba el caso, extraía datos, decidía si era TI y decidía
cuándo cerrar. Ahora cada proceso es **un agente con su propio prompt, su propia salida JSON y su propia validación**.
**La IA propone; el servidor decide.**

## Qué hace cada agente (`api/agentes.php`)

| Etapa | Agente | Responsabilidad | Qué valida el servidor |
|---|---|---|---|
| Entender | `triage` | ¿Es TI? urgencia, seguridad, cancelar | valores en listas cerradas; coherencia (saludo ⇒ no TI) |
| Entender | `matcher` | Qué caso del catálogo aplica, con confianza y casos descartados | el id existe; umbral de confianza; ambigüedad ⇒ **pregunta en vez de adivinar** |
| Entender | `extractor` | Datos que el usuario ya dio | **cada dato debe aparecer en lo que el usuario escribió** (si no, se descarta y se vuelve a pedir) |
| Responder | `conversador` | Solo redacta el mensaje (único con la personalidad) | — |
| Ticket | `descartes` | Qué se probó, qué causas quedan descartadas, hipótesis | se apoya en la **traza real** de pasos (la anota el servidor, no la IA) |
| Ticket | `redactor` | "Descripción del Incidente" | debe apoyarse en lo dicho; si inventa, se usa la descripción verificada |
| Ticket | `revisor` | QA: datos inventados, incoherencias, prioridad | su corrección también se verifica; solo puede **subir** la prioridad |

Triage + matcher + extractor corren **en paralelo** (1 sola espera). El guion paso a paso sigue siendo 100 % del
servidor (0 llamadas a IA). Si un agente falla, ese paso usa el respaldo que ya existía; solo si **ninguno** responde
y no había conversación en curso se deriva un ticket N1 genérico.

## Instalación
1. Copia los archivos de este zip sobre tu proyecto (**no incluye `config.php`**, no se tocó).
2. Opcional pero recomendado: `mysql -u root -p mesa_ayuda < sql/agentes_log.sql` (tabla `agentes_log`).
   Sin ella todo funciona igual.
3. Prueba la lógica: `php tests/probar_agentes.php` (56 pruebas, sin Gemini ni BD).

## Qué cambia en los tickets
* **Descripción** redactada (error literal, desde cuándo, impacto, pruebas previas) en vez de una frase.
* **Diagnóstico previo** con: resultado, *pruebas realizadas paso por paso*, causas descartadas, punto de falla, causa probable
  (marcada como hipótesis), sugerencia al analista y, en tickets genéricos, los **casos de la base descartados y por qué**.
* **Prioridad** = la del caso, que solo sube por urgencia real (impacto/seguridad) o por el revisor; ticket resuelto = Baja.
* Si el mensaje es vago o ambiguo, el asistente **pregunta antes de asumir** (máx. 2 veces).

## Ajustes opcionales (pégalos en `config.php`; si no, valen estos)
```php
const AGENTES_CONFIANZA_MIN  = 70;    // confianza mínima (0-100) para activar un caso. Más alto = pregunta más, se equivoca menos
const AGENTES_MARGEN_AMBIGUO = 15;    // si otro caso queda a menos de este margen, se pregunta
const AGENTES_REVISION_FINAL = true;  // false = sin agente revisor (1 llamada menos por ticket)
const AGENTES_PARALELO       = true;
const AGENTES_TIMEOUT        = 45;    // seg. por llamada
const AGENTES_MODELOS = ['redactor' => ['gemini-3.5-flash', 'gemini-3.6-flash'], 'revisor' => ['gemini-3.5-flash']]; // modelo mejor para redactar/revisar
```

## Cómo afinar (el "porqué" de cada decisión)
* **DevTools → Network → respuesta `fin` → `debug`**: `agentes` (quién corrió, modelo, ms, su análisis), `decision_caso`
  (confianza y motivo), `extractor_rechazados` (lo que la IA intentó inventar), `ticket_avisos`, `ticket_revision`.
* **Tabla `agentes_log`**: la salida JSON de cada agente por ticket. Úsala para ver dónde se equivoca un prompt.
* Para mejorar el matcher, mejora el `SINTOMA` de cada caso y su aclaración `NO aplica ...` (es lo que compara).
* Para mejores descartes, agrega `CAUSA_PASOS` a los casos (ver `_7.plantilla_casos.txt`).

## Costo / cuota (importante en plan gratuito)
Primer mensaje: 3 llamadas en paralelo (+1 si hay que conversar). Pasos del guion: 0. Pedir datos: 1.
Crear el ticket: 2–3 (descartes solo si hay pruebas). Con `AGENTES_REVISION_FINAL=false` baja una más.

## Archivos
`api/agentes.php` (nuevo) · `api/consultar_kb.php` (orquesta) · `api/helpers.php` (traza, prioridad, ficha, anti-duplicado previo) ·
`public/index.html` (muestra la etapa) · `base_conocimiento/1.personalidad.txt` (ya no pide JSON) · `sql/agentes_log.sql` · `tests/probar_agentes.php`
