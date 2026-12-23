from __future__ import annotations
import html
import http.cookiejar
import json
import os
import re
from urllib.parse import urlencode
from urllib.request import HTTPCookieProcessor, Request, build_opener

base = os.environ.get('PUBLISTATION_BASE_URL', 'http://127.0.0.1:8080').rstrip('/')
opener = build_opener(HTTPCookieProcessor(http.cookiejar.CookieJar()))
last_response = {}

def request(path: str, fields: dict[str, str] | None = None) -> str:
    global last_response
    data = urlencode(fields).encode() if fields is not None else None
    req = Request(base + path, data=data, headers={'Content-Type': 'application/x-www-form-urlencoded'} if data else {})
    with opener.open(req, timeout=10) as response:
        last_response = {'url': response.geturl(), 'status': response.status, 'location': response.headers.get('Location')}
        raw = response.read()
        try:
            body = raw.decode('utf-8')
        except UnicodeDecodeError as exc:
            raise AssertionError(f'Non-UTF-8 response at {path}: {raw[:80].hex()} headers={dict(response.headers)}') from exc
        assert response.status == 200, f'HTTP {response.status} at {path}'
        assert 'Warning:' not in body and 'Fatal error' not in body, f'PHP error at {path}'
        return body

def csrf(body: str) -> str:
    match = re.search(r'name="_csrf" value="([a-f0-9]{64})"', body)
    assert match, 'CSRF token missing'
    return html.unescape(match.group(1))

health = json.loads(request('/?health=1'))
assert health.get('ok') is True, 'Health endpoint failed'
probe = json.loads(request('/tests/request_probe.php?landing=probe/route', {'landing': 'post/route'}))
assert probe.get('method') == 'POST' and probe.get('get', {}).get('landing') == 'probe/route' and probe.get('post', {}).get('landing') == 'post/route', 'PHP built-in server did not preserve query and POST variables'
setup = request('/?page=setup')
assert 'Prepare seu espaço' in setup, 'Fresh-install setup page missing'
body = request('/', {'_csrf': csrf(setup), 'action': 'setup', 'tenant_name': 'QA HTTP Smoke Tenant', 'hotel_name': 'QA HTTP Smoke Hotel', 'city': 'São Paulo', 'state': 'SP', 'name': 'QA Owner', 'email': 'owner@http-smoke.test', 'password': 'SmokeTest-Only-2026!'})
match = re.search(r'<small>(qa-http-smoke-tenant-[a-f0-9]{6})</small>', body)
assert match, 'Tenant workspace slug missing after setup'
tenant_slug = html.unescape(match.group(1))
assert 'Visão geral' in body, 'Dashboard did not open after setup'
for page in ['dashboard', 'opportunities', 'leads', 'campaigns', 'landing', 'funnel', 'settings', 'activity', 'team']:
    result = request('/?page=' + page)
    assert 'PubliStation' in result, f'Page failed to render: {page}'
settings = request('/?page=settings')
request('/?page=settings', {'_csrf': csrf(settings), 'action': 'save_settings', 'brave_api_key': 'qa-mock-brave-token', 'ai_model': 'gpt-4o-mini'})
opportunities = request('/?page=opportunities')
queued = request('/?page=opportunities', {'_csrf': csrf(opportunities), 'action': 'queue_holiday_search', 'search_year': __import__('datetime').date.today().year})
assert 'pesquisas municipais aguardam' in queued, 'Municipal holiday jobs were not queued'
landing_form = request('/?page=landing')
request('/?page=landing', {'_csrf': csrf(landing_form), 'action': 'save_landing', 'title': 'HTTP smoke offer', 'slug': 'http-smoke', 'headline': 'Uma estadia de teste', 'body': 'Conteúdo de validação local.', 'offer': 'Consultar disponibilidade'})
query = 'landing=' + tenant_slug + '/http-smoke&' + urlencode({'utm_source': 'qa', 'utm_medium': 'http', 'utm_campaign': 'smoke'})
public = request('/?' + query)
assert 'Vamos planejar sua estadia?' in public, 'Public landing route did not render: '+repr(public[:1200])
privacy = request('/?privacy=' + tenant_slug)
assert 'pedido enviado' in privacy and 'opcional' in privacy, 'Public privacy notice is missing the separate purposes'
confirmed = request('/?' + query, {'_csrf': csrf(public), 'landing': tenant_slug + '/http-smoke', 'utm_source': 'qa', 'utm_medium': 'http', 'utm_campaign': 'smoke', 'name': 'QA HTTP Request Only', 'email': 'request@http-smoke.test', 'phone': '', 'consent': '1', 'website': ''})
capture_error = re.search(r'<div class="alert error">(.*?)</div>', confirmed, re.S)
assert 'Contato recebido' in confirmed, 'Public lead capture did not confirm: '+repr(last_response)+' error='+repr(html.unescape(capture_error.group(1)) if capture_error else None)
public = request('/?' + query)
confirmed = request('/?' + query, {'_csrf': csrf(public), 'landing': tenant_slug + '/http-smoke', 'utm_source': 'qa', 'utm_medium': 'http', 'utm_campaign': 'smoke', 'name': 'QA HTTP Campaign Opt-in', 'email': 'optin@http-smoke.test', 'phone': '', 'consent': '1', 'marketing_consent': '1', 'website': ''})
assert 'Contato recebido' in confirmed, 'Marketing opt-in lead capture did not confirm: '+repr(last_response)+' '+repr(confirmed[:1600])
campaign_form = request('/?page=campaigns')
request('/?page=campaigns', {'_csrf': csrf(campaign_form), 'action': 'save_campaign', 'name': 'HTTP smoke preview', 'channel': 'email', 'subject': 'Smoke', 'body': 'Test preview', 'template_name': '', 'template_language': 'pt_BR', 'scheduled_at': ''})
campaigns = request('/?page=campaigns')
campaign_id = re.search(r'name="campaign_id" value="(\d+)"', campaigns)
assert campaign_id, 'Created campaign was not listed'
preview = request('/?page=campaigns', {'_csrf': csrf(campaigns), 'action': 'send_campaign', 'campaign_id': campaign_id.group(1)})
assert 'Prévia registrada para 1 contatos consentidos' in preview, 'Campaign preview did not filter on explicit marketing consent'
leads = request('/?page=leads')
manual = request('/?page=leads', {'_csrf': csrf(leads), 'action': 'save_lead', 'name': 'QA Manual Without Opt-in', 'email': 'manual-no-optin@http-smoke.test', 'phone': '', 'origin_city': 'Santos', 'notes': 'Consentimento ausente deve permanecer desligado'})
assert 'Lead cadastrado' in manual and 'QA Manual Without Opt-in' in manual and 'Sem opt-in de marketing' in manual, 'Manual lead without marketing opt-in did not save safely'
leads = request('/?page=leads')
lead_id = re.search(r'name="action" value="unsubscribe_lead".*?name="lead_id" value="(\d+)"', leads, re.S)
assert lead_id, 'CRM did not offer marketing opt-out'
revoked = request('/?page=leads', {'_csrf': csrf(leads), 'action': 'unsubscribe_lead', 'lead_id': lead_id.group(1)})
assert 'Contato removido das próximas campanhas' in revoked, 'CRM did not revoke marketing consent'
dashboard = request('/?page=dashboard')
request('/', {'_csrf': csrf(dashboard), 'action': 'logout'})
registration = request('/?page=register')
assert 'Prepare seu espaço' in registration, 'Multi-tenant signup page missing'
second = request('/', {'_csrf': csrf(registration), 'action': 'register_tenant', 'tenant_name': 'QA HTTP Second Tenant', 'hotel_name': 'QA HTTP Second Hotel', 'city': 'Curitiba', 'state': 'PR', 'name': 'Second Owner', 'email': 'second@http-smoke.test', 'password': 'SmokeTest-Only-Second-2026!'})
assert 'Second Owner' in second and 'QA HTTP Second Tenant' in second, 'Second tenant registration failed'
second_leads = request('/?page=leads')
assert '0 contatos' in second_leads and 'optin@http-smoke.test' not in second_leads, 'Tenant data isolation failed in the web session'
print('PASS health, tenant signup and isolation, authenticated pages, municipal worker queue, privacy notice, separate opt-ins, landing capture, campaign preview and CRM revocation')
