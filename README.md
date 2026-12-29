# IT-Firmware.com

An online store for mobile firmware, flash files and repair solutions. Technicians top up a USD wallet with bKash, Nagad or USDT and buy individual files from it. The files are stored on Google Drive and streamed to buyers through the site.

The full specification and build plan are in [docs/PLAN.md](docs/PLAN.md).

## Stack

Laravel 13, Livewire 4 with Flux, Fortify (email verification, two-factor codes, passkeys), Tailwind CSS 4, Pest. MariaDB for local development, MySQL 8 in CI and production. No Redis: cache, queue and sessions use the database.

## Running it locally

You need PHP 8.3 or newer with the `bcmath`, `intl` and `pdo_mysql` extensions, Composer, Node 22 and MariaDB.

1. Create the databases and a user (run as a MariaDB admin, e.g. `sudo mariadb`):

    ```sql
    CREATE DATABASE it_firmware CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    CREATE DATABASE it_firmware_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    CREATE USER 'it_firmware'@'localhost' IDENTIFIED BY 'choose-a-password';
    GRANT ALL PRIVILEGES ON it_firmware.* TO 'it_firmware'@'localhost';
    GRANT ALL PRIVILEGES ON it_firmware_test.* TO 'it_firmware'@'localhost';
    ```

2. Copy `.env.example` to `.env` and set `DB_PASSWORD`.
3. Run `composer setup`. It installs dependencies, generates the app key, runs the migrations and builds the frontend.
4. Run `php artisan storage:link` once so uploaded folder images are served, then `composer dev` to start the app, queue worker and Vite together.
5. Register an account on the site and confirm its email address (locally, the link is written to `storage/logs/laravel.log`). Then make it an admin with `php artisan app:make-admin you@example.com`. Signing in then opens the admin panel at `/admin`. Two-factor authentication is optional, under Settings → Security.

`composer test` runs Pint, PHPStan and the test suite. Tests use the `it_firmware_test` database.

## Integrations are set in the admin panel

The Google Drive key, USDT wallet addresses, TronGrid key, Telegram alerts and PipraPay are set under **Settings** in the admin panel. A value saved there takes precedence over the matching `.env` value. Keys are stored encrypted with `APP_KEY` and are never shown again, only replaced or removed. The Settings page asks for the admin's password again. Every change to a payment number, wallet address, PipraPay or Telegram setting is reported to the admins' Telegram chat set before the change.

## Google Drive

Files live in Google Drive and are read by a service account. They can be in a normal Drive folder (personal Google accounts) or in a Google Workspace Shared Drive:

1. In Google Cloud Console, enable the Google Drive API, create a service account and download its JSON key.
2. Share the folder that holds the files with the service account's email as a Viewer. For a Shared Drive, add it as a member instead.
3. In the admin panel's Settings, paste the key file's contents under **Google Drive** and, only for a Shared Drive, enter the Shared Drive ID. For local development you can instead put the key at `storage/app/private/google-sa.json` (or set `GOOGLE_SA_JSON` to its path) and set `GOOGLE_SHARED_DRIVE_ID`. The key file is git-ignored; never put it under `public/`.

In the admin panel, **Drive imports** brings a Drive folder's folders and files into the catalogue as drafts, and a product's **Drive link or file ID** field fills in the file details from a share link. Imports run on the queue, so a queue worker must be running.

## Online bKash and Nagad payments (PipraPay)

Manual deposits work without this: customers send money and enter the TrxID, and an admin approves it. To credit bKash and Nagad payments automatically, run your own [PipraPay](https://github.com/PipraPay/PipraPay) v3. It is free and self-hosted, and reads payment SMS on an Android phone with its companion app.

1. Install PipraPay on its own subdomain, such as `pay.example.com`, and add the bKash and Nagad gateways you use.
2. In PipraPay, create an API key with the **Create Payment** and **Verify Payment** scopes.
3. Add the store's domain under **Domains**; PipraPay refuses return and webhook addresses on other domains.
4. Enter its address (such as `https://pay.example.com`) and the API key under **PipraPay** in the admin panel's Settings.

PipraPay's webhooks are not signed, so the store never trusts them: every payment is checked again with PipraPay before anything is credited. The scheduler re-checks unfinished payments every 10 minutes. Payments that don't match their deposit stay in the bKash and Nagad queue with a note for an admin.

## Crypto deposits

Customers can pay in USDT on TRON (TRC20) or BNB Smart Chain (BEP20). Each deposit gets its own amount, such as 10.37 USDT, so the amount alone shows who paid.

- Enter the store's own wallet addresses under **USDT** in the admin panel's Settings. The TRON address's checksum is verified, so a typo is refused. Use self-custody wallets, not exchange deposit addresses. Only public addresses go here; never put a private key or seed phrase on the server. If a network has no address, its tab tells customers it isn't available.
- TRON payments are found automatically every minute through TronGrid. Get a free API key at trongrid.io and enter it in the same section. This needs the scheduler running.
- BEP20 payments are confirmed when the customer pastes their transaction hash. The hash is checked on a public BSC node (`BSC_RPC_URL`).
- The smallest deposit is set there too; it is $5 until changed.
- Payments that match no deposit, such as an underpayment, appear under **Crypto transfers** in the admin panel. An admin can assign one to a customer from there.

## Content

The admin panel's **Content** group has announcements, blog posts, pages, file requests and World agents.

- No pages exist at the start. Before launch, write and publish About us, Privacy policy, Terms of service, Refund policy and How to buy. Published pages appear in the footer.
- An announcement marked for the notice bar scrolls at the top of every page.
- To let a World agent send balance, link the agent to their account. The agent then gets a **Send balance** page in their account area, which moves money from their own wallet.

## Telegram alerts

Customers' deposit emails need a real mail setup (`MAIL_MAILER` and friends) and the queue worker.

Enter a bot token (from @BotFather) and the admin chat ID under **Telegram alerts** in the admin panel's Settings to receive admin alerts, for example when Google limits a file's downloads. Alerts are sent by the queue worker. Leave them empty to turn alerts off.

## Deployment

The site runs on cPanel shared hosting (LiteSpeed, PHP 8.5, MariaDB 10.11), which has no SSH. Deploys go over encrypted FTP, and a cron job on the server installs them (PLAN.md Deviations #75).

**One-time setup**

1. Put the deploy FTP account's password in `~/.config/it-firmware/ftp-password` (`chmod 600`). The account and server are set in `deploy/lib.sh`.
2. Write the production `.env` to `~/.config/it-firmware/production.env` (`chmod 600`). The first deploy uploads it as the server's `.env`. Later deploys never overwrite it, so change settings on the server with cPanel's File Manager (`it-firmware/shared/.env`), then redeploy so the config cache is rebuilt. Keep a copy of `APP_KEY` somewhere safe: without it, two-factor secrets can't be read.
3. In cPanel → Cron Jobs, add one job that runs every minute:

    ```
    * * * * * /bin/bash $HOME/it-firmware/server.sh >/dev/null 2>&1
    ```

    It installs uploaded releases, runs Laravel's scheduler and starts a short-lived queue worker.

**Deploying**

Commit, then run `deploy/release.sh`. It builds the committed code on your computer, uploads it and waits for the server to install it, which takes up to a minute. Before migrating, the server backs up the database. If a migration fails, the previous release stays live. The last three releases are kept in `it-firmware/releases`.

To run an artisan command on the server, use `deploy/artisan.sh`, for example `deploy/artisan.sh app:make-admin you@example.com`. Only the commands listed in `deploy/server.sh` are allowed. The server's logs are `it-firmware/deploy.log`, `it-firmware/artisan.log` and `it-firmware/shared/storage/logs/`.

In production:

- Set `APP_ENV=production` and `APP_DEBUG=false`, and `LOG_STACK=daily` so logs rotate.
- **Backups:** the scheduler runs `php artisan app:backup-database` every night at 03:30. It saves a gzipped database dump in `storage/app/private/backups/` and keeps 14 days. `mysqldump` must be installed. Copy that folder off the server every day, for example with rclone to cloud storage, together with `.env` and the Google service account key. A backup that stays on the server is lost with it.
- **Error alerts:** with Telegram set up, unexpected server errors are sent to the admins' chat, at most once an hour for the same error. The full details are in `storage/logs`.
- **HTTPS:** cPanel's AutoSSL provides the certificate. The app already sets the other security headers.
- **Uploads:** raise `upload_max_filesize` and `post_max_size` in cPanel → MultiPHP INI Editor. The host's default of 2 MB is too small for cover images. The next deploy carries the new values over.
- **Before launch,** load-test a real download link. Check that LiteSpeed streams it rather than buffering it, and that enough downloads can run at once within the account's limits (PLAN.md Deviations #74 and #75).
- **One download can be at most 500 MB on the current host.** Its LiteSpeed server refuses or cuts off larger responses, so the app shows a "too large" page instead (PLAN.md Deviations #80). Ask the host to raise "Max Dynamic Response Body Size", then raise `LARGEST_RESPONSE_BYTES` in `DownloadController`.
- **Downloads at the same time are capped.** Each running download holds one PHP process (an "entry process" on cPanel), so the site serves 6 at once and 2 per customer by default; the rest see a "please wait" page with HTTP 429. Both numbers are under **Downloads** in the admin Settings. Keep the site-wide number well below the hosting plan's entry-process limit. On 29 December 2026, 20 downloads at once made the home page take 10 seconds on this host.
