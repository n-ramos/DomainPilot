#!/bin/sh
# Sauvegarde, contrôle et restauration, depuis l'hôte Docker.
#   bin/sauvegarde.sh creer [dossier]
#   bin/sauvegarde.sh verifier <archive>     restaure dans une base temporaire, puis la supprime
#   bin/sauvegarde.sh restaurer <archive>    remplace la base et les aperçus, après confirmation
# PROJET : nom du projet Compose (domainpilot par défaut, visible dans Dokploy).
# SAUVEGARDE_CLE : fichier contenant une phrase secrète ; l'archive est alors chiffrée (AES-256).
# SAUVEGARDE_JOURS : âge maximal des archives créées ici, 14 par défaut.
set -eu
umask 077
PROJET=${PROJET:-domainpilot}
ACTION=${1:-}

conteneur() {
    id=$(docker ps -q --filter "label=com.docker.compose.project=$PROJET" --filter "label=com.docker.compose.service=$1" | head -1)
    [ -n "$id" ] || { echo "Service « $1 » introuvable dans le projet « $PROJET »." >&2; exit 1; }
    echo "$id"
}
pg() { docker exec -i "$BASE" "$@"; }
ouvrir() {
    TMP=$(mktemp -d)
    trap 'rm -rf "$TMP"' EXIT
    case "$1" in
        *.enc) openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 -pass "file:${SAUVEGARDE_CLE:?Archive chiffrée : SAUVEGARDE_CLE attendu}" -in "$1" | tar -xf - -C "$TMP" ;;
        *) tar -xf "$1" -C "$TMP" ;;
    esac
    (cd "$TMP" && sha256sum -c --quiet empreintes) || { echo 'Archive altérée.' >&2; exit 1; }
}

case "$ACTION" in
    creer)
        BASE=$(conteneur postgres); WEB=$(conteneur web)
        DOSSIER=${2:-sauvegardes}
        mkdir -p "$DOSSIER"
        TMP=$(mktemp -d)
        trap 'rm -rf "$TMP"' EXIT
        pg pg_dump -U domainpilot -Fc domainpilot > "$TMP/base.dump"
        docker exec "$WEB" tar -C /app/storage/app/private -cf - . > "$TMP/fichiers.tar"
        (cd "$TMP" && sha256sum base.dump fichiers.tar > empreintes)
        SORTIE="$DOSSIER/domainpilot-$(date +%Y%m%d-%H%M%S).tar"
        if [ -n "${SAUVEGARDE_CLE:-}" ]; then
            SORTIE="$SORTIE.enc"
            tar -C "$TMP" -cf - base.dump fichiers.tar empreintes | openssl enc -aes-256-cbc -pbkdf2 -iter 600000 -salt -pass "file:$SAUVEGARDE_CLE" -out "$SORTIE"
        else
            tar -C "$TMP" -cf "$SORTIE" base.dump fichiers.tar empreintes
        fi
        find "$DOSSIER" -maxdepth 1 -name 'domainpilot-*.tar*' -mtime "+${SAUVEGARDE_JOURS:-14}" -delete
        echo "$SORTIE"
        ;;
    verifier)
        BASE=$(conteneur postgres)
        ouvrir "${2:?Archive attendue}"
        pg dropdb -U domainpilot --if-exists domainpilot_controle
        pg createdb -U domainpilot domainpilot_controle
        pg pg_restore -U domainpilot -d domainpilot_controle --no-owner --exit-on-error < "$TMP/base.dump"
        pg psql -U domainpilot -d domainpilot_controle -Atc "select 'domaines : '||(select count(*) from domains)||', entrées DNS : '||(select count(*) from dns_records)||', connexions : '||(select count(*) from connections)||', journal : '||(select count(*) from audit_logs)"
        pg dropdb -U domainpilot domainpilot_controle
        echo "fichiers : $(tar -tf "$TMP/fichiers.tar" | grep -vc '/$' || true)"
        ;;
    restaurer)
        BASE=$(conteneur postgres); WEB=$(conteneur web); WORKER=$(conteneur worker); CRON=$(conteneur scheduler)
        ouvrir "${2:?Archive attendue}"
        if [ "${CONFIRMER:-}" != "$PROJET" ]; then
            printf 'La base et les aperçus de « %s » seront remplacés. Saisis le nom du projet pour continuer : ' "$PROJET"
            read -r reponse
            [ "$reponse" = "$PROJET" ] || { echo 'Annulé.' >&2; exit 1; }
        fi
        # L'état actuel est gardé avant remplacement ; la base n'est remplacée que si toute la restauration réussit.
        AVANT="$(dirname "$2")/avant-restauration"
        "$0" creer "$AVANT"
        # Quoi qu'il arrive ensuite, les tâches de fond repartent : sinon la surveillance s'arrête sans rien dire.
        trap 'docker start "$WORKER" "$CRON" >/dev/null; rm -rf "$TMP"; [ -n "${FINI:-}" ] || echo "Restauration interrompue. L’état précédent est dans $AVANT." >&2' EXIT
        trap 'exit 1' INT TERM
        docker stop "$WORKER" "$CRON" >/dev/null
        pg pg_restore -U domainpilot -d domainpilot --clean --if-exists --no-owner --single-transaction --exit-on-error < "$TMP/base.dump"
        docker exec -i "$WEB" sh -c 'find /app/storage/app/private -mindepth 1 -delete && tar -C /app/storage/app/private -xf -' < "$TMP/fichiers.tar"
        FINI=1
        echo 'Restauré. Relance un déploiement si la sauvegarde vient d’une version plus ancienne : les migrations se rejouent.'
        ;;
    *) sed -n '2,9p' "$0" >&2; exit 2 ;;
esac
