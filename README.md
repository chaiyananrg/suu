# suu — Student Unlock to University

**Unlock Your Achievements. Unlock Your Future.**

suu is a student-developed web platform for organizing certificates, reviewing certificate information with Mali AI, and displaying achievements in an interactive museum.

Live project: https://suu.ct.ws/

## Features
- Google sign-in and personal certificate management
- Mali AI certificate recognition and data-entry assistance
- Interactive 3D certificate museum
- Portfolio preparation and an administration dashboard
- Public announcements, bilingual homepage, responsive UI and SEO

## Project structure
- `user/` – authenticated student workspace, OCR and museum
- `admin/` – privileged administration
- `assets/` – UI and 3D assets
- `config/` – server-side configuration code, without live credentials
- `database/` – SQL setup and migrations

## Run in development
1. Set up PHP 8.1+ with PDO MySQL, cURL and GD/WebP, MySQL or MariaDB, and Apache with rewrite support and AllowOverride.
2. Use this project directory as a dedicated site document root. Keep the supplied directory access restrictions enabled.
3. Create an empty development database. Import `database/base.sql`, then `database/admin.sql`, then `database/upgrade.sql`. The base schema is reconstructed from the code; it is not a production database dump.
4. Set the server environment variables listed in `.env.example`. PHP does not automatically read that file. Use host environment configuration or a secret manager. Configure your own OAuth callback URL to match your installation.
5. Keep `uploads/` writable by PHP, but preserve its access protection.
6. Optionally set `SUU_ADMIN_USERNAME` and `SUU_ADMIN_PASSWORD` in your shell and run `php scripts/create-admin.php`. Unset the password variable afterwards. No default admin is shipped.
7. Configure your own provider credentials to use hosted AI services. Without credentials, those integrations are unavailable.

The supplied snapshot was designed for the live suu domain; update public-origin metadata and redirect settings for a separate deployment. Public routes are extensionless via Apache rewrite rules.

## Public source snapshot
The live database credentials, OAuth secrets and client ID, AI keys, seeded admin hash, private uploads, provider rate-state files and Search Console verification have been removed. No production database contents are included. Do not upload this snapshot over the running site without restoring your own private environment configuration.

Before publishing, check rights for any bundled model weights, 3D assets and third-party software. This export excludes unused legacy OCR runtime and Remotion build assets; active 3D assets are retained. No new open-source license is granted by this export; the project owner should choose a license only after confirming distribution rights.

The reconstructed development schema and full server setup have not been tested against a live MySQL/PHP environment.
