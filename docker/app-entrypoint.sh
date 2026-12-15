#!/bin/sh
# Runs every time the app-processor container starts.
set -e

# Create or update the database tables (and the first admin) before taking any traffic.
# Safe to run on every start: finished migrations are skipped, and a lock stops two copies racing.
php /var/www/html/bin/initialize.php

exec apache2-foreground
