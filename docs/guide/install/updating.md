# Updating

The database updates itself when the new version starts. A backup is made right before that; if the backup fails, nothing is changed and AdamRMS doesn't start.

## From the web

*Server settings → Updates* shows new versions and what is in them. *Update now* installs one; AdamRMS is away for a minute or two and the page comes back by itself. This needs Watchtower, which is in the example compose file.

It stays within version 2. A new main version (3) needs a change of `ADAMRMS_VERSION` in `.env`; read its release notes first.

## On the server

```sh
docker compose pull
docker compose up -d
```

If you build the image yourself:

```sh
git pull
docker compose up -d --build
```

## From an older AdamRMS

You can go straight from any version 1, including the original AdamRMS from `adam-rms/adam-rms`.

1. **Make a backup of your database**, for example with `mysqldump`, and of your files. Keep them.
2. Use the new compose file, but keep your old database volume, database name, user and password (`DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`).
3. Keep your file storage settings. If you used S3 or MinIO, enter the same bucket and keys.
4. Start it, and follow `docker compose logs -f app` until *Starting Apache2* appears. A large database can take several minutes.
5. Look around: jobs, assets, a file, an invoice.

Afterwards, check these:

- [Project statuses](../business/job-settings.md#project-statuses): what each does with the stock
- [Asset statuses](../business/asset-settings.md#asset-statuses): that each has its warehouse step
- [Documents and invoices](../business/documents.md): texts and preview

An older version can't use the database after the update. To go back, restore the backup and start the old version.

## If it doesn't start

`docker compose logs app` says why.

- *The backup before updating the database failed*: check the [file storage](../server/files.md). If you have a backup of your own, start once with `ADAMRMS_SKIP_UPGRADE_BACKUP=true`, then remove it again.
- *Database migration failed*: nothing is lost. [Restore](backups.md#restoring), start the old version, and report it with the log on [GitHub](https://github.com/jogaxell/adam-rms/issues).
