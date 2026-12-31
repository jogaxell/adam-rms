#!/bin/bash

# This file is used by the docker container to build the database schema and seed the database with initial data

# Stop at the first command that fails, so the server is never started on a database that failed to migrate
set -euo pipefail

cd /var/www/html

# Validate expected environment variables
echo "AdamRMS - Checking for Environment Variables"
if [[ ! -v DB_HOSTNAME ]] || [[ ! -v DB_DATABASE ]] || [[ ! -v DB_USERNAME ]] || [[ ! -v DB_PASSWORD ]]; then
    echo "AdamRMS - Expected Environment Variables not set"
    exit 1
fi

# Wait for the database to accept connections: on a host reboot every container with a restart policy starts at once and
# compose's depends_on is not applied, so the database may still be starting up at this point. Waits for at most DB_WAIT_SECONDS (default 120)
echo "AdamRMS - Waiting for the database"
DB_WAIT_SECONDS="${DB_WAIT_SECONDS:-120}"
DB_WAIT_UNTIL=$((SECONDS + DB_WAIT_SECONDS))
until DB_ERROR=$(php -r '
    mysqli_report(MYSQLI_REPORT_OFF);
    $db = mysqli_init();
    $db->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
    if (!@$db->real_connect(getenv("DB_HOSTNAME"), getenv("DB_USERNAME"), getenv("DB_PASSWORD"), getenv("DB_DATABASE"), (int) (getenv("DB_PORT") ?: 3306))) {
        echo mysqli_connect_error();
        exit(1);
    }
'); do
    if ((SECONDS >= DB_WAIT_UNTIL)); then
        echo "AdamRMS - Could not connect to the database after ${DB_WAIT_SECONDS} seconds: ${DB_ERROR}"
        exit 1
    fi
    sleep 2
done

# Database migration & seed. Exit on failure rather than serve on a half-migrated schema,
# so the container's restart policy retries instead.
echo "AdamRMS - Starting Migration Script"

# A backup before an update changes the database (v2), so a failed or unwanted update can be undone with
# `php bin/backup.php restore latest`. If it can't be made, the update stops here and nothing is changed.
if [[ "${ADAMRMS_SKIP_UPGRADE_BACKUP:-}" == 'true' ]]; then
    echo "AdamRMS - Skipping the backup before migrating (ADAMRMS_SKIP_UPGRADE_BACKUP)"
elif ! php bin/backup.php upgrade; then
    echo "AdamRMS - The backup before updating the database failed, so the database was not changed."
    echo "AdamRMS - Check the file storage settings (where backups are kept), or start once with ADAMRMS_SKIP_UPGRADE_BACKUP=true."
    exit 1
fi

if ! php vendor/bin/phinx migrate -e production; then
    echo "AdamRMS - Database migration failed, exiting"
    exit 1
fi
if ! php vendor/bin/phinx seed:run -e production; then
    echo "AdamRMS - Database seeding failed, exiting"
    exit 1
fi

APACHE_ARGUMENTS=()
if [[ "${DEV_MODE:-}" == 'true' ]]; then
    echo "AdamRMS - Running in DEV MODE"
    # Lets docker/apache.conf turn on OPcache's check for changed files
    APACHE_ARGUMENTS+=(-DADAMRMS_DEV_MODE)
fi

# Scheduled backups (v2): every 10 minutes check whether one is due (Hours between automatic backups in the settings).
# Runs next to Apache in this container, so there's nothing else to set up; it stops with the container.
(
    while true; do
        sleep 600
        php bin/backup.php due || echo "AdamRMS - Scheduled backup failed"
    done
) &

# Start Server. exec replaces this script with Apache, so that Apache receives the container's stop signal and
# shuts down cleanly, rather than being killed once docker's stop timeout runs out
echo "AdamRMS - Starting Apache2"
exec apache2-foreground "${APACHE_ARGUMENTS[@]}"
