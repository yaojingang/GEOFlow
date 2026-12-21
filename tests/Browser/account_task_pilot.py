"""Run after building assets and installing both Composer trees. Requires requests and bs4."""

import base64
import hashlib
import json
import os
import platform
from pathlib import Path
import secrets
import shutil
import signal
import socket
import sqlite3
import subprocess
import sys
import tempfile
import time

import requests
from bs4 import BeautifulSoup

ROOT = Path(__file__).resolve().parents[2]
FIXTURE = ROOT / 'tests/Browser/account_task_pilot.php'
ADMIN = 'geo_browser'


def verify(temporary, batch=None, postgres=None, finish=False):
    assert (ROOT / 'public/build/manifest.json').is_file(), 'Build assets first'
    (temporary / '.browser-test-only').touch()
    database = temporary / 'test.sqlite'
    database.touch()
    empty = temporary / 'empty'
    empty.mkdir()
    for child in ['framework/sessions', 'framework/views', 'framework/cache/data', 'logs', 'app/private', 'app/public']:
        (temporary / 'storage' / child).mkdir(parents=True, exist_ok=True)
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        port = sock.getsockname()[1]
    base = f'http://127.0.0.1:{port}'
    client = dict(PATH=os.environ['PATH'], HOME=str(temporary), NO_PROXY='127.0.0.1',
                  GEOFLOW_CODEX_SKILLS_ROOT=str(temporary / 'skills'),
                  GEOFLOW_SKILL_BACKUP_ROOT=str(temporary / 'backup'))
    env = dict(client, APP_ENV='testing', APP_DEBUG='false', APP_KEY='base64:' + base64.b64encode(secrets.token_bytes(32)).decode(),
               APP_URL=base, ASSET_URL=base, APP_LOCALE='zh_CN', DB_CONNECTION='sqlite', DB_DATABASE=str(database), DB_URL='',
               GEOFLOW_BROWSER_TEST_ROOT=str(temporary), GEOFLOW_TEST_BATCH_B='1' if getattr(batch, 'content_test', False) else '0', ADMIN_BASE_PATH=ADMIN, CACHE_STORE='array', SESSION_DRIVER='file',
               SESSION_COOKIE='geoflow_browser_workflow', SESSION_SECURE_COOKIE='false', SESSION_DOMAIN='', QUEUE_CONNECTION='database',
               BROADCAST_CONNECTION='null', MAIL_MAILER='array', LOG_CHANNEL='single', BCRYPT_ROUNDS='4',
               GEOFLOW_SECURITY_FRESH_INSTALL_CONFIRMED='true', GEOFLOW_ADMIN_UI_V3_ENABLED='false',
               GEOFLOW_UPDATE_CHECK_ENABLED='false', GEOFLOW_ADMIN_EMAIL='fixture@example.test', GEOFLOW_ADMIN_PASSWORD='test-only-seed',
               APP_CONFIG_CACHE=str(temporary / 'config.php'), APP_ROUTES_CACHE=str(temporary / 'routes.php'),
               APP_EVENTS_CACHE=str(temporary / 'events.php'), APP_SERVICES_CACHE=str(temporary / 'services.php'),
               APP_PACKAGES_CACHE=str(temporary / 'packages.php'), PULSE_ENABLED='false', TELESCOPE_ENABLED='false', NIGHTWATCH_ENABLED='false')

    http = None
    if os.environ.get('GEOFLOW_PARITY_CLIENT') == 'api':
        from account_http import AccountHttp
        http = AccountHttp(base)

    def run(*args, isolated=False, stdin='', reject=False):
        if http and isolated and (args[0] == sys.executable or (args[1] == 'login' and '--permission-set' in args) or args[1]=='account'):
            return http.call(args, stdin, reject)
        if isolated and args[0] == sys.executable:
            from account_direct import client as selected_client, invoke
            if selected_client() == 'cli':
                assert args[1] == helper
                return invoke(args[2:], empty, client, reject)
        proc = subprocess.run(list(map(str, args)), cwd=empty if isolated else ROOT, env=client if isolated else env,
                              text=True, input=stdin, capture_output=True, timeout=100)
        assert bool(proc.returncode) == reject, (str(args[0]), proc.returncode, proc.stderr[:500], proc.stdout[:500] if not stdin else '')
        return proc.stdout

    password = secrets.token_urlsafe(28)
    if getattr(batch, 'extra', False):
        env.update(GEOFLOW_TEST_CONTENT_SCENARIOS='1',CACHE_STORE='file', CACHE_LIMITER_STORE='file')
    if getattr(batch, 'load_projects', None):
        env.update(GEOFLOW_TEST_LOAD_PROJECTS=str(batch.load_projects))
    if getattr(batch, 'release_test', False):
        env.update(GEOFLOW_TEST_BATCH_G='1', CACHE_STORE='file', GEOFLOW_ADMIN_UI_V3_ENABLED='true')
    if getattr(batch, 'governance_test', False):
        env.update(GEOFLOW_TEST_BATCH_F='1', CACHE_STORE='file')
        control = temporary / 'storage/control'
        control.mkdir()
        (control / 'state.json').write_text(json.dumps(dict(schema_version=1, instance_id='primary',
            host_id='b'*32, epoch='a'*32, transaction_id=None, phase='ready', minimum_updater_protocol=5)))
    if getattr(batch, 'site_test', False):
        env.update(GEOFLOW_TEST_BATCH_E='1', CACHE_STORE='file')
    if getattr(batch, 'distribution_test', False):
        env.update(GEOFLOW_TEST_BATCH_D='1', CACHE_STORE='file')
    if getattr(batch, 'intelligence_test', False):
        env.update(GEOFLOW_TEST_BATCH_C='1', GEOFLOW_ADMIN_UI_V3_ENABLED='true', CACHE_STORE='file')
    if batch:
        env['GEOFLOW_TEST_BATCH_A'] = '1'
    if finish:
        env.update(GEOFLOW_TEST_BATCH_FINISH='1', GEOFLOW_ADMIN_UI_V3_ENABLED='true',
                   GEOFLOW_AI_QUALITY_OPTIMIZATION_ENABLED='true', CACHE_STORE='file')
    if postgres:
        env.update(postgres.environment)
    replicas = getattr(postgres, 'replicas', None)
    if replicas:
        replicas.prepare(env)
    data = json.loads(run('php', FIXTURE, 'seed', stdin=password))
    env['GEOFLOW_ACCOUNT_PILOT_ADMIN_IDS'] = ','.join(str(v['actor']) for v in data['actors'].values())
    from account_candidate import build
    shared = os.environ.get('GEOFLOW_TEST_CANDIDATE')
    candidate = Path(shared).resolve() if shared else temporary / 'candidate'
    if not shared:
        build(candidate)
    installed = run('php', ROOT / 'packages/geoflow-cli/install.php', f'--bundle={candidate}/build',
                    f'--trusted-keys={candidate}/trust.json', f'--bin-dir={temporary}/bin', isolated=True)
    assert json.loads(installed)['signature_verified']
    run('bash', '.agents/skills/geoflow/scripts/install_codex_skill.sh')
    binary = temporary / 'bin/geoflow'
    helper = temporary / 'skills/geoflow/scripts/account_task.py'
    receiver = temporary / 'storage/receiver.jsonl'
    if postgres:
        db = postgres
        postgres.snapshot()
    else:
        db = sqlite3.connect(database, isolation_level=None)
        snapshot = sqlite3.connect(':memory:')
        db.backup(snapshot)
        db.row_factory = sqlite3.Row

    def rows(sql, *params):
        return [dict(row) for row in db.execute(sql, params)]

    def reset():
        if getattr(batch, 'site_test', False):
            for folder in ('geoflow-site-themes', 'geoflow-theme-replications'):
                shutil.rmtree(temporary / 'storage/app/private' / folder, ignore_errors=True)
        if getattr(batch, 'governance_test', False):
            shutil.rmtree(temporary / 'storage/fake-host', ignore_errors=True)
        if finish or getattr(batch, 'release_test', False) or getattr(batch, 'governance_test', False) or getattr(batch, 'site_test', False) or getattr(batch, 'distribution_test', False) or getattr(batch, 'extra', False) or getattr(batch, 'intelligence_test', False):
            cache = temporary / 'storage/framework/cache/data'
            shutil.rmtree(cache, ignore_errors=True)
            cache.mkdir(parents=True, exist_ok=True)
        if postgres:
            if replicas:
                replicas.reset()
            postgres.reset()
        else:
            snapshot.backup(db)
        receiver.unlink(missing_ok=True)

    def outcome(task):
        status = run('php', FIXTURE, 'work')
        assert receiver.exists(), (status, rows('select status,meta from task_runs'), rows('select queue from jobs'),
                                   rows('select status from article_distributions'))
        return dict(task=rows('select name,project_id,publish_scope,distribution_strategy,status from tasks where id=?', task),
                    channels=rows('select distribution_channel_id from task_distribution_channels where task_id=?', task),
                    city=rows('select enabled,scope_mode,allowed_levels,routing_strategy,targets_per_article,localization_mode,'
                              'title_template,daily_limit_per_subsite from task_city_subsite_policies where task_id=?', task),
                    regions=rows('select region_adcode from task_city_subsite_targets'),
                    city_posts=rows('select article_id,status,custom_title from city_subsite_articles where task_id=?', task),
                    runs=rows('select task_id,article_id,status from task_runs'),
                    articles=rows('select id,status from articles where task_id=?', task),
                    deliveries=rows('select article_id,distribution_channel_id,status from article_distributions'),
                    received=[json.loads(line) for line in receiver.read_text().splitlines()])

    if replicas:
        replicas.start(env, port)
    else:
        # A slow request must not block independent sessions on the WSL loopback server.
        if 'microsoft' in platform.release().lower():
            env['PHP_CLI_SERVER_WORKERS'] = '3'
        server = subprocess.Popen(['php','-d','opcache.enable_cli=1', '-S', f'127.0.0.1:{port}', '-t', 'public', FIXTURE],
                              cwd=ROOT, env=env, start_new_session=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    try:
        for _ in range(100):
            with socket.socket() as sock:
                if sock.connect_ex(('127.0.0.1', port)) == 0:
                    break
            time.sleep(.05)
        if batch:
            return batch(base, data, password, run, rows, reset, binary, helper, empty, db, lambda: run('php', FIXTURE, 'work'))
        for user, actor in data['actors'].items():
            reset()
            task, article = actor['task'], actor['article']
            channel = data['channel']
            assigned = user == 'pilot_member'
            patch = dict(name='Updated', publish_scope='local_and_distribution', distribution_strategy='broadcast',
                         distribution_channel_ids=[channel], city_subsite_enabled=True, city_scope_mode='selected_regions',
                         city_allowed_levels=[2], city_region_adcodes=['110100'], city_routing_strategy='round_robin',
                         city_targets_per_article=2, city_localization_mode='title_template',
                         city_title_template='{city_short} · {title}', city_daily_limit_per_subsite=8)
            web = requests.Session()
            web.trust_env = False
            url = base + '/' + ADMIN
            tasks = url + '/tasks'

            def page(path, code=200):
                response = web.get(path, allow_redirects=False, timeout=15)
                assert response.status_code == code, (path, response.status_code, response.headers.get('Location'))
                return BeautifulSoup(response.content, 'html.parser')

            csrf = page(url + '/login').select_one('input[name=_token]')['value']
            login = web.post(url + '/login', data=dict(username=user, password=password, _token=csrf), allow_redirects=False, timeout=15)
            assert login.status_code == 302, login.status_code
            page(f"{tasks}/{data['other']}/edit", 403 if assigned else 200)
            edit = page(f'{tasks}/{task}/edit')
            fields = {key: edit.select_one(f'input[name={key}]')['value'] for key in ['_token', 'task_revision', 'edit_revision', 'config_version']}
            form = {k + ('[]' if isinstance(v, list) else ''): 1 if v is True else v for k, v in patch.items()}
            form['task_name'] = form.pop('name')
            update = web.post(f'{tasks}/{task}', data=dict(actor['form'], **form, **fields, _method='PUT'),
                              headers={'Accept': 'application/json'}, allow_redirects=False, timeout=15)
            assert rows('select name from tasks where id=?', task)[0]['name'] == patch['name'], (update.status_code, update.text[:450])
            start = web.post(tasks + '/batch/start', data=dict(task_id=task, action='start', _token=fields['_token']), timeout=15)
            assert start.json()['success'], start.text[:500]
            expected = outcome(task)
            assert len(expected['city_posts']) == 1 and expected['city_posts'][0]['status'] == 'published', expected['city_posts']
            assert expected['city_posts'][0]['custom_title'] == '北京 · Approved article ' + str(actor['actor'])
            assert expected['received'] == [[article, channel]], expected
            assert expected['articles'] == [{'id': article, 'status': 'published'}], expected
            web_actions = rows("select action from admin_activity_logs where admin_id=? and action like 'admin.tasks.%'", actor['actor'])
            assert len(web_actions) >= 2, web_actions
            reset()

            profile = user

            def cli(*args, **kwargs):
                return json.loads(run(binary, *args, '--profile', profile, '--no-interaction', isolated=True, **kwargs))

            def skill(*args, **kwargs):
                return json.loads(run(sys.executable, helper, *args, '--cli', binary, '--profile', profile, isolated=True, **kwargs))

            cli('login', '--base-url', base, '--username', user, '--password-stdin', '--permission-set', 'account', stdin=password+'\n')
            assert cli('account', 'whoami')['admin']['id'] == actor['actor']
            project = ['--project', data['a']]
            target = project + ['--task', task]
            assert {p['id'] for p in skill('projects')['items']} == ({data['a']} if assigned else {data['a'], data['b']})
            assert {p['id'] for p in skill('list', *project)['items']} == {v['task'] for v in data['actors'].values()}
            other = skill('show', '--project', data['b'], '--task', data['other'], reject=assigned)
            assert other['state'] == 'unverified' if assigned else other['id'] == data['other']
            assert '110100' in {r['adcode'] for r in skill('regions', *project, '--search', '北京')['items']}
            source = empty / 'changes.json'
            source.write_text(json.dumps(dict(patch, city_title_templete='typo')))
            bad = skill('preview', *target, '--input', source, reject=True)
            assert bad['state'] == 'unverified' and not rows('select * from management_operations')
            source.write_text(json.dumps(patch))
            plan = skill('preview', *target, '--input', source)
            assert all(str(plan['before'][key]) == fields[key] for key in ('task_revision', 'edit_revision', 'config_version'))
            assert plan['after'] == patch and not rows('select * from task_city_subsite_policies'), plan['after']
            saved = skill('apply', *target, '--input', source, '--plan', plan['plan'], '--request-id', 'pilot-update-001')
            assert saved['readback_verified']
            review = skill('review', *target)
            request_id = 'pilot-enqueue-lost' if assigned else 'pilot-enqueue-001'
            submit = ['enqueue', *target, '--plan', review['plan'], '--request-id', request_id]
            if assigned:
                dropped = skill(*submit, reject=True)
                assert dropped['state'] == 'unverified' and dropped['client_request_id'] == request_id
                queued = skill('receipt', '--request-id', request_id)
            else:
                queued = skill(*submit)
            assert queued['state'] == 'queued'
            assert skill(*submit)['operation_id'] == queued['operation_id']
            audit = rows("select action, details from admin_activity_logs where admin_id=? and action in ('account.update','account.enqueue') order by id", actor['actor'])
            assert [r['action'] for r in audit] == ['account.update', 'account.enqueue'], audit
            assert json.loads(audit[-1]['details'])['client_request_id'] == request_id
            assert all(review['plan'] not in row['details'] and password not in row['details'] for row in audit)
            # Fork a pending request before handing it to the real worker.
            pending = sqlite3.connect(':memory:')
            db.backup(pending)
            actual = outcome(task)
            assert actual == expected, {key: [expected[key], value] for key, value in actual.items() if value != expected[key]}
            receipt = skill('receipt', '--request-id', request_id)
            assert receipt['state'] == 'succeeded' and receipt['result']['article_id'] == article, receipt
            assert receipt['result']['article_status'] == 'published' and receipt['result']['delivery_counts'] == {'synced': 1}, receipt
            assert 'deliveries' not in receipt['result']
            if assigned:
                pending.backup(db)
                receiver.unlink()
                db.execute('delete from project_members where admin_id=?', (actor['actor'],))
                run('php', FIXTURE, 'work')
                assert rows('select status from task_runs') == [{'status': 'cancelled'}]
                assert not receiver.exists() and not rows('select * from article_distributions')
                assert not rows('select * from city_subsite_articles')
                assert skill('receipt', '--request-id', request_id, reject=True)['state'] == 'unverified'
            pending.close()
            assert cli('account', 'logout') == {'revoked': True, 'local_credentials_cleared': True}
            if not assigned:
                profile = user + '_read'
                cli('login', '--base-url', base, '--username', user, '--password-stdin', '--permission-set', 'read', stdin=password+'\n')
                assert cli('account', 'whoami')['permission_set'] == 'read'
                assert skill('show', *target)['id'] == task
                assert skill('preview', *target, '--input', source, reject=True)['state'] == 'unverified'
                assert cli('account', 'logout')['revoked']
            print(json.dumps(dict(actor=user, read_only_denied=True if not assigned else None,
                                  revoked_run='cancelled' if assigned else None, unknown_field_denied=True, fields=len(patch), other_project='denied' if assigned else 'allowed',
                                  audit=[r['action'] for r in web_actions + audit], lost_response_recovered=assigned,
                                  state=receipt['state'], effects=actual, cli_sha256=hashlib.sha256(binary.read_bytes()).hexdigest(),
                                  skill_sha256=hashlib.sha256(helper.read_bytes()).hexdigest()), ensure_ascii=False))
    finally:
        if not replicas:
            if server.poll() is None:
                os.killpg(server.pid, signal.SIGTERM)
            server.wait(timeout=10)
        if not postgres:
            db.close()
            snapshot.close()


if __name__ == '__main__':
    if not __debug__:
        raise RuntimeError('Requires Python assertions')
    with tempfile.TemporaryDirectory(prefix='geoflow-workflow-browser-') as temp:
        verify(Path(temp).resolve())
