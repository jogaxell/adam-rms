# Files and storage

Where uploaded pictures, documents and the database backups are kept. *Server settings → Files & storage*

| | Local | S3 |
|---|---|---|
| Where | A folder on the server | A bucket: MinIO, AWS S3, Backblaze B2, Cloudflare R2 |
| Set up | Nothing to do, it is the default with Docker | Needs keys and an address browsers can reach |
| Good for | Most installations | Large amounts of files, or files kept elsewhere |

## Local

Files are in the Docker volume `files`. Include it in [your backups](../install/backups.md#files).

## MinIO beside AdamRMS

Set these in `.env`:

```sh
MINIO_ROOT_PASSWORD=
MINIO_APP_PASSWORD=
CONFIG_AWS_S3_BROWSER_ENDPOINT=https://files.example.com
```

Then

```sh
cp docker-compose.s3.example.yml docker-compose.s3.yml
docker compose -f docker-compose.yml -f docker-compose.s3.yml up -d
```

Browsers fetch files straight from MinIO (port 9000), so its address has to be reachable for everyone who uses AdamRMS, and over https if AdamRMS is. Old versions of changed and deleted files are kept for 30 days.

## Another S3 service

Choose *S3* and enter key, secret, bucket, region and both endpoints. The bucket has to allow requests from your AdamRMS address (CORS).

## Moving from one to the other

A change only affects new uploads. Files that exist stay where they are until you move them:

```sh
docker compose exec app php bin/file-storage.php status
docker compose exec app php bin/file-storage.php migrate --to=S3 --dry-run
docker compose exec app php bin/file-storage.php migrate --to=S3
docker compose exec app php bin/file-storage.php verify
```

`--to=Local` goes the other way. The old copies are kept unless you add `--delete-source`.

## Limits

One file can have up to 64 MB. How much a business may store is set under [Businesses](users-and-businesses.md#businesses).
