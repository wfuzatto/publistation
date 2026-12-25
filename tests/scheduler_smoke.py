"""Exercise the scheduler against an isolated test database with delivery disabled."""
import hashlib
import json
import os
from pathlib import Path
import secrets
import socket
import subprocess
import time
from urllib.error import HTTPError
from urllib.parse import urlencode
from urllib.request import Request, urlopen

root = Path(__file__).resolve().parents[1]
token = secrets.token_hex(32)
env = os.environ.copy()
env.update(SCHEDULER_TOKEN_SHA256=hashlib.sha256(token.encode()).hexdigest(), CAMPAIGN_DELIVERY_ENABLED='0')
with socket.socket() as sock:
    sock.bind(('127.0.0.1', 0))
    port = sock.getsockname()[1]
flags = getattr(subprocess, 'CREATE_NO_WINDOW', 0)
server = subprocess.Popen([os.environ.get('PHP_BINARY', 'php'), '-S', f'127.0.0.1:{port}', 'tests/scheduler_router.php'],
                          cwd=root, env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, creationflags=flags)
try:
    for _ in range(50):
        if server.poll() is not None:
            raise RuntimeError('PHP server stopped')
        try:
            with socket.create_connection(('127.0.0.1', port), timeout=.2):
                break
        except OSError:
            time.sleep(.1)
    else:
        raise RuntimeError('PHP server did not start')

    def call(path='', fields=None):
        data = urlencode(fields).encode() if fields is not None else None
        request = Request(f'http://127.0.0.1:{port}/scheduler.php' + path, data=data)
        try:
            with urlopen(request, timeout=30) as response:
                return response.status, json.load(response)
        except HTTPError as error:
            return error.code, json.load(error)

    assert call()[0] == 404
    assert call('?scheduler_token=invalid', {'probe': '1'})[0] == 404
    assert call('', {'scheduler_token': '0' * 64, 'probe': '1'})[0] == 404
    assert call('', {'scheduler_token': '0' * 64, 'smoke': '1'})[0] == 404
    assert call('?insecure=1', {'scheduler_token': token, 'probe': '1'})[0] == 404
    status, probe = call('', {'scheduler_token': token, 'probe': '1'})
    assert status == 200 and probe['ok'] and probe['mode'] == 'probe'
    status, smoke = call('', {'scheduler_token': token, 'smoke': '1'})
    assert status == 200 and smoke['ok'] and smoke['rolled_back']
    assert smoke['checks'] == ['tenant_isolation', 'opportunity_engine', 'city_market', 'ai_campaign_studio', 'radar_events_news', 'landing_draft', 'campaign_preview', 'attribution']
    assert call('', {'scheduler_token': token}) == (200, {'ok': True})
    status, probe = call('', {'scheduler_token': token, 'probe': '1'})
    assert status == 200 and probe['last_completed_at'] and probe['last_error'] == 0
    assert probe['worker_last_completed_at'] and probe['worker_last_error'] == 0
    print('Scheduler smoke passed: authentication, HTTPS, probe and worker execution.')
finally:
    server.terminate()
    try:
        server.wait(timeout=5)
    except subprocess.TimeoutExpired:
        server.kill()
