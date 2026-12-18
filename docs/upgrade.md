# Upgrading and backups

## What to back up

Everything Phoenix keeps is in two places:

- **The database.** With SQLite this is the file `DB_DSN` points at, `var/database.sqlite` by default. With MySQL or
  Postgres, dump it with `mysqldump --single-transaction` or `pg_dump`.
- **`var/uploads/`**, the media uploaded through the admin, the API or Micropub, or downloaded by
  `media:localize`.

Also keep a copy of `.env` (or your compose file), because it holds your settings. Caches (`var/cache`), logs
(`var/logs`), sync locks (`var/locks`) and smaller image copies (`var/copies`) can be thrown away: they are made again.

To copy a live SQLite database safely, use SQLite's backup command rather than `cp`. It takes a consistent snapshot
even while the site is writing:

```sh
sqlite3 var/database.sqlite ".backup 'backup/phoenix-$(date +%F).sqlite'"
tar czf backup/uploads-$(date +%F).tgz -C var uploads
```

With Docker, everything above is in the `phoenix-var` volume:

```sh
docker compose exec -T app sqlite3 /app/var/database.sqlite ".backup '/app/var/backup.sqlite'"
docker compose cp app:/app/var/backup.sqlite "phoenix-$(date +%F).sqlite"
docker compose cp app:/app/var/uploads ./uploads-backup
```

Or stop the site and archive the whole volume:

```sh
docker compose stop app
docker compose run --rm --no-deps -T --entrypoint tar app czf - -C /app/var . > phoenix-var.tgz
docker compose start app
```

## Upgrading

Back up first. Then:

**Docker:**

```sh
git pull
docker compose build
docker compose up -d
```

On start, the container runs `bin/xar migrate`, clears the config cache and republishes assets.

**Your own server:**

```sh
git pull
composer install --no-dev --optimize-autoloader
bin/xar migrate
bin/xar asset:publish
bin/xar cache:clear
```

If you run PHP-FPM with `opcache.validate_timestamps=0`, reload FPM afterwards as well.

`bin/xar migrate:status` shows what has run, and `bin/xar migrate:rollback` undoes the last batch.

### Notes for specific upgrades

- **From an install that predates sign-in (no users table):** run `bin/xar install` once. It runs the new
  migrations, seeds the roles and creates the administrator, and leaves everything else alone.
- **Posts from before ownership existed** have no owner, so only Editors and Administrators can edit them. Assign
  them with `bin/xar blog:owner <blog> --user=<handle>`, and try it first with `--dry-run`.
- **Search** uses its own index. After upgrading an install that has blogs, run `bin/xar blog:reindex --all` once, or
  older posts won't be found.
- **The `tokens` and `micropub` modules** need an absolute `APP_URL`. Set it before upgrading, or the site refuses to
  boot while they are enabled. If that happens, `bin/xar` falls back to safe mode, so `module:disable` still works.
- **To 3.0.1, with a blog on local media:** images inside post text are now stored too, but only for posts synced
  from now on. Run `bin/xar media:localize <blog>` once to fetch them for older posts.
- **To 3.0.2:** run `bin/xar asset:publish` after upgrading if your assets are copied rather than symlinked, so
  the Now band's styles in `blog.css` are served. With local media, run `bin/xar media:localize <blog>` once:
  3.0.1 already kept the Now list, and a plain sync stores only covers that are new to it.
- **To the release after 3.0.2, with photos stored by Phoenix:** install PHP's `gd` extension if you want smaller
  copies for phones (the Docker image has it). Run `bin/xar media:copies <blog>` once to make them ahead of the first
  visitor, and to correct the stored size of photos taken with the camera turned.
- **To the release after 3.0.2, for the second step at sign-in:** run `composer install` (two new packages) and `bin/xar migrate`
  (two new tables). Nobody's sign-in changes until they turn the step on at `/account/security` or you set
  `AUTH_SECOND_STEP=admins`. Until the migration has run the step is off for everyone. Rolling the migration back
  removes every user's step and recovery codes, and the password alone signs in again. If your assets are copied
  rather than symlinked, run `bin/xar asset:publish` for the new styles.
