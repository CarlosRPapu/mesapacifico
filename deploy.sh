#!/usr/bin/env bash
set -euo pipefail

# Despliegue seguro para Hostinger (Mesa Pacífico).
# Uso: bash deploy.sh
# Opcional: DEPLOY_BRANCH=main PUBLIC_HTML=/ruta/a/public_html bash deploy.sh

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PUBLIC_HTML="${PUBLIC_HTML:-$(cd "$APP_DIR/.." && pwd)/public_html}"
BRANCH="${DEPLOY_BRANCH:-main}"

if [ ! -d "$PUBLIC_HTML" ]; then
  echo "No se encontró public_html en: $PUBLIC_HTML" >&2
  exit 1
fi

cd "$APP_DIR"

echo "Actualizando código desde origin/$BRANCH..."
git pull --ff-only origin "$BRANCH"

echo "Publicando assets en $PUBLIC_HTML (sin tocar index.php ni .htaccess)..."
for dir in css js icons images build; do
  if [ -d "$APP_DIR/public/$dir" ]; then
    mkdir -p "$PUBLIC_HTML/$dir"
    rsync -a "$APP_DIR/public/$dir/" "$PUBLIC_HTML/$dir/"
  fi
done

rsync -a "$APP_DIR/public/sw.js" "$PUBLIC_HTML/sw.js"
rsync -a "$APP_DIR/public/manifest.webmanifest" "$PUBLIC_HTML/manifest.webmanifest"

echo "Ejecutando migraciones y optimizando cachés..."
php artisan migrate --force
php artisan optimize:clear
php artisan optimize

echo "Despliegue completado."
