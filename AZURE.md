# Desplegar la Mesa de Ayuda en Azure

Resultado: una página web pública con HTTPS (`https://<nombre>.azurewebsites.net`) con el asistente, el panel del
analista y la base de datos administrada, sin credenciales dentro del código.

## 1. Qué se crea

```
Usuarios ──HTTPS──> Azure App Service (Linux, contenedor)  ──TLS──> Azure Database for MySQL (Flexible Server)
                         │  imagen: Azure Container Registry (se descarga con identidad administrada, sin contraseña)
                         │  secretos: Azure Key Vault (referencias @Microsoft.KeyVault, sin claves en la configuración)
                         └──> API de Gemini (internet)         logs: Log Analytics
```

| Recurso | Para qué | Costo (orden de magnitud)* |
|---|---|---|
| App Service Plan B1 (Linux) | Ejecuta el sitio y la API | decenas de USD/mes |
| MySQL Flexible Server B1ms, 20 GB | Tickets, sesiones, límites de uso | decenas de USD/mes |
| Container Registry Basic | Guarda la imagen | pocos USD/mes |
| Key Vault, Log Analytics | Secretos y logs | centavos a pocos USD/mes |

\* Verifica precios reales de tu región en la calculadora de Azure. Consumo de Gemini aparte (límite diario por usuario configurable).

## 2. Requisitos
* Suscripción de Azure y [Azure CLI](https://learn.microsoft.com/cli/azure/install-azure-cli) — **o usa Azure Cloud Shell (bash)** en el portal, sin instalar nada.
* Una o más claves de la API de Gemini (https://aistudio.google.com/app/apikey), idealmente de proyectos distintos.
* El código en tu máquina (o en GitHub si usarás CI/CD).

## 3. Despliegue con un comando

```bash
az login
cp infra/main.parameters.example.json infra/main.parameters.json   # completa las claves (este archivo NO se sube a git)
./infra/desplegar.sh rg-mesa-ayuda eastus2
```

El script: crea el grupo de recursos → despliega `infra/main.bicep` (~10 min la primera vez) → construye la imagen **en Azure**
(`az acr build`, no necesitas Docker) → apunta el App Service a la imagen → espera a que `/api/salud.php` responda → imprime la URL.

Al arrancar, el contenedor aplica solo las migraciones (`scripts/migrar.php`): crea todas las tablas en la base vacía.

### Parámetros importantes (`infra/main.parameters.json`)
| Parámetro | Qué hace |
|---|---|
| `dbAdminPassword` | Contraseña de MySQL (≥12 caracteres). Se guarda en Key Vault. |
| `geminiApiKeys` | `clave1,clave2` en orden de prioridad. |
| `claveUsuario` / `claveAnalista` | Contraseñas de acceso (modo clave). **Deben ser distintas**: la de analista abre el panel. |
| `sedesValidas`, `correoDominios` | Validan sede y correo de los tickets (vacío = sin restricción). |
| `redPrivada` | `true` = la base de datos no tiene acceso público (recomendado en producción). |
| `entraClientId`, `entraClientSecret` | Activan el inicio de sesión con Microsoft (sección 5). |
| `skuPlan` | `B1` para empezar; `P0v3`/`P1v3` con más carga. |

## 4. Verificar
```bash
curl https://<tu-sitio>.azurewebsites.net/api/salud.php            # {"estado":"ok"}
```
* `ok` → todo bien · `degradado` → funciona pero falta algo (entra como analista y abre `/api/salud.php?detalle` para ver qué) · HTTP 503 → la base de datos no responde.
* Abre el sitio, ingresa con `claveUsuario` y reporta una falla de prueba. Entra con `claveAnalista` para ver el panel.
* Logs en vivo: `az webapp log tail -g rg-mesa-ayuda -n <web-app>`.

## 5. Inicio de sesión con Microsoft Entra ID (recomendado)
Con contraseña compartida cualquiera que la conozca entra y el "usuario" es solo un nombre escrito. Con Entra ID cada persona entra con su cuenta de la empresa y el sistema sabe quién es.

1. **Registro de aplicación**: Entra ID → *Registros de aplicaciones* → Nuevo. Tipo de cuenta: *solo este directorio*. URI de redirección (Web): `https://<tu-sitio>.azurewebsites.net/.auth/login/aad/callback`.
2. En *Certificados y secretos* crea un secreto de cliente. Anota el **Id de aplicación (cliente)** y el secreto.
3. En *Roles de aplicación* crea el rol **Analista** (valor `Analista`, tipo *Usuarios/Grupos*).
4. Despliega con `entraClientId` y `entraClientSecret` completos (se omiten `claveUsuario`/`claveAnalista`). Bicep activa *App Service Authentication* y pone `AUTH_MODO=easyauth`.
5. *Aplicaciones empresariales* → tu app → *Usuarios y grupos*: asigna el rol **Analista** a quienes atenderán tickets. (Activa "Asignación requerida" si solo quieres personas autorizadas.)

Notas: la identidad solo se acepta si Azure tiene la autenticación activa (`WEBSITE_AUTH_ENABLED`); una cabecera falsificada se rechaza (probado). El código de usuario será la parte local del correo (`aruiz@empresa.com` → `aruiz`). Si la sesión caduca, basta recargar la página.

## 6. Red privada (producción)
`redPrivada=true` crea una VNet con dos subredes (app y base de datos), DNS privado y quita el acceso público a MySQL. El App Service se integra a la VNet. La plantilla se validó con `bicep build`/`lint`; **no se desplegó** en una suscripción real: pruébala primero en un grupo de recursos de prueba.

## 7. CI/CD con GitHub Actions
`.github/workflows/azure.yml` prueba el código (sintaxis PHP/JS, pruebas unitarias, plantilla Bicep) y, en `main`, construye la imagen en el Container Registry y la despliega, verificando `/api/salud.php`. Autenticación **sin secretos de larga duración** (OIDC):

```bash
SUB=$(az account show --query id -o tsv); RG=rg-mesa-ayuda
APPID=$(az ad app create --display-name gh-mesa-ayuda --query appId -o tsv)
az ad sp create --id $APPID
az role assignment create --assignee $APPID --role Contributor --scope /subscriptions/$SUB/resourceGroups/$RG
az ad app federated-credential create --id $APPID --parameters '{
  "name":"github-produccion","issuer":"https://token.actions.githubusercontent.com",
  "subject":"repo:TU_ORG/TU_REPO:environment:produccion","audiences":["api://AzureADTokenExchange"]}'
```
En GitHub → *Settings*: **Secrets** `AZURE_CLIENT_ID` (=`$APPID`), `AZURE_TENANT_ID`, `AZURE_SUBSCRIPTION_ID`; **Variables** `RESOURCE_GROUP`, `ACR_NAME`, `WEBAPP_NAME` (salidas del despliegue de Bicep); crea el *Environment* `produccion` (puedes exigir aprobación manual).

## 8. Operación

| Tarea | Cómo |
|---|---|
| Cambiar casos de la base de conocimiento | Edita `base_conocimiento/*.txt` y haz push (CI reconstruye) o ejecuta `desplegar.sh`. |
| Rotar una clave (Gemini, contraseñas) | Key Vault → el secreto → *Nueva versión*; luego `az webapp restart`. Sin tocar código. |
| Ver qué decidió la IA en un ticket | Panel del analista → *Razonamiento de la IA*. |
| Escalar | Sube `skuPlan` o el número de instancias: las sesiones están en la base de datos, así que no se pierden. |
| Respaldos | MySQL Flexible Server hace copias automáticas (7 días). Restauración desde el portal. |
| Dominio propio | App Service → *Dominios personalizados* + certificado administrado gratuito. |
| Migraciones | Automáticas al iniciar (`AUTO_MIGRAR=1`). Manual: `php scripts/migrar.php`. |

## 9. Lista de seguridad
- [x] HTTPS obligatorio, TLS ≥ 1.2, FTP deshabilitado, HSTS.
- [x] Sin credenciales en el código ni en la imagen: Key Vault + identidad administrada.
- [x] MySQL con TLS y verificación del certificado (probado con una CA propia).
- [x] CSP estricta, sin scripts/estilos en línea; `config.php`, base de conocimiento, `sql/` y `scripts/` fuera de la carpeta pública (404 probado en Apache).
- [x] Roles usuario/analista; el panel, el borrado y el cambio de estado exigen analista; cada usuario solo ve sus tickets.
- [x] CSRF (origen + token), cookie `Secure/HttpOnly/SameSite=Strict`, bloqueo de intentos de login, límites de uso por minuto y por día.
- [ ] **Pendiente por tu parte**: rotar las claves que estaban en el `config.php` original (se compartieron en un chat), usar `redPrivada=true`, y Entra ID en vez de contraseña compartida.

## 10. Solución de problemas

| Síntoma | Causa probable |
|---|---|
| El sitio da 503 / "Application Error" al inicio | La imagen aún no existe en el ACR (corre `az acr build`) o la base está arrancando; mira `az webapp log tail`. |
| `/api/salud.php` → `degradado` | Falta clave de Gemini, contraseñas de acceso o migraciones. Detalle con `?detalle` (como analista). |
| `SQLSTATE[HY000] [2002]`/SSL | Con `redPrivada=false` revisa la regla `AllowAzureServices`; si el certificado no valida, copia el bundle de Azure al contenedor y define `DB_SSL_CA`. |
| Login rechaza siempre | `claveUsuario` vacía (en producción no hay clave por defecto) o intentos bloqueados 15 min. |
| Las claves de Key Vault no se leen (`@Microsoft.KeyVault(...)` literal) | El rol *Key Vault Secrets User* tarda unos minutos en propagarse: `az webapp restart`. |
| Respuestas lentas o cortadas | Cuota de Gemini: agrega más claves en `geminiApiKeys`. El asistente cambia de clave/modelo solo. |

## 11. Qué está probado y qué no
**Probado en este desarrollo** (con Gemini simulado): lógica completa, endpoints, seguridad, front en navegador simulado, la configuración de Apache+PHP del contenedor (rutas, archivos bloqueados, cabeceras, variables de entorno, HTTPS tras proxy), sesiones en base de datos, conexión MySQL con TLS verificado, migraciones sobre base vacía y existente, y la plantilla Bicep (`build` + `lint` sin avisos).

**No probado** (requiere tu suscripción): la construcción real de la imagen Docker, el despliegue de la plantilla en Azure, Entra ID de extremo a extremo, la red privada, el workflow de GitHub y el comportamiento con el **Gemini real** (calidad de prompts y umbrales; empieza revisando `agentes_log` y *Razonamiento de la IA*).
