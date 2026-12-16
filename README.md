# Sitetester

Lokale tool die een website controleert op SEO, GEO (zichtbaarheid in AI-antwoorden) en beveiliging,
met per punt een stappenplan. Open https://sitetester.test, vul een domein in en klik op Controleer.

- `public/`  webroot (index.php, api.php, app.js, app.css)
- `src/`     de checks: Checker.php (SEO/GEO/security), PageSpeed.php (Lighthouse via Google), Http.php
- `storage/reports/` opgeslagen rapporten (JSON per domein en tijdstip), zodat je kunt vergelijken
- `config.php` je eigen instellingen (kopie van config.sample.php), o.a. de gratis PageSpeed API-sleutel

Direct een scan starten via de URL: https://sitetester.test/?url=voorbeeld.nl
Vereist PHP 8.1+ met de extensies curl, dom, openssl en mbstring (standaard in Herd/Valet).

## Online (sitetester.dragonet.nl)

Elke push (of merge) naar `master` wordt via GitHub Actions (`.github/workflows/deploy.yml`) met rsync over SSH naar de server gezet.
De webroot van het domein moet naar de map `public/` wijzen; `src/`, `storage/` en `config.php` staan daardoor buiten bereik van bezoekers.

Benodigde GitHub-secrets (Settings > Secrets and variables > Actions):

| Secret | Inhoud |
|---|---|
| `DEPLOY_HOST` | SSH-host van de server |
| `DEPLOY_USER` | SSH-gebruiker |
| `DEPLOY_PORT` | SSH-poort (optioneel, standaard 22) |
| `DEPLOY_KEY` | private SSH-sleutel (de publieke sleutel staat in `~/.ssh/authorized_keys` op de server) |
| `DEPLOY_PATH` | map op de server, bijv. `/home/user/domains/sitetester.dragonet.nl` |
| `SITETESTER_PASSWORD` | wachtwoord voor de tool (verplicht online) |
| `PAGESPEED_KEY` | gratis Google PageSpeed API-sleutel (optioneel, maar aanbevolen) |

De deploy maakt `config.php` aan uit deze secrets. Rapporten in `storage/reports/` blijven bij een deploy staan.
