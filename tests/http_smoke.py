from __future__ import annotations
import html
import http.cookiejar
import json
import os
import re
import shutil
import subprocess
from urllib.parse import parse_qs, urlencode, urlsplit
from urllib.error import HTTPError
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
try:
    request('/cron.php')
    raise AssertionError('Unauthenticated worker endpoint was accessible')
except HTTPError as exc:
    assert exc.code == 404, 'Worker endpoint did not reject unauthenticated access'
probe = json.loads(request('/tests/request_probe.php?landing=probe/route', {'landing': 'post/route'}))
assert probe.get('method') == 'POST' and probe.get('get', {}).get('landing') == 'probe/route' and probe.get('post', {}).get('landing') == 'post/route', 'PHP built-in server did not preserve query and POST variables'
setup = request('/?page=setup')
assert 'Prepare seu espaço' in setup, 'Fresh-install setup page missing'
body = request('/', {'_csrf': csrf(setup), 'action': 'setup', 'tenant_name': 'QA HTTP Smoke Tenant', 'hotel_name': 'QA HTTP Smoke Hotel', 'city': 'São Paulo', 'state': 'SP', 'name': 'QA Owner', 'email': 'owner@http-smoke.test', 'password': 'SmokeTest-Only-2026!'})
match = re.search(r'<small>(qa-http-smoke-tenant-[a-f0-9]{6})</small>', body)
assert match, 'Tenant workspace slug missing after setup'
tenant_slug = html.unescape(match.group(1))
assert 'Visão geral' in body, 'Dashboard did not open after setup'
for page in ['dashboard', 'opportunities', 'leads', 'campaigns', 'ai', 'landing', 'funnel', 'settings', 'activity', 'team']:
    result = request('/?page=' + page)
    assert 'PubliStation' in result, f'Page failed to render: {page}'
studio = request('/?page=ai')
assert 'Configuração do agente' in studio and 'Nova campanha' in studio
created = request('/?page=ai', {'_csrf': csrf(studio), 'action': 'ai_create', 'brief': 'Campanha de inverno', 'cities': 'Campinas / SP'})
assert 'Na fila' in created and 'Campanha de inverno' in created, 'AI campaign request failed'
configured = request('/?page=ai', {'_csrf': csrf(created), 'action': 'ai_settings', 'provider': 'ollama',
    'art_mode': 'template', 'ai_agent_openai_model': 'gpt-4o-mini', 'ai_ollama_model': 'llama3.2:3b',
    'ai_image_model': 'gpt-image-1', 'ai_monthly_cents': '2000', 'ai_monthly_calls': '50',
    'ai_text_estimate_cents': '0', 'ai_image_estimate_cents': '200', 'ai_min_score': '65',
    'color': '#164e63', 'voice': 'Acolhedor'})
assert 'llama3.2:3b' in configured and 'Solicitação registrada' in configured, 'AI provider configuration failed'
settings = request('/?page=settings')
request('/?page=settings', {'_csrf': csrf(settings), 'action': 'save_settings', 'brave_api_key': 'qa-mock-brave-token', 'ai_model': 'gpt-4o-mini'})
opportunities = request('/?page=opportunities')
assert 'Eventos e notícias locais' in opportunities and 'Enfileirar busca agora' in opportunities
radar = request('/?page=opportunities', {'_csrf': csrf(opportunities), 'action': 'request_radar_discovery'})
assert 'buscas agendadas' in radar, 'Radar discovery was not queued'
radar = request('/?page=opportunities', {'_csrf': csrf(radar), 'action': 'save_radar_discovery', 'max_cities': '10'})
radar = request('/?page=opportunities', {'_csrf': csrf(radar), 'action': 'add_radar_signal', 'title': 'Congresso HTTP QA', 'city_name': 'São Paulo', 'state': 'SP', 'scope': 'destination', 'kind': 'event', 'topic': 'business', 'source_url': 'https://example.test/congresso'})
assert 'Congresso HTTP QA' in radar, 'Manual radar source missing'
signal = re.search(r'name="signal_id" value="(\d+)"', radar)
assert signal, 'Radar review form missing'
queued = request('/?page=opportunities', {'_csrf': csrf(opportunities), 'action': 'queue_holiday_search', 'search_year': __import__('datetime').date.today().year})
assert 'pesquisas municipais aguardam' in queued, 'Municipal holiday jobs were not queued'
landing_form = request('/?page=landing')
draft_page = request('/?page=landing', {'_csrf': csrf(landing_form), 'action': 'ai_copy', 'topic': 'Fim de semana romântico'})
assert 'Rascunho local preparado' in draft_page and 'value="fim-de-semana-romantico"' in draft_page, 'Landing draft did not prefill editable fields'
assert 'name="headline" value="Sua próxima estadia' in draft_page and 'name="offer" value="Consultar disponibilidade"' in draft_page, 'Landing draft missing headline or CTA'
assert 'Páginas publicadas' in draft_page and 'Abrir página' not in draft_page, 'Draft was published before review'
landing_form = request('/?page=landing')
request('/?page=landing', {'_csrf': csrf(landing_form), 'action': 'save_landing', 'title': 'HTTP smoke offer', 'slug': 'http-smoke', 'headline': 'Uma estadia de teste', 'body': 'Conteúdo de validação local.', 'offer': 'Consultar disponibilidade'})
query = 'landing=' + tenant_slug + '/http-smoke&' + urlencode({'utm_source': 'qa', 'utm_medium': 'http', 'utm_campaign': 'smoke'})
public = request('/?' + query)
assert 'Vamos planejar sua estadia?' in public, 'Public landing route did not render: '+repr(public[:1200])
privacy = request('/?privacy=' + tenant_slug)
assert 'pedido enviado' in privacy and 'opcional' in privacy and 'cidade de origem' in privacy, 'Public privacy notice is missing the separate purposes or origin-city field'
assert 'name="origin_city"' in public, 'Landing page did not request optional origin city'
confirmed = request('/?' + query, {'_csrf': csrf(public), 'landing': tenant_slug + '/http-smoke', 'utm_source': 'qa', 'utm_medium': 'http', 'utm_campaign': 'smoke', 'name': 'QA HTTP Request Only', 'email': 'request@http-smoke.test', 'phone': '', 'origin_city': 'Santos', 'consent': '1', 'website': ''})
capture_error = re.search(r'<div class="alert error">(.*?)</div>', confirmed, re.S)
assert 'Contato recebido' in confirmed, 'Public lead capture did not confirm: '+repr(last_response)+' error='+repr(html.unescape(capture_error.group(1)) if capture_error else None)
public = request('/?' + query)
confirmed = request('/?' + query, {'_csrf': csrf(public), 'landing': tenant_slug + '/http-smoke', 'utm_source': 'qa', 'utm_medium': 'http', 'utm_campaign': 'smoke', 'name': 'QA HTTP Campaign Opt-in', 'email': 'optin@http-smoke.test', 'phone': '', 'origin_city': 'Campinas', 'consent': '1', 'marketing_consent': '1', 'website': ''})
assert 'Contato recebido' in confirmed, 'Marketing opt-in lead capture did not confirm: '+repr(last_response)+' '+repr(confirmed[:1600])
campaign_form = request('/?page=campaigns')
landing_option = re.search(r'<option value="(\d+)">HTTP smoke offer</option>', campaign_form)
assert landing_option, 'Campaign landing selection missing'
request('/?page=campaigns', {'_csrf': csrf(campaign_form), 'action': 'save_campaign', 'name': 'HTTP smoke preview', 'channel': 'email', 'subject': 'Smoke', 'body': 'Test preview', 'template_name': '', 'template_language': 'pt_BR', 'scheduled_at': '', 'landing_page_id': landing_option.group(1)})
campaigns = request('/?page=campaigns')
campaign_id = re.search(r'name="campaign_id" value="(\d+)"', campaigns)
assert campaign_id, 'Created campaign was not listed'
preview = request('/?page=campaigns', {'_csrf': csrf(campaigns), 'action': 'send_campaign', 'campaign_id': campaign_id.group(1)})
assert 'Prévia registrada para 1 contatos consentidos' in preview, 'Campaign preview did not filter on explicit marketing consent'
php = os.environ.get('PUBLISTATION_PHP') or shutil.which('php') or r'C:\xampp\php\php.exe'
fixture = r'''
require 'app/bootstrap.php'; require 'app/campaigns.php';
$database=envv('DB_DATABASE');
if(!str_starts_with($database,'publistation_qa_') && $database!=='publistation_ci') exit(2);
$pdo=db(); $q=$pdo->prepare("SELECT d.tenant_id,d.campaign_id,d.lead_id,c.landing_page_id,d.id FROM deliveries d JOIN campaigns c ON c.id=d.campaign_id AND c.tenant_id=d.tenant_id WHERE c.id=? AND d.status='preview' LIMIT 1");
$q->execute([(int)$argv[1]]); $row=$q->fetch(); if(!$row) exit(3);
$pdo->prepare("UPDATE deliveries SET status='sent' WHERE id=?")->execute([$row['id']]);
echo campaign_tracking_link($row,$row);
'''
tracked_url = subprocess.check_output([php, '-r', fixture, '--', campaign_id.group(1)], text=True, encoding='utf-8').strip()
assert tracked_url.startswith(base + '/?campaign_link='), 'Tracked campaign link was not generated'
tracked = request(tracked_url[len(base):])
redirected = urlsplit(last_response['url'])
parameters = parse_qs(redirected.query)
assert parameters.get('ref') and parameters.get('utm_campaign') == ['campaign_' + campaign_id.group(1)], 'Campaign click attribution missing'
tracked_capture = request(redirected.path + '?' + redirected.query, {'_csrf': csrf(tracked), 'landing': tenant_slug + '/http-smoke', 'ref': parameters['ref'][0], 'name': 'QA HTTP Tracked', 'email': 'tracked@http-smoke.test', 'consent': '1', 'website': ''})
assert 'Contato recebido' in tracked_capture, 'Tracked landing capture failed'
campaigns = request('/?page=campaigns')
assert '1 cliques' in campaigns and '1 conversões' in campaigns, 'Campaign click or conversion statistics missing'
details = request('/?page=campaigns&detail=' + campaign_id.group(1))
assert 'Entregas · HTTP smoke preview' in details and 'Estado' in details and 'Cliques' in details, 'Campaign delivery details missing'
try:
    request('/?campaign_link=invalid')
    raise AssertionError('Invalid tracking token was accepted')
except HTTPError as exc:
    assert exc.code == 404, 'Invalid tracking token did not return 404'
leads = request('/?page=leads')
assert 'Campinas' in leads, 'CRM did not show the landing lead origin city'
manual = request('/?page=leads', {'_csrf': csrf(leads), 'action': 'save_lead', 'name': 'QA Manual Without Opt-in', 'email': 'manual-no-optin@http-smoke.test', 'phone': '', 'origin_city': 'Santos', 'notes': 'Consentimento ausente deve permanecer desligado'})
assert 'Lead cadastrado' in manual and 'QA Manual Without Opt-in' in manual and 'Sem opt-in de marketing' in manual, 'Manual lead without marketing opt-in did not save safely'
leads = request('/?page=leads')
lead_id = re.search(r'name="action" value="unsubscribe_lead".*?name="lead_id" value="(\d+)"', leads, re.S)
assert lead_id, 'CRM did not offer marketing opt-out'
revoked = request('/?page=leads', {'_csrf': csrf(leads), 'action': 'unsubscribe_lead', 'lead_id': lead_id.group(1)})
assert 'Contato removido das próximas campanhas' in revoked, 'CRM did not revoke marketing consent'
funnel = request('/?page=funnel')
booking_lead = re.search(r'<option value="(\d+)">QA HTTP Campaign Opt-in · optin@http-smoke\.test</option>', funnel)
assert booking_lead, 'Funnel did not offer the captured lead for booking attribution'
invalid_booking = request('/?page=funnel', {'_csrf': csrf(funnel), 'action': 'save_booking', 'reference_code': 'QA-BOOKING-INVALID', 'lead_id': booking_lead.group(1), 'amount': '1234.50', 'checkin': '2027-01-08', 'checkout': '2027-01-07', 'source': 'landing/smoke'})
assert 'O check-out deve ser posterior ao check-in' in invalid_booking, 'Invalid booking dates were not rejected'
funnel = request('/?page=funnel')
booking = request('/?page=funnel', {'_csrf': csrf(funnel), 'action': 'save_booking', 'reference_code': 'QA-BOOKING-0001', 'lead_id': booking_lead.group(1), 'amount': '1234.50', 'checkin': '2027-01-05', 'checkout': '2027-01-07', 'source': 'landing/smoke'})
assert 'Reserva registrada para atribuição' in booking and 'QA-BOOKING-0001' in booking, 'Booking attribution did not persist'
dashboard = request('/?page=dashboard')
assert 'R$ 1.234,50' in dashboard, 'Attributed booking revenue was not reflected on the dashboard'
funnel = request('/?page=funnel')
tracked_lead = re.search(r'<option value="(\d+)">QA HTTP Tracked · tracked@http-smoke\.test</option>', funnel)
assert tracked_lead, 'Tracked lead missing from funnel'
request('/?page=funnel', {'_csrf': csrf(funnel), 'action': 'save_booking', 'reference_code': 'QA-TRACKED-BOOKING', 'lead_id': tracked_lead.group(1), 'amount': '123.45', 'checkin': '2027-01-05', 'checkout': '2027-01-07', 'source': 'campaign'})
campaigns = request('/?page=campaigns')
assert 'R$ 123,45 em reservas atribuídas' in campaigns, 'Campaign booking revenue was not attributed'
settings = request('/?page=settings')
assert 'No raio do hotel' not in settings and 'Municípios cadastrados' not in settings and 'Total de habitantes com dado' in settings and 'Censo 2022 do IBGE' in settings, 'Census footer missing'
assert re.search(r'<td>1\.</td><td>', settings), 'City numbering missing'
city_saved = request('/?page=settings', {'_csrf': csrf(settings), 'action': 'add_city', 'city': 'Campinas', 'state': 'SP', 'distance_km': '95', 'population': '1139000', 'latitude': '', 'longitude': ''})
assert 'Cidade adicionada à área de prospecção' in city_saved, 'Origin city was not added to opportunity search'
opportunities = request('/?page=opportunities')
event_saved = request('/?page=opportunities', {'_csrf': csrf(opportunities), 'action': 'add_event', 'event_date': '2027-01-14', 'city_name': 'Campinas', 'state': 'SP', 'event_name': 'QA origin ranking date', 'category': 'national', 'source_url': ''})
assert 'Evento salvo' in event_saved, 'Opportunity event could not be saved'
opportunities = request('/?page=opportunities')
generated = request('/?page=opportunities', {'_csrf': csrf(opportunities), 'action': 'generate_opportunities'})
assert 'oportunidades recalculadas' in generated, 'Opportunity engine did not recalculate city priorities'
opportunities = request('/?page=opportunities')
assert 'Hospedagem em' in opportunities and 'Origem do público' in opportunities and 'Local ou abrangência' in opportunities, 'Opportunity geography missing'
assert 'QA origin ranking date' in opportunities and '1 reservas atribuídas com origem nesta cidade nos últimos 24 meses' in opportunities, 'Opportunity rationale did not use attributed booking history by origin city'
assert 'Possível emenda na sexta-feira' in opportunities and '5 de 5 pontos de janela' in opportunities, 'Opportunity engine did not identify a potential long weekend bridge'
target = re.search(r'<tr>\s*<td><strong>QA origin ranking date</strong>.*?<td>Campinas / SP</td>.*?opportunity_id=(\d+)', opportunities, re.S)
assert target, 'Radar did not offer a campaign for the selected city'
for name, city in [('QA Target Match', 'Campinas / SP'), ('QA Target Other State', 'Campinas / RJ'), ('QA Target Unknown State', 'Campinas')]:
    leads = request('/?page=leads')
    request('/?page=leads', {'_csrf': csrf(leads), 'action': 'save_lead', 'name': name, 'email': name.replace(' ', '-') + '@http-smoke.test', 'origin_city': city, 'consent': '1'})
campaign_form = request('/?page=campaigns&opportunity_id=' + target.group(1))
assert 'Público de origem' in campaign_form and 'Hospedagem em' in campaign_form and 'Campinas' in campaign_form and re.search(r"name='scheduled_at' value=\"\d{4}-\d{2}-\d{2}T09:00\"", campaign_form), 'Opportunity did not prefill audience and timing'
saved = request('/?page=campaigns', {'_csrf': csrf(campaign_form), 'action': 'save_campaign', 'name': 'QA Targeted Campaign', 'channel': 'email', 'body': 'QA offer', 'opportunity_id': target.group(1)})
campaign = re.search(r'QA Targeted Campaign.*?name="campaign_id" value="(\d+)"', saved, re.S)
assert campaign, 'Targeted campaign was not saved'
target_preview = request('/?page=campaigns', {'_csrf': csrf(saved), 'action': 'send_campaign', 'campaign_id': campaign.group(1)})
assert 'Prévia registrada para 1 contatos consentidos' in target_preview, 'Targeted campaign included the wrong city or state'
settings = request('/?page=settings')
configured = request('/?page=settings', {'_csrf': csrf(settings), 'action': 'save_hotel', 'hotel_name': 'QA Hotel', 'city': 'São Paulo', 'state': 'SP', 'latitude': '-23.5505', 'longitude': '-46.6333', 'radius_km': '30'})
assert 'Dados do hotel e raio salvos' in configured, 'Hotel coordinates were not saved'
opportunities = request('/?page=opportunities')
enabled = request('/?page=opportunities', {'_csrf': csrf(opportunities), 'action': 'save_automation', 'automation_enabled': '1', 'max_cities': '10'})
assert 'Agendamento do radar salvo' in enabled and 'Ativo' in enabled, 'Radar automation could not be enabled'
disabled = request('/?page=opportunities', {'_csrf': csrf(enabled), 'action': 'save_automation', 'max_cities': '10'})
assert 'Desativado' in disabled, 'Radar automation could not be disabled'
request('/', {'_csrf': csrf(dashboard), 'action': 'logout'})
registration = request('/?page=register')
assert 'Prepare seu espaço' in registration, 'Multi-tenant signup page missing'
second = request('/', {'_csrf': csrf(registration), 'action': 'register_tenant', 'tenant_name': 'QA HTTP Second Tenant', 'hotel_name': 'QA HTTP Second Hotel', 'city': 'Curitiba', 'state': 'PR', 'name': 'Second Owner', 'email': 'second@http-smoke.test', 'password': 'SmokeTest-Only-Second-2026!'})
assert 'Second Owner' in second and 'QA HTTP Second Tenant' in second, 'Second tenant registration failed'
second_leads = request('/?page=leads')
assert '0 contatos' in second_leads and 'optin@http-smoke.test' not in second_leads, 'Tenant data isolation failed in the web session'
second_radar = request('/?page=opportunities')
assert 'Congresso HTTP QA' not in second_radar, 'Radar source leaked across tenants'
denied = request('/?page=opportunities', {'_csrf': csrf(second_radar), 'action': 'review_radar_signal', 'signal_id': signal.group(1), 'review_status': 'dismissed', 'topic': 'business'})
assert 'Sinal não encontrado neste espaço' in denied, 'Cross-tenant radar review was accepted'
second_funnel = request('/?page=funnel')
second_campaigns = request('/?page=campaigns')
cross_campaign = request('/?page=campaigns', {'_csrf': csrf(second_campaigns), 'action': 'save_campaign', 'name': 'QA Cross Tenant', 'channel': 'email', 'body': 'QA', 'opportunity_id': target.group(1)})
assert 'Oportunidade não encontrada' in cross_campaign, 'Campaign could reference another tenant opportunity'
cross_tenant_booking = request('/?page=funnel', {'_csrf': csrf(second_funnel), 'action': 'save_booking', 'reference_code': 'QA-CROSS-TENANT', 'lead_id': booking_lead.group(1), 'amount': '1.00', 'checkin': '2027-01-05', 'checkout': '2027-01-06', 'source': 'qa'})
assert 'Lead não pertence a este espaço' in cross_tenant_booking, 'Booking could reference a lead from another tenant'
second_funnel = request('/?page=funnel')
assert 'Sem reservas registradas' in second_funnel and 'QA-BOOKING-0001' not in second_funnel, 'Booking from another tenant leaked into the second funnel'
print('PASS health, tenant signup and isolation, authenticated pages, municipal worker queue, privacy notice, origin-city capture, separate opt-ins, campaign preview, CRM revocation, booking validation, revenue attribution, city ranking, long-weekend bridge detection and cross-tenant booking rejection')
