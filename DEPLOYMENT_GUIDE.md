# Surest Plug — InfinityFree Deployment Guide

This guide walks you through deploying **Surest Plug** to **InfinityFree** free web hosting.

---

## 1. Prerequisites on InfinityFree

1. Sign up / Log in to your [InfinityFree Account](https://infinityfree.com).
2. Create a new hosting account with your free subdomain (e.g. `surestplug.infinityfreeapp.com` or `surestplug.epizy.com`).
3. In your InfinityFree Control Panel (cPanel):
   - Open **MySQL Databases**.
   - Create a new database (e.g. `if0_xxxxxxx_surestplug`).
   - Note down:
     - **MySQL Hostname** (e.g. `sql300.infinityfree.com` or `sql205.epizy.com`)
     - **MySQL Database Name** (e.g. `if0_38000000_surestplug`)
     - **MySQL Username** (e.g. `if0_38000000`)
     - **MySQL Password** (Your vPanel account password)

---

## 2. Import the MySQL Database Schema

1. In the InfinityFree cPanel, click **phpMyAdmin** next to your database.
2. Select your newly created database.
3. Click the **Import** tab at the top.
4. Click **Choose File** and select `database.sql` from this project.
5. Click **Go / Import**. All tables (`users`, `products`, `orders`, `transactions`, `deposits`, `custom_orders`, `support_tickets`, `notifications`, `system_settings`) will be created cleanly.

---

## 3. Upload Website Files to `htdocs/`

1. Open **Online File Manager** (or connect via FTP using FileZilla with your FTP credentials from InfinityFree).
2. Open the **`htdocs`** folder of your domain.
3. Upload all files and folders into `htdocs/`:
   ```
   htdocs/
   ├── assets/
   │   ├── css/
   │   ├── images/
   │   │   ├── sp-logo.png
   │   │   └── favicon.png
   │   └── js/
   ├── config/
   │   ├── database.php
   │   ├── app_config.php
   │   ├── smm_config.php
   │   └── google_auth.php
   ├── includes/
   ├── api/
   ├── admin/
   ├── dashboard/
   ├── index.php
   ├── marketplace.php
   ├── product.php
   ├── custom-website.php
   ├── boosting.php
   ├── login.php
   ├── register.php
   ├── logout.php
   ├── about.php
   ├── how-it-works.php
   ├── contact.php
   ├── terms.php
   ├── privacy.php
   ├── refund.php
   ├── install.php
   └── .htaccess
   ```

---

## 4. Configure Database Credentials

Edit `config/database.php` in the File Manager (or use `install.php`):

```php
define('DB_HOST', 'sqlXXX.infinityfree.com'); // Your InfinityFree MySQL Hostname
define('DB_NAME', 'if0_XXXXXXX_surestplug');  // Your Database Name
define('DB_USER', 'if0_XXXXXXX');             // Your Database Username
define('DB_PASS', 'YOUR_VPANEL_PASSWORD');    // Your Database Password
```

---

## 5. First-Time Setup & Administrator Creation

1. Open your browser and navigate to:
   ```
   http://yourdomain.infinityfreeapp.com/install.php
   ```
2. Enter your desired Administrator Name, Email, and Password.
3. Click **"Initialize Database & Create Admin"**.
4. Once completed, the installer will lock itself for security.

---

## 6. SMM Boosting API Setup (Optional / Real Production)

1. Log in to the Admin Dashboard at `/admin/settings.php`.
2. Enter your SMM provider's API URL (e.g. `https://smm-provider.com/api/v2`) and your SMM API key.
3. The API key is stored securely in MySQL and `config/smm_config.php` and is **never** exposed to the browser or JavaScript.

---

## 7. Google OAuth Setup (Optional)

1. Go to [Google Cloud Console](https://console.cloud.google.com/).
2. Create a project and configure the OAuth consent screen.
3. Under **Credentials**, create an **OAuth 2.0 Client ID (Web Application)**.
4. Set **Authorized redirect URI** to:
   `https://yourdomain.infinityfreeapp.com/api/auth/google-callback.php`
5. Copy the Client ID & Secret into `/admin/settings.php`.

## 8. LogsPoll API Setup (Accounts & Logs Only)

1. Obtain the API key from your LogsPoll account/API settings.
2. In the deployed `htdocs/config/` directory, create `server_config.php` using `server_config.example.php` as the template. Do not upload the example file as the live configuration and do not commit the real configuration to GitHub.
3. Set the LogsPoll entries in `config/server_config.php`:

   ```php
   'LOGSPOLL_API_KEY' => 'YOUR_REAL_LOGSPOLL_API_KEY',
   'LOGSPOLL_API_BASE_URL' => 'https://logspoll.com/api/v1',
   ```

   Keep these entries inside the existing PHP `return [ ... ];` configuration array. Preserve the other payment, SMM, database, and authentication settings already present in that file.
4. The API key must remain server-side. Never put it in a `VITE_*` variable, frontend source, browser storage, or a public file.
5. The root `.htaccess` blocks direct web access to the `config/` directory. Keep that protection in place.
6. After uploading the LogsPoll integration files and configuring the key, sign in as an administrator and use the Accounts & Logs connection diagnostic to verify the server can reach LogsPoll and read the catalogue.

**Important:** The server-side Accounts & Logs wallet reservation, idempotency, order-record, refund, and reconciliation workflow has been implemented on the draft branch, but checkout remains paused until database-backed tests and production-host verification pass. A successful catalogue connection does not mean purchases are enabled. This setup does not change the FollowSPanel SMM integration.

### Existing-database migration for Accounts & Logs

Before any future Accounts & Logs checkout activation, import `migrations/20261221_accounts_logs_orders.sql` into the existing production database using phpMyAdmin. This creates only the dedicated Accounts & Logs order/idempotency ledger; it does not alter existing wallet, SMM, Paystack, or international-number tables. Confirm the table and its unique indexes exist before proceeding. Checkout remains paused until the implemented reserve/submit/complete/refund workflow passes database-backed concurrency, duplicate-request, refund, reconciliation, and production-host tests.
