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

You can go straight from any version 1, including the original AdamRMS from `adam-rms/adam-rms`. An older version can't use the database after the update, so the backup below is the only way back.

The commands use the service names `app`, `db` and `minio`. `docker compose ps` shows yours.

### 1. Hold back automatic updates

`docker compose config | grep "image:"` shows the images. If AdamRMS uses `:latest`, a Watchtower that checks by itself installs version 2 as soon as it is out. Write your current version there instead, e.g. `ghcr.io/jogaxell/adam-rms:v1.7.1`, and run `docker compose up -d`.

### 2. Make a backup

In the folder of your old `docker-compose.yml`. Nobody can use AdamRMS meanwhile.

```sh
docker compose stop app
docker compose exec db sh -c 'MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysqldump -uroot --single-transaction --routines --triggers --default-character-set=utf8mb4 $MYSQL_DATABASE > /tmp/adamrms.sql'
docker compose cp db:/tmp/adamrms.sql ./adamrms.sql
tail -1 adamrms.sql
```

The last line must say `Dump completed`. If it doesn't, the backup is incomplete.

Then the uploaded files, depending on where they are:

- **MinIO**: `docker compose stop minio`, then `docker compose cp minio:/data ./minio-data`. `/data` is the folder MinIO keeps its data in, see the `volumes` in your compose file.
- **On the server**: `docker compose cp app:/var/www/html/storage ./adamrms-files`
- **S3 or another service**: nothing to do, they stay there.

Copy `.env` and `docker-compose.yml` too, start again with `docker compose up -d`, and put everything on another computer. It contains passwords and personal data.

### 3. Try it with a copy

In a new folder, next to the running system, which isn't touched. [Get the files](docker.md#1-get-the-files) and enter in the new `.env`, besides the passwords:

```sh
COMPOSE_PROJECT_NAME=adamrms-test
APP_PORT=8090
CONFIG_ROOTURL=http://192.168.1.10:8090
CONFIG_EMAILS_ENABLED=Disabled
CONFIG_FILES_STORAGE_DRIVER=Local
```

`COMPOSE_PROJECT_NAME` keeps it apart from the running system, `CONFIG_EMAILS_ENABLED` stops it from writing to your crew. Use the address of your server. Then copy `adamrms.sql` into the folder:

```sh
docker compose up -d --wait db
docker compose cp adamrms.sql db:/tmp/adamrms.sql
docker compose exec db sh -c 'MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysql -uroot --default-character-set=utf8mb4 $MYSQL_DATABASE < /tmp/adamrms.sql'
docker compose up -d app
docker compose logs -f app
```

*Starting Apache2* means it is ready. Look at some jobs, their prices, assets and an invoice. Pictures and files are missing in the copy.

`docker compose down -v` **in this folder** removes the copy with its database.

### 4. Update

1. Make a new backup as in step 2.
2. Use the new compose file, but keep your old database volume, database name, user and password (`DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`).
3. Keep your file storage settings. If you used S3 or MinIO, enter the same bucket and keys. A `CONFIG_` setting in `.env` or the compose file now wins over the one made in the web interface; in version 1 it was the other way round.
4. Start it, and follow `docker compose logs -f app` until *Starting Apache2* appears. A large database can take several minutes.
5. Look around: jobs, assets, a file, an invoice.

Afterwards, check these:

- [Project statuses](../business/job-settings.md#project-statuses): what each does with the stock
- [Asset statuses](../business/asset-settings.md#asset-statuses): that each has its warehouse step
- [Documents and invoices](../business/documents.md): texts and preview

### Going back

With the old compose file and the old version of the image:

```sh
docker compose up -d db
docker compose cp adamrms.sql db:/tmp/adamrms.sql
docker compose exec db sh -c 'MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysql -uroot -e "DROP DATABASE $MYSQL_DATABASE; CREATE DATABASE $MYSQL_DATABASE CHARACTER SET utf8mb4"'
docker compose exec db sh -c 'MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysql -uroot --default-character-set=utf8mb4 $MYSQL_DATABASE < /tmp/adamrms.sql'
docker compose up -d
```

Everything entered since the backup is lost.

## If it doesn't start

`docker compose logs app` says why.

- *The backup before updating the database failed*: check the [file storage](../server/files.md). If you have a backup of your own, start once with `ADAMRMS_SKIP_UPGRADE_BACKUP=true`, then remove it again.
- *Database migration failed*: nothing is lost. [Restore](backups.md#restoring), start the old version, and report it with the log on [GitHub](https://github.com/jogaxell/adam-rms/issues).
