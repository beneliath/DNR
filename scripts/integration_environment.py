"""Own a fresh, labelled Compose project; never infer a test target from cwd/.env."""
import base64
import http.client
import ipaddress
import json
import os
from pathlib import Path
import secrets
import subprocess
import sys
import tempfile

from local_docker_storage import image_lock, remove_run_images

ROOT = Path(__file__).resolve().parent.parent
LABEL = 'org.dnr.disposable-test'


def run_audience_suite(compose, env, suite, extra_env=()):
    background = suite == 'audience_http_integration_test.php'
    extra_env = list(extra_env)
    for key in ('DNR_CAMPAIGN_SCALE_COUNT', 'DNR_CAMPAIGN_SCALE_FIELD_BYTES', 'DNR_AUDIENCE_LARGE_EXPORT'):
        if os.environ.get(key):
            extra_env += ['-e', key + '=' + os.environ[key]]
    try:
        if background:
            subprocess.run(compose + ['up', '-d', '--no-build', '--wait', 'audience-jobs'], cwd=ROOT, env=env, check=True)
        php_options = ['-d', 'disable_functions=exec,passthru,shell_exec,system,popen'] if suite == 'audience_job_worker_integration_test.php' else []
        subprocess.run(compose + ['exec', '-T', '-u', 'www-data', '-e', 'DNR_INTEGRATION_TEST=1',
            '-e', 'DNR_INTEGRATION_TARGET=disposable', '-e', 'DNR_TEST_SOURCE_DIR=/var/www/html',
            *extra_env, 'web', 'php', *php_options, '/opt/dnr/tests/' + suite], cwd=ROOT, env=env, check=True)
    finally:
        if background:
            subprocess.run(compose + ['stop', 'audience-jobs'], cwd=ROOT, env=env, check=True)


def verify_inbox_gateway(compose, env, values):
    subprocess.run(compose + ['run', '--rm', '--no-deps', '--entrypoint', 'php',
        '-e', 'DNR_INTEGRATION_TEST=1', '-e', 'DNR_INTEGRATION_TARGET=disposable',
        '-e', 'MYSQL_USER=dnrmailingest', '-e', 'MYSQL_PASSWORD_FILE=/run/secrets/test_ingest_password',
        '-v', values['DNR_MYSQL_MAIL_INGEST_PASSWORD_FILE']+':/run/secrets/test_ingest_password:ro',
        # Only the disposable harness starts the real label worker against its IMAP fixture.
        'web', '-d', 'disable_functions=exec,passthru,shell_exec,system,popen',
        '/opt/dnr/tests/audience_inbox_gateway_test.php'], cwd=ROOT, env=env, check=True)


def verify_inbox_forward_smtp(compose, env, values):
    # The synthetic receiver and the dispatch-role process share only loopback.
    subprocess.run(compose + ['exec','-T','web','php','-r',
        """require '/var/www/html/bootstrap.php'; applicationDatabaseConnection()->query("UPDATE marketing_delivery_policy SET hourly_budget=1000,daily_budget=1000,blocked_until=NULL WHERE audience_id=1");"""],
        cwd=ROOT, env=env, check=True)
    subprocess.run(compose + ['run','--rm','--no-deps','--entrypoint','sh',
        # Only this in-container 127.0.0.1 relay exercises production routing.
        '-e','DNR_OUTBOUND_EMAIL_POLICY_REQUIRED=0',
        '-e','DNR_INTEGRATION_TARGET=disposable','-e','MYSQL_USER=dnrmaildispatch',
        '-e','MYSQL_PASSWORD_FILE=/run/secrets/test_dispatch_password',
        '-v',values['DNR_MYSQL_MAIL_DISPATCH_PASSWORD_FILE']+':/run/secrets/test_dispatch_password:ro',
        'web','-ec','''mkfifo /tmp/forward-receipts
php /opt/dnr/tests/fixtures/inbox_forward_smtp_capture.php accept disconnect accept > /tmp/forward-receipts &
relay=$!
trap 'kill "$relay" 2>/dev/null || true' EXIT
php /opt/dnr/tests/audience_inbox_forward_worker.php < /tmp/forward-receipts
wait "$relay"'''],cwd=ROOT,env=env,check=True)


def allocate_test_networks(existing, *, include_backup=False):
    """Pin every test bridge; Docker's automatic pools can overlap the real LAN."""
    used = [ipaddress.ip_network(config['Subnet'])
            for network in existing for config in (network.get('IPAM', {}).get('Config') or [])
            if config.get('Subnet')]
    names = ('backend', 'ingress', 'egress', 'default', 'scanning')
    if include_backup:
        names += ('backup_backend',)
    selected = {}
    start = secrets.randbelow(256)
    for offset in range(256):
        candidate = ipaddress.ip_network(f'10.252.{(start + offset) % 256}.0/24')
        if any(candidate.overlaps(network) for network in used):
            continue
        selected[names[len(selected)]] = candidate
        used.append(candidate)
        if len(selected) == len(names):
            return selected
    raise ValueError(f'Unable to allocate {len(names)} non-overlapping test networks in 10.252.0.0/16')


def test_bridge_config(name, subnet):
    config = {'subnet': str(subnet)}
    if name == 'backend':
        # The test ingress owns .254 even when stopped. Dynamic containers
        # use the lower half of this disposable /24 in every startup order.
        config['ip_range'] = str(next(subnet.subnets()))
    return config


def verify(project, token):
    if not project.startswith('dnr-test-') or len(token) != 32:
        raise ValueError('A marked disposable test project is required')
    ids = subprocess.check_output(['docker', 'ps', '-aq', '--filter',
                                  'label=com.docker.compose.project=' + project], text=True).split()
    if not ids:
        raise ValueError('Disposable test containers are missing')
    containers = json.loads(subprocess.check_output(['docker', 'inspect', *ids]))
    for container in containers:
        labels = container['Config']['Labels']
        if labels.get(LABEL) != token:
            raise ValueError('Refusing an unmarked container')
        for mount in container['Mounts']:
            if mount['Type'] != 'volume':
                continue
            volume = json.loads(subprocess.check_output(['docker', 'volume', 'inspect', mount['Name']]))[0]
            if volume.get('Labels', {}).get(LABEL) != token:
                raise ValueError('Refusing unmarked test volume ' + mount['Name'] + ' on ' + container['Name'])


def main():
    suite_group = sys.argv[1:] if sys.argv[1:] in (['database'], ['storage']) else []
    if sys.argv[1:] == ['verify']:
        verify(os.environ.get('DNR_INTEGRATION_PROJECT', ''), os.environ.get('DNR_ISOLATION_TOKEN', ''))
        return
    if not suite_group and sys.argv[1:] not in ([], ['deployment-backup'], ['backups'], ['backups-http'], ['downloads'], ['coach'], ['uploads'], ['calendar'], ['maintenance'], ['recovery'], ['scanning'], ['reimbursements'], ['authenticated'], ['uiux'], ['functional'], ['actions'], ['data-management'], ['test-account-closeout'], ['event-tasks'], ['audience'], ['audience-ses'], ['release-audience'], ['audience-minor-fixes'], ['audience-signup'], ['audience-presend'], ['audience-capacity'], ['user-timezone'], ['audience-planner'], ['audience-template-transfer'], ['audience-performance'], ['audience-security'], ['audience-data'], ['defensive-data'], ['queue-workers'], ['task-notification-recovery'], ['release-browser']):
        raise ValueError('Usage: integration_environment.py [database|storage|deployment-backup|backups|backups-http|downloads|coach|uploads|calendar|maintenance|recovery|scanning|reimbursements|authenticated|uiux|functional|actions|test-account-closeout|event-tasks|audience|audience-ses|release-audience|audience-minor-fixes|audience-signup|audience-presend|audience-capacity|user-timezone|audience-planner|audience-template-transfer|audience-performance|audience-security|audience-data|defensive-data|queue-workers|task-notification-recovery|release-browser|verify]')
    browser_only = sys.argv[1:] == ['release-browser']
    uiux_only = sys.argv[1:] in (['uiux'], ['functional'], ['actions'])
    authenticated_only = sys.argv[1:] == ['authenticated']
    reimbursements_only = sys.argv[1:] == ['reimbursements']
    scanning_only = sys.argv[1:] == ['scanning']
    recovery_only = sys.argv[1:] == ['recovery']
    maintenance_only = sys.argv[1:] == ['maintenance']
    calendar_only = sys.argv[1:] == ['calendar']
    downloads_only = sys.argv[1:] == ['downloads']
    coach_only = sys.argv[1:] == ['coach']
    uploads_only = sys.argv[1:] == ['uploads']
    token = secrets.token_hex(16)
    project = 'dnr-test-' + token[:12]
    # Do not inherit real application secrets, addresses, project selection or mail settings.
    env = {k: v for k, v in os.environ.items()
           if not k.startswith(('DNR_', 'MYSQL_', 'COMPOSE_')) and k not in ('PORT', 'DEFAULT_SPEAKER')}
    with tempfile.TemporaryDirectory(prefix='dnr-test-') as temporary, image_lock():
        folder = Path(temporary)
        # HTTP is the disposable transport; recipient-facing links still need a public HTTPS identity.
        values = {'PORT': '0', 'DNR_PUBLIC_BASE_URL': 'https://message-monkey.example.test',
                  'DNR_PRIMARY_PUBLIC_URL': 'https://message-monkey.example.test', 'DNR_REQUIRE_HTTPS': '0',
                  'DNR_INBOUND_ADDRESS': 'inbox@receiving.example.test'}
        for name in ('ROOT', 'APP', 'BACKUP', 'MAINTENANCE', 'FILE_MONITOR', 'FILE_MIGRATOR', 'GEOCODER', 'MAIL_INGEST', 'MAIL_DISPATCH'):
            path = folder / ('mysql_' + name.lower())
            path.write_text(secrets.token_hex(32)); path.chmod(0o444)
            values['DNR_MYSQL_' + name + '_PASSWORD_FILE'] = str(path)
        for name in ('DNR_2FA_KEY_FILE', 'DNR_INBOUND_ROUTING_KEY_FILE', 'DNR_BACKUP_PASSWORD_FILE', 'DNR_IMAP_PASSWORD_FILE'):
            path = folder / name.lower()
            path.write_text(base64.b64encode(secrets.token_bytes(32)).decode()); path.chmod(0o444)
            values[name] = str(path)
        networks = subprocess.check_output(['docker', 'network', 'ls', '-q'], text=True).split()
        existing = json.loads(subprocess.check_output(['docker', 'network', 'inspect', *networks])) if networks else []
        test_networks = allocate_test_networks(existing, include_backup=not sys.argv[1:] or suite_group == ['storage'])
        # Nested restore projects have their own subnet, pool and reserved ingress.
        # Keep their bridge out of the parent project's Compose overlay.
        if 'backup_backend' in test_networks:
            if os.environ.get('DNR_TEST_BACKUP_HOST_WORK') == '1':
                # Docker Desktop's disk may be much smaller than the host.
                # Only www-data's synthetic restore files go in this private run directory.
                work = folder / 'backup-work'
                work.mkdir()
                work.chmod(0o777)  # Parent is 0700. The container uses a different UID.
                env['DNR_INTEGRATION_BACKUP_WORK'] = str(work)
            backup = test_networks.pop('backup_backend')
            env.update(DNR_BACKUP_TEST_SUBNET=str(backup),
                       DNR_BACKUP_TEST_IP_RANGE=test_bridge_config('backend', backup)['ip_range'],
                       DNR_BACKUP_TEST_PROXY_IP=str(backup.network_address + 254))
        values.update(DNR_BACKEND_IP_RANGE=test_bridge_config('backend', test_networks['backend'])['ip_range'],
                      DNR_BACKEND_SUBNET=str(test_networks['backend']),
                      DNR_INGRESS_PROXY_IP=str(test_networks['backend'].network_address + 254))
        owned_images = []
        build_services = []
        image_services = [('APP', 'web'), ('INGRESS', 'ingress'), ('DATABASE', 'db')]
        if scanning_only:
            image_services.append(('SCANNER', 'document-scanner'))
        for kind, service in image_services:
            image = os.environ.get('DNR_TEST_' + kind + '_IMAGE')
            if not image:
                image = project + '-' + kind.lower() + ':latest'
                owned_images.append(image)
                build_services.append(service)
            values['DNR_' + kind + '_IMAGE'] = image
        if scanning_only:
            values['DNR_DOCUMENT_SCANNING'] = '1'
        # Exercise the private mailbox routing contract with a disposable identity only.
        profile = folder / 'application.yaml'
        template = (ROOT / 'deployments/moed/application.yaml').read_text()
        profile.write_text(template.replace('inbound_email:\n', 'inbound_email:\n'
            '  proton_correspondence_account: shalom-in-messiah\n'
            '  proton_correspondence_recipient: team@correspondence.example.test\n', 1))
        profile.chmod(0o444)
        values['DNR_CONFIG_FILE_HOST'] = str(profile)
        envfile = folder / 'test.env'
        envfile.write_text(''.join(k + '=' + v + '\n' for k, v in values.items()))
        services = ('web', 'downloads', 'document-scans', 'document-scanner', 'audience-jobs', 'data-maintenance', 'file-monitor', 'file-migrator', 'backup', 'ingress', 'geocoder', 'maintenance', 'key-rotation', 'db', 'migrator', 'mail-ingest', 'ai-coach-worker')
        override = {'services': {s: {'labels': {LABEL: token}} for s in services},
                    'volumes': {v: {'labels': {LABEL: token}} for v in ('app_sessions', 'passkeys', 'uploaded_files', 'audience_exports', 'backup_jobs', 'backup_restore_work', 'db_data', 'db_keyring', 'db_socket', 'scanner_signatures')},
                    'networks': {name: {'labels': {LABEL: token}, 'ipam': {'config': [test_bridge_config(name, subnet)]}}
                                 for name, subnet in test_networks.items()}}
        if os.environ.get('DNR_TEST_DATABASE_TMPFS') == '1':
            # Opt-in memory-backed storage for disposable tests on small Docker disks.
            override['services']['db']['volumes'] = [
                {'type': 'tmpfs', 'target': '/var/lib/mysql', 'tmpfs': {'size': 2 * 1024**3}},
                {'type': 'tmpfs', 'target': '/var/lib/mysql-keyring', 'tmpfs': {'size': 1024**2}},
            ]
        # MySQL images declare volumes even when used only as a migration CLI.
        override['services']['migrator']['tmpfs'] = ['/var/lib/mysql', '/var/lib/mysql-keyring']
        override['services']['web']['environment'] = {'DNR_AI_COACH_ENABLED': '1', 'DNR_AI_COACH_URL': 'http://127.0.0.1:9', 'DNR_AI_COACH_ASYNC': '1'}
        if sys.argv[1:] == ['audience-presend']:
            # Exercise the HTTP enqueue path; the only SMTP receiver is the worker's loopback fixture.
            override['services']['web']['environment']['DNR_MAIL_TRANSPORT'] = 'smtp'
        override['services']['ai-coach-worker']['environment'] = {'DNR_AI_COACH_URL': 'http://127.0.0.1:9'}
        # Keep maintenance notice files and any test output away from the live bind mount.
        notice = folder / 'notice'; notice.mkdir()
        for service in ('web', 'ingress'):
            override['services'][service]['volumes'] = [str(notice) + ':/run/dnr/deployment:ro']
        if sys.argv[1:] in (['audience'], ['audience-ses'], ['audience-minor-fixes'], ['audience-signup'], ['audience-presend'], ['audience-capacity'], ['user-timezone'], ['audience-planner'], ['audience-template-transfer'], ['audience-performance'], ['audience-security'], ['audience-data'], ['defensive-data']):
            override['services']['web']['volumes'].append(str(ROOT/'tests')+':/opt/dnr/tests:ro')
        if sys.argv[1:] in ([], ['database'], ['storage'], ['release-audience'], ['task-notification-recovery']):
            override['services']['web']['volumes'] += [str(ROOT/'tests')+':/opt/dnr/tests:ro', values['DNR_MYSQL_MAIL_DISPATCH_PASSWORD_FILE']+':/run/secrets/test_dispatch_password:ro']
        if browser_only:
            override['services']['web']['environment'].update(DNR_MAIL_TRANSPORT='log', DNR_AI_COACH_ENABLED='0')
        overlay = folder / 'test.json'; overlay.write_text(json.dumps(override))
        env.update(values, DNR_INTEGRATION_PROJECT=project, DNR_ISOLATION_TOKEN=token,
                   DNR_INTEGRATION_ENV_FILE=str(envfile), DNR_INTEGRATION_OVERLAY=str(overlay))
        compose = ['docker', 'compose', '--env-file', str(envfile), '-p', project,
                   '-f', str(ROOT/'docker-compose.yaml'), '-f', str(ROOT/'docker-compose.dev.yaml'),
                   '-f', str(ROOT/'docker-compose.mail.yaml')]
        if browser_only:
            compose += ['-f', str(ROOT/'docker-compose.ci-image.yaml')]
        compose += ['-f', str(overlay)]
        try:
            if build_services:
                subprocess.run(compose + ['build', *build_services], cwd=ROOT, env=env, check=True)
            subprocess.run(compose + ['up', '-d', '--no-build', '--wait', 'web', 'backup', 'ingress'], cwd=ROOT, env=env, check=True)
            verify(project, token)
            print('Verified isolated integration project: ' + project, flush=True)
            if sys.argv[1:] == ['deployment-backup']:
                # Use only this run's verified fixture, never a caller's container or secrets.
                db = subprocess.check_output(compose + ['ps', '-q', 'db'], cwd=ROOT, env=env, text=True).strip()
                if not db:
                    raise ValueError('No disposable deployment backup database')
                subprocess.run(compose + ['stop', 'ingress', 'web', 'downloads', 'backup', 'file-monitor'],
                               cwd=ROOT, env=env, check=True)
                env.update(DNR_INTEGRATION_TARGET='disposable', DNR_DEPLOYMENT_BACKUP_CONTAINER=db,
                           DNR_DEPLOYMENT_BACKUP_APP_IMAGE=values['DNR_APP_IMAGE'],
                           DNR_DEPLOYMENT_BACKUP_PASSWORD_FILE=values['DNR_BACKUP_PASSWORD_FILE'],
                           DNR_DEPLOYMENT_BACKUP_BENCHMARK='1')
                subprocess.run([sys.executable, 'tests/deployment_backup_integration_test.py'], cwd=ROOT, env=env, check=True)
                return
            if scanning_only or recovery_only:
                for service in ('file-monitor', 'file-migrator'):
                    subprocess.run(compose + ['run', '--rm', '--no-deps', '--entrypoint', 'php',
                        '-e', 'DNR_INTEGRATION_TARGET=disposable',
                        '-v', str(ROOT/'tests/storage_worker_privileges_test.php')+':/tmp/privileges.php:ro',
                        service, '/tmp/privileges.php'], cwd=ROOT, env=env, check=True)
            if sys.argv[1:] in (['backups'], ['backups-http']):
                subprocess.run(compose + ['run', '--rm', '--no-deps', '--entrypoint', 'php',
                    '-e', 'DNR_INTEGRATION_TARGET=disposable',
                    '-v', values['DNR_MYSQL_MAIL_DISPATCH_PASSWORD_FILE']+':/run/secrets/test_dispatch_password:ro',
                    'web', '-d', 'disable_functions=exec,passthru,shell_exec,system,popen',
                    '/opt/dnr/tests/outbound_email_policy_integration_test.php'], cwd=ROOT, env=env, check=True)
                subprocess.run(compose + ['run', '--rm', '--no-deps', '--entrypoint', 'php',
                    '-e', 'DNR_INTEGRATION_TARGET=disposable', '-e', 'DNR_INBOUND_PRIVILEGE_TEST=1',
                    '-e', 'DNR_TEST_SOURCE_DIR=/var/www/html', '-e', 'MYSQL_USER=dnrmailingest',
                    '-e', 'MYSQL_PASSWORD_FILE=/run/secrets/test_ingest_password',
                    '-v', values['DNR_MYSQL_MAIL_INGEST_PASSWORD_FILE']+':/run/secrets/test_ingest_password:ro',
                    'web', '/opt/dnr/tests/inbound_email_privileges_test.php'], cwd=ROOT, env=env, check=True)
                subprocess.run(compose + ['exec', '-T', '-u', 'www-data',
                    '-e', 'DNR_INTEGRATION_TEST=1', '-e', 'DNR_INTEGRATION_TARGET=disposable',
                    '-e', 'DNR_TEST_SOURCE_DIR=/var/www/html', '-e', 'DNR_TEST_BASE_URL=http://ingress',
                    'web', 'php', '/opt/dnr/tests/mandatory_two_factor_http_integration_test.php'], cwd=ROOT, env=env, check=True)
                # A stopped worker must fail health even while Apache still responds.
                subprocess.run(compose + ['exec', '-T', 'backup', 'sh', '-c',
                    'kill -STOP "$(cat /var/run/apache2/backup-worker.pid)"'], cwd=ROOT, env=env, check=True)
                try:
                    subprocess.run(compose + ['exec', '-T', '-u', 'www-data', 'backup', 'php', '-r',
                        'file_put_contents("/var/lib/dnr/backups/worker-health", json_encode(["checked_at"=>time()-181,"phase"=>"idle"]));'],
                        cwd=ROOT, env=env, check=True)
                    probe = subprocess.run(compose + ['exec', '-T', 'backup', 'php', '/opt/dnr/bin/check_database_backup_health.php'],
                        cwd=ROOT, env=env, capture_output=True, text=True)
                    if probe.returncode != 1 or 'heartbeat' not in probe.stderr:
                        raise RuntimeError('Stopped backup worker incorrectly passed health')
                finally:
                    subprocess.run(compose + ['exec', '-T', 'backup', 'sh', '-c',
                        'kill -CONT "$(cat /var/run/apache2/backup-worker.pid)"'], cwd=ROOT, env=env, check=True)
                subprocess.run(compose + ['restart', 'backup'], cwd=ROOT, env=env, check=True)
                subprocess.run(compose + ['up', '-d', '--no-deps', '--no-build', '--wait', 'backup'], cwd=ROOT, env=env, check=True)
                subprocess.run(compose + ['exec', '-T', 'backup', 'php', '/opt/dnr/bin/check_database_backup_health.php'], cwd=ROOT, env=env, check=True)
                cleanup = compose + ['run', '--rm', '--no-deps', '--entrypoint', 'php',
                    '-e', 'DNR_INTEGRATION_TARGET=disposable', 'maintenance',
                    '/opt/dnr/tests/database_backup_restore_cleanup_test.php']
                subprocess.run(cleanup + ['prepare'], cwd=ROOT, env=env, check=True)
                failed_restore = subprocess.run(compose + ['run', '--rm', '--no-deps', 'maintenance',
                    '/var/lib/dnr/backup-work/cleanup-fixture.dnrbackup', 'RESTORE'], cwd=ROOT, env=env, text=True, capture_output=True)
                if failed_restore.returncode != 1 or 'Database restore failed:' not in failed_restore.stderr:
                    raise RuntimeError('Invalid archive did not reach the CLI restore failure path')
                subprocess.run(cleanup + ['verify'], cwd=ROOT, env=env, check=True)
                subprocess.run([sys.executable, 'tests/database_backup_timeout_integration_test.py'],
                    cwd=ROOT, env={**env, 'DNR_TEST_APP_IMAGE': values['DNR_APP_IMAGE']}, check=True)
                if sys.argv[1:] == ['backups-http']:
                    return
                for suite in ('database_backup_integration_test.php', 'large_backup_capacity_test.php'):
                    subprocess.run(compose + ['run', '--rm', '--no-deps', '--entrypoint', 'php',
                        '-e', 'DNR_INTEGRATION_TEST=1', '-e', 'DNR_INTEGRATION_TARGET=disposable',
                        '-e', 'DNR_DESTRUCTIVE_BACKUP_TEST=isolated-restore', '-e', 'DNR_LARGE_BACKUP_TEST=1',
                        '-e', 'DNR_ACCOUNTS_ENABLED=0', '-e', 'DNR_ACCOUNT_GATEWAY_ENABLED=0', '-e', 'DNR_ACCOUNT_MAIL_ENABLED=0',
                        '-e', 'DNR_DATABASE_BACKUP_TEMP_PATH=/var/lib/dnr/files',
                        '-e', 'DNR_TEST_SOURCE_DIR=/var/www/html',
                        '-v', str(ROOT/'src')+':/var/www/html:ro',
                        'key-rotation', '/opt/dnr/tests/' + suite], cwd=ROOT, env=env, check=True)
                return
            if sys.argv[1:] == ['task-notification-recovery']:
                for suite in ('task_notification_reconciliation_integration_test.php', 'queue_health_integration_test.php', 'task_notifications_integration_test.php'):
                    run_audience_suite(compose, env, suite, ['-e', 'DNR_TEST_MAIL_DISPATCH_PASSWORD_FILE=/run/secrets/test_dispatch_password'])
                return
            if sys.argv[1:] == ['queue-workers']:
                for suite in ('audience_job_worker_integration_test.php', 'queue_health_integration_test.php', 'audience_http_integration_test.php'):
                    run_audience_suite(compose, env, suite)
                return
            if browser_only:
                address = subprocess.check_output(compose + ['port', 'ingress', '80'], cwd=ROOT, env=env, text=True).strip()
                subprocess.run(['node', '--test', 'tests/browser/release-workflows.test.cjs'],
                    cwd=ROOT, env={**env, 'DNR_TEST_BASE_URL': 'http://' + address}, check=True)
                return
            if sys.argv[1:] == ['defensive-data']:
                for suite in ('audience_public_security_http_integration_test.php',
                              'audience_data_management_integration_test.php',
                              'audience_flow_queue_integration_test.php',
                              'audience_flow_export_integration_test.php',
                              'restore_session_http_integration_test.php',
                              'review_regressions_http_integration_test.php',
                              'short_links_http_integration_test.php'):
                    print('Running ' + suite, flush=True)
                    subprocess.run(compose + ['exec', '-T', '-u', 'www-data',
                        '-e', 'DNR_INTEGRATION_TEST=1', '-e', 'DNR_INTEGRATION_TARGET=disposable',
                        '-e', 'DNR_TEST_SOURCE_DIR=/var/www/html', '-e', 'DNR_TEST_BASE_URL=http://127.0.0.1',
                        'web', 'php', '/opt/dnr/tests/' + suite],
                        cwd=ROOT, env=env, check=True)
                subprocess.run(compose + ['run', '--rm', '--no-deps', '--entrypoint', 'php',
                    '-e', 'DNR_INTEGRATION_TEST=1', '-e', 'DNR_INTEGRATION_TARGET=disposable',
                    '-e', 'DNR_DESTRUCTIVE_BACKUP_TEST=isolated-restore',
                    '-e', 'DNR_ACCOUNTS_ENABLED=0', '-e', 'DNR_ACCOUNT_GATEWAY_ENABLED=0',
                    '-e', 'DNR_ACCOUNT_MAIL_ENABLED=0',
                    '-e', 'DNR_TEST_SOURCE_DIR=/var/www/html',
                    '-v', str(ROOT/'src')+':/var/www/html:ro',
                    'key-rotation', '/opt/dnr/tests/database_backup_integration_test.php'],
                    cwd=ROOT, env=env, check=True)
                operator = compose + ['run', '--rm', '--no-deps', '--entrypoint', 'php',
                    '-e', 'DNR_ACCOUNTS_ENABLED=0', '-e', 'DNR_ACCOUNT_GATEWAY_ENABLED=0',
                    '-e', 'DNR_ACCOUNT_MAIL_ENABLED=0',
                    '-v', str(ROOT/'src')+':/var/www/html:ro',
                    'maintenance', '/opt/dnr/bin/restore_security.php']
                prepared = json.loads(subprocess.run(operator + ['prepare'], cwd=ROOT, env=env,
                    check=True, capture_output=True, text=True).stdout)
                rejected = subprocess.run(operator + ['resume', '0'*64, 'RECONCILED'], cwd=ROOT,
                    env=env, capture_output=True, text=True)
                if not prepared['mail_hold'] or rejected.returncode == 0:
                    raise ValueError('Recovery operator accepted a stale reconciliation generation')
                resumed = json.loads(subprocess.run(operator + ['resume', prepared['generation'], 'RECONCILED'],
                    cwd=ROOT, env=env, check=True, capture_output=True, text=True).stdout)
                if resumed['mail_hold'] or resumed['generation'] != prepared['generation']:
                    raise ValueError('Recovery operator did not release exactly the reviewed generation')
                print('Recovery operator prepare, stale-generation rejection and audited release passed.', flush=True)
                return
            if sys.argv[1:] in (['audience-minor-fixes'], ['audience-signup'], ['audience-presend'], ['audience-capacity'], ['user-timezone'], ['audience-planner'], ['audience-template-transfer'], ['audience-performance'], ['audience-security'], ['audience-data'], ['defensive-data'], ['event-tasks']):
                suites = {'event-tasks': ('optional_presentations_integration_test.php', 'standard_task_generation_integration_test.php',
                                          'standard_task_generation_http_integration_test.php', 'uiux_workflow_http_integration_test.php'),
                          'audience-minor-fixes': ('audience_daily_summary_integration_test.php', 'audience_existing_signup_integration_test.php',
                                                   'audience_subscription_notice_integration_test.php', 'audience_tag_unlock_http_integration_test.php'),
                          'audience-signup': ('audience_http_integration_test.php', 'audience_signup_memberships_integration_test.php', 'audience_existing_signup_integration_test.php',
                                              'audience_collection_lifecycle_http_integration_test.php',
                                              'audience_public_security_http_integration_test.php'),
                          'audience-presend': ('audience_http_integration_test.php',),
                          'audience-capacity': ('audience_export_archive_integration_test.php','queue_health_integration_test.php','audience_http_integration_test.php'),
                          'user-timezone': ('user_timezone_http_integration_test.php', 'admin_user_profile_http_integration_test.php'),
                          'audience-planner': ('audience_planner_lifecycle_http_integration_test.php',),
                          'audience-template-transfer': ('audience_template_transfer_http_integration_test.php',),
                          'audience-security': ('audience_public_security_http_integration_test.php',
                                                'audience_notification_history_integration_test.php', 'audience_notification_history_http_integration_test.php',
                                                'audience_notes_http_integration_test.php'),
                          'audience-data': ('audience_data_management_integration_test.php',),
                          'audience-performance': ('audience_performance_integration_test.php',
                                                   'audience_workspace_performance_http_integration_test.php')}[sys.argv[1]]
                for suite in suites:
                    run_audience_suite(compose, env, suite, ['-e', 'DNR_TEST_BASE_URL=http://127.0.0.1',
                        '-e', 'DNR_SUBSCRIPTION_NOTICE_WORKER_FIXTURE='+('1' if sys.argv[1:] == ['audience-minor-fixes'] else '0')])
                if sys.argv[1:] == ['audience-presend']:
                    verify_inbox_gateway(compose, env, values)
                    subprocess.run(compose + ['run', '--rm', '--no-deps', '--entrypoint', 'php',
                        '-e', 'DNR_INTEGRATION_TEST=1', '-e', 'DNR_INTEGRATION_TARGET=disposable',
                        '-e', 'MYSQL_USER=dnrmaildispatch', '-e', 'MYSQL_PASSWORD_FILE=/run/secrets/setup_test_mail_password',
                        '-v', values['DNR_MYSQL_MAIL_DISPATCH_PASSWORD_FILE']+':/run/secrets/setup_test_mail_password:ro',
                        'web', '/opt/dnr/tests/audience_scheduled_delivery_worker.php'], cwd=ROOT, env=env, check=True)
                    verify_inbox_forward_smtp(compose,env,values)
                if sys.argv[1:] == ['audience-minor-fixes']:
                    subprocess.run(compose + ['run', '--rm', '--no-deps', '--entrypoint', 'php',
                        '-e', 'DNR_INTEGRATION_TEST=1', '-e', 'DNR_INTEGRATION_TARGET=disposable',
                        '-e', 'DNR_TEST_SOURCE_DIR=/var/www/html', '-e', 'MYSQL_USER=dnrmaildispatch',
                        '-e', 'MYSQL_PASSWORD_FILE=/run/secrets/setup_test_mail_password',
                        '-v', values['DNR_MYSQL_MAIL_DISPATCH_PASSWORD_FILE']+':/run/secrets/setup_test_mail_password:ro',
                        # Synthetic production recipient fixtures with an injected fake SES client.
                        '-e', 'DNR_OUTBOUND_EMAIL_POLICY_REQUIRED=0',
                        'web', '/opt/dnr/tests/audience_subscription_notice_worker.php'], cwd=ROOT, env=env, check=True)
                return
            if sys.argv[1:] in (['audience'], ['audience-ses'], ['release-audience']):
                focused = sys.argv[1:] == ['release-audience']
                if focused or sys.argv[1:] == ['audience-ses']:
                    # The HTTP suite prepares the signed events and delivery fixtures used by the restricted SES worker.
                    suites = ['audience_ses_test.php', 'audience_http_integration_test.php']
                    if focused:
                        suites[:0] = ['audience_giving_flows_integration_test.php', 'audience_giving_integration_test.php',
                                      'audience_giving_segments_integration_test.php']
                else:
                    # Include every Audience integration suite, including newer lifecycle,
                    # transfer, AI and performance regressions, so focused QA cannot
                    # silently omit functionality covered by the full CI dispatcher.
                    suites = ['audience_stage1b_test.php'] + sorted(
                        path.name for path in (ROOT / 'tests').glob('audience*_integration_test.php'))
                for suite in suites:
                    print('Running ' + suite, flush=True)
                    run_audience_suite(compose, env, suite)
                if focused or sys.argv[1:] == ['audience-ses']:
                    passes = str(max(1, min(8, int(os.environ.get('DNR_SES_BENCHMARK_PASSES', '1')))))
                    benchmark = ['-e', 'DNR_SES_BENCHMARK_PASSES=' + passes]
                    run_audience_suite(compose, env, 'audience_ses_alert_admin_fixture.php', benchmark)
                    subprocess.run(compose + ['run', '--rm', '--no-deps', '--entrypoint', 'php',
                        '-e', 'DNR_INTEGRATION_TEST=1', '-e', 'DNR_INTEGRATION_TARGET=disposable',
                        '-e', 'MYSQL_USER=dnrmaildispatch', '-e', 'MYSQL_PASSWORD_FILE=/run/secrets/test_dispatch_password',
                        '-v', values['DNR_MYSQL_MAIL_DISPATCH_PASSWORD_FILE']+':/run/secrets/test_dispatch_password:ro',
                        # Synthetic production recipient fixtures with an injected fake SES client.
                        '-e', 'DNR_OUTBOUND_EMAIL_POLICY_REQUIRED=0', *benchmark,
                        'web', '/opt/dnr/tests/audience_delivery_worker_privileges_test.php'], cwd=ROOT, env=env, check=True)
                    if focused:
                        run_audience_suite(compose, env, 'audience_subsplash_integration_test.php')
                    return
                subprocess.run(compose + ['run', '--rm', '--no-deps', '--entrypoint', 'php',
                    '-e', 'DNR_INTEGRATION_TEST=1', '-e', 'DNR_INTEGRATION_TARGET=disposable',
                    '-e', 'MYSQL_USER=dnrmailingest', '-e', 'MYSQL_PASSWORD_FILE=/run/secrets/test_ingest_password',
                    '-v', values['DNR_MYSQL_MAIL_INGEST_PASSWORD_FILE']+':/run/secrets/test_ingest_password:ro',
                    'web', '/opt/dnr/tests/audience_inbox_ingest_privileges_test.php'], cwd=ROOT, env=env, check=True)
                verify_inbox_gateway(compose, env, values)
                subprocess.run(compose + ['run', '--rm', '--no-deps', '--entrypoint', 'php',
                    '-e', 'DNR_INTEGRATION_TEST=1', '-e', 'DNR_INTEGRATION_TARGET=disposable',
                    '-e', 'MYSQL_USER=dnrmaintenance', '-e', 'MYSQL_PASSWORD_FILE=/run/secrets/setup_test_maintenance_password',
                    '-v', values['DNR_MYSQL_MAINTENANCE_PASSWORD_FILE']+':/run/secrets/setup_test_maintenance_password:ro',
                    'web', '/opt/dnr/tests/audience_ses_key_rotation_test.php'], cwd=ROOT, env=env, check=True)
                verify_inbox_forward_smtp(compose,env,values)
                return
            if sys.argv[1:] == ['test-account-closeout']:

                subprocess.run(compose + ['run', '--rm', '--no-deps', '--entrypoint', 'php',
                    '-e', 'DNR_INTEGRATION_TARGET=disposable', '-e', 'DNR_INTEGRATION_TEST=1',
                    '-e', 'DNR_TEST_SOURCE_DIR=/var/www/html', '-v', str(ROOT/'src')+':/var/www/html:ro',
                    'key-rotation', '/opt/dnr/tests/test_account_closeout_integration_test.php'], cwd=ROOT, env=env, check=True)
                return
            if sys.argv[1:] == ['data-management']:
                subprocess.run(compose + ['run', '--rm', '--no-deps', '--entrypoint', 'php',
                    '-e', 'DNR_INTEGRATION_TARGET=disposable', '-e', 'DNR_INTEGRATION_TEST=1',
                    '-e', 'DNR_TEST_SOURCE_DIR=/var/www/html',
                    '-e', 'DNR_TEST_WEB_PASSWORD_FILE=/run/secrets/test_web_password',
                    '-v', str(ROOT/'src')+':/var/www/html:ro',
                    '-v', values['DNR_MYSQL_APP_PASSWORD_FILE']+':/run/secrets/test_web_password:ro',
                    'key-rotation', '/opt/dnr/tests/record_merge_privileges_integration_test.php'],
                    cwd=ROOT, env=env, check=True)
                for suite in ('data_management_integration_test.php', 'review_improvements_integration_test.php',
                              'contact_organizations_integration_test.php','data_maintenance_integration_test.php','financial_tracking_integration_test.php'):
                    subprocess.run(compose + ['run', '--rm', '--no-deps', '--entrypoint', 'php',
                        '-e', 'DNR_INTEGRATION_TARGET=disposable', '-e', 'DNR_INTEGRATION_TEST=1',
                        '-e', 'DNR_TEST_SOURCE_DIR=/var/www/html', '-v', str(ROOT/'src')+':/var/www/html:ro',
                        'key-rotation', '/opt/dnr/tests/'+suite], cwd=ROOT, env=env, check=True)
                for suite in ('contact_affiliation_http_integration_test.php','engagement_contacts_http_integration_test.php',
                              'record_workspace_integration_test.php','standard_task_generation_http_integration_test.php',
                              'uiux_workflow_http_integration_test.php','functional_workflows_integration_test.php',
                              'reimbursement_workflow_http_integration_test.php'):
                    subprocess.run(compose + ['exec','-T','-u','www-data',
                        '-e','DNR_INTEGRATION_TARGET=disposable','-e','DNR_INTEGRATION_TEST=1',
                        '-e','DNR_TEST_SOURCE_DIR=/var/www/html','-e','DNR_TEST_BASE_URL=http://127.0.0.1',
                        'web','php','-d','disable_functions=passthru,shell_exec,system,popen',
                        '/opt/dnr/tests/'+suite],cwd=ROOT,env=env,check=True)
                subprocess.run(compose + ['up','-d','--no-build','--wait','data-maintenance'],cwd=ROOT,env=env,check=True)
                return
            if uiux_only:
                for suite in (('bulk_delete_http_integration_test.php', 'short_links_http_integration_test.php', 'media_http_integration_test.php') if sys.argv[1] == 'actions' else ('functional_workflows_integration_test.php', 'engagement_lifecycle_integration_test.php', 'engagement_cancellation_http_integration_test.php') if sys.argv[1] == 'functional' else ('follow_up_tasks_integration_test.php', 'workflow_improvements_http_integration_test.php', 'functional_workflows_integration_test.php')):
                    subprocess.run(compose + ['exec', '-T', '-u', 'www-data',
                        '-e', 'DNR_INTEGRATION_TEST=1', '-e', 'DNR_INTEGRATION_TARGET=disposable',
                        '-e', 'DNR_TEST_SOURCE_DIR=/var/www/html', '-e', 'DNR_TEST_BASE_URL=http://127.0.0.1',
                        'web', 'php', '/opt/dnr/tests/' + suite], cwd=ROOT, env=env, check=True)
                return
            if authenticated_only:
                address = subprocess.check_output(compose + ['port', 'ingress', '80'], cwd=ROOT, env=env, text=True).strip()
                env['DNR_TEST_BASE_URL'] = 'http://' + address
                subprocess.run(['bash', '-E', '-c', 'trap \'echo "HTTP assertion failed at line $LINENO" >&2\' ERR; source tests/http_authenticated_test.sh'], cwd=ROOT, env=env, check=True)
                return
            if reimbursements_only:
                for suite in ('reimbursement_account_name_integration_test.php', 'reimbursement_workflow_http_integration_test.php'):
                    subprocess.run(compose + ['exec', '-T', '-u', 'www-data',
                        '-e', 'DNR_INTEGRATION_TEST=1', '-e', 'DNR_INTEGRATION_TARGET=disposable',
                        '-e', 'DNR_TEST_SOURCE_DIR=/var/www/html',
                        'web', 'php', '-d', 'disable_functions=passthru,shell_exec,system,popen',
                        '/opt/dnr/tests/' + suite], cwd=ROOT, env=env, check=True)
                return
            if scanning_only:
                subprocess.run(compose + ['up', '-d', '--no-build', '--wait', '--wait-timeout', '600', 'document-scanner'], cwd=ROOT, env=env, check=True)
                # Only the fixture that creates uploads needs a writable mount.
                writer = folder / 'scanner-fixture.json'
                writer.write_text(json.dumps({'services': {'document-scans': {'volumes': [
                    {'type':'volume', 'source':'uploaded_files', 'target':'/var/lib/dnr/files', 'read_only':False}
                ]}}}))
                subprocess.run(compose + ['-f', str(writer), 'run', '--rm', '--no-deps', '--entrypoint', 'php',
                    '-e', 'DNR_INTEGRATION_TEST=1', '-e', 'DNR_INTEGRATION_TARGET=disposable',
                    'document-scans', '/opt/dnr/tests/document_scan_integration_test.php'], cwd=ROOT, env=env, check=True)
                # Exercise normal read-only worker startup while the static proxy is stopped.
                def dc(*args):
                    return subprocess.check_output(compose + list(args), cwd=ROOT, env=env, text=True).strip()
                dc('stop', 'ingress')
                dc('up', '-d', '--no-build', '--no-deps', '--wait', '--wait-timeout', '240', 'document-scans')
                backend = json.loads(subprocess.check_output(['docker', 'network', 'inspect', project + '_backend']))[0]
                pool = ipaddress.ip_network(values['DNR_BACKEND_IP_RANGE'])
                if backend['IPAM']['Config'][0].get('IPRange') != str(pool) or any(
                        ipaddress.ip_interface(c['IPv4Address']).ip not in pool for c in backend['Containers'].values()):
                    raise ValueError('Stopped ingress reservation is not protected')
                dc('up', '-d', '--no-build', '--no-deps', '--wait', 'ingress')
                address = dc('port', 'ingress', '80')
                if not address.startswith('127.0.0.1:'):
                    raise ValueError('Expected loopback ingress')
                marker = 'private-marker-' + secrets.token_hex(8)
                request_id = None
                for url in ('/login.php?token=' + marker, '/login.php/' + marker):
                    client = http.client.HTTPConnection(address, timeout=10)
                    try:
                        client.request('GET', url, headers={'Referer':'https://example.test/' + marker})
                        response = client.getresponse()
                        response.read()
                        request_id = request_id or response.getheader('X-Request-ID')
                    finally:
                        client.close()
                for service in ('ingress', 'web'):
                    logs = dc('logs', '--no-color', service)
                    if marker in logs or not request_id or request_id not in logs:
                        raise ValueError('Log redaction or request correlation failed for ' + service)
                print('Verified scanner health, stopped ingress reservation, web and ingress log privacy.')
                return
            if recovery_only:
                db = subprocess.check_output(compose + ['ps', '-q', 'db'], cwd=ROOT, env=env, text=True).strip()
                web = subprocess.check_output(compose + ['ps', '-q', 'web'], cwd=ROOT, env=env, text=True).strip()
                env.update(DNR_INTEGRATION_TARGET='disposable', DNR_RECOVERY_TEST_DB=db,
                           DNR_RECOVERY_TEST_WEB=web, DNR_RECOVERY_TEST_PASSWORD=values['DNR_BACKUP_PASSWORD_FILE'],
                           DNR_RECOVERY_DRILL_REPORT='/tmp/dnr-synthetic-restore-report.json')
                subprocess.run([sys.executable, 'tests/online_recovery_integration_test.py'], cwd=ROOT, env=env, check=True)
                return
            if maintenance_only:
                subprocess.run(compose + ['run', '--rm', '--no-deps', '--entrypoint', 'php',
                    '-e', 'DNR_INTEGRATION_TEST=1', '-e', 'DNR_INTEGRATION_TARGET=disposable',
                    '-e', 'DNR_TEST_SOURCE_DIR=/var/www/html',
                    '-v', str(ROOT/'src')+':/var/www/html:ro',
                    'key-rotation', '/opt/dnr/tests/data_maintenance_integration_test.php'], cwd=ROOT, env=env, check=True)
                subprocess.run(compose + ['run', '--rm', '--no-deps', '--entrypoint', 'php',
                    '-e', 'DNR_INTEGRATION_TEST=1', '-e', 'DNR_INTEGRATION_TARGET=disposable',
                    '-e', 'DNR_TEST_SOURCE_DIR=/var/www/html', '-v', str(ROOT / 'src') + ':/var/www/html:ro',
                    'key-rotation', '/opt/dnr/tests/review_improvements_integration_test.php'], cwd=ROOT, env=env, check=True)
                benchmark = subprocess.check_output(compose + ['run', '--rm', '--no-deps', '--entrypoint', 'php',
                    '-e', 'DNR_INTEGRATION_TARGET=disposable', '-v', str(ROOT / 'scripts/benchmark_application_queries.php') + ':/opt/dnr/benchmark.php:ro',
                    'key-rotation', '/opt/dnr/benchmark.php', '--seed-synthetic'], cwd=ROOT, env=env, text=True)
                print('Synthetic query benchmark: ' + benchmark, flush=True)
                subprocess.run(compose + ['up', '-d', '--no-build', '--wait', 'data-maintenance'], cwd=ROOT, env=env, check=True)
                return
            if calendar_only:
                subprocess.run(compose + ['exec', '-T', '-u', 'www-data',
                    '-e', 'DNR_INTEGRATION_TEST=1', '-e', 'DNR_INTEGRATION_TARGET=disposable',
                    '-e', 'DNR_TEST_SOURCE_DIR=/var/www/html',
                    'web', 'php', '/opt/dnr/tests/calendar_subscription_content_http_integration_test.php'], cwd=ROOT, env=env, check=True)
                return
            if uploads_only:
                subprocess.run(compose + ['exec', '-T', '-u', 'www-data',
                    '-e', 'DNR_INTEGRATION_TEST=1', '-e', 'DNR_INTEGRATION_TARGET=disposable',
                    '-e', 'DNR_TEST_SOURCE_DIR=/var/www/html', '-e', 'DNR_TEST_BASE_URL=http://ingress',
                    '-e', 'DNR_CHUNK_UPLOAD_ONLY=1',
                    'web', 'php', '/opt/dnr/tests/presentation_slidedeck_http_integration_test.php'], cwd=ROOT, env=env, check=True)
                return
            if coach_only:
                for suite in ('ai_coach_http_integration_test.php', 'ai_coach_queue_integration_test.php', 'audience_ai_terminal_http_integration_test.php', 'ai_coach_feedback_integration_test.php'):
                    subprocess.run(compose + ['exec', '-T', '-u', 'www-data',
                        '-e', 'DNR_INTEGRATION_TEST=1', '-e', 'DNR_INTEGRATION_TARGET=disposable',
                        '-e', 'DNR_TEST_SOURCE_DIR=/var/www/html',
                        'web', 'php', '/opt/dnr/tests/' + suite], cwd=ROOT, env=env, check=True)
                subprocess.run(compose + ['up', '-d', '--no-build', '--no-deps', 'ai-coach-worker'], cwd=ROOT, env=env, check=True)
                subprocess.run(compose + ['exec', '-T', '-u', 'www-data', '-e', 'DNR_INTEGRATION_TEST=1', '-e', 'DNR_INTEGRATION_TARGET=disposable', '-e', 'DNR_TEST_SOURCE_DIR=/var/www/html', 'web','php','/opt/dnr/tests/ai_coach_worker_integration_test.php'], cwd=ROOT, env=env, check=True)
                return
            if not downloads_only:
                subprocess.run(['sh', 'scripts/run_integration_tests.sh', 'disposable', *suite_group], cwd=ROOT, env=env, check=True)
                if suite_group == ['storage']:
                    return
            fixture = json.loads(subprocess.check_output(compose + ['exec', '-T', '-u', 'www-data',
                '-e', 'DNR_INTEGRATION_TARGET=disposable', 'web', 'php', '/opt/dnr/tests/download_pool_fixture.php'], cwd=ROOT, env=env))
            address = subprocess.check_output(compose + ['port', 'ingress', '80'], cwd=ROOT, env=env, text=True).strip()
            subprocess.run([sys.executable, 'tests/download_pool_capacity_test.py', 'http://' + address, fixture['path']], cwd=ROOT, env=env, check=True)
        except subprocess.CalledProcessError:
            # Preserve startup/test diagnostics before removing the disposable project.
            subprocess.run(compose + ['logs', '--no-color', '--tail', '60', 'db', 'migrator', 'file-migrator', 'file-monitor', 'web', 'backup', 'audience-jobs', 'ai-coach-worker', 'document-scanner'], cwd=ROOT, env=env, check=False)
            service_ids = subprocess.check_output(compose + ['ps', '-aq', 'web', 'backup', 'audience-jobs'], cwd=ROOT, env=env, text=True).split()
            for identifier in service_ids:
                info = json.loads(subprocess.check_output(['docker', 'inspect', identifier]))[0]
                print(info['Name'] + ' health diagnostics:', json.dumps(info['State'].get('Health', {})), flush=True)
            raise
        finally:
            # Project name is generated here, never supplied by a caller.
            # Explicitly started profile services can be stopped but still retain
            # the app image. Include every profile before removing owned images.
            subprocess.run(compose + ['--profile', '*', 'down', '--volumes', '--remove-orphans'], cwd=ROOT, env=env, check=True)
            remove_run_images(project, owned_images)


if __name__ == '__main__':
    main()
