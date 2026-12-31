#!/bin/sh
set -e
cd /var/www/html

# 確保 storage 子目錄存在並讓 PHP-FPM (www-data) 可寫，避免 500
mkdir -p storage/framework/{sessions,views,cache/data} storage/logs bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache 2>/dev/null || true
chmod -R 775 storage bootstrap/cache 2>/dev/null || true

# Render 預設要求服務監聽 PORT（例如 10000）
NGINX_CONF="/etc/nginx/conf.d/default.conf"
if [ -n "${PORT}" ] && [ "${PORT}" != "80" ]; then
  sed -i "s/listen 80;/listen ${PORT};/" "$NGINX_CONF"
fi

echo "Caching config..."
php artisan config:cache

echo "Caching routes..."
php artisan route:cache

echo "Creating storage link if missing..."
php artisan storage:link 2>/dev/null || true

# 使用 MongoDB，無需 migrate；若日後有 SQL 再取消註解
# php artisan migrate --force

# 台中活動金額規則同步至 MongoDB validator；失敗不影響網站啟動
echo "Updating Taichung price validator..."
php scripts/update-taichung-validator.php || echo "WARNING: Taichung price validator update failed"

echo "Render deploy script done."
