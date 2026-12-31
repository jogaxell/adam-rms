# Backups and restoring

## The database

AdamRMS backs up its own database every 24 hours, and before every update. *Server settings → Backups* shows them.

![Backups](../images/backups.png)

- **Back up now** makes one at once.
- **Hours between automatic backups** and **Backups to keep** are set on the same page.
- Backups are stored with the uploaded files, under `backups/`.

**Copy them to another place regularly.** If the server's disk breaks, backups on the same disk are gone too.

> A backup contains everything, including personal data. Keep it as safe as the server.

## Files

Uploaded files are **not** in these backups.

- **Local storage**: copy the Docker volume `files`. That includes the database backups, so this one copy has everything:

  ```sh
  docker compose cp app:/var/www/html/storage ./adamrms-files
  ```

- **MinIO or S3**: use the service's own copy or replication. Versioning helps against deleted files, not against a broken disk.

Also keep a copy of `.env`.

## Restoring

```sh
docker compose exec app php bin/backup.php list
docker compose exec app php bin/backup.php restore latest
```

Instead of `latest` you can use a name from the list. **This replaces the whole database.** A backup of the current state is made first.

## On a new server

1. [Install](docker.md) AdamRMS there with your old `.env`, and start it.
2. Copy the files back:

   ```sh
   docker compose cp ./adamrms-files/. app:/var/www/html/storage
   docker compose exec -u root app chown -R www-data:www-data /var/www/html/storage
   ```

3. `docker compose exec app php bin/backup.php restore latest`
4. `docker compose restart app`

Try this once before you need it.
