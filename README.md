# Daymark attendance (Laravel)

Daymark is a Laravel and MySQL web application for student registration, employee time clocking, personal attendance history, and admin monitoring. Students can register their own accounts; administrators create employee accounts from the Employees page. Authentication, password hashing, CSRF protection, sessions, and database access use Laravel.

## Requirements

- PHP 8.3 or newer with `pdo_mysql`
- Composer
- Node.js and npm (to build the QR scanner assets)
- MySQL 8.0 or newer

## Setup on Windows

1. Copy `.env.example` to `.env`. Set `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD` for your MySQL server. The MySQL database must exist, and the application database user needs permissions to create and modify tables while running migrations.

   For example, connect to MySQL as an administrator and run:

   ```sql
   CREATE DATABASE IF NOT EXISTS daymark CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER IF NOT EXISTS 'daymark_app'@'localhost' IDENTIFIED BY 'use-a-strong-password';
   GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES, DROP ON daymark.* TO 'daymark_app'@'localhost';
   ```

   Use the same database name and app-user credentials in `.env`.

2. Install dependencies, generate the app key, and migrate the database:

   ```powershell
   composer install
   npm install
   npm run build
   php artisan key:generate
   php artisan migrate
   php artisan storage:link
   ```

3. Create the first administrator using the interactive command. Its password is entered privately and is not stored in source code:

   ```powershell
   php artisan attendance:make-admin
   ```

4. Start Laravel and open the local address:

   ```powershell
   php artisan serve
   ```

   Visit `http://127.0.0.1:8000`. Students can register from the sign-in screen. Administrators create employee accounts from the Employees page; self-registration cannot grant employee or administrator access.

5. Before students complete their first profile setup, sign in as an administrator and add the available courses from **Courses**. Students choose one before they can use attendance. Employees can enter their position in their profile. Students and employees can upload a profile photo and change their password from **My profile**.

## Password reset email

The sign-in screen includes **Forgot your password?** Reset links expire after 60 minutes and are rate-limited. Configure a real email transport in `.env` before using this feature outside local development, for example set `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`, and `MAIL_FROM_NAME`. Ensure `APP_URL` is the public HTTPS address so links point to the deployed app. The default local `MAIL_MAILER=log` writes reset email contents, including the link, to `storage/logs/laravel.log` instead of delivering email.

## Production

Set `APP_ENV=production`, `APP_DEBUG=false`, and the correct HTTPS `APP_URL` in the deployment environment. Serve the app over HTTPS, protect `APP_KEY` and MySQL credentials, use a least-privileged database account, run migrations during deployment, and back up the database.

This app records clock actions but does not connect to biometric hardware. A biometric integration and its privacy, consent, and retention requirements need a separate design.

## QR attendance

Sign in as an administrator and open **Kiosk QR**. Use **Generate time-in QR** or **Generate time-out QR** to display the selected code in the shared kiosk QR panel; choosing the other action replaces the displayed QR. Employees sign in on their phones, tap **Scan workplace QR**, allow camera access, and scan the appropriate code. The same code can be used by multiple employees, but each employee can use a particular code only once. Codes have no time limit; **Close kiosk and deactivate codes** revokes both immediately. Leaving or closing the kiosk page also attempts to deactivate its codes.

Camera access requires HTTPS in production; `http://localhost` is allowed for local development. A QR code is an attendance credential, not biometric verification or proof of physical location. Anyone who photographs a displayed code may use it while the kiosk remains open, so display it only in the intended workplace and close the kiosk when it is unattended.

Attendance uses the configured `WORK_SCHEDULE_TIMEZONE` (default `Asia/Manila`) for schedule rules. Clock-ins at or after 8:06 AM are marked late in red. Completed work time after 5:00 PM is counted as overtime and shown in attendance records and the employee's daily summary.

## Tests

Run the feature suite with:

```powershell
php artisan test
```

Tests use an in-memory SQLite database and do not require a MySQL server.
