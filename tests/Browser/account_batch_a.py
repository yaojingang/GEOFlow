"""Compare Web forms with the installed Skill and standalone CLI on isolated, identical databases."""

import argparse
from contextlib import contextmanager, nullcontext
import hashlib
import os
import subprocess
import time
import json
from pathlib import Path
import secrets
import sys
import tempfile

import requests
from bs4 import BeautifulSoup

from account_task_pilot import ADMIN, verify


class DisposablePostgres:
    """Use only the loopback port assigned to a fresh container, never application DB credentials."""

    def __init__(self, port, secret):
        import psycopg
        from psycopg.rows import dict_row

        self.environment = dict(GEOFLOW_TEST_PG_PORT=port, GEOFLOW_TEST_PG_SECRET=secret)
        self.connect = lambda name: psycopg.connect(
            host='127.0.0.1', port=port, user='fixture', password=secret, dbname=name,
            row_factory=dict_row, autocommit=True, connect_timeout=3)
        for _ in range(60):
            try:
                self.admin = self.connect('postgres')
                return
            except psycopg.OperationalError:
                time.sleep(.5)
        raise RuntimeError('Temporary database did not start')

    def snapshot(self):
        self.admin.execute('create database batch_seed template batch_a')

    def reset(self):
        self.admin.execute('drop database batch_a')
        self.admin.execute('create database batch_a template batch_seed')

    def execute(self, sql, params=()):
        with self.connect('batch_a') as connection:
            cursor = connection.execute(sql.replace('?', '%s'), params)
            return cursor.fetchall() if cursor.description else []


@contextmanager
def isolated_postgres():
    secret = secrets.token_hex(24)
    cid = subprocess.check_output([
        'docker', 'run', '--rm', '--pull=never', '-d', '-p', '127.0.0.1::5432',
        '-e', 'POSTGRES_DB=batch_a', '-e', 'POSTGRES_USER=fixture', '-e', 'POSTGRES_PASSWORD',
        'pgvector/pgvector:pg18'], env=dict(os.environ, POSTGRES_PASSWORD=secret), text=True).strip()
    try:
        endpoint = subprocess.check_output(['docker', 'port', cid, '5432/tcp'], text=True).strip()
        assert endpoint.startswith('127.0.0.1:')
        db = DisposablePostgres(endpoint.split(':')[1], secret)
        db.container_id = cid
        with db.admin:
            yield db
    finally:
        subprocess.run(['docker', 'rm', '-f', cid], check=True, stdout=subprocess.DEVNULL)


def matrix(base, data, password, run, rows, reset, binary, helper, empty, db, work):
    root = f'{base}/{ADMIN}'
    a, b = data['a'], data['b']
    people = data['actors']
    client = people['pilot_client']['actor']
    source = empty / 'action.json'
    for user, actor in people.items():
        admin = user in ('pilot_super_admin', 'pilot_owner')
        manager = admin or user == 'pilot_member'
        operator = user != 'pilot_client'
        states = {}
        profile = ['--profile', user]

        def skill(*args, deny=False):
            return json.loads(run(sys.executable, helper, *args, '--cli', binary, *profile, isolated=True, reject=deny))

        def command(action, payload, write=False, deny=False):
            source.write_text(json.dumps(payload), encoding='utf-8')
            source.chmod(0o600)
            options = ['--operation', action, '--input', source]
            result = skill('plan' if write else 'query', *options, deny=deny)
            if deny:
                assert result['state'] == 'unverified', action
                return
            if not write:
                return result
            assert result['action'] == action and 'password' not in json.dumps(result['impact'])
            request = secrets.token_hex(12)
            receipt = skill('commit', *options, '--plan', result['plan'], '--request-id', request)
            assert receipt['state'] == 'succeeded' and receipt['operation'] == action
            return receipt['result']

        def checkpoint(label):
            state = [
                rows('select id,name,slug,status,client_name from projects order by id'),
                rows('select id,project_id,admin_id,can_export_leads from project_members order by id'),
                rows('select project_id,distribution_channel_id,is_primary_binding from project_site_bindings order by id'),
                rows("select id,username,role,project_scope_mode,status from admins where username='quick_client'"),
                rows('select id,name,project_id,status,schedule_enabled,content_type,publish_scope,need_review,'
                     'publish_interval,topic_limit,topic_config_version,topic_settings,deleted_at is not null as deleted '
                     'from tasks order by id'),
                rows('select task_id,sequence from task_trash_entries order by sequence'),
                rows('select task_id,status,content_type from task_runs order by id'),
                rows('select id,task_id,title,public_revision_id from topics order by id'),
                rows('select task_id,status,article_id,topic_id from task_runs order by id'),
                rows('select task_id,status from articles order by id'),
            ]
            if via_web:
                states[label] = state
            else:
                assert states[label] == state, (label, [(l, r) for l, r in zip(states[label], state) if l != r])

        for via_web in [True, False]:
            reset()
            web = requests.Session()
            web.trust_env = False

            def get(path, expected=200):
                res = web.get(root + path, allow_redirects=False, timeout=20)
                assert res.status_code == expected, (user, path, res.status_code, res.headers.get('Location'))
                return BeautifulSoup(res.content, 'html.parser')

            def post(path, payload, expected=302, method='POST'):
                res = web.post(root + path, data=dict(payload, _token=csrf, _method=method),
                               headers={'Accept': 'application/json'}, allow_redirects=False, timeout=20)
                assert res.status_code == expected, (user, path, res.status_code, res.text[:220])
                if expected == 200:
                    assert res.json()['success']

            if via_web:
                csrf = get('/login').select_one('input[name=_token]')['value']
                post('/login', dict(username=user, password=password))
                page = get(f'/projects/{a}')
                csrf = page.select_one('input[name=_token]')['value']
                get(f'/projects/{b}', 200 if admin else 403)
                get('/tasks', 200 if operator else 403)
                if not admin:
                    get(f"/tasks/{data['other']}/edit", 403)
                if not operator:
                    get('/tasks/create', 403)
                    post('/tasks/create', dict(name='Forbidden'), 403)
                get('/projects/create', 200 if admin else 403)
                get(f'/projects/{a}/edit', 200 if manager else 403)
                if not admin:
                    post(f'/projects/{a}/members', dict(admin_id=client), 403)
                if not manager:
                    post(f'/projects/{a}', dict(name='Forbidden'), 403, 'PUT')
            else:
                run(binary, 'login', '--base-url', base, '--username', user, '--password-stdin',
                    '--permission-set', 'account', *profile, '--no-interaction', isolated=True, stdin=password+'\n')
                session = json.loads(run(binary, 'account', 'whoami', *profile, isolated=True))
                assert session['admin']['id'] == actor['actor']
                assert len(session['permissions']) == dict(pilot_super_admin=31, pilot_owner=24, pilot_member=24,
                                                           pilot_staff=15, pilot_client=5)[user]
                assert ('projects.create' in session['catalog']) == admin
                assert ('members.quick-client' in session['catalog']) == manager
                assert ('tasks.create' in session['catalog']) == operator
                assert {p['id'] for p in skill('projects')['items']} == ({a, b} if admin else {a})
                filtered = command('projects.index', dict(search='Alpha', status='active'))
                assert [item['id'] for item in filtered['items']] == [a]
                assert filtered['stats']['total_projects'] == (2 if admin else 1)
                detail = command('projects.get', dict(project_id=a))
                assert detail['id'] == a and len(detail['recent_leads']) == 5
                assert detail['can_export_leads'] == (admin or user == 'pilot_staff')
                assert data['channel'] in [b['id'] for b in detail['bindings']]
                if not operator:
                    assert all('Approved article' not in item['title'] for item in detail['recent_articles'])
                command('projects.get', dict(project_id=b), deny=not admin)
                assert client in [m['admin_id'] for m in command('members.list', dict(project_id=a))['items']]
                options = command('projects.options', dict(project_id=a), deny=not manager)
                if manager:
                    assert data['channel'] in [c['id'] for c in options['channels']]
                    if not admin:
                        assert not options['candidates']
                if admin:
                    assert client in [m['id'] for m in command('projects.options', {})['candidates']]
                if not admin:
                    command('members.add', dict(project_id=a, admin_id=client), True, True)
                if not manager:
                    command('projects.update', dict(project_id=a, name='Forbidden'), True, True)
                skill('list', '--project', a, deny=not operator)
                if not admin:
                    command('tasks.form', dict(project_id=a, task_id=data['other']), deny=True)
                if not operator:
                    command('tasks.create', dict(project_id=a, form={'name': 'Forbidden'}), True, True)

            can_export = admin or user == 'pilot_staff'
            if via_web:
                response = web.get(root + f'/leads/export?project_id={a}', timeout=20, allow_redirects=False)
                assert response.status_code == (200 if can_export else 403), (user, response.status_code)
                reference = response.content
            else:
                output = empty / (user + '.csv')
                source.write_text(json.dumps(dict(project_id=a)), encoding='utf-8')
                saved = skill('export', '--input', source, '--output', output, deny=not can_export)
                assert output.exists() == can_export
                if can_export:
                    assert saved['count'] == 52 and output.read_bytes() == reference, (user, saved, reference[:100], output.read_bytes()[:100])
                    assert output.stat().st_mode & 0o077 == 0
                else:
                    assert saved['state'] == 'unverified'
            checkpoint('leads.export' if can_export else 'leads.denied')
            checkpoint('permissions')
            if admin:
                payload = dict(name='Gamma')
                if via_web:
                    post('/projects', payload)
                else:
                    command('projects.create', payload, True)
                p = rows("select id from projects where name='Gamma'")[0]['id']
                checkpoint('projects.create')
                if via_web:
                    post(f'/projects/{p}/members', dict(admin_id=client))
                else:
                    command('members.add', dict(project_id=p, admin_id=client), True)
                checkpoint('members.add')
                for action, status in [('archive', 'archived'), ('restore', 'active')]:
                    if via_web:
                        post(f'/projects/{p}/toggle-status', dict(next_status=status))
                    else:
                        command('projects.'+action, dict(project_id=p), True)
                    assert rows('select status from projects where id=?', p)[0]['status'] == status
                    checkpoint('projects.'+action)
            if manager:
                if via_web:
                    post(f'/projects/{a}', {'name': 'Updated Alpha', 'channel_ids[]': [data['channel']]}, method='PUT')
                else:
                    command('projects.update', dict(project_id=a, name='Updated Alpha', channel_ids=[data['channel']]), True)
                checkpoint('projects.update')
                pwd = secrets.token_urlsafe(20)
                quick = dict(username='quick_client', password=pwd, confirm_password=pwd, can_export_leads=0)
                if via_web:
                    post(f'/projects/{a}/members/quick-client', quick)
                else:
                    command('members.quick-client', dict(project_id=a, **quick), True)
                    source.unlink()
                    audit = rows("select details from admin_activity_logs where action='account.members.quick-client'")
                    assert audit and pwd not in json.dumps(audit)
                member = rows("select m.id from project_members m join admins u on u.id=m.admin_id where u.username='quick_client'")[0]['id']
                checkpoint('members.quick-client')
                for action in ['export', 'remove']:
                    fields = dict(can_export_leads=1) if action == 'export' else {}
                    if via_web:
                        post(f'/projects/{a}/members/{member}', fields, method='PATCH' if fields else 'DELETE')
                    else:
                        command('members.'+action, dict(project_id=a, member_id=member, **fields), True)
                    checkpoint('members.'+action)
            if operator:
                original = actor['form']
                readiness = dict(title_library_id=original['title_library_id'], article_limit=1, is_loop=0, status='paused')
                if via_web:
                    for path in ('/tasks/workers', '/tasks/jobs', '/tasks/create'):
                        get(path + f'?project_id={a}')
                    health = web.get(root + f'/tasks/health-check?project_id={a}', timeout=20).json()
                    checked = web.post(root + '/tasks/title-readiness', data=dict(readiness, _token=csrf),
                                       headers={'Accept': 'application/json'}, timeout=20).json()
                else:
                    for action in ['workers', 'jobs', 'options', 'trash']:
                        page = command('tasks.'+action, dict(project_id=a))
                        if action in ('jobs', 'trash'):
                            assert not page['items']
                        if action == 'options':
                            assert original['ai_model_id'] in [m['id'] for m in page['aiModels']]
                            assert 'api_key' not in json.dumps(page)
                    current = command('tasks.health', dict(project_id=a))
                    assert current['task_summary'] == health['task_summary']
                    assert [(x['id'], x['can_manage']) for x in current['tasks']] == [
                        (x['id'], x['can_manage']) for x in health['tasks']]
                    assert data['other'] not in [x['id'] for x in current['tasks']]
                    assert checked == command('tasks.readiness', dict(project_id=a, **readiness))
                checkpoint('tasks.monitoring')
                for topic in [False, True]:
                    kind = 'topics' if topic else 'tasks'
                    form = (dict(name=kind, target_site_key='primary', interval_value=1, interval_unit='hour',
                                 status='paused', topic_limit=1, title_library_id=data['topic_library'],
                                 ai_model_id=original['ai_model_id'], topic_settings={'after': 'auto_publish'})
                            if topic else dict(original, name=kind, status='paused', publish_scope='local_only'))
                    for step in ['create', 'edit']:
                        if step == 'edit':
                            form['name'] += ' changed'
                            if topic:
                                form['topic_config_version'] = 1
                        if via_web:
                            webform = dict(form, project_id=a, content_type='topic' if topic else 'article')
                            if topic:
                                webform['topic_settings[after]'] = webform.pop('topic_settings')['after']
                            else:
                                webform['task_name'] = webform.pop('name')
                                if step == 'edit':
                                    edit = get(f'/tasks/{task}/edit')
                                    for field in ('task_revision', 'edit_revision', 'config_version'):
                                        webform[field] = edit.select_one(f'input[name={field}]')['value']
                            if step == 'create':
                                post('/tasks/create', webform)
                            else:
                                post(f'/tasks/{task}', webform, method='PUT')
                        else:
                            payload = dict(project_id=a, form=form)
                            if step == 'edit':
                                payload['task_id'] = task
                                current_form = command('tasks.form', dict(project_id=a, task_id=task))
                                assert current_form['name'] == kind
                                payload['form'] = dict(current_form, name=form['name'])
                            saved = command(kind+'.'+step, payload, True)
                        task = rows('select id from tasks where name=?', form['name'])[0]['id']
                        assert via_web or saved['task_id'] == task
                        checkpoint(kind+'.'+step)

                    target = dict(project_id=a, task_id=task)
                    if not topic:
                        db.execute('update articles set task_id=? where id=?', (task, actor['article']))
                        db.execute("update tasks set next_publish_at='2020-01-01 00:00:00' where id=?", (task,))
                    for step in ['start', 'run', 'stop', 'delete', 'restore']:
                        if step == 'restore':
                            seq = rows('select sequence from task_trash_entries where task_id=?', task)[0]['sequence']
                        if via_web:
                            if step == 'start':
                                post(f'/tasks/{task}/toggle-status', dict(status='paused'))
                            elif step in ('run', 'stop'):
                                post('/tasks/batch/start', dict(task_id=task, action='start' if step == 'run' else 'stop'), 200)
                            elif step == 'delete':
                                post(f'/tasks/{task}/delete', {})
                            else:
                                post(f'/tasks/{task}/restore?trash_sequence={seq}', {})
                        elif step == 'run':
                            args = ['--project', a, '--task', task]
                            plan = skill('review', *args)
                            queued = skill('enqueue', *args, '--plan', plan['plan'], '--request-id', secrets.token_hex(12))
                            assert queued['state'] == 'queued'
                        else:
                            if step == 'restore':
                                assert any(item['trash_sequence'] == seq for item in command('tasks.trash', dict(project_id=a))['items'])
                            command('tasks.'+step, dict(target, **({'trash_sequence': seq} if step == 'restore' else {})), True)
                        if step == 'run':
                            work()
                            jobs = rows('select status, article_id,topic_id, error_message from task_runs where task_id=?', task)
                            assert len(jobs) == 1 and jobs[0]['status'] == 'completed', (user, kind, jobs)
                            if topic:
                                assert jobs[0]['topic_id'] and rows('select public_revision_id from topics where task_id=?', task)[0]['public_revision_id'], rows('select status,error from topic_build_runs')
                            else:
                                assert jobs[0]['article_id'] == actor['article']
                            if not via_web:
                                receipt = skill('receipt', '--request-id', queued['client_request_id'])
                                key = 'topic_id' if topic else 'article_id'
                                assert receipt['state'] == 'succeeded' and receipt['result'][key] == jobs[0][key]
                        current = rows('select status,deleted_at from tasks where id=?', task)[0]
                        assert bool(current['deleted_at']) == (step == 'delete'), (step, current)
                        if step in ('start','run','stop'):
                            assert current['status'] == ('paused' if step == 'stop' else 'active'), (step, current)
                        checkpoint(kind+'.'+step)
        print(json.dumps(dict(user=user, permissions=len(session['permissions']), comparisons=list(states),
                              engine='postgresql' if isinstance(db, DisposablePostgres) else 'sqlite',
                              helper_digest=hashlib.sha256(helper.read_bytes()).hexdigest(),
                              cli_digest=hashlib.sha256(binary.read_bytes()).hexdigest())), flush=True)


if __name__ == '__main__':
    if not __debug__:
        raise RuntimeError('Requires Python assertions')
    parser = argparse.ArgumentParser()
    parser.add_argument('--postgres', action='store_true', help='Requires Docker, local pgvector:pg18 and psycopg 3')
    with tempfile.TemporaryDirectory(prefix='geoflow-workflow-browser-') as directory:
        with (isolated_postgres() if parser.parse_args().postgres else nullcontext()) as pg:
            verify(Path(directory).resolve(), matrix, pg)
