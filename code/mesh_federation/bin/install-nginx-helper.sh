#!/bin/sh
# One-time root installer for Mesh Federation automatic Nginx apply helper.
# Usage: sudo bash install-nginx-helper.sh [staging_dir] [server_domain]
set -eu

SCRIPT_DIR=$(cd "$(dirname "$0")" && pwd)
APP_DIR=$(cd "$SCRIPT_DIR/.." && pwd)
NC_ROOT=$(cd "$APP_DIR/../.." && pwd)

fail() {
    printf '{"ok":false,"error":"%s","message":"%s"}\n' "$1" "$2"
    exit 1
}

[ "$(id -u)" -eq 0 ] || fail "root_required" "Script must be run as root (sudo)."
command -v nginx >/dev/null 2>&1 || fail "nginx_not_found" "Nginx binary not found on this host."

STAGING_DIR=${1:-}
DOMAIN=${2:-}

if [ -z "$STAGING_DIR" ] && command -v php >/dev/null 2>&1 && [ -f "$NC_ROOT/config/config.php" ]; then
    STAGING_DIR=$(php -r '
        $c = @include $argv[1];
        if (is_array($c) && !empty($c["datadirectory"])) {
            echo rtrim($c["datadirectory"], "/") . "/mf-nginx-staging";
        }
    ' "$NC_ROOT/config/config.php" 2>/dev/null || true)
fi

if [ -z "$STAGING_DIR" ]; then
    STAGING_DIR="$NC_ROOT/data/mf-nginx-staging"
fi

mkdir -p "$STAGING_DIR"
chown www-data:www-data "$STAGING_DIR"
chmod 0770 "$STAGING_DIR"

install -o root -g root -m 0755 "$SCRIPT_DIR/mf-nginx-apply" /usr/local/sbin/mf-nginx-apply
printf 'staging_dir=%s\n' "$STAGING_DIR" > /etc/mf-nginx-apply.conf
chmod 0644 /etc/mf-nginx-apply.conf

printf 'www-data ALL=(root) NOPASSWD: /usr/local/sbin/mf-nginx-apply\n' > /etc/sudoers.d/mf-nginx-apply
chmod 0440 /etc/sudoers.d/mf-nginx-apply
if command -v visudo >/dev/null 2>&1; then
    if ! visudo -cf /etc/sudoers.d/mf-nginx-apply >/dev/null 2>&1; then
        rm -f /etc/sudoers.d/mf-nginx-apply
        fail "visudo_failed" "Validation failed for /etc/sudoers.d/mf-nginx-apply"
    fi
fi

# Ensure placeholder mf-locations.inc exists so nginx -t succeeds
mkdir -p /etc/nginx/conf.d
if [ ! -f /etc/nginx/conf.d/mf-locations.inc ]; then
    printf '# Mesh Federation DS proxy locations (populated automatically)\n' > /etc/nginx/conf.d/mf-locations.inc
    chmod 0644 /etc/nginx/conf.d/mf-locations.inc
fi

VHOST=""
if ! grep -Rqs 'mf-locations\.inc' /etc/nginx 2>/dev/null; then
    if [ -n "$DOMAIN" ]; then
        SAFE_DOMAIN=$(printf '%s' "$DOMAIN" | tr -cd 'a-zA-Z0-9._-')
        if [ -n "$SAFE_DOMAIN" ]; then
            VHOST=$(grep -rslF "$SAFE_DOMAIN" /etc/nginx/sites-enabled/ /etc/nginx/conf.d/ 2>/dev/null | grep -v 'mf-maps\.conf' | head -n 1 || true)
        fi
    fi
    if [ -z "$VHOST" ]; then
        VHOST=$(grep -rslE 'nextcloud|index\.php' /etc/nginx/sites-enabled/ /etc/nginx/conf.d/ 2>/dev/null | grep -v 'mf-maps\.conf' | head -n 1 || true)
    fi
    if [ -z "$VHOST" ]; then
        fail "vhost_not_found" "Nextcloud vhost not found in /etc/nginx. Add 'include /etc/nginx/conf.d/mf-locations.inc;' inside server{} manually."
    fi

    mkdir -p /var/backups/mf-nginx
    BK_VHOST="/var/backups/mf-nginx/vhost-$(date +%Y%m%d%H%M%S)-$$.bak"
    cp -a "$VHOST" "$BK_VHOST"

    if grep -qE '^[[:space:]]*server_name[[:space:]]' "$VHOST"; then
        awk '
            !done && /^[[:space:]]*server_name[[:space:]]/ {
                print
                print "    include /etc/nginx/conf.d/mf-locations.inc;"
                done=1
                next
            }
            { print }
        ' "$VHOST" > "${VHOST}.mf-tmp"
    else
        awk '
            !done && /^[[:space:]]*server[[:space:]]*\{/ {
                print
                print "    include /etc/nginx/conf.d/mf-locations.inc;"
                done=1
                next
            }
            { print }
        ' "$VHOST" > "${VHOST}.mf-tmp"
    fi
    mv "${VHOST}.mf-tmp" "$VHOST"

    if ! nginx -t >/dev/null 2>&1; then
        cp -a "$BK_VHOST" "$VHOST"
        fail "vhost_nginx_test_failed" "Failed to auto-insert include into $VHOST (rolled back)."
    fi
    nginx -s reload >/dev/null 2>&1 || true
fi

printf '{"ok":true,"message":"helper_installed","staging_dir":"%s","vhost":"%s"}\n' "$STAGING_DIR" "$VHOST"
exit 0
