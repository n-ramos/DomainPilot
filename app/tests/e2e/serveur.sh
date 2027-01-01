#!/bin/sh
# Base « domainpilot_e2e » recréée à chaque lancement ; bases Redis 4 et 5 réservées. Ne touche ni la base de développement ni celle de Pest.
set -e
cd "$(dirname "$0")/../.."
# Stockage à part : la démo de développement garde ses aperçus.
export LARAVEL_STORAGE_PATH="${TMPDIR:-/tmp}/domainpilot-e2e"
mkdir -p "$LARAVEL_STORAGE_PATH/app/private" "$LARAVEL_STORAGE_PATH/logs" "$LARAVEL_STORAGE_PATH/framework/cache/data" "$LARAVEL_STORAGE_PATH/framework/sessions" "$LARAVEL_STORAGE_PATH/framework/views"
export APP_ENV=local APP_DEBUG=false APP_URL=http://localhost:8010 DB_URL= DB_CONNECTION=pgsql DB_DATABASE=domainpilot_e2e \
    REDIS_DB=4 REDIS_CACHE_DB=5 CACHE_STORE=redis QUEUE_CONNECTION=redis SESSION_DRIVER=database \
    DOMAINPILOT_DEMO=true DOMAINPILOT_REQUIRE_MFA=false DOMAINPILOT_PURCHASES_ENABLED=true \
    RENDERER_URL=http://renderer.sim.test RENDERER_TOKEN=renderer-e2e RESEND_ADMIN_API_KEY= PHP_CLI_SERVER_WORKERS=4
php -r '$p = new PDO("pgsql:host=".(getenv("DB_HOST") ?: "127.0.0.1").";port=".(getenv("DB_PORT") ?: "54350").";dbname=postgres", getenv("DB_USERNAME") ?: "domainpilot", getenv("DB_PASSWORD") ?: "domainpilot"); $p->query("select 1 from pg_database where datname = '"'"'domainpilot_e2e'"'"'")->fetch() || $p->exec("create database domainpilot_e2e");'
# Un verrou laissé par un arrêt brutal bloquerait la préparation.
php artisan cache:clear
php artisan queue:clear redis --queue=default --force
php artisan migrate:fresh --seed --force --no-interaction
echo 'mot-de-passe-e2e' | php artisan domainpilot:user member membre@domainpilot.test --name="Lou Membre" --project=Planiko --role=viewer --password-stdin
php artisan queue:work redis --queue=operations,default,monitoring,previews --sleep=0.2 &
W=$!
php artisan schedule:work >/dev/null &
C=$!
# « artisan serve » laisse ses processus orphelins à l'arrêt : serveur PHP lancé directement.
ROUTER="$PWD/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php"
# Laravel lit LARAVEL_STORAGE_PATH dans $_ENV, vide avec le php.ini fourni par PHP.
(cd public && exec php -d variables_order=EGPCS -S 127.0.0.1:8010 "$ROUTER") &
S=$!
# Les processus fils de « php -S » (PHP_CLI_SERVER_WORKERS) survivent à leur parent : ils s'arrêtent d'abord.
trap 'pkill -P $S 2>/dev/null; kill $W $C $S 2>/dev/null' EXIT INT TERM
wait $S
