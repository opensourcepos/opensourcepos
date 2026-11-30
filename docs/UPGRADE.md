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

## Docker-specific upgrade instructions

### Upgrading a Docker container

The bundled `docker-compose.yml` no longer runs `env:provision` at startup.
The provisioning step is run separately before the first start. See
[INSTALL.md#local-install-using-docker](INSTALL.md#local-install-using-docker)
for the full setup guide.

1. **Preserve your legacy `ENCRYPTION_KEY`** if you manually set one in your
   old compose file. The key decrypts stored CI3-era secrets (`smtp_pass`,
   `mailchimp_api_key`, etc.) — if you never set it, no encryption was
   performed and no migration is needed.
2. **Back up** your `.env` file and database.
3. **Pull** the new image: `docker compose pull`.
4. **Preserve** your existing `.env` file — do **not** overwrite it with
   `.env.example`.
5. **Restart** the stack: `docker compose up -d`.
6. **Verify:** check the service logs (`docker compose logs`) for success
   messages. The application will use the keys from `.env` (or the
   `ENCRYPTION_KEY` / `THROTTLE_KEY` environment variables) at startup.

### Encryption key migration (pre-CI4 → CI4)

If your installation predates the CI4 migration (OSPOS 3.3 and earlier), the
`ospos_app_config` table stores encrypted secrets but **never** the encryption
key itself. Your legacy `ENCRYPTION_KEY` value must be present either in `.env`
(as `encryption.key=`) or as the `ENCRYPTION_KEY` environment variable.

The `env:provision` command handles migration:

- **Short key (< 64 chars, CI3 format):** decrypts legacy secrets, generates a
  new 64-char CI4 key, re-encrypts the secrets, and verifies the round-trip.
- **64-char key (valid CI4 key):** leaves it unchanged and exits.
- **Missing or new key with legacy secrets:** generates a fresh CI4 key and
  warns that old secrets cannot be recovered.

### After migration

Once the key has been rotated, your `.env` will contain a 64-character hex key.
For Docker deployments, the recommended approach is to supply the key via the
`ENCRYPTION_KEY` environment variable in `docker-compose.yml`:

```yaml
environment:
    - ENCRYPTION_KEY=${ENCRYPTION_KEY}
    - THROTTLE_KEY=${THROTTLE_KEY}
```

This avoids any filesystem write issues and makes the keys explicit in the
compose configuration.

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

> [!CAUTION]
> **Preserve your legacy `ENCRYPTION_KEY` before restarting.** If your old
> pre-CI4 compose file set `ENCRYPTION_KEY`, that value is required to decrypt
> stored CI3 secrets. The old compose file did not set this variable by default,
> so if you never configured it, no encryption was performed and no migration
> is needed. If you did set it, the key is not stored in the database and cannot
> be recovered from the container — you must supply the same value during
> migration.

1. **Preserve the legacy `ENCRYPTION_KEY`** (see the caution above) if you
   manually set one in your old compose file. If you never set `ENCRYPTION_KEY`,
   no encryption was performed and you can skip the migration steps below.
2. **Back up** your `.env` file (it holds your `encryption.key` and database
   password) and database.
3. **Preserve** your existing `.env` file — do **not** overwrite it with
   `.env.example`.
4. **Migrate legacy keys (if needed):** if you have pre-CI4 encrypted secrets,
   run provisioning with the legacy key before restarting:
   ```bash
   export ENCRYPTION_KEY=<your-legacy-ci3-key>
   docker compose run --rm ospos php spark env:provision
   ```
   This rotates the key and re-encrypts stored secrets.
5. **Pull** the new image: `docker compose pull`.
6. **Restart** the stack: `docker compose up -d`.
7. **Verify:** check the service logs (`docker compose logs`) for success
   messages.

### Encryption key migration (pre-CI4 → CI4)

If your installation predates the CI4 migration (OSPOS 3.3 and earlier), the
`ospos_app_config` table stores encrypted secrets but **never** the encryption
key itself. Your legacy `ENCRYPTION_KEY` value must be present either in `.env`
(as `encryption.key=`) or as the `ENCRYPTION_KEY` environment variable.

The `env:provision` command handles migration:

- **Short key (< 64 chars, CI3 format):** decrypts legacy secrets, generates a
  new 64-char CI4 key, re-encrypts the secrets, and verifies the round-trip.
- **64-char key (valid CI4 key):** leaves it unchanged and exits.
- **Missing or new key with legacy secrets:** generates a fresh CI4 key and
  warns that old secrets cannot be recovered.

### After migration

Once the key has been rotated, the 64-character hex key will be in your `.env`
file. For Docker deployments, the recommended approach is to supply the key via
the `ENCRYPTION_KEY` / `THROTTLE_KEY` environment variables in your shell or
in a `.env` file that Docker Compose reads for variable substitution:

```bash
# Set the variables in your shell
export ENCRYPTION_KEY=<the-64-char-key-from-.env>
export THROTTLE_KEY=<the-64-char-key-from-.env>

# Start the stack — compose passes them as environment variables
docker compose up -d
```

This avoids any filesystem issues and makes the keys explicit in the
container configuration.
