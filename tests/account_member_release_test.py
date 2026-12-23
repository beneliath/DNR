import copy
import importlib
import json
from pathlib import Path
import sys
import tempfile
from types import SimpleNamespace
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'scripts'))
import account_release as release
import account_production as production
import provision_local_account as provisioning
from deploy_release_host import reload_account_operators, active_account_worker


class MemberReleaseTest(unittest.TestCase):
    def test_restore_temp_space_upgrades_the_old_default_and_preserves_custom_mounts(self):
        default = '/tmp:rw,noexec,nosuid,size=2g'
        custom = '/tmp:rw,noexec,nosuid,size=4g'
        canonical = {'services': {'db': {'tmpfs': [default]}}}
        for previous, expected in [([], default), (['/tmp:rw,noexec,nosuid,size=512m'], default),
                                   ([custom], custom)]:
            with self.subTest(previous=previous):
                db = {'tmpfs': ['/run:rw,size=8m', *previous]}
                for _ in range(2):
                    release.refresh_worker_contracts({'services': {'db': db}}, canonical)
                self.assertEqual(db['tmpfs'], ['/run:rw,size=8m', expected])

    def test_session_defaults_upgrade_together_and_preserve_custom_limits(self):
        idle, absolute = 'DNR_SESSION_IDLE_SECONDS', 'DNR_SESSION_ABSOLUTE_SECONDS'
        defaults = {idle: '108000', absolute: '0'}
        canonical = {'services': {'web': {'environment': defaults}}}
        for previous, expected in [
            ({}, defaults),
            ({idle: '3600', absolute: '86400'}, defaults),
            ({idle: '43200', absolute: '86400'}, defaults),
            ({idle: '7200', absolute: '86400'}, {idle: '7200', absolute: '86400'}),
            ({idle: '3600', absolute: '14400'}, {idle: '3600', absolute: '14400'}),
        ]:
            environment = {**previous, 'DNR_SESSION_ROTATION_SECONDS': '600'}
            document = {'services': {'web': {'environment': environment}}}
            release.refresh_worker_contracts(document, canonical)
            self.assertEqual(environment, {**expected, 'DNR_SESSION_ROTATION_SECONDS': '600'})

    def test_existing_worker_gains_its_own_outbound_network(self):
        document = {'services': {'audience-jobs': {'networks': {'backend': {'aliases': ['jobs']}}}},
                    'networks': {'backend': {'internal': True}, 'egress': {'name': 'member_egress'}}}
        canonical = {'services': {'audience-jobs': {'networks': {'backend': {}, 'egress': {}}}}}
        original_networks = copy.deepcopy(document['networks'])
        release.refresh_worker_contracts(document, canonical)
        self.assertEqual(document['services']['audience-jobs']['networks'],
                         {'backend': {'aliases': ['jobs']}, 'egress': {}})
        self.assertEqual(document['networks'], original_networks)
        del document['networks']['egress']
        with self.assertRaisesRegex(ValueError, 'outbound network is missing'):
            release.refresh_worker_contracts(document, canonical)

    def setUp(self):
        # Unit staging checks stay independent of the Docker CLI. The Compose
        # contract test exercises the canonical service definition separately.
        template = {'image': 'canonical-app', 'entrypoint': ['php', '/opt/dnr/bin/process_audience_jobs.php', '--loop'],
                    'environment': {'DNR_ACCOUNT_KEY': 'primary', 'DNR_PUBLIC_BASE_URL': '', 'MYSQL_USER': 'dnruser',
                                    'MYSQL_PASSWORD_FILE': '/run/secrets/primary_password',
                                    'DNR_AUDIENCE_EXPORT_MIN_FREE_BYTES': '1073741824'},
                    'volumes': [{'type': 'volume', 'source': 'audience_exports', 'target': '/var/lib/dnr/audience-exports'}],
                    'networks': {'backend': {}}, 'read_only': True}
        self.canonical = {'services': {'audience-jobs': template, 'web': {
            'volumes': [{**template['volumes'][0], 'read_only': True}]}},
            'volumes': {'audience_exports': {'name': 'primary_audience_exports'}}}
        loader = patch.object(release, 'shared_runtime_template', return_value=self.canonical)
        loader.start()
        self.addCleanup(loader.stop)

    def test_worker_reload_targets_only_an_active_matching_checkout_service(self):
        root = Path('/qualified/moed')
        for invocation, allowed in [('/qualified/moed', True), ('/another/moed', False)]:
            result = SimpleNamespace(returncode=0, stdout='ActiveState=active\nType=simple\nExecStart={ argv[]=/usr/bin/python3 '
                + invocation + '/scripts/account_production.py ' + invocation + '/var/deployment/account-production/config.json --apply --watch ; }\n')
            with patch('deploy_release_host.subprocess.run', return_value=result):
                if allowed:
                    self.assertEqual(active_account_worker(root), ['systemctl','--user','restart','moed-account-worker.service'])
                else:
                    with self.assertRaisesRegex(ValueError, 'does not match'): active_account_worker(root)
        with patch('deploy_release_host.subprocess.run', return_value=SimpleNamespace(returncode=0, stdout='ActiveState=inactive\n')):
            self.assertIsNone(active_account_worker(root))

    def test_release_reloads_previous_checkout_control_adapter_after_fast_forward(self):
        names = ['provision_local_account', 'integration_environment', 'account_lifecycle_local',
            'account_ingress_security', 'account_map_configuration', 'account_production']
        with tempfile.TemporaryDirectory() as folder, patch.dict(sys.modules), patch.object(sys, 'path', list(sys.path)):
            root = Path(folder); scripts = root / 'scripts'; scripts.mkdir()
            for name in names:
                sys.modules.pop(name, None)
                source = 'from provision_local_account import control\n' if name in ['account_lifecycle_local', 'account_production'] else 'SOURCE = "previous"\n'
                (scripts / (name + '.py')).write_text(source)
            adapter = scripts / 'provision_local_account.py'
            adapter.write_text('def control(container, action, key="", value=""):\n    return "previous"\n')
            sys.path.insert(0, str(scripts))
            previous = importlib.import_module('account_production')
            lifecycle = importlib.import_module('account_lifecycle_local')
            with self.assertRaises(TypeError): previous.control('web', 'probe', 'member', 'url', 'commit')
            adapter.write_text('def control(container, action, key="", value="", expected_commit=""):\n    return "qualified:" + expected_commit\n')
            reload_account_operators(root)
            self.assertEqual(previous.control('web', 'probe', 'member', 'url', 'commit'), 'qualified:commit')
            self.assertEqual(lifecycle.control('web', 'probe', 'member', 'url', 'commit'), 'qualified:commit')

    def fixture(self, root):
        directory = root / 'var/accounts/member-account'
        frozen = directory / 'runtime-config'
        frozen.mkdir(parents=True)
        for name in ['migrate.sh', 'configure_database_privileges.sh']:
            path = frozen / name
            path.write_text('old ' + name)
            path.chmod(0o444)
            (root / 'scripts').mkdir(exist_ok=True)
            (root / 'scripts' / name).write_text('new ' + name)
        (frozen / 'migrations').mkdir()
        (frozen / 'migrations/old.sql').write_text('original schema')
        (root / 'migrations').mkdir()
        (root / 'migrations/old.sql').write_text('original schema')
        (root / 'migrations/new.sql').write_text('qualified new schema')
        (frozen / 'ingress-security.conf').write_text('previous gateway policy')
        (frozen / 'ingress-security.conf').chmod(0o444)
        (frozen / 'application.yaml').write_text('brand:\n  display_name: Member Account\n')
        (frozen / 'application.yaml').chmod(0o444)
        document = {'name': 'member-project', 'services': {'web': {'image': 'old-app', 'environment': {'DNR_ACCOUNT_KEY': 'member-account',
            'DNR_PUBLIC_BASE_URL': 'https://example.test/a/member-account', 'SETTING': 'private value',
            'MYSQL_PASSWORD_FILE': '/run/secrets/member_password', 'DNR_PLATFORM_API_KEY_FILE': '/run/secrets/member_api'},
            'volumes': [{'type': 'bind', 'source': str(frozen / 'application.yaml'),
                         'target': '/run/dnr/config/application.yaml', 'read_only': True}]},
            'db': {'image': 'old-db'}, 'ingress': {'image': 'old-ingress', 'volumes': [
                {'type': 'bind', 'source': str(frozen / 'ingress-security.conf'),
                 'target': '/etc/apache2/conf-enabled/zy-dnr-account-security.conf', 'read_only': True}]},
            'migrator': {'image': 'old-db', 'volumes': [
                {'type': 'bind', 'source': str(frozen / 'migrations'), 'target': '/opt/dnr/migrations', 'read_only': True},
                {'type': 'bind', 'source': str(frozen / 'migrate.sh'), 'target': '/opt/dnr/bin/migrate', 'read_only': True},
                {'type': 'bind', 'source': str(frozen / 'configure_database_privileges.sh'), 'target': '/opt/dnr/bin/configure_database_privileges', 'read_only': True}]},
            'file-migrator': {'image': 'old-app'}, 'scanner': {'image': 'unchanged-third-party'}},
            'networks': {'edge': {'external': True, 'name': 'protected-edge'}},
            'secrets': {'private-key': {'file': str(directory / 'private-key')}},
            'x-moed-active-services': ['web', 'ingress'], 'x-moed-live-binds': [],
            'x-moed-frozen-configuration': {str(p.relative_to(directory)): production.configuration_digest(p)
                for p in [frozen / 'migrations', frozen / 'migrate.sh', frozen / 'configure_database_privileges.sh', frozen / 'ingress-security.conf', frozen / 'application.yaml']}}
        metadata = {'commit': '1' * 40, 'mode': 'production', 'project': 'member-project', 'networks': {'backend': '10.252.4.0/24'}}
        qualified = {'commit': 'a' * 40, 'version': '2.5.11', 'images': {'app': 'qualified-app', 'database': 'qualified-db', 'ingress': 'qualified-ingress'}}
        member = dict(key='member-account', project='member-project', directory=directory, document=document,
            metadata=metadata, active=['web', 'ingress'], command=['compose'], protected_identity='unchanged',
            backup={'restore_verified': True})
        return member, qualified

    def test_staging_preserves_settings_and_topology_and_original_recovery_snapshot(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder); member, qualified = self.fixture(root)
            original = copy.deepcopy(member['document'])
            staged = release.stage_runtime(root, member['directory'], original, qualified, 'release-time')
            self.assertEqual(original, member['document'])
            self.assertEqual(staged['networks'], original['networks'])
            self.assertEqual(staged['secrets'], original['secrets'])
            self.assertEqual(staged['x-moed-active-services'], original['x-moed-active-services'] + ['audience-jobs'])
            worker = staged['services']['audience-jobs']
            self.assertEqual(worker['image'], 'qualified-app')
            self.assertEqual(worker['environment']['DNR_ACCOUNT_KEY'], 'member-account')
            self.assertEqual(worker['networks'], {'backend': {}})
            self.assertTrue(worker['read_only'])
            self.assertEqual(worker['environment']['MYSQL_PASSWORD_FILE'], '/run/secrets/member_password')
            self.assertEqual(worker['environment']['DNR_PLATFORM_API_KEY_FILE'], '/run/secrets/member_api')
            configuration = next(v for v in worker['volumes'] if v['target'] == '/run/dnr/config/application.yaml')
            self.assertIn(configuration, staged['services']['web']['volumes'])
            self.assertIn('Member Account', Path(configuration['source']).read_text())
            self.assertEqual(staged['volumes']['audience_exports']['name'], 'member-project_audience_exports')
            self.assertFalse(next(v for v in worker['volumes'] if v['type'] == 'volume').get('read_only', False))
            self.assertTrue(next(v for v in staged['services']['web']['volumes'] if v['type'] == 'volume')['read_only'])
            self.assertEqual(staged['services']['web']['environment']['SETTING'], 'private value')
            self.assertEqual(staged['services']['web']['image'], 'qualified-app')
            self.assertEqual(staged['services']['db']['image'], 'qualified-db')
            self.assertEqual(staged['services']['scanner']['image'], 'unchanged-third-party')
            production.verify_frozen_configuration(member['directory'], staged)
            self.assertEqual((member['directory'] / 'runtime-config/migrate.sh').read_text(), 'old migrate.sh')
            migration = Path(staged['services']['migrator']['volumes'][0]['source'])
            self.assertTrue((migration / 'new.sql').is_file())
            grants = Path(staged['services']['migrator']['volumes'][2]['source'])
            self.assertEqual(grants.read_text(), 'new configure_database_privileges.sh')
            policy = Path(staged['services']['ingress']['volumes'][0]['source'])
            self.assertEqual(policy.read_text(), production.ingress_security_configuration(
                'member-account', 'https://example.test/a/member-account'))
            self.assertEqual(policy.stat().st_mode & 0o777, 0o444)
            self.assertEqual((member['directory'] / 'runtime-config/ingress-security.conf').read_text(), 'previous gateway policy')
            self.assertEqual(release.stage_runtime(root, member['directory'], original, qualified, 'release-time'), staged)
            grants.write_text('tampered staging')
            with self.assertRaisesRegex(ValueError, 'differs from the qualified'):
                release.stage_runtime(root, member['directory'], original, qualified, 'release-time')

    def test_staging_rejects_a_changed_gateway_policy_on_retry(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder); member, qualified = self.fixture(root)
            staged = release.stage_runtime(root, member['directory'], member['document'], qualified, 'release-time')
            policy = Path(staged['services']['ingress']['volumes'][0]['source'])
            policy.chmod(0o644); policy.write_text('unreviewed gateway policy')
            with self.assertRaisesRegex(ValueError, 'differs from the qualified'):
                release.stage_runtime(root, member['directory'], member['document'], qualified, 'release-time')

    def test_existing_workers_upgrade_disk_storage_startup_and_frozen_policies(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder); member, qualified = self.fixture(root)
            document = member['document']; frozen = member['directory'] / 'runtime-config'
            document['services']['audience-jobs'] = copy.deepcopy(self.canonical['services']['audience-jobs'])
            document['services']['audience-jobs'].update(image='old-app', volumes=[])
            document['x-moed-active-services'].append('audience-jobs')
            document['services']['audience-jobs']['environment']['DNR_AUDIENCE_EXPORT_MIN_FREE_BYTES'] = '5368709120'
            for name, volume, target in [('backup', 'backup_jobs', '/var/lib/dnr/backups'),
                                         ('maintenance', 'backup_restore_work', '/var/lib/dnr/backup-work'),
                                         ('downloads', 'audience_exports', '/var/lib/dnr/audience-exports')]:
                service = {'image': 'old-app', 'environment': {'DNR_DATABASE_BACKUP_MAX_BYTES': '2147483648'},
                           'tmpfs': ['/tmp:rw,size=4608m', '/run:rw,size=1m'], 'volumes': []}
                template = {'environment': {'DNR_DATABASE_BACKUP_MAX_BYTES': '0',
                             'DNR_DATABASE_BACKUP_FREE_RESERVE_BYTES': '1073741824'},
                            'tmpfs': ['/tmp:rw,noexec,nosuid,size=64m'], 'volumes': [
                                {'type': 'volume', 'source': volume, 'target': target, 'read_only': name == 'downloads'}]}
                if name == 'backup':
                    template.update(entrypoint=['/usr/local/bin/dnr-backup-entrypoint'],
                                    healthcheck={'test': ['CMD', 'php', '/opt/dnr/bin/check_database_backup_health.php']})
                    service['healthcheck'] = {'test': ['CMD', 'old-api-only-check']}
                if name == 'maintenance':
                    template['environment']['DNR_DATABASE_BACKUP_TEMP_PATH'] = '/var/lib/dnr/backup-work'
                    service['environment']['DNR_DATABASE_BACKUP_MAX_BYTES'] = '9876543210'
                else:
                    old = frozen / (name + '.conf'); old.write_text('old endpoint policy'); old.chmod(0o444)
                    current = root / (name + '.conf'); current.write_text('qualified background endpoint policy')
                    bind = {'type': 'bind', 'source': str(old), 'target': '/etc/apache2/sites-enabled/000-default.conf', 'read_only': True}
                    service['volumes'].append(bind)
                    template['volumes'].append({**bind, 'source': str(current)})
                    document['x-moed-frozen-configuration'][str(old.relative_to(member['directory']))] = production.configuration_digest(old)
                document['services'][name] = service
                self.canonical['services'][name] = template
            original = copy.deepcopy(document)
            staged = release.stage_runtime(root, member['directory'], document, qualified, 'release-time')
            self.assertEqual(document, original)
            production.verify_frozen_configuration(member['directory'], staged)
            backup = staged['services']['backup']
            self.assertEqual(backup['entrypoint'], self.canonical['services']['backup']['entrypoint'])
            self.assertEqual(backup['healthcheck'], self.canonical['services']['backup']['healthcheck'])
            self.assertIn('/run:rw,size=1m', backup['tmpfs'])
            self.assertIn('/tmp:rw,noexec,nosuid,size=64m', backup['tmpfs'])
            self.assertEqual(backup['environment']['DNR_DATABASE_BACKUP_MAX_BYTES'], '0')
            self.assertEqual(staged['services']['maintenance']['environment']['DNR_DATABASE_BACKUP_MAX_BYTES'], '9876543210')
            self.assertEqual(staged['services']['maintenance']['environment']['DNR_DATABASE_BACKUP_TEMP_PATH'], '/var/lib/dnr/backup-work')
            self.assertEqual(staged['services']['audience-jobs']['environment']['DNR_AUDIENCE_EXPORT_MIN_FREE_BYTES'], '5368709120')
            for name in ('audience_exports', 'backup_jobs', 'backup_restore_work'):
                self.assertEqual(staged['volumes'][name]['name'], 'member-project_' + name)
            for name in ('backup', 'downloads'):
                policy = next(v for v in staged['services'][name]['volumes'] if v['type'] == 'bind')
                self.assertEqual(Path(policy['source']).read_text(), 'qualified background endpoint policy')
                self.assertEqual((frozen / (name + '.conf')).read_text(), 'old endpoint policy')
            self.assertEqual(staged['networks'], original['networks'])
            self.assertEqual(staged['secrets'], original['secrets'])
            self.assertEqual(release.stage_runtime(root, member['directory'], staged, qualified, 'release-time'), staged)

    def test_worker_storage_refuses_unexpected_bind_instead_of_exposing_exports(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder); member, qualified = self.fixture(root)
            member['document']['services']['web']['volumes'].append({
                'type': 'bind', 'source': '/public', 'target': '/var/lib/dnr/audience-exports'})
            with self.assertRaisesRegex(ValueError, 'Unexpected Account worker storage'):
                release.stage_runtime(root, member['directory'], member['document'], qualified, 'release-time')

    def test_upgrade_requires_verified_backup_before_any_changes(self):
        member = {'backup': {'restore_verified': False}}
        with patch.object(release, 'stage_runtime') as staged, patch.object(release, 'compose') as compose:
            with self.assertRaisesRegex(ValueError, 'restore-verified'):
                release.apply_members(Path('/unused'), [member], {}, '')
            staged.assert_not_called(); compose.assert_not_called()

    def test_upgrade_applies_qualified_runtime_and_ordered_migrations_with_writers_paused(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder); member, qualified = self.fixture(root)
            with patch.object(production, 'qualify_runtime') as qualify, patch.object(release, 'compose') as compose, \
                 patch.object(release, 'protected_identity', return_value='unchanged'):
                release.apply_members(root, [member], qualified, 'release-time')
            qualify.assert_called_once()
            commands = [call.args[1:] for call in compose.call_args_list]
            self.assertEqual(commands, [('up', '-d', '--no-build', '--no-deps', '--wait', 'db'),
                ('run', '--rm', '--no-deps', 'migrator'), ('run', '--rm', '--no-deps', 'file-migrator')])
            metadata = json.loads((member['directory'] / 'deployment.json').read_text())
            self.assertEqual(metadata['commit'], qualified['commit'])
            self.assertEqual(metadata['runtime_sha256'], production.sha(member['directory'] / 'runtime.compose.json'))
            self.assertEqual(metadata['networks'], {'backend': '10.252.4.0/24'})
            self.assertIn('audience-jobs', member['active'])

    def test_public_version_mismatch_cannot_complete_member_release(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder); member, qualified = self.fixture(root)
            member['document']['services']['web']['image'] = 'qualified-app'
            member['document']['services']['db']['image'] = 'qualified-db'
            member['document']['services']['ingress']['image'] = 'qualified-ingress'
            def inspect(identifier):
                if identifier.startswith('qualified-'): return {'Id': identifier + '-id'}
                return {'Image': identifier + '-id', 'State': {'Health': {'Status': 'healthy'}}}
            def compose(item, *args, **options):
                if args[:2] == ('ps', '-aq'): return item['document']['services'][args[2]]['image']
                return ''
            # Container names are distinct from their corresponding image refs.
            def state(identifier):
                if identifier.startswith('qualified-'): return {'Id': identifier + '-id',
                    'Image': identifier + '-id', 'State': {'Health': {'Status': 'healthy'}}}
                return inspect(identifier)
            import account_lifecycle_local
            for version in ['2.5.10', '2.5.11']:
                def public_response(command, **_):
                    if command[-1].endswith('/login.php'):
                        return '<input name="username"><input name="password">'
                    return json.dumps({'status': 'ready', 'version': version})
                with self.subTest(version=version), patch.object(release, 'compose', side_effect=compose), \
                     patch.object(account_lifecycle_local, 'inspect', side_effect=state), \
                     patch.object(provisioning, 'run', return_value=SimpleNamespace(stdout='{"ok":true}')) as control, \
                     patch.object(release.subprocess, 'check_output', side_effect=public_response):
                    if version == '2.5.10':
                        with self.assertRaisesRegex(ValueError, 'readiness/version'):
                            release.start_and_verify_members([member], {'primary_web': 'primary'}, qualified)
                    else:
                        result = release.start_and_verify_members([member], {'primary_web': 'primary'}, qualified)
                        self.assertEqual(result[0]['commit'], qualified['commit'])
                        self.assertIsInstance(result[0]['public_ready_at'], float)
                    self.assertEqual(control.call_args.args[0], ['docker', 'exec', '-i', 'primary',
                        'php', '/dev/stdin', 'probe', member['key'],
                        member['document']['services']['web']['environment']['DNR_PUBLIC_BASE_URL'], qualified['commit']])
                    self.assertEqual(control.call_args.kwargs['input'],
                        (provisioning.ROOT / 'scripts/account_control.php').read_text())

    def test_control_keeps_legacy_arguments_without_a_release_commit(self):
        with patch.object(provisioning, 'run', return_value=SimpleNamespace(stdout='{"ok":true}')) as run:
            self.assertEqual(provisioning.control('primary', 'directory'), {'ok': True})
            self.assertEqual(run.call_args.args[0], ['docker', 'exec', '-i', 'primary',
                'php', '/dev/stdin', 'directory', '', ''])
            provisioning.control('primary', 'ready', 'member-account', 'https://example.test/a/member-account')
            self.assertEqual(run.call_args.args[0], ['docker', 'exec', '-i', 'primary',
                'php', '/dev/stdin', 'ready', 'member-account', 'https://example.test/a/member-account'])

    def test_authentication_or_settings_change_stops_upgrade(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder); member, qualified = self.fixture(root)
            with patch.object(production, 'qualify_runtime'), patch.object(release, 'compose'), \
                 patch.object(release, 'protected_identity', return_value='changed'):
                with self.assertRaisesRegex(ValueError, 'authentication identities changed'):
                    release.apply_members(root, [member], qualified, 'release-time')

    def test_wrong_running_image_stops_before_public_probe(self):
        member = {'active': ['web'], 'document': {'services': {'db': {'image': 'qualified-db'}, 'web': {'image': 'qualified-app'}}}}
        import account_lifecycle_local
        def inspect(identifier):
            return {'Id': 'expected-image'} if identifier.startswith('qualified-') else {'Image': 'old-image', 'State': {'Health': {'Status': 'healthy'}}}
        with patch.object(release, 'compose', return_value='container'), \
             patch.object(account_lifecycle_local, 'inspect', side_effect=inspect), patch.object(production, 'control') as probe:
            with self.assertRaisesRegex(ValueError, 'image verification'):
                release.start_and_verify_members([member], {}, {})
            probe.assert_not_called()


if __name__ == '__main__': unittest.main()
