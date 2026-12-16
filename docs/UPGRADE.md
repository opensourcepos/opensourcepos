# How to Upgrade

> [!NOTE]
> This guide covers upgrading an existing installation of OSPOS 3.x (for example
> 3.4.1 → 3.4.2, or any 3.4.x → a newer 3.4.x).
> Installing OSPOS for the first time is different — see [INSTALL.md](INSTALL.md).

## What is in the code, and what is not

Upgrading replaces the **application code** with the new release. Your data and
settings are **not** stored in the code. They live in:

- **Your database** — all of your business data (products, customers, sales,
  employees, settings, …).
- **Your `.env` file** (project root) — database credentials, `encryption.key`,
  `throttle.key`, `app.allowedHostnames`, and other configuration.
- **Your `public/uploads/` folder** — uploaded product images and other files.
- **Any custom `app/Config/*.php` edits** — only if you personally changed a
  config file.

Because of this, an upgrade is simply: **back up → replace the code → restore
your files → log in** (the database schema updates itself automatically — see
below). You do **not** need to run any SQL upgrade scripts by hand.

## What to back up before you start

1. **Your database** — a full dump (for example `mysqldump`) is the most
   important thing; it is the only place your data lives.
2. **Your `.env` file** (project root) — it holds your database password and
   your `encryption.key`. Losing `encryption.key` makes previously encrypted
   data unrecoverable.
3. **Your `public/uploads/` folder.**
4. **Your current code directory** — a full copy, so you can roll back.

## How to upgrade

1. **Back up** your database, your `.env` file, and your current code directory.
2. **Download** the new release (e.g. 3.4.2) from the
   [Releases page](https://github.com/opensourcepos/opensourcepos/releases) and
   unzip it.
3. **Replace the application code** with the files from the new release.
   (You can overwrite your existing install in place — see the next section.)
4. **Restore your user-specific files** on top of the new code:
   - Put your original `.env` back in the project root.
   - Put your original `public/uploads/` folder back in place.
   - Re-apply any custom `app/Config/*.php` edits you made.
5. **Log in.** The first login takes a little longer: OSPOS runs its database
   migrations automatically to bring your schema up to the new version.
6. That's it. Your data, settings, and uploads are intact and the app is on the
   new version.

## Can I just overwrite the new files on top of the old install?

Yes — uploading the new release on top of your existing install is fine, **as
long as you protect your user-specific files first.** Two things to watch:

> [!WARNING]
> Releases ship with a **fresh, default `.env` file** (generated from
> `.env.example`, pointing at `localhost` with the default `ospos` credentials).
> If you let the new release's `.env` replace yours, you lose your database
> password and `encryption.key`. **Copy your current `.env` out of the way before
> overwriting, and copy it back afterwards.** If you do end up starting from the
> new `.env`, copy your old `database.*` and `encryption.key` values into it.

> [!WARNING]
> Do **not** delete your database or `public/uploads/` folder during an upgrade —
> they are separate from the code and hold everything you care about.



## Version-specific notes

Check the [CHANGELOG](../CHANGELOG.md) for your target version for the full list of
changes. A few things that can require action when upgrading:

### 3.4.2 and later (production)
- **`app.allowedHostnames` is required in production.** If it is not set, the
  application fails to start (host-header-injection protection). Add it to your
  `.env` (or set the `ALLOWED_HOSTNAMES` environment variable), e.g.:
  ```
  app.allowedHostnames='yourdomain.com,www.yourdomain.com'
  ```

## Upgrading your MySQL/MariaDB version

This is independent of the OSPOS version upgrade above and only applies if you
want to move your database server to a newer MySQL/MariaDB major version
(for example 5.7 → 8.0). MySQL 8.4 support was added in OSPOS 3.4.3 (see the
[CHANGELOG](../CHANGELOG.md)); earlier 3.4 releases do not record MySQL 8
support, so make sure your OSPOS release supports the target version first.

> **Important:** if you are also upgrading OSPOS, do that **first** on your
> current MySQL version, then move the database server.

1. Stop application writes (take the POS offline or put the site in
   maintenance mode). They must stay stopped until the new server is active,
   otherwise transactions recorded after the final dump will be missing from
   the import.
2. Take the final backup of your database (a full `mysqldump`).
3. If you are upgrading in place:
   - **MySQL:** see the
     [MySQL in-place upgrade guide (5.7 → 8.0)](https://dev.mysql.com/blog-archive/inplace-upgrade-from-mysql-5-7-to-mysql-8-0/)
     or your distro's equivalent for your target version.
   - **MariaDB:** see the
     [MariaDB upgrade documentation](https://mariadb.com/kb/en/upgrading-mariadb/).
4. If you are moving to a fresh server instead:
    - Create the application database and the OSPOS database account on the
      new server and grant it access to that database (the same credentials
      your `.env` uses). A plain `mysqldump ospos` does not create the
      database, so it must exist before you import.
    - Import your dump into that database on the new server.
    - Point `.env` at the new server. Note that the `MYSQL_HOST_NAME`,
      `MYSQL_USERNAME`, `MYSQL_PASSWORD`, and `MYSQL_DB_NAME` environment
      variables, if set, override the corresponding `.env` values (see
      `app/Config/Database.php`), so make sure they are unset or updated to
      the new server.
5. Still with application writes stopped, log in and let OSPOS run its
   migrations if needed. Only resume writes once the migrations have completed
   and you have verified the app works against the new database.

## Rolling back

To roll back, restore your backed-up code directory. Because the upgrade applies
database migrations on first login, check whether the older release works with
the current schema — if it does not, restore your pre-upgrade database dump along
with the old code. Your `.env` is independent of the code and does not need to
change.

## Still having trouble?

- Read the [README](../README.md) and the
  [GitHub issues](https://github.com/opensourcepos/opensourcepos/issues) — a
  similar issue may already be reported and answered.
- Open a new issue with your OSPOS version, the version you upgraded from, and
  the exact error you see. If the page is blank, check your web server and PHP
  error logs (you can temporarily raise `logger.threshold` in your `.env` to
  capture more detail) and include the relevant lines. Avoid enabling
  `display_errors` on a public production site, as it can expose internal details.


## Docker-specific upgrade instructions

### Upgrading a Docker container

The bundled `docker-compose.yml` no longer runs `env:provision` at startup.
The provisioning step is run separately before the first start (or when keys
need to be migrated). See [INSTALL.md#local-install-using-docker](INSTALL.md#local-install-using-docker)
for the full setup guide.

> [!IMPORTANT]
> **The compose file now reads `.env` from `docker-config/`, not the repository root.** Before provisioning, move your existing `.env` into place. If you skip this, `env:provision` generates a fresh `encryption.key` and your stored secrets become unreadable.
>
> 1. Create the directory and keep it private until every file in it is protected: `mkdir -p docker-config && chmod 700 docker-config`
> 2. Protect the files **before** the directory becomes traversable. Do this for the root `.env` (a moved file keeps its original mode) and for any existing `docker-config/.env`: `sudo chgrp 33 .env && chmod 640 .env`, and likewise for `docker-config/.env` if it exists (UID/GID 33 is the container's `www-data`).
> 3. Move your root `.env` in: `mv -n .env docker-config/.env`. `-n` refuses to overwrite an existing `docker-config/.env`; if one already exists, compare the two files and merge them: keep your real `encryption.key` **and** copy over any other settings you need from the root `.env`, because the container reads only `docker-config/.env`. If you merged by editing or replacing the file, re-run `sudo chgrp 33 docker-config/.env && chmod 640 docker-config/.env`.
> 4. Only now allow the container user to traverse the directory: `chmod 711 docker-config`. `.env` itself stays `0640`.
> 5. **Keep Compose variables in the root `.env`.** Docker Compose reads interpolation values such as `OSPOS_DB_IMAGE` (used in `docker/docker-mysql.yml`) from a `.env` in the project directory. If your old `.env` set any of them, keep a root `.env` containing only those variables (or export them in your shell before running Compose). Otherwise Compose falls back to the default `mariadb:10.6` image, which may not start against an existing database volume.

> [!CAUTION]
> **Preserve your legacy `ENCRYPTION_KEY` before restarting.** If your old
> pre-CI4 compose file set `ENCRYPTION_KEY`, that value is required to decrypt
> stored CI3 secrets. A CI3 install may also have a literal
> `$config['encryption_key']` in `application/config/config.php`, which OSPOS
> 3.3.x accepts without `ENCRYPTION_KEY` being set. Check **both** the old compose
> environment and that config file. The key is not stored in the database and
> cannot be recovered from the container — you must supply the same value during
> migration.

1. **Preserve the legacy encryption key** (see the caution above). Check both
   `ENCRYPTION_KEY` in your old compose file and `$config['encryption_key']` in
   `application/config/config.php`. Only if neither was ever set can you skip
   step 6.
2. **Back up** your `.env` file (it holds your `encryption.key` and database
   password) and database.
3. **Preserve** your existing `.env` file — do **not** overwrite it with
   `.env.example`.
4. **Pull** the new image: `docker compose pull`.
5. **Stop the service** before provisioning so it cannot store a secret encrypted
   with the old key while the migration converts them:
   ```bash
   docker compose stop ospos
   ```
6. **Set the legacy key (if needed):** if you have pre-CI4 encrypted secrets,
   set the legacy key in your `docker-config/.env` file:

   ```
   encryption.key=<your-legacy-ci3-key>
   ```
   If the `encryption.key` line already exists, change its value instead of
   adding a second line. If you confirmed in step 1 that no legacy key was ever
   set (neither `ENCRYPTION_KEY` nor `$config['encryption_key']`), skip this step.
7. **Provision runtime keys:** run provisioning once to generate or migrate keys:
   ```bash
   docker compose run --rm ospos php spark env:provision
   ```
   This rotates the key and re-encrypts stored secrets if a legacy key was
   provided, or generates fresh keys if none existed. **Run this step on every
   upgrade, even if you skipped step 6**: whenever `throttle.key` is missing, the
   login throttle filter calls `checkThrottleEncryption()` unguarded and login
   POSTs fail unless the PHP process can write `docker-config/.env` or
   `THROTTLE_KEY` is set.
8. **Restart** the stack: `docker compose up -d`.
9. **Verify:** check the output printed by the provisioning command in step 7
   for the migration result. That output belongs to the disposable
   container and is gone once it exits — the restarted service's logs
   (`docker compose logs`) will not contain it.

### Encryption key migration (pre-CI4 → CI4)

If your installation predates the CI4 migration (OSPOS 3.3 and earlier), the
`ospos_app_config` table stores encrypted secrets but **never** the encryption
key itself. Your legacy `ENCRYPTION_KEY` value must be present either in `.env`
(as `encryption.key=`) or as the `ENCRYPTION_KEY` environment variable.

The `env:provision` command handles migration:

- **Short key (< 64 chars, CI3 format):** decrypts legacy secrets, generates a
  new 64-char CI4 key, re-encrypts the secrets, and verifies the round-trip.
- **64-char key (valid CI4 key):** leaves it unchanged and exits.
- **Missing key with legacy secrets:** generates a fresh CI4 key and warns that
  old secrets cannot be recovered.
- **Existing 64-char key with legacy secrets:** returns early with no warning,
  even though the legacy secrets stay unmigrated. Do not rely on a warning to
  detect this case — inspect the `ospos_app_config` table directly.

### After migration

Once the key has been rotated, the 64-character hex key will be in your
`docker-config/.env` file. The container reads keys from the mounted config
directory — no environment variables are needed.

```bash
# Start the stack
docker compose up -d
```

