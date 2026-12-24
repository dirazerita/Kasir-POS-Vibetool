#!/bin/sh
# Server uji dengan basis data kosong. Jalankan setelah "npm run build".
set -e
cd "$(dirname "$0")/../../server"
export APP_ENV=local APP_DEBUG=true DB_CONNECTION="${DB_CONNECTION:-sqlite}" ALLOW_DEMO=true ALLOW_REGISTER=true LOG_LEVEL=error POS_LIMIT_FACTOR=100
if [ "$DB_CONNECTION" = sqlite ]; then export DB_DATABASE="${TMPDIR:-/tmp}/kasir-e2e.sqlite"; : > "$DB_DATABASE"; fi
php artisan migrate:fresh --force -q
cd public
PHP_CLI_SERVER_WORKERS=8 exec php -S 127.0.0.1:8123 -t . ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
