#!/usr/bin/env bash
# Deploy production Tuffero di VPS CloudPanel (DEPLOYMENT_RUNBOOK.md bagian 3.3).
# Dijalankan sebagai root:  bash deploy-production.sh [ref]   ref = tag rilis atau origin/main (bawaan).
# Perintah aplikasi berjalan sebagai user site (tuffero), bukan root.
# Seeder TIDAK otomatis: RolePermissionSeeder menyinkronkan ulang izin role, jalankan manual bila rilis membutuhkannya.
# Lewati backup (hanya deploy pertama, sebelum backup dikonfigurasi):  SKIP_BACKUP=1 bash deploy-production.sh
set -euo pipefail

APP="${APP:-/home/tuffero/htdocs/tuffero.com}"
SITE_USER="${SITE_USER:-tuffero}"
PHP="${PHP:-/usr/bin/php8.5}"
REF="${1:-origin/main}"

as_site() { sudo -u "$SITE_USER" -H bash -c "cd '$APP' && $*"; }

[ "$(id -u)" -eq 0 ] || { echo "Jalankan sebagai root."; exit 1; }
[ -f "$APP/.env" ] || { echo "$APP/.env tidak ada. Buat dulu (izin 600)."; exit 1; }

as_site "git fetch --tags --prune origin && git checkout -q --detach '$REF'"
echo "Kode: $(as_site 'git log -1 --format="%h %s"')"

as_site "composer install --no-dev --optimize-autoloader --no-interaction --no-progress"
as_site "npm ci --no-audit --no-fund && npm run build"

if [ "${SKIP_BACKUP:-0}" != "1" ]; then
    as_site "$PHP artisan backup:run"
fi

as_site "$PHP artisan down --retry=60"
# Toko dibuka lagi walau migrasi gagal; galatnya tetap menghentikan skrip (set -e).
trap 'as_site "$PHP artisan up" || true' EXIT
as_site "$PHP artisan migrate --force"
as_site "[ -L public/storage ] || $PHP artisan storage:link"
as_site "$PHP artisan optimize"
as_site "$PHP artisan queue:restart"
systemctl reload php8.5-fpm

echo "Selesai. Cek: curl -s https://tuffero.com/api/v1/health"
