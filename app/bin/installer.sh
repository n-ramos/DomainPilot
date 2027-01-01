#!/bin/sh
# Prépare .env.production avec des secrets aléatoires. N'écrase jamais un fichier existant.
#   bin/installer.sh https://domaines.exemple.fr
set -eu
cd "$(dirname "$0")/.."
URL=${1:?Adresse publique attendue, par exemple https://domaines.exemple.fr}
FICHIER=${2:-.env.production}
[ ! -e "$FICHIER" ] || { echo "$FICHIER existe déjà : rien n'a été modifié." >&2; exit 1; }
umask 077
cat > "$FICHIER" <<FIN
APP_URL=$URL
APP_KEY=base64:$(openssl rand -base64 32)
DB_PASSWORD=$(openssl rand -hex 24)
REDIS_PASSWORD=$(openssl rand -hex 24)
RENDERER_TOKEN=$(openssl rand -hex 32)
DOMAINPILOT_TIMEZONE=Europe/Paris
DOMAINPILOT_PURCHASES_ENABLED=false
RESEND_ADMIN_API_KEY=
RESEND_WEBHOOK_SECRET=
GOOGLE_CLIENT_ID=
GOOGLE_CLIENT_SECRET=
FIN
# Images publiées : « docker compose » trouve seul ses fichiers si le second argument est .env.
if [ -n "${DOMAINPILOT_REGISTRY:-}" ]; then
    cat >> "$FICHIER" <<FIN
DOMAINPILOT_REGISTRY=$DOMAINPILOT_REGISTRY
DOMAINPILOT_VERSION=${DOMAINPILOT_VERSION:-latest}
COMPOSE_PROJECT_NAME=domainpilot
COMPOSE_FILE=compose.production.yaml:compose.local.yaml
FIN
fi
echo "$FICHIER créé, lisible par toi seul."
echo "Garde APP_KEY dans ton gestionnaire de mots de passe : sans elle, les jetons d'une sauvegarde sont illisibles."
