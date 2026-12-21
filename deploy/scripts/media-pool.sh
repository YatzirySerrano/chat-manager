#!/usr/bin/env bash
# Own PHP-FPM pool for the requests that send chat files and pictures, so viewers waiting
# for a slow NAS never use up the processes of the rest of the application,
# and a long video is not cut by the request_terminate_timeout of the pages.
# Run as root; safe to repeat. Any failed check restores the previous files.
set -euo pipefail

DOMAIN="${1:-mensajes.mr-lana.com}"
POOLS="${POOLS:-/etc/php/8.4/fpm/pool.d}"
SITES="${SITES:-/etc/nginx/sites-enabled}"
MAP="${MAP:-/etc/nginx/conf.d/chat-manager-media.conf}"
FPM="${FPM:-php-fpm8.4}"
SERVICE="${SERVICE:-php8.4-fpm}"
OLD=/run/php/php8.4-fpm-chat-manager.sock
NEW=/run/php/php8.4-fpm-chat-manager-media.sock

pool=$(grep -lxF '[chat-manager]' "$POOLS"/*.conf | head -1 || true)
[ -n "$pool" ] || { echo "No se encontró el pool [chat-manager] en $POOLS"; exit 1; }
site=$(grep -lE "server_name[^;]*[[:space:]]${DOMAIN//./\\.}" "$SITES"/* | head -1 || true)
[ -n "$site" ] || { echo "No se encontró el sitio $DOMAIN en $SITES"; exit 1; }
site=$(readlink -f "$site")
media="$POOLS/chat-manager-media.conf"

backup=$(mktemp -d /root/chat-manager-media.XXXXXX 2>/dev/null || mktemp -d)
cp -p "$site" "$backup/site"
[ ! -f "$media" ] || cp -p "$media" "$backup/pool"
[ ! -f "$MAP" ] || cp -p "$MAP" "$backup/map"

restore() {
    echo "Falló una comprobación: se restauran los archivos anteriores."
    cat "$backup/site" > "$site"
    if [ -f "$backup/pool" ]; then cp -p "$backup/pool" "$media"; else rm -f "$media"; fi
    if [ -f "$backup/map" ]; then cp -p "$backup/map" "$MAP"; else rm -f "$MAP"; fi
}
trap restore ERR

sed -E \
    -e 's|^\[chat-manager\]$|[chat-manager-media]|' \
    -e "s|^listen[[:space:]]*=.*|listen = $NEW|" \
    -e '/^(pm(\..*)?|request_terminate_timeout)[[:space:]]*=/d' \
    "$pool" > "$media"
cat >> "$media" <<'POOL'

pm = dynamic
pm.max_children = 40
pm.start_servers = 6
pm.min_spare_servers = 4
pm.max_spare_servers = 10
pm.max_requests = 500
request_terminate_timeout = 1800s
POOL

cat > "$MAP" <<NGINX
# Written by deploy/scripts/media-pool.sh
map \$request_uri \$chat_manager_fpm {
    default unix:$OLD;
    ~^/conversations/[^/?]+/messages/[^/?]+/attachments/ unix:$NEW;
    ~^/team-chat/(threads|internal)/([^?]+/)?attachments/ unix:$NEW;
    ~^/descargas/ unix:$NEW;
    ~^/(conversations/[^/?]+/contact|contacts/[^/?]+|users/[^/?]+)/avatar unix:$NEW;
}
NGINX

if ! grep -qF 'fastcgi_pass $chat_manager_fpm;' "$site"; then
    grep -qF "fastcgi_pass unix:$OLD;" "$site"
    sed -i "s|fastcgi_pass unix:$OLD;|fastcgi_pass \$chat_manager_fpm;|" "$site"
fi

"$FPM" -t
systemctl reload "$SERVICE"
for _ in $(seq 1 20); do [ ! -S "$NEW" ] || break; sleep 0.5; done
[ -S "$NEW" ]
nginx -t
systemctl reload nginx
trap - ERR
echo "Listo: los archivos usan su propio grupo de procesos. Respaldo en $backup"
