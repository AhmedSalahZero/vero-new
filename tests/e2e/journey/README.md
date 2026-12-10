# Browser journeys (old system)

Runs the app in a real Chrome against a local copy of the data, never against `veroanalysis`.

1. Copy the data (once, or again to start fresh). Definers are removed so triggers run locally:

       export MYSQL_PWD=...   # local root password
       mysql -uroot -e "drop database if exists veroanalysis_e2e; create database veroanalysis_e2e character set utf8mb4 collate utf8mb4_unicode_ci"
       mysqldump -uroot --single-transaction --routines --triggers --events --set-gtid-purged=OFF veroanalysis | sed -E 's/DEFINER=`[^`]+`@`[^`]+`//g' | mysql -uroot veroanalysis_e2e
       mysql -uroot veroanalysis_e2e -e "update companies set odoo_db_url=null, odoo_db_name=null; update users set odoo_db_password=null, odoo_username=null"
       H=$(php8.4 -r 'echo password_hash("e2e-pass-123", PASSWORD_BCRYPT);'); mysql -uroot veroanalysis_e2e -e "update users set password='$H' where id=1"

2. Start the server: `tests/e2e/journey/serve.sh` (port 8795, 4 workers, mail to the log, no debugbar).
3. Run a journey: `E2E_DB_PASSWORD=$MYSQL_PWD node tests/e2e/journey/<name>.journey.mjs`.
   Screenshots go to `tests/e2e/journey/screenshots`.

Playwright and Chrome come from the cashvero checkout (`node_modules/playwright`, `channel: 'chrome'`).
A journey changes the rows it uses. Copy the data again before running it a second time.
