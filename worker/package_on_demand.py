"""Process only visitor-requested refreshes; never refresh carriers on a timer."""
import json
import os
import pathlib
import requests
import package_script_updater as updater

URL = os.environ['TRACKER_REFRESH_URL']
if not URL.startswith('https://') and not URL.startswith('http://127.0.0.1:'):
    raise ValueError('Use HTTPS except for local testing')
KEY = os.environ['TRACKER_WORKER_KEY']
if len(KEY) < 32:
    raise ValueError('Worker key must have at least 32 characters')


def main():
    headers = {'X-Tracker-Worker': KEY}
    response = requests.get(URL, headers=headers, timeout=30, allow_redirects=False)
    response.raise_for_status()
    job = response.json()
    if not job.get('claimed'):
        return 0
    payload = {'id': job['id'], 'packages': []}
    try:
        rows = job['packages']
        if rows:
            updater.ensure_browser()
        payload['packages'] = [updater.observe(row) for row in rows]
    except Exception:
        payload['error'] = 'Refresh could not complete. Saved carrier details are unchanged; press Update to retry.'
    response = requests.post(URL, headers=headers, json=payload, timeout=30, allow_redirects=False)
    response.raise_for_status()
    receipt = {'execution': 'script_only_on_demand', 'request_id': job['id'],
               'checked': len(payload['packages']), 'model_calls': 0, 'paid_api_calls': 0,
               'result': response.json()}
    updater.STATE.mkdir(parents=True, exist_ok=True)
    (updater.STATE / 'last-on-demand.json').write_text(json.dumps(receipt, indent=2))
    return 0


if __name__ == '__main__':
    try:
        raise SystemExit(main())
    except Exception:
        # Infrastructure failures do not trigger AI or an unsolicited carrier retry.
        raise SystemExit(1)
