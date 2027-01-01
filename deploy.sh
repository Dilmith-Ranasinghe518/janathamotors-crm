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

echo "Step 1: Installing Composer dependencies (no-dev, optimized)..."
composer install --no-dev --optimize-autoloader --no-interaction

echo "Step 2: Checking application key..."
if ! grep -q "^APP_KEY=base64:" .env 2>/dev/null; then
    php artisan key:generate --force
fi

echo "Step 3: Running database migrations..."
php artisan migrate --force

echo "Step 4: Ensuring storage link exists..."
rm -f public/storage 2>/dev/null || true
php artisan storage:link || true

echo "Step 5: Optimizing caches (config, routes, views)..."
php artisan config:cache
php artisan route:cache
php artisan view:cache

echo "=== Deployment Finished Successfully! ==="
