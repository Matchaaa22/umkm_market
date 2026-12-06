#!/bin/sh
# Startup sequence. Every stage logs with a "[deploy]" or "[migrate]" prefix.
# Stage 1 preflight -> web-server config + volume checks -> stage 2 migrate -> stage 3 selfcheck (background) -> apache
set -e

ts() { date -u +%Y-%m-%dT%H:%M:%SZ; }
say() { echo "[$(ts)] [deploy] $1"; }

echo "===== DEPLOY REPORT START ====="
php /opt/docker/preflight.php || true

# --- Apache config + uploads volume (informational; never aborts)
UP=/var/www/html/uploads
if out=$(apache2ctl -t 2>&1); then say "PASS apache config: $out"; else say "FAIL apache config: $out"; fi
if grep -q " $UP " /proc/mounts 2>/dev/null; then say "PASS uploads is a mounted volume: $(grep " $UP " /proc/mounts | awk '{print $1" ("$3")"}')"
else say "WARN uploads is NOT a separate mount (data will be lost on redeploy)"; fi
say "INFO uploads owner/mode: $(stat -c '%U:%G %a' $UP/products 2>/dev/null || echo 'n/a')  disk: $(df -h $UP 2>/dev/null | awk 'NR==2{print $4" free of "$2}')"
if su -s /bin/sh www-data -c "touch $UP/products/.write_test && rm -f $UP/products/.write_test" 2>/dev/null; then
  say "PASS uploads writable by www-data"
else
  say "FAIL uploads NOT writable by www-data (product image upload will fail)"
fi

# --- Stage 2: migrations + admin seed (fatal on failure so Coolify shows the error)
if ! php /opt/db/migrate.php; then
  say "FAIL migrations failed -> container exiting (see [migrate] ERROR above)"
  echo "===== DEPLOY REPORT END (overall: FAILED - migrations) ====="
  exit 1
fi

# --- Stage 3: HTTP self-check runs in background once Apache is up
php /opt/docker/selfcheck.php &

say "INFO starting apache"
exec apache2-foreground
