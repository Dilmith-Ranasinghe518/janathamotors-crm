#!/usr/bin/env bash
set -e

echo "=== Janatha Motors CRM — Hostinger Deployment Script ==="

# Repository root = the Laravel app
ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$ROOT_DIR"

# One-time move from the old backend/ + frontend/ layout: bring over the server's
# .env and uploaded files (petty cash receipts) that git doesn't track.
if [ -d backend ]; then
    if [ -f backend/.env ] && [ ! -f .env ]; then
        echo "Moving backend/.env to the project root..."
        mv backend/.env .env
    fi
    if [ -d backend/storage/app/public ]; then
        echo "Moving uploaded files from backend/storage/app/public..."
        mkdir -p storage/app/public
        cp -Rn backend/storage/app/public/. storage/app/public/ 2>/dev/null || true
    fi
    if [ -d backend/storage/app/private ]; then
        mkdir -p storage/app/private
        cp -Rn backend/storage/app/private/. storage/app/private/ 2>/dev/null || true
    fi
    echo "Old backend/ folder kept for safety. Delete it once the site works: rm -rf backend frontend"
fi

# Ensure .env exists
if [ ! -f .env ]; then
    echo "Notice: .env not found. Copying .env.example..."
    cp .env.example .env
    echo "Please remember to update database credentials in .env!"
fi

PHP_BIN="${PHP_BIN:-php}"
COMPOSER_BIN="${COMPOSER_BIN:-composer}"

# Site shows "back soon" while updating; always brought back up, even if a step fails.
# Laravel's cached package/config lists can name packages that are no longer installed
# (e.g. dev-only ones after a plain `composer install`), which stops artisan from starting.
# They are rebuilt below.
rm -f bootstrap/cache/packages.php bootstrap/cache/services.php bootstrap/cache/config.php \
      bootstrap/cache/events.php bootstrap/cache/routes-v7.php

$PHP_BIN artisan down --retry=15 2>/dev/null || true
# Always bring the site back up, even if a step fails (deleting the flag file works even
# when artisan itself can't start).
trap '$PHP_BIN artisan up >/dev/null 2>&1 || rm -f storage/framework/down' EXIT

echo "Step 1: Installing Composer dependencies (no-dev, optimized)..."
# Hostinger disables proc_open, which Composer needs to run Laravel's post-install scripts,
# so skip them and run package discovery directly (it doesn't need proc_open).
$COMPOSER_BIN install --no-dev --optimize-autoloader --no-interaction --no-scripts
$PHP_BIN artisan package:discover --ansi

echo "Step 2: Checking application key..."
if ! grep -q "^APP_KEY=base64:" .env 2>/dev/null; then
    $PHP_BIN artisan key:generate --force
fi

echo "Step 3: Running database migrations..."
$PHP_BIN artisan migrate --force

echo "Step 4: Ensuring storage link exists..."
# A plain symlink (PHP's symlink() can be disabled on shared hosting).
[ -L public/storage ] && rm public/storage
[ -e public/storage ] || ln -s ../storage/app/public public/storage

echo "Step 5: Optimizing caches (config, routes, views)..."
$PHP_BIN artisan config:cache
$PHP_BIN artisan route:cache
$PHP_BIN artisan view:cache

echo "=== Deployment Finished Successfully! ==="
