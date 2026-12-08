#!/usr/bin/env bash
# ============================================================
# Despliegue completo de la Mesa de Ayuda en Azure (infraestructura + imagen + verificación).
#
#   az login
#   cp infra/main.parameters.example.json infra/main.parameters.json    # y complétalo (NO lo subas a git)
#   ./infra/desplegar.sh rg-mesa-ayuda eastus2
#
# Pasos: 1) grupo de recursos  2) infraestructura (Bicep)  3) imagen en ACR (sin Docker local)
#        4) apunta el App Service a la imagen  5) espera a que /api/salud.php responda
# ============================================================
set -euo pipefail

RG="${1:?Uso: $0 <grupo-de-recursos> <region>   (ej: $0 rg-mesa-ayuda eastus2)}"
REGION="${2:?Falta la región (ej: eastus2, brazilsouth, centralus)}"
RAIZ="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PARAMS="${PARAMS:-$RAIZ/infra/main.parameters.json}"
TAG="${TAG:-$(date +%Y%m%d%H%M%S)}"

[ -f "$PARAMS" ] || { echo "Falta $PARAMS (copia infra/main.parameters.example.json y complétalo)"; exit 1; }
grep -q "PEGA_CLAVE\|CAMBIA-ESTA" "$PARAMS" && { echo "El archivo de parámetros todavía tiene valores de ejemplo (PEGA_CLAVE / CAMBIA-ESTA). Complétalo."; exit 1; }
az account show >/dev/null 2>&1 || { echo "Ejecuta primero: az login"; exit 1; }

echo "==> 1/5 Grupo de recursos $RG ($REGION)"
az group create -n "$RG" -l "$REGION" -o none

echo "==> 2/5 Infraestructura (App Service, MySQL, ACR, Key Vault, Log Analytics)... tarda ~10 min la primera vez"
SALIDA=$(az deployment group create -g "$RG" -f "$RAIZ/infra/main.bicep" -p "@$PARAMS" -p imagenTag="$TAG" \
          --query 'properties.outputs' -o json)
ACR=$(echo "$SALIDA" | python3 -c "import sys,json; print(json.load(sys.stdin)['nombreAcr']['value'])")
WEB=$(echo "$SALIDA" | python3 -c "import sys,json; print(json.load(sys.stdin)['nombreWebApp']['value'])")
URL=$(echo "$SALIDA" | python3 -c "import sys,json; print(json.load(sys.stdin)['urlSitio']['value'])")
SRV=$(echo "$SALIDA" | python3 -c "import sys,json; print(json.load(sys.stdin)['servidorAcr']['value'])")

echo "==> 3/5 Construyendo la imagen en el Container Registry ($ACR) — no necesitas Docker instalado"
( cd "$RAIZ" && az acr build -r "$ACR" -t "mesa-ayuda:$TAG" -t "mesa-ayuda:latest" . )

echo "==> 4/5 Apuntando el App Service a mesa-ayuda:$TAG"
az webapp config container set -g "$RG" -n "$WEB" -i "$SRV/mesa-ayuda:$TAG" -r "https://$SRV" -o none
az webapp restart -g "$RG" -n "$WEB" -o none

echo "==> 5/5 Esperando a que el sitio responda ($URL/api/salud.php)..."
for i in $(seq 1 40); do
  CODIGO=$(curl -s -o /tmp/salud.json -w '%{http_code}' "$URL/api/salud.php" || true)
  if [ "$CODIGO" = "200" ]; then echo "    OK -> $(cat /tmp/salud.json)"; break; fi
  echo "    intento $i/40 (HTTP $CODIGO)..."; sleep 10
done
[ "$CODIGO" = "200" ] || { echo "El sitio no respondió. Revisa: az webapp log tail -g $RG -n $WEB"; exit 1; }

echo
echo "LISTO: $URL"
echo "  - Si usas Entra ID, registra esta URL de retorno en tu aplicación: $URL/.auth/login/aad/callback"
echo "  - Logs en vivo:  az webapp log tail -g $RG -n $WEB"
