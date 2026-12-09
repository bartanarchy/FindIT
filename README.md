# FindIT — Campus Lost and Found

FindIT is a web-based Lost and Found information system for the campus community of the Information Technology department (JTI, Polinema). Students report items they found, search for belongings they lost, and submit ownership claims. Administrators verify each claim before an item is handed over.

The platform centralizes information that used to be scattered across chat groups and front desks, and gives every handover a documented process.

## Features

### Students

* Register with a campus email (`NIM@student.polinema.ac.id`). The 12-digit NIM must match the Student ID (it is filled in automatically from the email), the phone number must be 10 to 15 digits, and a captcha protects the form. After registering, the student is signed in automatically.
* Verify the campus email with a one-time link sent by email. Only verified students can report found items or submit claims; an unverified student is sent straight to the verification step on the profile page.
* Sign in, sign out, and reset a forgotten password through an email link (valid for 30 minutes, single use). The new password must be different from the previous one, and the forgot-password form is protected by a captcha.
* Browse the found items on the homepage, 12 per page. Search while typing and filter by category; the search covers every page, not only the one on screen.
* Open an item to see its details. The item's secret characteristic is never shown publicly.
* Report a found item, with an optional photo. After choosing a photo it can be moved and zoomed inside a 4:3 frame (crop) before it is sent. After submitting, the student returns to the homepage with a confirmation message.
* Claim an item by describing it (where it was lost, where it was last seen, and its specific characteristics).
* Follow claims in **My claims**. An approved claim shows a pickup code (as a QR code) and the pickup location.
* Receive notifications through a bell icon that updates automatically.
* Manage a profile: upload a photo (JPG, PNG, or WebP, up to 2 MB) or choose one of 8 built-in avatars, change the password (a message warns right away when the two password fields do not match, and a meter shows the password strength), and send the verification email.
* See a short "How to use FindIT" guide (5 steps) the first time a student signs in. It appears once, and finishing or skipping it is remembered.
* Read the About and Privacy pages (linked in the footer).

### Administrators

* Dashboard with a summary of items and claims.
* Add, edit, search, and filter item reports.
* Review each claim and approve or reject it with a note. Approving a claim marks the item as claimed, automatically rejects the other pending claims for that item, and deletes the item's photo to save space.
* View registered users, 20 per page, with their role and whether their email is verified. Filter them with the **All / Verified / Not verified** buttons, which also show how many users each one holds.
* Create, download, and restore database backups from the admin panel.
* Export the item reports and the claim history as a CSV file (opens in Excel).
* Receive live alerts for new activity.
* Sign in as an emergency administrator when the database is down, to reach Backup Management and restore it (see *Emergency Administrator* below).

### Security and reliability

* Prepared statements for every query, CSRF tokens on every form, and escaped output.
* Passwords are hashed with `password_hash()`.
* Sensitive columns (names, emails, phone numbers, NIM, item details, claim answers, notes, notification text, and profile photos) are encrypted with AES-256-GCM. Lookups by email and NIM use blind indexes.
* Password reset and email verification tokens are stored only as hashes, are single use, and expire.
* Folders that must stay private (`app`, `config`, `database`, `scripts`) are blocked from direct web access with `.htaccess`, and the root `.htaccess` blocks dotfiles such as `.env` and `.git`.
* Security headers on every page (`X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`).
* Encrypted backups copied to remote storage, with restore tests, and a maintenance page when the database cannot be reached.
* An optional restricted database account (`database/hardening/least-privilege.sql`) that cannot delete or drop anything.

## Project Status

**Current stage:** core features complete. The team is now testing and hardening the system.

### Completed

* [x] PostgreSQL database, tables, and relationships.
* [x] Homepage with live search, category filter, and pagination (searching happens on the server, so it covers all pages).
* [x] Item detail page.
* [x] Registration, login, logout, and session management with password hashing.
* [x] Campus email and NIM validation, and registration captcha.
* [x] Forgot and reset password by email.
* [x] Campus email verification before reporting or claiming items.
* [x] Found-item reporting, with photo upload and crop.
* [x] Claim submission, claim status, and claim details.
* [x] Admin dashboard, item management, and claim verification.
* [x] Student notifications and admin alerts.
* [x] Student profile with photo or avatar.
* [x] Data encryption and blind indexes.
* [x] Backup and restore system, with remote copies in Supabase Storage.
* [x] Cloud database (Supabase) and email through Brevo.
* [x] Reusable pagination bar, used on the homepage and the admin users page.
* [x] About and Privacy pages.
* [x] Emergency administrator sign-in for when the database is down.
* [x] Responsive interface.

### Planned

* [ ] Pagination for the admin items page, the admin claims page, and My claims.
* [ ] Final testing with clean demonstration data.

## Tech Stack

| Technology | Purpose |
| --- | --- |
| PHP 8.1+ | Backend development |
| PostgreSQL | Relational database (Supabase in production, Laragon locally) |
| PDO | Database connection and prepared statements |
| Bootstrap 5 | Responsive interface (served locally from `public/assets/vendor`) |
| HTML5, CSS3 | Page structure and custom styling |
| Vanilla JavaScript | Client-side interactions |
| PHP GD | Captcha (register and forgot password) and profile photo processing |
| OpenSSL (PHP) | AES-256-GCM encryption |
| Brevo SMTP (Mailpit or Gmail locally) | Password reset and verification emails |
| Supabase Storage | Remote copies of the encrypted backups |
| Laragon | Local development environment |
| Git and GitHub | Version control and team collaboration |

## Project Structure

```text
FindIT/
├── admin/                      Administrator pages
│   ├── add-item.php
│   ├── alerts-api.php
│   ├── backup-download.php
│   ├── backups.php
│   ├── claim-detail.php
│   ├── claims.php
│   ├── edit-item.php
│   ├── export.php
│   ├── index.php
│   ├── items.php
│   └── users.php
├── app/
│   ├── backup/                 Backup and restore engine
│   ├── controllers/
│   │   └── AuthController.php  Register, login, logout, password reset
│   ├── helpers/                Shared tools (auth, csrf, crypto, ui, mailer,
│   │                           verification, recovery, notifications, captcha,
│   │                           avatar, item-photo, site_info, and others)
│   └── models/                 Admin.php, EmailVerification.php,
│                               PasswordReset.php, User.php
├── config/
│   └── config.php              Reads .env and opens the database connection
├── database/
│   ├── hardening/              least-privilege.sql
│   ├── migrations/             001 to 013 (numbered, run in order)
│   ├── schema.sql              Base tables
│   └── seed.sql                Categories and the initial admin account
├── docs/
│   └── TESTING.md              Manual testing notes
├── public/                     Pages and assets that visitors can reach
│   ├── assets/                 css, js, images (logo, favicon), vendor
│   ├── about.php, avatar.php, captcha.php, claim.php, forgot-password.php,
│   ├── index.php, item-detail.php, login.php, logout.php, my-claims.php,
│   ├── notifications.php, notifications-api.php, onboarding-api.php, privacy.php, profile.php,
│   ├── recovery-login.php, register.php, report-item.php,
│   └── reset-password.php, verify-email.php
├── scripts/                    Command-line tools (keys, backup, restore,
│                               recovery-account.php)
├── .env.example                Template for the local .env file
├── .htaccess                   Blocks .env and .git from the web
└── README.md
```

## Database

The base tables are in `database/schema.sql`. Features added later live in numbered files in `database/migrations/`.

| Table | Purpose |
| --- | --- |
| `"User"` | Student accounts, including `email_verified_at` and `onboarding_completed_at` (note the quotes: the table name starts with a capital letter) |
| `admin` | Administrator accounts and access levels |
| `category` | Item categories |
| `location` | Item discovery locations |
| `item` | Reported found items |
| `claim` | Ownership claims and verification results |
| `notification` | Student notifications |
| `password_resets` | Password reset tokens (hashed, expiring, single use) |
| `pickup_token` | Pickup codes for approved claims |
| `user_photo` | Profile photos and chosen avatars |
| `email_verifications` | Email verification links (hashed, expiring, single use) |
| `backup_history`, `restore_history` | Backup and restore log. Created by the app itself; they are not part of a backup and a restore never touches them |

Status values are stored as exact English text and are case-sensitive:

* Item: `Found`, `Claimed`
* Claim: `Pending Verification`, `Approved`, `Rejected`

### Migrations

| File | Purpose |
| --- | --- |
| `001_create_notification_table.sql` | Notification table |
| `002_security_encryption.sql` | Encrypted columns and blind indexes |
| `003_one_claim_per_user_per_item.sql` | One claim per student per item |
| `004_pickup_qr.sql` | Pickup codes |
| `005_claimed_on_approval.sql` | Approved claim marks the item as `Claimed` |
| `006_password_resets.sql` | Password reset tokens |
| `007_notifcation_upgrade.sql` | Notification types, links, and de-duplication |
| `008_user_profile_photo.sql` | Profile photo and avatars |
| `009_add_item_photo.sql` | Check that the item photo column exists |
| `010_email_verification.sql` | Email verification (`email_verified_at` and `email_verifications`). Existing students are marked as verified |
| `011_user_onboarding.sql` | First-time guide (`onboarding_completed_at` on `"User"`) |
| `012_backup_history.sql` | Backup and restore history tables (optional: the app creates them on first use) |
| `013_clear_claimed_photos.sql` | One-time clean-up: deletes the photos of items that are already `Claimed`. **Cannot be undone** |

The migrations are written to be safe to run more than once. The database is not shared through Git. **Each database (your local one, and the Supabase one used by the live site) needs the migrations run on it once.** Team members who share the Supabase database do not repeat them. If `003` fails with "could not create unique index", the local data contains duplicate claims from the same student for the same item. Remove the extras and run it again.

## Getting Started

### Requirements

* Windows with Laragon (Apache) and PHP 8.1 or later
* PostgreSQL and pgAdmin for a local database, or a Supabase project for the shared database
* PHP extensions: `pdo_pgsql`, `pgsql`, `gd`, `openssl`, `mbstring`
* Git

### 1. Clone the repository

Open a terminal in the Laragon `www` folder:

```bash
git clone <repository-url>
cd FindIT
```

### 2. Create the database

**Local database:** in pgAdmin, create an empty database named `FindIT`.

**Supabase database:** ask the team for access to the Supabase project. Run migrations there from the **SQL Editor** in the Supabase dashboard.

> Warning: a `.env` that points to Supabase means every test changes the real data of the live site, including Restore and migration `013`. For daily development, use a local database.

### 3. Configure the environment

Copy `.env.example` to `.env`, then fill in your values.

```text
DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS   your PostgreSQL settings (local, or the Supabase pooler)
DB_SSLMODE                                    used by the backup system: `require` for Supabase, empty locally
APP_ENC_KEY                                   encryption key (see below)
APP_URL                                       http://localhost/FindIT/public
MAIL_*                                        email settings (see below)
```

Generate the encryption key:

```bash
php scripts/generate-key.php --write
```

Important about `APP_ENC_KEY`:

* It is not stored in Git. **Everyone who shares data must use the same key**, otherwise encrypted data cannot be read.
* If the key is lost, the encrypted data and the backups cannot be recovered. Keep a safe copy and share it privately, never through GitHub.

Never commit `.env`.

### 4. Create the tables

**New, empty database:** run these files in pgAdmin's Query Tool, in this order:

1. `database/schema.sql`
2. `database/seed.sql`
3. the files in `database/migrations/`, from `001` to `012` (`013` is a one-time clean-up of claimed-item photos; skip it for a new database)

**Existing database:** run only the migrations you have not run yet. Do not run `schema.sql` again.

`seed.sql` adds the item categories and the initial administrator account (`findit@gmail.com`). Ask the team for the initial password and change it before any demonstration.

### 5. Enable the PHP extensions

In Laragon open the PHP menu, then Extensions, and make sure `gd`, `pdo_pgsql`, `pgsql`, `openssl`, and `mbstring` are enabled. Restart Apache afterwards.

### 6. Run the application

Start Apache and PostgreSQL in Laragon, then open:

```text
http://localhost/FindIT/public/
```

Register a student account with an email like `123456789012@student.polinema.ac.id`, where `123456789012` is a 12-digit NIM, and enter the same NIM as the Student ID. Sign in as the administrator with the seeded admin account to use the admin panel.

A new student account must verify its email before it can report or claim items: open **Profile**, press **Send verification email**, then open the link from the email (in Mailpit when testing locally).

### 7. Email for password reset and verification

Choose one option in `.env`:

* **Mailpit (local, nothing is really sent):** `MAIL_HOST=127.0.0.1`, `MAIL_PORT=1025`, and leave the rest empty. Run Mailpit, then read the emails in its web page.
* **Brevo SMTP (used by the live site):** `MAIL_HOST=smtp-relay.brevo.com`, `MAIL_PORT=587`, `MAIL_ENCRYPTION=tls`, with the SMTP login and key from the Brevo dashboard as `MAIL_USERNAME` and `MAIL_PASSWORD`, and a sender address you have verified in Brevo as `MAIL_FROM_ADDRESS`.
* **Gmail SMTP:** `MAIL_HOST=smtp.gmail.com`, `MAIL_PORT=587`, `MAIL_ENCRYPTION=tls`, your Gmail address as `MAIL_USERNAME` and `MAIL_FROM_ADDRESS`, and a Google App Password as `MAIL_PASSWORD`.

The reset and verification links point to `APP_URL`, so they only open on the computer that runs the server.

### 8. Optional: restricted database account

By default the app connects as `postgres`. For a safer setup, run `database/hardening/least-privilege.sql` in pgAdmin (after changing the password inside it), then set `DB_USER=findit_app` and `DB_PASS` in `.env`. Keep `postgres` for maintenance and restore only. New tables need a `GRANT` for `findit_app`, like migration `010` does.

## Backup and Restore

The backup system is controlled from the admin panel (**Backups**) and from the command line:

| Command | Purpose |
| --- | --- |
| `php scripts/backup-check.php` | Checks that backups are set up correctly on this computer |
| `php scripts/backup.php` | Creates a backup (this is what the scheduled task runs) |
| `php scripts/restore.php --list` | Lists backups that can be restored |
| `php scripts/restore-test.php` | Restores the newest backup into a throw-away test database |
| `php scripts/restore-drill.php` | Full rehearsal on the test database only |
| `scripts/windows/install-scheduler.ps1` | Schedules daily backups in Windows Task Scheduler |

Backups are encrypted with `APP_ENC_KEY`, so keep that key safe. How it works:

* **Engine:** `BACKUP_ENGINE=auto` uses `pg_dump` when it is installed and otherwise a pure PHP engine (`app/backup/PhpDump.php`). The PHP engine is what makes backups possible on managed databases such as Supabase and on shared hosting, where `pg_dump` is not available.
* **Remote copy:** `REMOTE_DRIVER` can be `none`, `folder`, `sftp`, or `supabase`. With `supabase`, every backup is copied to the Storage bucket named in `SUPABASE_BUCKET` (using `SUPABASE_SERVICE_KEY`) and verified, then the local copy is removed unless `BACKUP_KEEP_LOCAL=true`.
* **History:** backups and restores are logged in the database (`backup_history`, `restore_history`), not in files, and a restore never rolls this history back.
* **Limits:** `BACKUP_MIN_INTERVAL_HOURS` (default 12) stops backups from being created too often.
* **Admin panel:** **Backups** can create a backup, download a backup file from remote storage to your computer, and restore. Restoring from the website can be switched off with `RESTORE_WEB_ENABLED=false`, and `RESTORE_TEST_DB` names the throw-away database used for restore tests.

## Emergency Administrator

If the database is deleted or broken, nobody could sign in to restore it. For that case, set up one emergency administrator on the computer that runs the server:

```bash
php scripts/recovery-account.php
```

It asks for an email and a password (at least 12 characters) and writes `ADMIN_RECOVERY_EMAIL` and `ADMIN_RECOVERY_PASSWORD_HASH` to `.env`. Only the password hash is stored.

* Sign in at `public/recovery-login.php`. It works only while the database cannot be reached.
* An emergency session can open only **Backup Management**, and only for 30 minutes.
* After 5 wrong attempts the sign-in is locked for 15 minutes.
* Students cannot sign in until the restore is finished, because their accounts are in the database.

## Development Notes

* Database access uses PDO. Always use prepared statements when a query contains user input.
* Escape every value printed to a page with `fiE()` (a wrapper around `htmlspecialchars`).
* Every form that changes data must send and verify a CSRF token.
* Pages for signed-in users start with `requireRole('student')` or `requireRole('admin')`.
* Pages where a student reports or claims an item also call `requireVerifiedStudent($pdo)` right after `requireRole('student')`.
* Long lists are paginated. Use `fiPager()` (see `admin/users.php`) and give the query a stable `ORDER BY` that ends with a unique column.
* Encrypted columns cannot be searched with SQL. Filter by plain columns (category, status) in SQL, then decrypt and search in PHP, as `public/index.php` does.
* File names are case-sensitive on Linux hosting: the name in a `require` must match the file exactly.
* Keep existing table and column names unless the whole team agrees on a change.
* Put every schema change in a new numbered file in `database/migrations/`.
* Do not commit `.env`, backups, or uploaded files.

## Team Collaboration

1. Pull the latest changes before starting work.
2. Work on one feature or fix per branch when possible.
3. Test your change in the browser, as a student, as an administrator, and signed out.
4. Commit with clear messages that start with a type: `feat:`, `fix:`, `style:`, `refactor:`, `docs:`, or `chore:`.
5. Pull again, then push.
6. Tell the team before changing the database structure, because the new migration has to be run on every database that is in use.

Suggested branch names:

```text
feature/login-limits
style/new-logo
fix/database-query
docs/readme-update
```

---

*FindIT — Helping students reconnect with their lost belongings.*