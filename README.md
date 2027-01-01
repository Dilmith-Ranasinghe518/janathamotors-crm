# Janatha Motors — Invoice & Inventory Management System

A spare-parts shop management system: inventory, customers, invoicing, and
role-based admin: one Laravel app with a React (Vite) front end in
`resources/js`, talking to its own token-based JSON API. See [DEVELOPMENT_PLAN.md](DEVELOPMENT_PLAN.md)
(or the styled [DEVELOPMENT_PLAN.html](DEVELOPMENT_PLAN.html)) for the full
architecture, data model, and deployment plan this scaffold follows.

## Stack

- **Laravel 13** (PHP 8.3+), MySQL, Sanctum (bearer-token auth),
  `spatie/laravel-permission` for roles/permissions, `barryvdh/laravel-dompdf`
  for invoice PDFs.
- **React 19** + Vite (through `laravel-vite-plugin`), Tailwind CSS v4,
  TanStack Query, React Router, Recharts. Light/dark theme via a `dark` class
  on `<html>`, saved in `localStorage`.

## Folder structure

Standard Laravel layout at the repository root:

| Folder | What's in it |
|---|---|
| `app/`, `routes/`, `database/`, `config/`, `tests/` | The Laravel API |
| `resources/js/` | The React app (entry: `main.jsx`, pages, components) |
| `resources/css/app.css` | Tailwind and the theme colours |
| `resources/views/app.blade.php` | The page that loads the React app (every non-API URL) |
| `resources/views/invoices/` … | PDF templates (bills, delivery notes, transfers) |
| `public/` | Web root: `index.php`, icons, `manifest.json`, `sw.js` (offline) |
| `public/build/` | Built React files. **Committed**, because the live server doesn't run npm |

## Prerequisites

- PHP 8.3+, Composer
- Node 20+, npm
- MySQL/MariaDB running locally

> **If you also have Homebrew's MySQL installed alongside XAMPP**: the two
> run as separate servers. On this machine, XAMPP's bundled MariaDB (the one
> phpMyAdmin connects to) runs on **port 3307**, while a Homebrew MySQL
> install occupies the default **port 3306**. `.env` is set to
> `DB_PORT=3307` so the app's data is the same data you see in phpMyAdmin.
> Run `lsof -iTCP:3307 -iTCP:3306 -sTCP:LISTEN` if tables ever "disappear" —
> it usually means a command connected to the wrong instance.

## First-time setup

### 1. Database

```bash
mysql -u root -e "CREATE DATABASE IF NOT EXISTS janatha_motors CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
```

### 2. App

```bash
composer install
npm install
cp .env.example .env   # already present locally; adjust DB_* if your MySQL differs
php artisan key:generate
php artisan migrate --seed
```

This seeds:
- Roles: **Admin**, **Manager**, **Cashier**, **Inventory Clerk** (see
  `database/seeders/RolePermissionSeeder.php` for the permission matrix)
- An admin login: **admin@janathamotors.lk / password** — change this
  password immediately in a real deployment
- Default settings: company name, invoice prefix (`JM-INV-`), tax rate

### 3. Run it

```bash
php artisan serve --port=8000   # terminal 1
npm run dev                     # terminal 2: hot-reloads the React app
```

Open http://127.0.0.1:8000 and sign in with the admin credentials above.

Before committing front-end changes, run `npm run build` so `public/build`
holds the new files.

## What's implemented

- Token-based auth (Sanctum), roles & permissions (Spatie), permission-gated
  API routes and frontend navigation/routes
- Inventory: categories, brands, products with SKU/compatible-models,
  stock ledger as the single source of truth for on-hand quantity, manual
  stock adjustments, low-stock flagging
- Suppliers & purchases: recording a purchase increments stock via the ledger
- Customers: profiles, running due balance, per-customer invoice history
- Invoices: atomic invoice numbering (`JM-INV-00001`, ...), automatic stock
  deduction with an availability check, partial payments, due tracking,
  void/return with stock reversal, server-rendered PDF download
- Dashboard: today/week/month sales, outstanding due, low-stock list,
  top-selling parts, 14-day revenue chart
- Admin: user management (create/deactivate, assign one role per user),
  role management (create roles, toggle permissions), company/invoice
  settings
- Light/dark theme, applied consistently across the app

## Deploying (Hostinger hPanel)

The repository root goes in the site folder; the root `.htaccess` sends every
request to `public/` and blocks the rest of the app. After pulling, run:

```bash
bash deploy.sh
```

It installs Composer packages, runs migrations, links storage and rebuilds
Laravel's caches. The scheduler cron is `* * * * * php /path/to/site/artisan schedule:run`.

**Moving from the old `backend/` + `frontend/` layout (once):** `deploy.sh`
moves the server's `backend/.env` and uploaded receipts to the new places.
Update the cron path from `…/backend/artisan` to `…/artisan`. When the site
works, delete the leftover `backend/` and `frontend/` folders.
