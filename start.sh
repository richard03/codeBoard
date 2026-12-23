#!/bin/zsh
# Spustí PHP dev server. Výchozí je jen localhost: aplikace klonuje libovolná repozitáře a nemá přihlášení.
# Pro přístup z jiných strojů (např. přes Tailscale): CB_HOST=0.0.0.0 ./start.sh
cd "$(dirname "$0")"
exec php -d memory_limit=1G -S "${CB_HOST:-127.0.0.1}:${CB_PORT:-8082}" -t public public/router.php
