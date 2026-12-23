#!/usr/bin/env python3
"""Print only sanitized database diagnostics from the authenticated worker."""
import json
import os
import sys
from urllib.parse import urlsplit
from urllib.request import Request, build_opener

from ftp_deploy import worker_token
from run_remote_worker import NoRedirect

try:
    base = sys.argv[1].rstrip('/')
    parsed = urlsplit(base)
    if parsed.scheme != 'https' or not parsed.hostname or parsed.username or parsed.password or parsed.query or parsed.fragment:
        raise ValueError('Invalid URL')
    request = Request(base + '/cron.php?diagnostics=1', data=b'', method='POST', headers={
        'X-PubliStation-Worker': worker_token(os.environ.get('FTP_PASSWORD', '')),
        'X-PubliStation-Account': os.environ.get('FTP_USERNAME', ''),
    })
    with build_opener(NoRedirect()).open(request, timeout=60) as response:
        data = json.load(response)
    print('Deployment diagnostics:', json.dumps({'diagnostics': data.get('diagnostics'), 'extensions': data.get('extensions'), 'worker_location': data.get('worker_location'), 'delivery_enabled': data.get('delivery_enabled')}, ensure_ascii=True))
except Exception as exc:
    print('Deployment diagnostics unavailable:', type(exc).__name__, file=sys.stderr)
    raise SystemExit(1)
