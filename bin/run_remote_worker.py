#!/usr/bin/env python3
"""Invoke the authenticated web worker without disclosing its credential."""
import json
import os
import sys
from urllib.error import HTTPError, URLError
from urllib.parse import urlsplit
from urllib.request import HTTPRedirectHandler, Request, build_opener

from ftp_deploy import worker_token


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def main() -> int:
    base = os.environ.get('WORKER_URL', '').rstrip('/')
    parsed = urlsplit(base)
    if parsed.scheme != 'https' or not parsed.hostname or parsed.username or parsed.password or parsed.query or parsed.fragment:
        print('A public HTTPS worker base URL is required.', file=sys.stderr)
        return 1
    try:
        token = worker_token(os.environ.get('FTP_PASSWORD', ''))
        req = Request(base + '/cron.php', data=b'', method='POST', headers={'X-PubliStation-Worker': token, 'User-Agent': 'PubliStation-Worker/1.0'})
        with build_opener(NoRedirect()).open(req, timeout=480) as response:
            result = json.load(response)
        if result.get('ok') is not True:
            raise ValueError('Invalid response')
        batch = result.get('result', {})
        if batch.get('busy'):
            print('Worker is already running.')
            return 0
        failed = int(batch.get('failed', 0)) + int(batch.get('gateway_sync', {}).get('failed', 0)) + int(batch.get('opportunity_automation', {}).get('failed', 0)) + int(batch.get('municipal_search', {}).get('failed', 0)) + int(batch.get('radar_discovery', {}).get('failed', 0))
        print('Worker completed; failed items:', failed)
        return int(failed > 0)
    except (HTTPError, URLError, OSError, ValueError, RuntimeError) as exc:
        print('Worker request failed:', type(exc).__name__, file=sys.stderr)
        return 1


if __name__ == '__main__':
    raise SystemExit(main())
