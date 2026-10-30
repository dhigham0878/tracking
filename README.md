# Package Tracker

A PHP/MySQL dashboard for packages across UPS, USPS, FedEx, DHL and other tracking links. Built around the incoming-supply tracking needs of a small business.

![Package tracker with fictional packages](docs/dashboard.png)

## What it does

- Keeps active and delivered packages separate, with search and mobile-friendly layouts.
- Adds and edits packages; marking delivered can be undone for 15 minutes. Permanent deletion is limited to delivered records.
- Checks carrier pages when someone opens the dashboard or presses **Update**. Concurrent requests share one queued job; idle tabs do not repeatedly check carriers.
- Saves identity-matched observations and keeps the last good result when a carrier page fails. Failed attempts and stale observations remain visible.
- Uses a Python worker and free public carrier pages. No language model, paid tracking API, or automatic purchase is involved.

Automatic parsing supports UPS, USPS, FedEx and DHL when their public pages return readable, recognized states. Amazon and 17TRACK are links only. Carrier page changes or access challenges can prevent a fresh observation; the worker does not bypass them.

## Local setup with Docker

Requirements: Docker with Compose. Python 3.10+ is needed only for the optional carrier worker.

1. Copy `.env.example` to `.env`.
2. Set a random database password, your dashboard username, and a random worker key of at least 32 characters.
3. Generate your dashboard password hash. This prompts without echoing your password, then prints its hash:

   ```sh
   docker run --rm -it php:8.2-cli php -r 'echo "Dashboard password: "; system("stty -echo"); $p = rtrim(fgets(STDIN), "\r\n"); system("stty echo"); echo "\n", password_hash($p, PASSWORD_DEFAULT), "\n";'
   ```

   Paste the hash as the single-quoted `TRACKER_AUTH_PASSWORD_HASH` value in `.env`. Do not commit `.env`.
4. Run `docker compose up --build -d`.
5. Open <http://127.0.0.1:8088> and sign in with your chosen dashboard username/password.

The schema is created on the first database initialization. To add the three fictional sample packages:

```sh
docker compose exec -T db sh -c 'exec mariadb -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE"' < database/demo.sql
```

The fictional tracking numbers are intentionally invalid. Do not send them to carrier sites. A fresh install has no real packages, observations or credentials.

The dashboard works without the optional worker. Update requests will eventually report a worker timeout until one is configured.

## Optional on-demand worker

```sh
python -m pip install -r worker/requirements.txt
```

Configure these environment variables for the worker process:

| Variable | Purpose |
| --- | --- |
| `TRACKER_REFRESH_URL` | Your HTTPS dashboard URL ending in `/refresh.php`; loopback HTTP is allowed for local tests. |
| `TRACKER_WORKER_KEY` | Same random key as the PHP server. |
| `TRACKER_CDP_URL` | Existing local Chromium DevTools endpoint; defaults to `http://127.0.0.1:9222`. |
| `TRACKER_WORKER_STATE` | Local directory for the latest count/status receipt. |

Run `python worker/package_on_demand.py`, or invoke that command once per minute through your operating system's scheduler. Each invocation exits without visiting carrier pages when no visitor request is pending. Queue polling is not scheduled carrier refreshing. Prevent overlapping worker runs, and keep the worker and Chromium endpoint available.

Use a dedicated local Chromium profile with remote debugging bound to loopback. Do not expose the DevTools port to a network. This worker creates and closes only its own temporary tabs. A claim or completed queue job means attempts finished, not that every carrier returned a fresh result.

## Hosting outside Docker

Use PHP 8.2+ with `mysqli`, MySQL/MariaDB, and HTTPS. Point the document root at `public/`, import `database/schema.sql`, and set the environment variables listed in `compose.yaml`. Set `TRACKER_PRIVATE_DIR` to a writable directory **outside** the document root. Give the web-server account access to it; do not make it world-writable.

The application requires dashboard authentication by default. A worker key can access only the refresh endpoint; it does not grant dashboard access. The dashboard is one shared workspace, not a multi-user account system. Keep database ports private, configure web-server rate limits and backups, and use HTTPS for deployed credentials.

## Verification

```sh
python -m unittest discover -s worker -p 'test_*.py' -v
docker compose exec web php -l /var/www/html/config.php
```

Parser tests cover wrong tracking numbers, false delivery milestones, access challenges, ambiguous statuses and unsupported states. The public release also has an HTTP integration test in `tests/test_dashboard.py`; run it against an isolated Docker instance using the environment variables documented in that file.

## Project background

Developed by David Higham / Dave the Professor for small-business operations. This repository contains the reusable application, not the production database, customer/order records, hosting credentials, or deployment automation. See [CHANGELOG.md](CHANGELOG.md) for the public-release changes.

## More business tools

- [Higham Time Card Tracker](https://github.com/DaveTheProfessor/higham-time-card-tracker): WordPress staff hours and payroll exports.
- [Etsy Ops MCP](https://github.com/DaveTheProfessor/etsy-ops-mcp), [Square Ops MCP](https://github.com/DaveTheProfessor/square-ops-mcp), and [WordPress Ops MCP](https://github.com/DaveTheProfessor/wordpress-ops-mcp): confirmation-gated API tools.
- [Sendy Batch Ops MCP](https://github.com/DaveTheProfessor/sendy-batch-ops-mcp): verification-first campaign operations.
