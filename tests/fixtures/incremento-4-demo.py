#!/usr/bin/env python3
"""Roteiro local do Incremento 4: popula e confere dados sintéticos somente pela API HTTP.

Uso (ver docs/runbooks/incremento-4-e2e.md):
    python3 tests/fixtures/incremento-4-demo.py seed     # associa SmartBands e envia telemetria
    python3 tests/fixtures/incremento-4-demo.py review   # revisão humana de dois alertas
    python3 tests/fixtures/incremento-4-demo.py verify   # consultas e limites de permissão

Nada é gravado direto no banco. Senha e tokens vêm de variáveis de ambiente e não são impressos:
    SC_DEMO_PASSWORD      senha dos usuários de teste (admin e profissional)
    SC_DEMO_ADMIN         login do administrador      (padrão admin@example.org)
    SC_DEMO_PROFESSIONAL  login do profissional       (padrão medico@example.org)
    SC_DEMO_TOKEN_01/02   credenciais das SmartBands smartband-01/02 (somente para "seed")
A API precisa estar em loopback; o script recusa qualquer outro destino.
"""
import datetime as dt
import http.cookiejar
import json
import os
import sys
import urllib.error
import urllib.parse
import urllib.request
import uuid

API = os.environ.get('SC_DEMO_API', 'http://127.0.0.1:8080').rstrip('/')
if urllib.parse.urlparse(API).hostname not in ('127.0.0.1', 'localhost', '::1'):
    sys.exit('Este roteiro só pode ser executado contra a API local (loopback).')

PATIENTS = {'smartband-01': 'pat-synth-001', 'smartband-02': 'pat-synth-002'}
UNITS = {'spo2': '%', 'heart_rate': 'bpm', 'temperature': '°C', 'blood_pressure': 'mmHg'}
# (minutos atrás, métrica, valor). Valores sintéticos escolhidos para acionar as regras DEMO_*.
READINGS = {
    'smartband-01': [
        (30, 'heart_rate', 72), (29, 'spo2', 98), (28, 'temperature', 36.6),
        (27, 'blood_pressure', {'systolic': 120, 'diastolic': 80}), (26, 'fall_sensor', False),
        (25, 'panic_button', False), (20, 'heart_rate', 88), (19, 'spo2', 97), (15, 'heart_rate', 120),
        (10, 'spo2', 93), (8, 'spo2', 92), (5, 'heart_rate', 96), (3, 'panic_button', True), (1, 'spo2', 96),
    ],
    'smartband-02': [
        (30, 'heart_rate', 65), (29, 'spo2', 99), (28, 'temperature', 36.4),
        (27, 'blood_pressure', {'systolic': 118, 'diastolic': 76}), (26, 'fall_sensor', False),
        (18, 'temperature', 38.2), (12, 'blood_pressure', {'systolic': 150, 'diastolic': 95}),
        (6, 'heart_rate', 70), (4, 'fall_sensor', True), (2, 'temperature', 37.0),
    ],
}


def env(name):
    value = os.environ.get(name, '').strip()
    if not value:
        sys.exit('Defina a variável de ambiente ' + name + '.')
    return value


def call(opener, method, path, body=None, headers=None):
    request = urllib.request.Request(
        API + path,
        method=method,
        data=None if body is None else json.dumps(body).encode(),
        headers={'Accept': 'application/json', **({'Content-Type': 'application/json'} if body is not None else {}), **(headers or {})},
    )
    try:
        with opener.open(request) as response:
            return response.status, json.loads(response.read() or b'null')
    except urllib.error.HTTPError as error:
        return error.code, json.loads(error.read() or b'null')


class Session:
    """Sessão de usuário por cookie, com o token CSRF devolvido no login."""

    def __init__(self, login):
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        status, body = call(self.opener, 'POST', '/api/v1/auth/login', {'login_identifier': login, 'password': env('SC_DEMO_PASSWORD')})
        if status != 200:
            sys.exit('Login de ' + login + ' falhou com HTTP ' + str(status) + '.')
        self.csrf = body['data']['csrf_token']
        self.role = body['data']['user']['role']

    def get(self, path):
        return call(self.opener, 'GET', path)

    def post(self, path, body):
        return call(self.opener, 'POST', path, body, {'X-CSRF-Token': self.csrf})


def code(body):
    return (body.get('error') or {}).get('code', 'ok')


def rule_id(detail):
    """O detalhe traz o snapshot do arquivo da regra: {contract, schema_version, rule: {...}}."""
    snapshot = detail.get('rule') or {}
    return (snapshot.get('rule') or snapshot).get('rule_id', '')


def period():
    now = dt.datetime.now(dt.timezone.utc)
    return urllib.parse.urlencode({
        'from': (now - dt.timedelta(days=1)).strftime('%Y-%m-%dT%H:%M:%SZ'),
        'to': (now + dt.timedelta(minutes=5)).strftime('%Y-%m-%dT%H:%M:%SZ'),
    })


def seed():
    admin = Session(os.environ.get('SC_DEMO_ADMIN', 'admin@example.org'))
    for device, patient in PATIENTS.items():
        status, body = admin.post('/api/v1/devices/assignments', {'device_id': device, 'patient_id': patient, 'replace_existing': False})
        print('associação', device, '->', patient, status, code(body))

    now = dt.datetime.now(dt.timezone.utc)
    anonymous = urllib.request.build_opener()
    for device, rows in READINGS.items():
        token = env('SC_DEMO_TOKEN_' + device[-2:])
        counts = {}
        for minutes, metric, value in rows:
            payload = {
                'schema_version': '1.0', 'device_id': device, 'patient_id': PATIENTS[device], 'metric': metric, 'value': value,
                'timestamp': (now - dt.timedelta(minutes=minutes)).strftime('%Y-%m-%dT%H:%M:%S.000Z'),
            }
            if metric in UNITS:
                payload['unit'] = UNITS[metric]
            status, body = call(anonymous, 'POST', '/api/v1/telemetry', payload, {'Authorization': 'Bearer ' + token, 'Idempotency-Key': str(uuid.uuid4())})
            counts[status] = counts.get(status, 0) + 1
            if status >= 300:
                print('  recusada:', metric, status, code(body))
        print('telemetria', device, counts)


def review():
    professional = Session(os.environ.get('SC_DEMO_PROFESSIONAL', 'medico@example.org'))
    alerts = {}
    for patient in PATIENTS.values():
        _, body = professional.get('/api/v1/alerts?per_page=100&status=awaiting_human_review&patient_id=' + patient + '&' + period())
        for alert in body['data']:
            _, detail = professional.get('/api/v1/alerts/detail?alert_id=' + alert['alert_id'])
            alerts[rule_id(detail['data'])] = alert['alert_id']
    plan = {'DEMO_HEART_RATE_001': ['acknowledged'], 'DEMO_TEMPERATURE_001': ['acknowledged', 'under_review', 'confirmed', 'resolved']}
    for rule, steps in plan.items():
        if rule not in alerts:
            print('sem alerta aguardando revisão para', rule)
            continue
        for step in steps:
            status, body = professional.post('/api/v1/alerts/review', {
                'alert_id': alerts[rule], 'target_status': step,
                'justification': 'Revisão humana de demonstração com dados sintéticos.',
                'notes': 'Roteiro ponta a ponta do Incremento 4.',
            })
            print('revisão', rule, 'alerta', alerts[rule], '->', step, status, code(body))


def verify():
    professional = Session(os.environ.get('SC_DEMO_PROFESSIONAL', 'medico@example.org'))
    admin = Session(os.environ.get('SC_DEMO_ADMIN', 'admin@example.org'))
    failures = []

    def expect(label, status, wanted, extra=''):
        print(('ok   ' if status == wanted else 'FALHA'), label, status, extra)
        if status != wanted:
            failures.append(label)

    status, body = professional.get('/api/v1/dashboard/summary')
    data = body.get('data', {})
    expect('profissional: dashboard', status, 200, json.dumps({
        'pacientes': data.get('patients', {}).get('with_read_grant'),
        'smartbands_associadas': data.get('devices', {}).get('currently_assigned'),
        'alertas_no_periodo': data.get('alerts', {}).get('created_in_period'),
        'alertas_pendentes': data.get('alerts', {}).get('pending_current'),
        'telemetria_no_periodo': data.get('telemetry', {}).get('received_in_period'),
    }, ensure_ascii=False))
    for device, patient in PATIENTS.items():
        status, body = professional.get('/api/v1/devices?patient_id=' + patient)
        expect('profissional: SmartBand de ' + patient, status, 200, str([d['device_id'] for d in body.get('data', [])]))
        status, body = professional.get('/api/v1/telemetry?patient_id=' + patient + '&device_id=' + device + '&' + period())
        expect('profissional: histórico de ' + patient, status, 200, 'total=' + str(body.get('pagination', {}).get('total')))
        status, body = professional.get('/api/v1/alerts?per_page=100&patient_id=' + patient + '&' + period())
        expect('profissional: alertas de ' + patient, status, 200, str([(a['alert_id'], a['status']) for a in body.get('data', [])]))
        for alert in body.get('data', []):
            status, detail = professional.get('/api/v1/alerts/detail?alert_id=' + alert['alert_id'])
            d = detail.get('data', {})
            expect('profissional: detalhe do alerta ' + alert['alert_id'], status, 200,
                   rule_id(d) + ' evidências=' + str(len(d.get('evidence', []))) + ' histórico=' + str(len(d.get('history', []))))
    status, body = professional.get('/api/v1/indicators?bucket=day&' + period())
    timings = body.get('data', {}).get('alert_timings', {})
    expect('profissional: indicadores', status, 200, 'reconhecimento=' + str(timings.get('time_to_acknowledgement', {}).get('sample_count'))
           + ' resolução=' + str(timings.get('time_to_resolution', {}).get('sample_count')))
    status, body = professional.get('/api/v1/alert-rules')
    expect('profissional: regras', status, 200, 'regras=' + str(len(body.get('data', []))))
    status, body = admin.get('/api/v1/audit-events?per_page=100')
    expect('administrador: auditoria', status, 200, str(sorted({e['action'] for e in body.get('data', [])})))

    # Limites de permissão: cada papel só alcança o próprio escopo.
    patient = PATIENTS['smartband-01']
    expect('administrador não lê alertas clínicos', admin.get('/api/v1/alerts?patient_id=' + patient + '&' + period())[0], 403)
    expect('administrador não lê telemetria clínica', admin.get('/api/v1/telemetry?patient_id=' + patient + '&' + period())[0], 403)
    expect('profissional não lê auditoria', professional.get('/api/v1/audit-events')[0], 403)
    expect('profissional não encerra associação', professional.post('/api/v1/devices/assignments/end', {'device_id': 'smartband-01'})[0], 403)
    expect('profissional não acessa paciente sem concessão', professional.get('/api/v1/alerts?patient_id=pat-sem-concessao&' + period())[0], 403)
    expect('anônimo não lê dashboard', call(urllib.request.build_opener(), 'GET', '/api/v1/dashboard/summary')[0], 401)

    if failures:
        sys.exit('Falhas: ' + ', '.join(failures))
    print('Roteiro conferido sem falhas.')


if __name__ == '__main__':
    commands = {'seed': seed, 'review': review, 'verify': verify}
    if len(sys.argv) != 2 or sys.argv[1] not in commands:
        sys.exit(__doc__)
    commands[sys.argv[1]]()
