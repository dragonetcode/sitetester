# Sitetester

Lokale tool die een website controleert op SEO, GEO (zichtbaarheid in AI-antwoorden) en beveiliging,
met per punt een stappenplan. Open https://sitetester.test, vul een domein in en klik op Controleer.

- `public_html/`  webroot (index.php, api.php, app.js, app.css)
- `src/`     de checks: Checker.php (SEO/GEO/security), PageSpeed.php (Lighthouse via Google), Http.php
- Opslag: groepen, rapporten en instellingen in MariaDB (online) of een SQLite-bestand `storage/sitetester.sqlite` (lokaal, als er geen db in config.php staat). Oude JSON-rapporten in `storage/reports/` worden bij de eerste start automatisch ingelezen.
- `config.php` je eigen instellingen (kopie van config.sample.php), o.a. de gratis PageSpeed API-sleutel

Direct een scan starten via de URL: https://sitetester.test/?url=voorbeeld.nl
Vereist PHP 8.1+ met de extensies curl, dom, openssl en mbstring (standaard in Herd/Valet).

## Online (sitetester.dragonet.nl)

Een push of merge naar `master` deployt naar het GitHub-environment **Production**, naar `test` naar **Test**. Dat gebeurt via GitHub Actions (`.github/workflows/deploy.yml`) met FTP (lftp, TLS als de server dat ondersteunt) naar de server gezet.
Laat de webroot van het domein bij voorkeur naar de map `public_html/` wijzen. Kan dat niet, dan schermen `src/.htaccess` en `storage/.htaccess` die mappen af (alleen op Apache/LiteSpeed).

Per environment (Settings > Environments > Production / Test) in te stellen. Gevoelige waarden als secret; `FTP_HOST`, `FTP_USER`, `FTP_PORT`, `FTP_PATH` mogen ook als variable:

| Secret | Inhoud |
|---|---|
| `FTP_HOST` | FTP-server, bijv. `ftp.dragonet.nl` |
| `FTP_USER` | FTP-gebruiker |
| `FTP_PASSWORD` | FTP-wachtwoord |
| `FTP_PORT` | poort (optioneel, standaard 21) |
| `FTP_PATH` | map op de server waar de app komt, bijv. `/domains/sitetester.dragonet.nl` |
| `SITETESTER_PASSWORD` | wachtwoord voor de tool (verplicht online) |
| `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` | MariaDB/MySQL-database (tabellen worden automatisch aangemaakt); optioneel `DB_PORT` |
| `PAGESPEED_KEY` | gratis Google PageSpeed API-sleutel (optioneel, maar aanbevolen) |
| `WORDFENCE_KEY` | gratis Wordfence Intelligence-sleutel: WordPress, plugins en thema's worden dan vergeleken met bekende lekken (optioneel) |

De deploy maakt `config.php` aan uit deze secrets. Rapporten in `storage/reports/` blijven bij een deploy staan.
