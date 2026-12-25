#!/usr/bin/env python3
"""Run the authenticated, rollback-only production smoke test."""
import json
import os
import sys
from urllib.parse import urlsplit
from urllib.request import Request, build_opener

from ftp_deploy import worker_token
from run_remote_worker import NoRedirect


def main() -> int:
    base = os.environ.get('WORKER_URL', '').rstrip('/')
    parsed = urlsplit(base)
    if parsed.scheme != 'https' or not parsed.hostname or parsed.username or parsed.password or parsed.query or parsed.fragment:
        print('A public HTTPS worker base URL is required.', file=sys.stderr)
        return 1
    try:
        request = Request(base + '/cron.php?smoke=1', data=b'', method='POST',
                          headers={'X-PubliStation-Worker': worker_token(os.environ.get('FTP_PASSWORD', ''))})
        with build_opener(NoRedirect()).open(request, timeout=120) as response:
            result = json.load(response)
        expected = ['tenant_isolation', 'opportunity_engine', 'city_market', 'ai_campaign_studio', 'radar_events_news', 'landing_draft', 'campaign_preview', 'attribution']
        if result.get('ok') is not True or result.get('rolled_back') is not True or result.get('checks') != expected:
            raise ValueError('Invalid smoke result')
        print('Production smoke passed; transaction rolled back:', ', '.join(expected))
        return 0
    except (OSError, ValueError, RuntimeError) as exc:
        print('Production smoke failed:', type(exc).__name__, file=sys.stderr)
        return 1


if __name__ == '__main__':
    raise SystemExit(main())
