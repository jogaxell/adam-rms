# Installation

You need a computer that stays on, with [Docker](https://docs.docker.com/get-docker/) and Docker Compose: a server, a NAS that can run Docker, a virtual machine. 2 GB of memory is a good start.

## 1. Get the files

```sh
git clone --branch v2 https://github.com/jogaxell/adam-rms.git
cd adam-rms
cp .env.example .env
cp docker-compose.example.yml docker-compose.yml
```

## 2. Fill in `.env`

| Setting | What to enter |
|---|---|
| `DB_PASSWORD`, `DB_ROOT_PASSWORD` | Two long passwords, letters and digits |
| `WATCHTOWER_TOKEN` | Another long random text, for updates from the web |
| `CONFIG_ROOTURL` | The address people will type in, e.g. `https://rms.example.com`. No slash at the end. Leave it empty to try it on this computer |
| `CONFIG_TIMEZONE` | e.g. `Europe/Berlin` |

`openssl rand -hex 32` makes a good random text. Never publish this file.

Everything else can wait; most of it can be changed later in the [server settings](../server/settings.md).

## 3. Start

```sh
docker compose up -d
```

The first start takes a minute or two while the database is created. Then open your address, or `http://localhost:8080`.

> The ready-made image `ghcr.io/jogaxell/adam-rms:2` is published with the 2.0 release. Until then, or if you changed the code, build it yourself: put `build: .` into `docker-compose.yml` where the comment says so, and run `docker compose up -d --build`.

## 4. First sign-in

1. Answer the questions of the setup page.
2. Sign in as `test@example.com` with the password `password!`.
3. **Change the email address and password straight away** under [My account](../account.md). Everyone knows these.
4. [Create your business](../business/general.md#another-business), and carry on with [Getting started](../getting-started.md#setting-up-a-new-business).

## Next

- [Make it reachable](https.md), with https
- [Email](../server/email.md)
- [Check the backups](backups.md)

## Without Docker

AdamRMS is a PHP 8.3 application with MySQL 8, so it runs without Docker too. You then look after PHP, the web server and updates yourself. The [Dockerfile](../../../Dockerfile) shows which extensions and settings are needed, and [`migrate.sh`](../../../migrate.sh) what happens at each start. Only the `src` folder may be reachable from the web.
