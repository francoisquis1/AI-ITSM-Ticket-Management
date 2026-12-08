// ============================================================
// Mesa de Ayuda en Azure
//
//   Azure App Service (Linux, contenedor)  <-- imagen en Azure Container Registry (pull con identidad administrada)
//        |  secretos por referencia a Key Vault (sin contraseñas en la configuración)
//        v
//   Azure Database for MySQL – Flexible Server (TLS obligatorio)
//   Log Analytics (logs HTTP y de consola del contenedor)
//
// Opcionales:
//   redPrivada = true      -> la base de datos NO tiene acceso público: VNet + subred delegada + DNS privado
//   entraClientId != ''    -> inicio de sesión con Microsoft Entra ID (App Service Authentication) en vez de contraseña compartida
//
// Uso (ver AZURE.md):
//   az group create -n rg-mesa-ayuda -l eastus2
//   az deployment group create -g rg-mesa-ayuda -f infra/main.bicep -p infra/main.parameters.json
// ============================================================

targetScope = 'resourceGroup'

@description('Prefijo para nombrar los recursos (minúsculas y números, 3-12 caracteres).')
@minLength(3)
@maxLength(12)
param prefijo string = 'mesaayuda'

@description('Región de Azure. Por defecto, la del grupo de recursos.')
param ubicacion string = resourceGroup().location

@description('Plan de App Service. B1 basta para empezar; P0v3/P1v3 para producción con más carga.')
@allowed(['B1', 'B2', 'B3', 'P0v3', 'P1v3', 'P2v3'])
param skuPlan string = 'B1'

@description('Tamaño de la base de datos (Burstable es la opción económica).')
param dbSku string = 'Standard_B1ms'

@description('Usuario administrador de MySQL (lo usa la aplicación).')
param dbAdminUser string = 'mesaadmin'

@description('Contraseña del administrador de MySQL (mín. 12 caracteres, con mayúsculas, minúsculas y números).')
@secure()
@minLength(12)
param dbAdminPassword string

@description('Claves de la API de Gemini separadas por coma, en orden de prioridad.')
@secure()
param geminiApiKeys string

@description('Contraseña de acceso para usuarios (modo clave). Ignorada si activas Entra ID.')
@secure()
param claveUsuario string = ''

@description('Contraseña de acceso para analistas (modo clave). Debe ser distinta a la de usuarios.')
@secure()
param claveAnalista string = ''

@description('Modelos de Gemini separados por coma (vacío = los predeterminados de la aplicación).')
param geminiModelos string = ''

@description('Sedes permitidas separadas por coma (vacío = cualquiera). Ej: Lima,Lambayeque,Chiclayo')
param sedesValidas string = ''

@description('Dominios de correo permitidos separados por coma (vacío = cualquiera). Ej: empresa.com')
param correoDominios string = ''

@description('true = base de datos sin acceso público (VNet + DNS privado). Recomendado en producción.')
param redPrivada bool = false

@description('Id de cliente (appId) del registro de aplicación de Entra ID. Si lo indicas, se activa el inicio de sesión con Microsoft.')
param entraClientId string = ''

@description('Secreto de cliente del registro de aplicación de Entra ID (solo si usas Entra ID).')
@secure()
param entraClientSecret string = ''

@description('Etiqueta inicial de la imagen del contenedor.')
param imagenTag string = 'latest'

// ------------------------------------------------------------
// Nombres
// ------------------------------------------------------------
var sufijo = take(uniqueString(resourceGroup().id), 6)
var nombreWeb = '${prefijo}-web-${sufijo}'
var nombrePlan = '${prefijo}-plan-${sufijo}'
var nombreAcr = take('acr${prefijo}${sufijo}', 50)
var nombreKv = take('kv${prefijo}${sufijo}', 24)
var nombreDb = '${prefijo}-mysql-${sufijo}'
var nombreLogs = '${prefijo}-logs-${sufijo}'
var nombreVnet = '${prefijo}-vnet-${sufijo}'
var usaEntra = !empty(entraClientId)
var dnsPrivadoMysql = '${nombreDb}.private.mysql.database.azure.com'

// Roles integrados de Azure
var rolAcrPull = '7f951dda-4ed3-4680-a7ca-43fe172d538d'
var rolKvSecretsUser = '4633458b-17de-404a-8b3c-d1dc4d0f6df1'

// ------------------------------------------------------------
// Registros de diagnóstico
// ------------------------------------------------------------
resource logs 'Microsoft.OperationalInsights/workspaces@2023-09-01' = {
  name: nombreLogs
  location: ubicacion
  properties: {
    sku: { name: 'PerGB2018' }
    retentionInDays: 30
  }
}

// ------------------------------------------------------------
// Red privada (opcional)
// ------------------------------------------------------------
resource vnet 'Microsoft.Network/virtualNetworks@2023-11-01' = if (redPrivada) {
  name: nombreVnet
  location: ubicacion
  properties: {
    addressSpace: { addressPrefixes: ['10.40.0.0/16'] }
    subnets: [
      {
        name: 'snet-app'
        properties: {
          addressPrefix: '10.40.1.0/24'
          delegations: [
            { name: 'appservice', properties: { serviceName: 'Microsoft.Web/serverFarms' } }
          ]
        }
      }
      {
        name: 'snet-db'
        properties: {
          addressPrefix: '10.40.2.0/24'
          delegations: [
            { name: 'mysql', properties: { serviceName: 'Microsoft.DBforMySQL/flexibleServers' } }
          ]
        }
      }
    ]
  }
}

resource dnsPrivado 'Microsoft.Network/privateDnsZones@2020-06-01' = if (redPrivada) {
  name: dnsPrivadoMysql
  location: 'global'
}

resource dnsVinculo 'Microsoft.Network/privateDnsZones/virtualNetworkLinks@2020-06-01' = if (redPrivada) {
  parent: dnsPrivado
  name: 'vinculo-${nombreVnet}'
  location: 'global'
  properties: {
    registrationEnabled: false
    virtualNetwork: { id: vnet.id }
  }
}

// ------------------------------------------------------------
// Container Registry (imágenes de la aplicación)
// ------------------------------------------------------------
resource acr 'Microsoft.ContainerRegistry/registries@2023-07-01' = {
  name: nombreAcr
  location: ubicacion
  sku: { name: 'Basic' }
  properties: {
    adminUserEnabled: false   // se accede con identidad administrada, no con usuario/contraseña
  }
}

// ------------------------------------------------------------
// MySQL Flexible Server
// ------------------------------------------------------------
resource mysql 'Microsoft.DBforMySQL/flexibleServers@2023-12-30' = {
  name: nombreDb
  location: ubicacion
  sku: {
    name: dbSku
    tier: startsWith(dbSku, 'Standard_B') ? 'Burstable' : (startsWith(dbSku, 'Standard_D') ? 'GeneralPurpose' : 'MemoryOptimized')
  }
  properties: {
    version: '8.0.21'
    administratorLogin: dbAdminUser
    administratorLoginPassword: dbAdminPassword
    storage: { storageSizeGB: 20, autoGrow: 'Enabled' }
    backup: { backupRetentionDays: 7, geoRedundantBackup: 'Disabled' }
    network: redPrivada ? {
      delegatedSubnetResourceId: resourceId('Microsoft.Network/virtualNetworks/subnets', nombreVnet, 'snet-db')
      privateDnsZoneResourceId: dnsPrivado.id
    } : {
      publicNetworkAccess: 'Enabled'
    }
  }
  dependsOn: [dnsVinculo]   // si no hay red privada, esta dependencia se ignora
}

resource baseDatos 'Microsoft.DBforMySQL/flexibleServers/databases@2023-12-30' = {
  parent: mysql
  name: 'mesa_ayuda'
  properties: {
    charset: 'utf8mb4'
    collation: 'utf8mb4_unicode_ci'
  }
}

// Con acceso público: solo servicios de Azure (el App Service). Con red privada no hace falta ninguna regla.
resource reglaAzure 'Microsoft.DBforMySQL/flexibleServers/firewallRules@2023-12-30' = if (!redPrivada) {
  parent: mysql
  name: 'AllowAzureServices'
  properties: {
    startIpAddress: '0.0.0.0'
    endIpAddress: '0.0.0.0'
  }
}

// ------------------------------------------------------------
// Key Vault: guarda los secretos; la aplicación los lee con su identidad (sin claves en la configuración)
// ------------------------------------------------------------
resource kv 'Microsoft.KeyVault/vaults@2023-07-01' = {
  name: nombreKv
  location: ubicacion
  properties: {
    tenantId: tenant().tenantId
    sku: { family: 'A', name: 'standard' }
    enableRbacAuthorization: true
    enableSoftDelete: true
    softDeleteRetentionInDays: 7
    publicNetworkAccess: 'Enabled'
  }
}

resource secDb 'Microsoft.KeyVault/vaults/secrets@2023-07-01' = {
  parent: kv
  name: 'db-password'
  properties: { value: dbAdminPassword }
}

resource secGemini 'Microsoft.KeyVault/vaults/secrets@2023-07-01' = {
  parent: kv
  name: 'gemini-keys'
  properties: { value: geminiApiKeys }
}

resource secClaveUsuario 'Microsoft.KeyVault/vaults/secrets@2023-07-01' = if (!usaEntra && !empty(claveUsuario)) {
  parent: kv
  name: 'clave-usuario'
  properties: { value: claveUsuario }
}

resource secClaveAnalista 'Microsoft.KeyVault/vaults/secrets@2023-07-01' = if (!usaEntra && !empty(claveAnalista)) {
  parent: kv
  name: 'clave-analista'
  properties: { value: claveAnalista }
}

resource secEntra 'Microsoft.KeyVault/vaults/secrets@2023-07-01' = if (usaEntra) {
  parent: kv
  name: 'entra-secret'
  properties: { value: entraClientSecret }
}

// ------------------------------------------------------------
// App Service (Linux, contenedor)
// ------------------------------------------------------------
resource plan 'Microsoft.Web/serverfarms@2023-12-01' = {
  name: nombrePlan
  location: ubicacion
  kind: 'linux'
  sku: { name: skuPlan }
  properties: { reserved: true }
}

// Referencia a un secreto de Key Vault: App Service la resuelve con la identidad de la aplicación
var kvRef = '@Microsoft.KeyVault(VaultName=${nombreKv};SecretName='

var ajustesBase = [
  { name: 'WEBSITES_PORT', value: '80' }
  { name: 'WEBSITES_ENABLE_APP_SERVICE_STORAGE', value: 'false' }
  { name: 'WEBSITES_CONTAINER_START_TIME_LIMIT', value: '300' }
  { name: 'APP_ENTORNO', value: 'produccion' }
  { name: 'TRUST_PROXY', value: '1' }
  { name: 'SESSION_DRIVER', value: 'db' }
  { name: 'AUTO_MIGRAR', value: '1' }
  { name: 'DB_HOST', value: mysql.properties.fullyQualifiedDomainName }
  { name: 'DB_PORT', value: '3306' }
  { name: 'DB_NAME', value: 'mesa_ayuda' }
  { name: 'DB_USER', value: dbAdminUser }
  { name: 'DB_PASS', value: '${kvRef}db-password)' }
  { name: 'DB_SSL', value: '1' }
  { name: 'GEMINI_API_KEYS', value: '${kvRef}gemini-keys)' }
]
var ajustesClave = (!usaEntra && !empty(claveUsuario)) ? [
  { name: 'AUTH_MODO', value: 'clave' }
  { name: 'CLAVE_USUARIO', value: '${kvRef}clave-usuario)' }
] : []
var ajustesClaveAnalista = (!usaEntra && !empty(claveAnalista)) ? [
  { name: 'CLAVE_ANALISTA', value: '${kvRef}clave-analista)' }
] : []
var ajustesEntra = usaEntra ? [
  { name: 'AUTH_MODO', value: 'easyauth' }
  { name: 'MICROSOFT_PROVIDER_AUTHENTICATION_SECRET', value: '${kvRef}entra-secret)' }
] : []
var ajustesOpcionales = concat(
  empty(geminiModelos) ? [] : [{ name: 'GEMINI_MODELOS', value: geminiModelos }],
  empty(sedesValidas) ? [] : [{ name: 'SEDES_VALIDAS', value: sedesValidas }],
  empty(correoDominios) ? [] : [{ name: 'CORREO_DOMINIOS', value: correoDominios }],
  redPrivada ? [{ name: 'WEBSITE_DNS_SERVER', value: '168.63.129.16' }] : []
)

resource web 'Microsoft.Web/sites@2023-12-01' = {
  name: nombreWeb
  location: ubicacion
  kind: 'app,linux,container'
  identity: { type: 'SystemAssigned' }
  dependsOn: [vnet]   // si no hay red privada, esta dependencia se ignora
  properties: {
    serverFarmId: plan.id
    httpsOnly: true
    clientAffinityEnabled: true
    virtualNetworkSubnetId: redPrivada ? resourceId('Microsoft.Network/virtualNetworks/subnets', nombreVnet, 'snet-app') : null
    siteConfig: {
      linuxFxVersion: 'DOCKER|${acr.properties.loginServer}/mesa-ayuda:${imagenTag}'
      acrUseManagedIdentityCreds: true
      alwaysOn: true
      http20Enabled: true
      minTlsVersion: '1.2'
      ftpsState: 'Disabled'
      healthCheckPath: '/api/salud.php'
      appSettings: concat(ajustesBase, ajustesClave, ajustesClaveAnalista, ajustesEntra, ajustesOpcionales)
    }
  }
}

// La identidad de la aplicación puede bajar imágenes y leer los secretos (y nada más)
resource rolAcr 'Microsoft.Authorization/roleAssignments@2022-04-01' = {
  scope: acr
  name: guid(acr.id, web.id, rolAcrPull)
  properties: {
    roleDefinitionId: subscriptionResourceId('Microsoft.Authorization/roleDefinitions', rolAcrPull)
    principalId: web.identity.principalId
    principalType: 'ServicePrincipal'
  }
}

resource rolKv 'Microsoft.Authorization/roleAssignments@2022-04-01' = {
  scope: kv
  name: guid(kv.id, web.id, rolKvSecretsUser)
  properties: {
    roleDefinitionId: subscriptionResourceId('Microsoft.Authorization/roleDefinitions', rolKvSecretsUser)
    principalId: web.identity.principalId
    principalType: 'ServicePrincipal'
  }
}

// Inicio de sesión con Microsoft Entra ID (opcional). El health check queda excluido para que Azure pueda sondear la app.
resource auth 'Microsoft.Web/sites/config@2023-12-01' = if (usaEntra) {
  parent: web
  name: 'authsettingsV2'
  properties: {
    platform: { enabled: true, runtimeVersion: '~1' }
    globalValidation: {
      requireAuthentication: true
      unauthenticatedClientAction: 'RedirectToLoginPage'
      redirectToProvider: 'azureactivedirectory'
      excludedPaths: ['/api/salud.php']
    }
    identityProviders: {
      azureActiveDirectory: {
        enabled: true
        registration: {
          openIdIssuer: '${environment().authentication.loginEndpoint}${tenant().tenantId}/v2.0'
          clientId: entraClientId
          clientSecretSettingName: 'MICROSOFT_PROVIDER_AUTHENTICATION_SECRET'
        }
        validation: { allowedAudiences: ['api://${entraClientId}'] }
      }
    }
    login: { tokenStore: { enabled: false } }
  }
}

// Logs HTTP y de consola (stdout/stderr del contenedor) hacia Log Analytics
resource diagnostico 'Microsoft.Insights/diagnosticSettings@2021-05-01-preview' = {
  scope: web
  name: 'a-log-analytics'
  properties: {
    workspaceId: logs.id
    logs: [
      { category: 'AppServiceHTTPLogs', enabled: true }
      { category: 'AppServiceConsoleLogs', enabled: true }
      { category: 'AppServiceAppLogs', enabled: true }
      { category: 'AppServicePlatformLogs', enabled: true }
    ]
  }
}

// ------------------------------------------------------------
// Resultados (los usa infra/desplegar.sh y el workflow de GitHub)
// ------------------------------------------------------------
output urlSitio string = 'https://${web.properties.defaultHostName}'
output nombreWebApp string = web.name
output nombreAcr string = acr.name
output servidorAcr string = acr.properties.loginServer
output nombreKeyVault string = kv.name
output servidorMysql string = mysql.properties.fullyQualifiedDomainName
output urlRetornoEntra string = 'https://${web.properties.defaultHostName}/.auth/login/aad/callback'
