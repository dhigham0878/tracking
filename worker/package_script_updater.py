"""Free public carrier-page observations, using an existing local Chromium CDP endpoint."""
from __future__ import annotations
import json, os, time, re, pathlib
from urllib.parse import quote
import requests, websocket
STATE=pathlib.Path(os.environ.get('TRACKER_WORKER_STATE','./worker-state'))
CDP=os.environ.get('TRACKER_CDP_URL','http://127.0.0.1:9222')
URLS = {
    'fedex': 'https://www.fedex.com/fedextrack/?trknbr=',
    'ups': 'https://www.ups.com/track?tracknum=',
    'usps': 'https://tools.usps.com/go/TrackConfirmAction?tLabels=',
    'dhl': 'https://www.dhl.com/us-en/home/tracking.html?tracking-id=',
    '17track': 'https://t.17track.net/en#nums=',
    'auto': 'https://t.17track.net/en#nums=',
}
STATUSES = {
    'label created': 'Label created - carrier has not received the package',
    'shipment information received': 'Shipment information received',
    'shipping label created, usps awaiting item': 'Label created - USPS awaiting item',
    'pre-shipment': 'Pre-shipment - carrier awaiting package',
    'we have your package': 'Carrier has received the package',
    'dropped off at ups access point by customer': 'Dropped off at UPS Access Point by customer',
    'on the way': 'On the way',
    'in transit': 'In transit',
    'in transit to next facility': 'In transit to next facility',
    'moving through network': 'Moving through network',
    'in possession of item': 'Carrier has received the package',
    'arrived at usps facility': 'Arrived at USPS facility',
    'departed usps facility': 'Departed USPS facility',
    'at local fedex facility': 'At local FedEx facility',
    'out for delivery': 'Out for delivery',
    'delivered': 'Delivered',
    'available for pickup': 'Available for pickup',
    'ready for pickup': 'Ready for pickup',
    'delivery exception': 'Delivery exception',
    'shipment exception': 'Shipment exception',
    'delivery attempted': 'Delivery attempted',
    'exception': 'Shipment exception',
    'running late': 'Running late',
    'clearance in progress': 'Clearance in progress',
}
BLOCKS = ('access denied', 'pardon our interruption', 'verify you are human',
          'verify that you are human', 'complete the captcha', 'unusual traffic')


class Unavailable(ValueError):
    pass


# Read public rendered DOM state only. Inactive timeline milestones are NOT scans.
# These selectors were verified on the actual FedEx/UPS layouts, October21.
OBSERVATION_SCRIPT = r'''(() => {
 const visible = e => !!e.getClientRects().length && getComputedStyle(e).visibility !== 'hidden';
 const labels = selector => [...document.querySelectorAll(selector)].filter(visible).map(e => e.innerText.trim()).filter(Boolean);
 return {text:document.body?.innerText || '',
   fedex_current:labels('.phase3-progress-bar__label--active'),
   ups_current:labels('li.progress-step[aria-current="true"] .step-label')};
})()'''


def compact(value):
    return re.sub(r'[^a-z0-9]', '', value.casefold())


def parse_visible(carrier, number, text):
    """Fail closed unless the exact number and an explicit current status appear.

    In particular UPS renders future timeline milestones too. Never mistake an
    inactive 'Delivered' step for the current shipment status.
    """
    if any(marker in text.casefold() for marker in BLOCKS):
        raise Unavailable('Carrier verification/access restriction; no bypass attempted.')
    if len(number) < 6 or compact(number) not in compact(text):
        raise Unavailable('Tracking result could not be matched to this package.')
    carrier = carrier.casefold()
    scope = text
    if carrier == 'ups':
        if not re.search(r'latest\s+update', text, re.I):
            raise Unavailable('UPS current-status section unavailable.')
        scope = re.split(r'latest\s+update', text, maxsplit=1, flags=re.I)[0]
    elif carrier in ('17track', 'auto'):
        # Multi-result timelines and translated statuses require explicit support.
        # Do not guess or silently mark a newly added carrier as fresh.
        raise Unavailable('Automatic parsing is not supported for this tracking page; use its tracking link.')
    lines = [re.sub(r'\s+', ' ', line).strip() for line in scope.splitlines() if line.strip()]
    hits = [(i, STATUSES[line.casefold()]) for i, line in enumerate(lines)
            if line.casefold() in STATUSES]
    if not hits:
        raise Unavailable('Carrier page loaded without a supported current shipment status.')
    # An ambiguous, unscoped timeline is not trustworthy enough to publish.
    if carrier != 'ups' and len({status for _, status in hits}) > 1:
        raise Unavailable('Multiple shipment statuses visible; current status could not be isolated.')
    message = hits[0][1]
    location = ''
    if carrier == 'fedex':
        match = re.search(r'^Currently in ([^\n]{1,120})$', text, re.M | re.I)
        if match:
            location = match.group(1).strip()
    # Do not scrape names, street addresses, or infer scan times/ETAs.
    return dict(message=message, location=location, scan_time='', estimated_delivery='', error='')


def parse_observation(carrier, number, observation):
    """Use only explicitly active carrier DOM labels; retain strict identity checks."""
    if not isinstance(observation, dict):
        raise Unavailable('Carrier page is still loading.')
    text = observation.get('text', '')
    if not isinstance(text, str) or any(marker in text.casefold() for marker in BLOCKS):
        raise Unavailable('Carrier verification/access restriction; no bypass attempted.')
    if len(number) < 6 or compact(number) not in compact(text):
        raise Unavailable('Tracking result could not be matched to this package.')
    key = {'fedex':'fedex_current', 'ups':'ups_current'}.get(carrier)
    current = observation.get(key, []) if key else []
    if current:
        labels = {re.sub(r'\s+', ' ', label).strip().casefold() for label in current if isinstance(label, str)}
        if len(labels) != 1:
            raise Unavailable('Carrier current status is ambiguous; saved details preserved.')
        label = next(iter(labels))
        if label not in STATUSES:
            raise Unavailable('Carrier current status is not supported yet; use the tracking link.')
        location = ''
        if carrier == 'fedex':
            match = re.search(r'^Currently in ([^\n]{1,120})$', text, re.M | re.I)
            if match: location = match.group(1).strip()
        return dict(message=STATUSES[label],location=location,scan_time='',estimated_delivery='',error='')
    return parse_visible(carrier, number, text)


def ensure_browser():
    requests.get(CDP + '/json/version', timeout=5).raise_for_status()


def observe(row):
    carrier = row['carrier'].strip().casefold()
    base = {key: str(row[key]) for key in ('id', 'carrier', 'tracking_number')}
    if carrier not in ('fedex', 'ups', 'usps', 'dhl'):
        return {**base, 'error': 'Automatic parsing is not supported for this carrier; use its tracking link.'}
    target = None
    connection = None
    try:
        response = requests.put(CDP + '/json/new?about:blank', timeout=10)
        response.raise_for_status()
        target = response.json()
        connection = websocket.create_connection(target['webSocketDebuggerUrl'],
                                                   timeout=5, suppress_origin=True)
        sequence = 0

        def command(method, params):
            nonlocal sequence
            sequence += 1
            connection.send(json.dumps(dict(id=sequence, method=method, params=params)))
            deadline = time.monotonic() + 10
            while time.monotonic() < deadline:
                reply = json.loads(connection.recv())
                if reply.get('id') == sequence:
                    if 'error' in reply:
                        raise RuntimeError('Page protocol command failed.')
                    return reply['result']
            raise TimeoutError('Page protocol command timed out.')

        command('Page.navigate', {'url': URLS[carrier] + quote(row['tracking_number'], safe='')})
        deadline = time.monotonic() + 40
        last_error = 'Carrier page unavailable or still loading; previous update preserved.'
        while time.monotonic() < deadline:
            result = command('Runtime.evaluate', {'expression': OBSERVATION_SCRIPT, 'returnByValue': True})
            observation = result.get('result', {}).get('value', {})
            visible = observation.get('text', '') if isinstance(observation, dict) else ''
            try:
                return {**base, **parse_observation(carrier, row['tracking_number'], observation)}
            except Unavailable as exc:
                last_error = str(exc)
                if any(marker in visible.casefold() for marker in BLOCKS):
                    break
            time.sleep(1)
        return {**base, 'error': last_error}
    except Exception:
        return {**base, 'error': 'Carrier page unavailable or still loading; previous update preserved.'}
    finally:
        if connection:
            connection.close()
        if target:
            try:
                requests.get(CDP + '/json/close/' + target['id'], timeout=5)
            except requests.RequestException:
                pass
