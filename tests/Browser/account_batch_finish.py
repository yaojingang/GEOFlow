"""Compare Web forms with the installed Skill and standalone CLI on isolated, identical databases."""

import argparse
from contextlib import nullcontext
from functools import partial
import hashlib
import json
import os
from pathlib import Path
import secrets
import sys
import tempfile
from uuid import uuid4

import requests
from bs4 import BeautifulSoup

from account_batch_a import ADMIN, verify, DisposablePostgres, isolated_postgres
from account_task_pilot import FIXTURE


def matrix(base, data, password, run, rows, reset, binary, helper, empty, db, work, sessions_only=False):
    root = f'{base}/{ADMIN}'
    a, b = data['a'], data['b']
    people = data['actors']
    source = empty / 'action.json'
    for user, actor in people.items():
        admin = user in ('pilot_super_admin', 'pilot_owner')
        manager = admin or user == 'pilot_member'
        operator = user != 'pilot_client'
        states = {}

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
            assert password not in json.dumps(result)
            request = secrets.token_hex(12)
            receipt = skill('commit', *options, '--plan', result['plan'], '--request-id', request)
            assert receipt['state'] == 'succeeded' and receipt['operation'] == action
            assert password not in json.dumps(receipt)
            return receipt['result']


        def compare(label, value):
            if via_web:
                states[label] = value
            else:
                assert states[label] == value, (user, label, states[label], value)

        def checkpoint(label):
            compare(label, [
                rows('select id, name, slug, status, fields from lead_forms order by id'),
                rows('select id, status, note, handled_by from lead_submissions order by id'),
                rows('select id, display_name, email, welcome_seen_version, auth_version from admins order by id'),
                rows("select id, name from personal_access_tokens where name like ? order by id", 'device-%'),
                rows('select id, article_id, status, strategy, candidate_hash from article_ai_optimization_runs order by id'),
                rows('select id, content, status, review_status from articles order by id'),
            ])

        for via_web in [True, False]:
            profile = ['--profile', user]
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
                return res

            if via_web:
                csrf = get('/login').select_one('input[name=_token]')['value']
                post('/login', dict(username=user, password=password))

                page = get('/account')
                csrf = page.select_one('input[name=_token]')['value']
                version = page.select_one('input[name=profile_version]')['value']
                recent = web.get(root + '/recent', params={'limit': 2}, timeout=10).json()
                assert recent['has_more']
                last = web.get(root + '/recent', params={'limit': 2, 'cursor': recent['next_cursor']}, timeout=10).json()
                assert not last['has_more']
                chats = recent['data'] + last['data']
            else:
                run(binary, 'login', '--base-url', base, '--username', user, '--password-stdin',
                    '--permission-set', 'account', *profile, '--no-interaction', isolated=True, stdin=password+'\n')
                session = skill('identity')
                assert session['admin']['id'] == actor['actor']
                version = command('account.show', {})['profile_version']
                recent = command('account.recent.list', {'limit': 2})
                assert recent['has_more']
                last = command('account.recent.list', {'limit': 2, 'cursor': recent['next_cursor']})
                assert not last['has_more']
                chats = recent['items'] + last['items']
            assert len(chats) == 3 and all(item['title'].startswith(user+' chat ') for item in chats)
            compare('account.recent.list', chats)
            compare('account.show', version)

            if sessions_only:
                if via_web:
                    get('/locale/en', 302)
                    assert get('/account').html['lang'].startswith('en')
                else:
                    command('account.locale.update', dict(locale='en'), True)
                    assert skill('identity')['locale'] == 'en'
                    profile = ['--profile', user+'-other']
                    run(binary, 'login', '--base-url', base, '--username', user, '--password-stdin',
                        '--permission-set', 'account', *profile, '--no-interaction', isolated=True, stdin=password+'\n')
                    assert skill('identity')['locale'] == 'zh_CN'
                compare('account.locale.update', 'en')
                continue

            if via_web:
                post('/welcome/dismiss', {}, 200)
            else:
                assert command('account.welcome.dismiss', {}, True)['version']
            checkpoint('account.welcome.dismiss')
            changes = dict(display_name='Fixture User', email='fixture@example.test', profile_version=version)
            if via_web:
                post('/account/profile', changes, method='PUT')
            else:
                command('account.profile.update', changes, True)
            assert rows('select display_name from admins where id=?', actor['actor'])[0]['display_name'] == 'Fixture User'
            checkpoint('account.profile.update')

            devices = '/account/browser-clients'
            if via_web:
                html = str(get(devices, 200 if operator else 403))
                names = sorted('device-'+u for u in people if 'device-'+u in html)
                post(devices+'/'+str(actor['device']), {}, 302 if operator else 403, 'DELETE')
            else:
                records = command('browser-clients.list', {}, deny=not operator)
                names = sorted(x['name'] for x in records['items']) if operator else []
                command('browser-clients.revoke', dict(token_id=actor['device']), True, not operator)
            assert len(names) == (5 if user == 'pilot_super_admin' else int(operator)), names
            compare('browser-clients.list', names)
            checkpoint('browser-clients.revoke')

            forms = '/lead-forms'
            form = dict(name='Registration', slug='registration', status='active',
                        fields=[dict(name='customer', label='Customer', type='text', required=1)])
            flat = {key: value for key, value in form.items() if key != 'fields'}
            flat.update({f'fields[0][{key}]': value for key, value in form['fields'][0].items()})
            if via_web:
                listing = get(forms, 200 if manager else 403)
                if manager:
                    assert 'Contact' in listing.text
                get(forms + '/create', 200 if manager else 403)
                get(forms + '/1/edit', 200 if manager else 403)
                post(forms + '/1/delete', {}, 302 if manager else 403)
                post(forms, flat, 302 if manager else 403)
            else:
                listing = command('lead-forms.list', {}, deny=not manager)
                if manager:
                    assert listing['items'][0]['submissions_count'] == 52
                command('lead-forms.create-schema', {}, deny=not manager)
                command('lead-forms.edit-schema', dict(form_id=1), deny=not manager)
                command('lead-forms.delete', dict(form_id=1), True, True)
                command('lead-forms.create', dict(form=form), True, not manager)
            assert len(rows('select id from lead_forms')) == 1 + int(manager)
            checkpoint('lead-forms.list.schema.delete-guard.create')
            fid = 2 if manager else 1
            if via_web:
                post(forms+f'/{fid}', dict(flat, name='Updated'), 302 if manager else 403, 'PUT')
            else:
                command('lead-forms.update', dict(form_id=fid, form=dict(form, name='Updated')), True, not manager)
            checkpoint('lead-forms.update')
            if via_web:
                post(forms+f'/{fid}/toggle-status', {}, 302 if manager else 403)
            else:
                command('lead-forms.status.update', dict(form_id=fid), True, not manager)
                current = command('lead-forms.show', dict(form_id=fid), deny=not manager)
                if manager:
                    assert current['form']['name'] == 'Updated' and current['form']['status'] == 'inactive'
            checkpoint('lead-forms.status.update')
            if manager:
                if via_web:
                    post(forms+f'/{fid}/delete', {})
                else:
                    command('lead-forms.delete', dict(form_id=fid), True)
                assert len(rows('select id from lead_forms')) == 1
                checkpoint('lead-forms.delete')

            target = dict(project_id=a, submission_id=1)
            filters = dict(project_id=a, form_id=1, search='Fixture 52', status='new')
            can_export = admin or user == 'pilot_staff'
            if via_web:
                result = get(f'/leads?project_id={a}&form_id=1&search=Fixture%2052&status=new')
                assert 'Fixture 52' in result.text and 'Fixture 51' not in result.text
                get(f'/leads/1?project_id={b}', 403)
                detail = str(get(f'/leads/1?project_id={a}'))
                response = web.get(root + f'/leads/export?project_id={a}', timeout=20, allow_redirects=False)
                assert response.status_code == (200 if can_export else 403)
                csv = response.content if can_export else None
            else:
                result = command('leads.list', filters)
                assert result['total'] == 1 and result['items'][0]['id'] == 52
                assert result['can_export_leads'] == can_export
                command('leads.show', dict(target, project_id=b), deny=True)
                detail = json.dumps(command('leads.show', target))
                source.write_text(json.dumps(dict(project_id=a)))
                output = empty / (user + '.csv')
                skill('export', '--input', source, '--output', output, deny=not can_export)
                assert output.exists() == can_export
                csv = output.read_bytes() if can_export else None
            assert ('=safe' in detail) == operator and 'Fixture 1' in detail
            compare('leads.list.show.export', hashlib.sha256(csv).hexdigest() if csv else None)
            update = dict(status='contacted', note='Called')
            if via_web:
                post(f'/leads/1?project_id={a}', update, 302 if operator else 403, 'PUT')
            else:
                command('leads.update', dict(target, **update), True, not operator)
            assert rows('select note from lead_submissions where id=1')[0]['note'] == ('Called' if operator else '=safe')
            checkpoint('leads.update')
            if via_web:
                get('/locale/en', 302)
                assert get('/account').html['lang'].startswith('en')
            else:
                command('account.locale.update', dict(locale='en'), True)
                assert skill('identity')['locale'] == 'en'
            checkpoint('account.locale.update')
            change = dict(current_password=password, password=password+'X', password_confirmation=password+'X')
            if via_web:
                post('/account/password', change, method='PUT')
                get('/account', 302)
            else:
                assert command('account.password.update', change, True)['reauthentication_required']
                skill('identity', deny=True)
                source.unlink()
            checkpoint('account.password.update')
            if via_web:
                csrf = get('/login').select_one('input[name=_token]')['value']
                post('/login', dict(username=user, password=change['password']))
                get('/account')
            else:
                profile = ['--profile', user+'-changed']
                run(binary, 'login', '--base-url', base, '--username', user, '--password-stdin',
                    '--permission-set', 'account', *profile, '--no-interaction', isolated=True, stdin=change['password']+'\n')
                assert skill('identity')['admin']['id'] == actor['actor']
            compare('account.reauthenticated', True)

            reset()
            profile = ['--profile', user+'-optimization']
            if via_web:
                web.cookies.clear()
                csrf = get('/login').select_one('input[name=_token]')['value']
                post('/login', dict(username=user, password=password))
                csrf = get('/account').select_one('input[name=_token]')['value']
                post('/welcome/dismiss', {}, 200)
            else:
                run(binary, 'login', '--base-url', base, '--username', user, '--password-stdin',
                    '--permission-set', 'account', *profile, '--no-interaction', isolated=True, stdin=password+'\n')
                command('account.welcome.dismiss', {}, True)

            execution = actor if operator else people['pilot_owner']
            article = execution['target']
            target = dict(project_id=a, article_id=article)
            path = f'/articles/{article}/ai-quality/optimization'
            start = dict(optimization_model_id=execution['model'], strategy='excellent_80')

            def logout():
                if via_web:
                    post('/logout', {})
                    get('/account', 302)
                else:
                    result = skill('logout')
                    assert result['revoked']
                    if os.environ.get('GEOFLOW_PARITY_CLIENT') != 'api':
                        assert result['local_credentials_cleared']
                    skill('identity', deny=True)
                compare('account.logout', True)

            def legacy_login():
                reset()
                legacy = ['--profile', user+'-legacy']
                run(binary, 'login', '--base-url', base, '--username', user, '--password-stdin',
                    '--scopes', 'articles:read,articles:publish', *legacy, '--no-interaction',
                    isolated=True, stdin=password+'\n', reject=not admin)
                if not admin:
                    states['legacy.denied'] = True
                return legacy

            if not operator:
                denied = dict(start, request_key=str(uuid4()))
                if via_web:
                    post(path, denied, 403)
                    get(path+'/1/candidate', 403)
                    for action in ['cancel', 'apply', 'rollback']:
                        post(path+'/1/'+action, {'candidate_hash': 'a'*64}, 403)
                else:
                    command('optimization.status', target, deny=True)
                    command('optimization.start', dict(target, **denied), True, True)
                    command('optimization.candidate', dict(target, run_id=1), deny=True)
                    for action in ['cancel', 'apply', 'rollback']:
                        payload = dict(target, run_id=1)
                        if action == 'apply':
                            payload['candidate_hash'] = 'a'*64
                        command('optimization.'+action, payload, True, True)
                checkpoint('optimization.denied')
                logout()
                if not via_web:
                    legacy_login()
                continue

            def optimize(action, values, rid=None):
                if via_web:
                    endpoint = path if rid is None else f'{path}/{rid}/{action}'
                    status = post(endpoint, values, 202 if rid is None else 200).json()['data']
                else:
                    payload = dict(target, **values)
                    if rid is not None:
                        payload['run_id'] = rid
                    receipt = command('optimization.'+action, payload, True)
                    status = command('optimization.status', target)['optimization']
                    assert receipt['status'] == status['status'] and receipt['run_id'] == status['run_id']
                label = 'optimization.' + action + '.' + str(status['run_id'])
                compare(label, {key: status[key] for key in ['run_id', 'status', 'strategy', 'candidate_hash',
                                                             'can_apply', 'can_cancel', 'can_rollback', 'should_poll']})
                checkpoint(label+'.storage')
                return status

            if via_web:
                get(path+f'/1/candidate?project_id={b}', 403)
            else:
                command('optimization.status', dict(target, project_id=b), deny=True)
            first = optimize('start', dict(start, request_key=str(uuid4())))
            assert first['can_cancel']
            assert optimize('cancel', {}, first['run_id'])['status'] == 'cancelled'
            second = optimize('start', dict(start, request_key=str(uuid4())))
            rid = second['run_id']
            assert rid != first['run_id']
            run('php', FIXTURE, 'candidate', rid)
            if via_web:
                response = web.get(root+f'{path}/{rid}/candidate', timeout=20, headers={'Accept': 'application/json'})
                assert response.status_code == 200, response.text[:160]
                candidate = response.json()['data']
            else:
                candidate = command('optimization.candidate', dict(target, run_id=rid))
            assert candidate['after_score'] == 88 and candidate['status'] == 'candidate_ready'
            compare('optimization.candidate', candidate)
            values = dict(candidate_hash=candidate['candidate_hash'])
            assert optimize('apply', values, rid)['can_rollback']
            content = 'select content from articles where id=?'
            assert '有助于改善体验' in rows(content, article)[0]['content']
            assert not optimize('rollback', {}, rid)['can_rollback']
            assert '保证100%有效' in rows(content, article)[0]['content']

            logout()

            # Exercise both v1 run-specific routes on an independent run, using a separate legacy profile.
            if not via_web:
                profile = ['--profile', user+'-isolated']
                legacy = legacy_login()
                if not admin:
                    continue
                run(binary, 'login', '--base-url', base, '--username', user, '--password-stdin',
                    '--permission-set', 'account', *profile, '--no-interaction', isolated=True, stdin=password+'\n')
                record = command('optimization.start', dict(target, **start, request_key=str(uuid4())), True)
                rid = record['run_id']
                run('php', FIXTURE, 'candidate', rid)

                def article_command(action, *options):
                    output = json.loads(run(binary, 'article', 'ai-optimization-'+action, article,
                                            '--run-id', rid, *options, *legacy, '--no-interaction', isolated=True))
                    return output.get('data', output)

                candidate = command('optimization.candidate', dict(target, run_id=rid))
                assert article_command('run-candidate') == article_command('candidate') == candidate
                states['legacy.run-candidate'] = True
                command('optimization.apply', dict(target, run_id=rid, candidate_hash=candidate['candidate_hash']), True)
                assert '有助于改善体验' in rows(content, article)[0]['content']
                key = secrets.token_hex(16)
                assert not article_command('rollback', '--idempotency-key', key)['can_rollback']
                assert not article_command('rollback', '--idempotency-key', key)['can_rollback']
                assert '保证100%有效' in rows(content, article)[0]['content']
                states['legacy.rollback.replay'] = True
        print(json.dumps(dict(user=user, permissions=len(session['permissions']), comparisons=list(states),
                              engine='postgresql' if isinstance(db, DisposablePostgres) else 'sqlite',
                              helper_digest=hashlib.sha256(helper.read_bytes()).hexdigest(),
                              cli_digest=hashlib.sha256(binary.read_bytes()).hexdigest())), flush=True)


if __name__ == '__main__':
    if not __debug__:
        raise RuntimeError('Requires Python assertions')
    parser = argparse.ArgumentParser()
    parser.add_argument('--postgres', action='store_true', help='Requires Docker, local pgvector:pg18 and psycopg 3')
    parser.add_argument('--sessions-only', action='store_true', help='Focus on profile, recent pages and session isolation')
    args = parser.parse_args()
    with tempfile.TemporaryDirectory(prefix='geoflow-workflow-browser-') as directory:
        with (isolated_postgres() if args.postgres else nullcontext()) as pg:
            verify(Path(directory).resolve(), partial(matrix, sessions_only=args.sessions_only), pg, finish=True)
