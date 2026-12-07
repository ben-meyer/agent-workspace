#!/usr/bin/env bash
# Zero-surprise deploy on the VPS: run from the app directory as the deploy user.
set -euo pipefail
php artisan down --retry=15 || true
git pull --ff-only
composer install --no-dev --optimize-autoloader --no-interaction
npm ci && npm run build
php artisan migrate --force
php artisan optimize
php artisan queue:restart
php artisan reverb:restart
php artisan up
