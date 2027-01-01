#!/bin/sh
set -e
# Le système de fichiers est en lecture seule : ces dossiers vivent en mémoire.
mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views
if [ "${DOMAINPILOT_OPTIMIZE:-1}" = 1 ]; then
    php artisan optimize --quiet
fi
exec "$@"
