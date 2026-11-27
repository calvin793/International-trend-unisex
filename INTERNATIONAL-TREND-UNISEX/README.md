# International Trend Unisex — POS & Inventory

Web-based point-of-sale and stock management for a multi-branch clothing shop. The PHP JSON API is the shared business layer for the web dashboard and future Android/iOS applications.

## Features

- First-run manager account setup; individual manager and employee accounts with role checks.
- Dashboard with today's revenue, sales count, inventory totals, low-stock count and recent receipts.
- Manager finance page with weekly, monthly and yearly sales summaries, expense recording, and a voidable expense audit ledger.
- Public customer shop with WhatsApp contact details, branch-specific available stock, customer accounts, 24-hour stock reservations and a manager order inbox.
- Product catalog with categories, multiple JPG/PNG/WebP photos, colors, sizes, branch stock and buying/selling prices. The inventory list groups products by branch and expands through color/size options to individual stock records for easier review. POS uses one cover image; the public shop shows one card per product with color/size selection and a gallery preview.
- POS cart with one vertically listed product card per same-name/category style and selectable color/size, required customer names and phone numbers, saved-customer lookup by either field, employee discount limits, cash/mobile money/bank/card payments, atomic stock deduction and printable customer receipts. Out-of-stock variants are omitted and stock counts are not shown on POS product cards.
- Staff can enter a negotiated per-item selling price at checkout. The listed price and actual sold price are both retained, and the staff member's discount limit is enforced server-side.
- Optional profile pictures for staff accounts; managers control receipt email, stock notice, low-stock email, and the notification recipient from the dashboard.
- Sales receipts are emailed to the configured manager address. Low-stock email alerts trigger when stock falls to four units or fewer.
- Sales history, receipt reprinting, branch management, employee account activation and stock adjustment audit history.
- Managers can archive and restore stock movement history or POS sales history (all employees or one selected employee) without changing on-hand inventory or financial reports. Saved POS customer phone numbers can be selected to view their receipts or exported as CSV.
- Customer order history hides completed orders after 24 hours while retaining the orders and sales records.
- Installable PWA support uses the International Trend Unisex logo; install prompts require HTTPS outside localhost.
- English-language web interface using the supplied International Trend Unisex logo.
- TZS currency and Dar es Salaam timezone defaults.

## Requirements

- PHP 8.2+
- MySQL 8.0+
- PHP extensions: PDO, pdo_mysql, OpenSSL
- Apache with `mod_rewrite`, Nginx configured to forward requests to `public/index.php`, or PHP's built-in server.

## Installation

1. Create a MySQL database and user (or use the database name in `.env.example`).
2. Copy `.env.example` to `.env` and set `DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD`.
3. Import `database/migrations/001_initial_schema.sql`, then `database/seeders/001_initial_seed.sql`, followed by migrations `002_add_listed_sale_price.sql` through `023_shop_branding_settings.sql` in numerical order. Migration 015 adds return/refund records and end-of-day cash closing tables; migration 016 preserves historical buying prices for accurate gross profit; migration 017 adds staff permissions, attendance, shifts, leave requests, and stock count records; migration 018 adds targets, in-app notifications, login protection, password reset tokens, and opening cash; migration 019 adds commission percentages to monthly targets; migration 020 controls POS access by attendance and records reopened shift events; migration 021 makes targets revenue-only; migration 022 adds manager-controlled internal system branding; migration 023 adds separate public Shop branding.
4. Ensure the web server can write to `public/uploads/` for optional product pictures and to `storage/logs/` if you configure PHP error logging.
5. Set the web server document root to `public/`.
6. Open the website. On the first visit, create the initial manager account. After that, initial setup is disabled and the manager can create employee accounts.
7. For local development, enable the required PHP extensions and run `php -S 127.0.0.1:8000 -t public`; open `http://127.0.0.1:8000`. For trusted Wi-Fi testing, bind to `0.0.0.0:8000` and open the PC's LAN IP on the phone. Do not expose PHP's built-in server to the public internet.
8. PWA installation requires HTTPS except on localhost; plain HTTP from a phone's LAN address can browse the app but cannot install it as a PWA.
9. Check database connectivity at `/api/health`.

The initial manager is assigned to the first active branch inserted by the seed data. No default password or backdoor account is included.

## API

All routes return JSON under `/api/`. Browser write requests use a session cookie and a CSRF token returned by `/api/bootstrap`. Authentication and role checks are performed server-side.

Main endpoints:

- `GET /api/bootstrap`, `POST /api/setup`, `POST /api/login`, `POST /api/logout`, `GET /api/me`
- `GET /api/dashboard`, `GET /api/catalog`
- `GET /api/finance/summary?period=week|month|year&date=YYYY-MM-DD`, `GET/POST /api/expenses`, `DELETE /api/expenses/{id}` (manager only)
- `GET/POST /api/cash-closing`, `GET /api/stock-transfers`, `POST /api/stock-transfers`, `POST /api/stock-transfers/{id}/approve|receive`
- `GET /api/shop/bootstrap`, `GET /api/shop/products?branch_id={id}`, `POST /api/customer/register`, `POST /api/customer/login`, `POST /api/customer/orders`, `GET /api/customer/orders`
- `GET /api/orders` and `POST /api/orders/{id}/complete|reject` (manager only)
- `GET/POST /api/products`, `PATCH/DELETE /api/products/{id}`, `POST /api/products/{id}/variants`, `POST /api/uploads`
- `POST /api/stock/{variantId}/adjust`, `GET /api/stock/movements`, `POST /api/stock/movements/archive|restore` (manager only)
- `GET /api/customer-phones`, `GET /api/customer-phones/sales?phone={number}`, `POST /api/customer-phones/save` (manager only)
- `GET/POST /api/sales`, `GET /api/sales/{id}`, `POST /api/sales/archive`, `POST /api/sales/restore` (manager only)
- `GET/POST /api/staff`, `PATCH/DELETE /api/staff/{id}`
- `GET/POST /api/branches`, `PATCH /api/branches/{id}`
- `GET/POST /api/settings` (manager only)

## Operational notes

- Sale creation locks inventory rows and writes the sale, payment, stock movements and inventory deductions in one database transaction.
- Sale item names and prices are snapshots so later catalog changes do not alter old receipts.
- Migration `002_add_listed_sale_price.sql` is required for per-item POS price overrides. Run it once on existing installations; it preserves existing sale item prices as their listed-price snapshot.
- Migrations `003_notifications_and_profile_pictures.sql`, `004_restock_email_setting.sql`, and `005_gmail_sender_settings.sql` add staff pictures and notification settings. Set `APP_MAIL_FROM`, `APP_SMTP_USERNAME`, `APP_SMTP_PASSWORD` (fallback only), `APP_ENCRYPTION_KEY`, and Gmail SMTP host/port/encryption in `.env`; do not commit or share secrets. Managers may replace the App Password and sender name in the dashboard. App Passwords saved there are encrypted in the database with `APP_ENCRYPTION_KEY` and never returned to the browser. The dashboard includes a test-email button. Sale receipts attach as PNG and require PHP GD and a TrueType font; the system will not substitute another image format. Emails include both plain-text and HTML bodies. The API reports whether Gmail's SMTP server accepted a message, not final inbox delivery or spam-folder placement.
- Apply migration `006_receipt_email_outbox.sql` to persist unsent receipt emails and retry transient delivery failures. Retries are handled by `php scripts/process_receipt_email_outbox.php`; schedule this CLI command every few minutes with Windows Task Scheduler or cron. Email retry work is kept out of regular page/API requests so it cannot delay normal system use.
- Apply migration `007_expenses.sql` to add the manager expense ledger. Voiding an expense preserves its audit record and removes it from totals. The finance page's balance is sales revenue minus recorded expenses, not net profit; it does not include inventory cost, taxes, loans, or expenses that have not been entered.
- Apply migration `008_customer_orders.sql` to add customer accounts and the online-order ledger. Customers can browse stock at one selected active branch, then submit an order while signed in with their name, username, and WhatsApp number. An order reserves stock for 24 hours. Rejecting or expiring an order releases its reservation; completing an order requires confirmed payment, records a regular sale, deducts inventory and payment, and includes revenue in sales summaries. Customer-order notifications are sent to the configured manager notification email with the complete item list attached as a PNG. Email retries are handled by `scripts/process_receipt_email_outbox.php`; configure Gmail SMTP and schedule this worker in Windows Task Scheduler or cron for retries while the dashboard is idle.
- Apply migration `009_product_image_gallery.sql` to add product photo galleries and migrate existing cover photos. Managers must upload at least two photos when creating a product; the first remains the single cover image shown in POS. Add each color/size combination as a variant of the same product. The public shop also combines legacy duplicate records with the same product name and category into one card, sums available stock for matching color/size options, and reserves stock against the actual variants when an order is submitted. Clicking the product photo opens the product gallery.
- Apply migration `010_manager_email_outbox.sql` to queue stock and low-stock notification emails. Sale receipts, customer-order alerts, and stock notifications are sent by the scheduled `scripts/process_receipt_email_outbox.php` worker, not during page actions. Schedule that worker every few minutes so queued messages are delivered and retried.
- Apply migration `013_pos_customer_names.sql` after `012_pos_history_archive.sql` to store the customer name with each POS sale. The POS can then find saved customer names and numbers as either field is entered.
- Apply migration `014_saved_customer_names.sql` to store customer names alongside saved phone numbers. Completing a POS sale now saves its customer name and phone automatically, and the Customer phones page displays and exports both.
- Generate a 32-byte encryption key for `APP_ENCRYPTION_KEY` with `php -r "echo bin2hex(random_bytes(32));"` and keep a protected backup. Losing this key prevents decrypting App Passwords saved in the database.
- On XAMPP, enable `extension=gd` in `php.ini` and restart the PHP server for PNG receipt attachments.
- Products, employees and branches with historical records are deactivated rather than physically deleted.
- Use HTTPS in production, keep `.env` private, back up MySQL regularly, and configure PHP/web-server error logs.
- Before production use, define the store's return/refund, tax, stock-transfer and receipt-retention policies; those workflows are not currently exposed in the web interface.
- Staff operations are available from the internal dashboard: employees can clock in/out and submit leave requests; managers can schedule shifts, approve leave, review employee performance, manage stock transfers, and inspect the audit log.
