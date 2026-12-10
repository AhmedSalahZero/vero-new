#!/usr/bin/env bash
# Serves this app on a local copy of the data (veroanalysis_e2e), never on veroanalysis.
# Odoo is off in the copy (companies.odoo_db_*, users.odoo_* emptied) and mail goes to the log.
set -euo pipefail
cd "$(dirname "$0")/../../../public"
PORT="${E2E_PORT:-8795}"
exec env PHP_CLI_SERVER_WORKERS=4 DB_DATABASE=veroanalysis_e2e MAIL_MAILER=log DEBUGBAR_ENABLED=false APP_URL="http://127.0.0.1:${PORT}" SESSION_DOMAIN= \
  php8.4 -S "127.0.0.1:${PORT}" -t . ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
