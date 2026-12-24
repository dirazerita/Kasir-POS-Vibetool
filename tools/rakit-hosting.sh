#!/bin/sh
# Rakit folder siap unggah: server, pustaka PHP tanpa alat uji, dan aplikasi web hasil build.
# Pakai: sh tools/rakit-hosting.sh <folder tujuan>. Jalankan "npm run build" di web/ lebih dulu.
set -e
A="$(cd "$(dirname "$0")/.." && pwd)"
T="${1:?sebutkan folder tujuan}"
[ -f "$A/server/public/app/index.html" ] || { echo "Aplikasi web belum dibangun"; exit 1; }
mkdir -p "$T"
[ -z "$(ls -A "$T")" ] || { echo "Folder tujuan harus kosong"; exit 1; }
cd "$A/server"
tar --exclude=./vendor --exclude=./node_modules --exclude=./.env --exclude=./tests --exclude='./database/*.sqlite*' --exclude='./storage/logs/*.log' --exclude='./storage/app/private/*' --exclude='./storage/framework/views/*.php' --exclude='./storage/framework/cache/data/*' -cf - . | tar -xf - -C "$T"
cd "$T"
composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist --no-progress
cat > .htaccess <<'H'
# Bila folder ini langsung menjadi akar domain, semua permintaan diarahkan ke public/ dan berkas lain tidak bisa dibuka.
<IfModule mod_rewrite.c>
RewriteEngine On
RewriteRule ^(.*)$ public/$1 [L]
</IfModule>
H
echo "Paket siap di $T"
