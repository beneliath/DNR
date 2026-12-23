"""Upgrade active member Accounts inside the primary's guarded release transaction."""
import copy
from functools import partial
import hashlib
import json
from pathlib import Path
import re
import shutil
import subprocess
import sys
import time

from deployment_backup import create_verified_backup, query, sha


def protected_identity(project):
    profile = query(project + '-db-1', 'SELECT * FROM dnr.account_profile WHERE id=1')
    users = query(project + '-db-1', 'SELECT id,username,password,role,email,account_status,two_factor_enabled,'
        'totp_secret_encrypted,auth_version,is_superadmin,platform_identity_id FROM dnr.users ORDER BY id')
    return hashlib.sha256((profile + '\n' + users).encode()).hexdigest()


def discover_members(root, config):
    sys.path.insert(0, str(root / 'scripts'))
    import account_production as production
    from account_lifecycle_local import inspect
    members = []
    for account in production.control(config['primary_web'], 'directory'):
        key = account['account_key']
        if account['state'] != 'ready' or key == config['primary_key']:
            continue
        if not production.re.fullmatch(r'[a-z][a-z0-9-]{2,63}', key):
            raise ValueError('Invalid active Account identity')
        directory = root / 'var/accounts' / key
        if directory.is_symlink():
            raise ValueError('Unsafe Account release directory')
        metadata = json.loads((directory / 'deployment.json').read_text())
        project = config['project_prefix'] + '-' + key
        if metadata.get('mode') != 'production' or metadata.get('project') != project:
            raise ValueError('Active Account deployment ownership mismatch')
        command = production.saved_compose(directory, project, metadata)
        document = json.loads((directory / 'runtime.compose.json').read_text())
        if query(project + '-db-1', 'SELECT account_key FROM dnr.account_profile WHERE id=1') != key:
            raise ValueError('Account database identity mismatch')
        previous_version = subprocess.check_output(['docker', 'exec', project + '-web-1',
            'cat', '/opt/dnr/VERSION'], text=True).strip()
        members.append(dict(key=key, directory=directory, project=project, metadata=metadata,
            document=document, command=command, active=production.validate_active_services(document),
            previous_version=previous_version, previous_database=inspect(project + '-db-1')['Image']))
    return members


def compose(member, *arguments, **options):
    from provision_local_account import clean_environment
    return subprocess.check_output(member['command'] + list(arguments),
        text=True, **compose_options(clean_environment(), **options)).strip()


def compose_options(env, *, serial=False, stderr=None):
    # Apply retry limits after cleaning the member environment. Never change the
    # parent process, the running services or subsequent deployment commands.
    if serial:
        env = dict(env, COMPOSE_PARALLEL_LIMIT='1', GOMAXPROCS='1')
    return dict(env=env, stderr=stderr)


def start_services(invoke, before_retry, member=None):
    """Retry only the Compose dependency-recreation crash, inside the host transaction."""
    args = ['up', '-d', '--no-build', '--wait', '--wait-timeout', '600']
    targets = ['--no-deps', *member['active']] if member is not None else []
    try:
        invoke(*args, *targets, stderr=subprocess.PIPE)
    except subprocess.CalledProcessError as error:
        diagnostic = error.stderr or ''
        if (before_retry is None or error.returncode != 2
                or 'fatal error: concurrent map writes' not in diagnostic.splitlines()
                or not re.search(r'(?m)^github\.com/docker/compose/v\d+/pkg/compose\.\(\*convergence\)\.stopDependentContainers\(', diagnostic)):
            print(diagnostic[-2000:], file=sys.stderr)
            raise
        services = before_retry(member)
        if not services:
            raise
        # No recursive retry and no implicit database or migration dependencies.
        invoke(*args, '--no-deps', *services, serial=True)


def pause_members(members):
    for member in members:
        # Keep ingress and its Traefik route available for the maintenance page.
        compose(member, 'stop', *(service for service in member['active'] if service != 'ingress'))


def backup_members(members, app_image, password_file, records, *, verify_migrations):
    from account_lifecycle_local import backup_configuration
    receipts = []
    for member in members:
        member['protected_identity'] = protected_identity(member['project'])
        receipt = create_verified_backup(member['project'] + '-db-1', member['previous_database'],
            app_image, member['metadata']['commit'], member['previous_version'], password_file,
            records / 'accounts' / member['key'] / 'backups',
            restore_verifier=lambda restored: verify_migrations(restored, member['key']))
        receipt['configuration'] = backup_configuration(member['directory'], receipt, app_image, Path(password_file))
        member['backup'] = receipt
        from account_production import private_file
        private_file(records / 'accounts' / member['key'] / 'receipt.json', json.dumps(receipt, indent=2))
        receipts.append(dict(account_key=member['key'], previous_commit=member['metadata']['commit'], backup=receipt))
    return receipts


def shared_runtime_template(root):
    """Read release-owned contracts without host overrides or container changes."""
    from provision_local_account import clean_environment
    command = ['docker', 'compose', '--env-file', '/dev/null', '--project-directory', str(root),
               '-f', str(root / 'docker-compose.yaml'), '--profile', 'maintenance', '--profile', 'scanning', 'config', '--format', 'json']
    return json.loads(subprocess.check_output(command, env=clean_environment(), text=True, timeout=45))


def refresh_worker_contracts(document, canonical):
    """Upgrade storage/startup contracts while retaining Account settings and topology."""
    private_volumes = {'audience_exports', 'backup_jobs', 'backup_restore_work', 'passkeys'}
    for name, service in document['services'].items():
        template = canonical['services'].get(name, {})
        if 'logging' in template:
            service['logging'] = copy.deepcopy(template['logging'])
        if name == 'audience-jobs' and 'egress' in template.get('networks', {}):
            # Frozen member runtimes must receive the same read-only provider
            # access as newly provisioned Accounts, using their own network.
            if 'egress' not in document.get('networks', {}):
                raise ValueError('Account outbound network is missing')
            service.setdefault('networks', {}).setdefault('egress', {})
        environment = service.setdefault('environment', {})
        defaults = template.get('environment', {})
        # Frozen Compose files contain the old defaults as explicit values.
        # Upgrade the pair together so a custom policy stays intact.
        idle, absolute = 'DNR_SESSION_IDLE_SECONDS', 'DNR_SESSION_ABSOLUTE_SECONDS'
        if (idle in defaults and absolute in defaults
                and environment.get(idle) in (None, '3600', '43200')
                and environment.get(absolute) in (None, '86400')):
            environment[idle] = defaults[idle]
            environment[absolute] = defaults[absolute]
        for key, value in defaults.items():
            if not key.startswith(('DNR_DATABASE_BACKUP_', 'DNR_AUDIENCE_EXPORT_')):
                continue
            if key not in environment or key == 'DNR_DATABASE_BACKUP_TEMP_PATH' or (
                    key == 'DNR_DATABASE_BACKUP_MAX_BYTES' and str(environment[key]) == '2147483648'):
                environment[key] = value
        if name in ('backup', 'maintenance'):
            # Archive workspace is now on private disk; retain other tmpfs settings.
            temporary = next(item for item in template['tmpfs'] if item.split(':', 1)[0] == '/tmp')
            service['tmpfs'] = [item for item in service.get('tmpfs', []) if item.split(':', 1)[0] != '/tmp'] + [temporary]
        if name == 'db' and template.get('tmpfs'):
            # Frozen Account definitions retain the old binary log spill limit.
            # Upgrade the shipped default without reducing a custom allocation.
            temporary = next(item for item in template['tmpfs'] if item.startswith('/tmp:'))
            mounts = service.setdefault('tmpfs', [])
            if not any(item.split(':', 1)[0] == '/tmp' for item in mounts):
                mounts.append(temporary)
            service['tmpfs'] = [temporary if item == '/tmp:rw,noexec,nosuid,size=512m' else item for item in mounts]
        if name == 'backup':
            for key in ('entrypoint', 'healthcheck'):
                service[key] = copy.deepcopy(template[key])
        for volume in template.get('volumes', []):
            if volume['type'] != 'volume' or volume['source'] not in private_volumes:
                continue
            mounts = service.setdefault('volumes', [])
            existing = [item for item in mounts if item['target'] == volume['target']]
            if len(existing) > 1 or any(item['type'] != 'volume' or item['source'] != volume['source'] for item in existing):
                raise ValueError('Unexpected Account worker storage mount: ' + name)
            mounts[:] = [item for item in mounts if item['target'] != volume['target']]
            mounts.append(copy.deepcopy(volume))
            # Never copy a resolved primary volume name from the canonical render.
            document.setdefault('volumes', {}).setdefault(volume['source'],
                {'name': document['name'] + '_' + volume['source']})


def secure_account_services(document, canonical, directory):
    """Bring previously frozen Accounts up to the same contracts as fresh provisioning."""
    from storage_worker_secrets import prepare
    templates = canonical['services']
    services = document['services']
    if 'file-monitor' in templates:
        credentials = prepare(directory, member=True)
        for secret, path in credentials.items():
            document.setdefault('secrets', {})[secret] = {'file': str(path), 'name': document['name'] + '_' + secret}
        for name in ('db', 'migrator'):
            service = services[name]
            for entry in templates[name]['secrets']:
                if entry['source'] not in credentials:
                    continue
                if entry['source'] not in {s['source'] for s in service['secrets']}:
                    service['secrets'].append(copy.deepcopy(entry))
            service['environment'].update({k:v for k,v in templates[name]['environment'].items()
                                           if k.startswith('MYSQL_FILE_')})
        for name in ('file-monitor', 'file-migrator'):
            for field in ('environment', 'secrets'):
                services[name][field] = copy.deepcopy(templates[name][field])
    if 'document-scanner' in templates:
        for name in ('document-scanner', 'document-scans'):
            if name not in services:
                raise ValueError('Missing frozen scanner configuration. Requalify this Account before activation.')
            if name not in document['x-moed-active-services']:
                document['x-moed-active-services'].append(name)
        for name, service in services.items():
            env = service.get('environment', {})
            if 'DNR_DOCUMENT_SCANNING' in env or name in ('web','downloads','document-scans','receipt-previews'):
                env['DNR_DOCUMENT_SCANNING'] = '1'


def stage_runtime(root, directory, document, release, timestamp):
    """Preserve topology/settings; refresh qualified code binds into a new frozen tree."""
    from account_production import configuration_digest, ingress_security_configuration
    updated = copy.deepcopy(document)
    canonical = shared_runtime_template(root)
    if 'audience-jobs' not in updated['services']:
        # Image replacement cannot add a service to an Account's frozen Compose
        # document. Use the canonical definition and the Account's own config.
        worker = copy.deepcopy(canonical['services']['audience-jobs'])
        web = updated['services']['web']
        worker['image'] = web['image']
        allowed_environment = set(worker.get('environment', {})) | {'DNR_PLATFORM_API_KEY_FILE'}
        worker['environment'].update({key: value for key, value in web.get('environment', {}).items()
                                      if key in allowed_environment})
        worker['secrets'] = copy.deepcopy(web.get('secrets', []))
        worker['volumes'] = [copy.deepcopy(volume) for volume in web.get('volumes', [])
                             if volume['target'] == '/run/dnr/config/application.yaml'
                             or volume['target'].startswith('/run/secrets/')]
        worker['networks'] = {'backend': {}}
        updated['services']['audience-jobs'] = worker
    if 'audience-jobs' not in updated['x-moed-active-services']:
        updated['x-moed-active-services'].append('audience-jobs')
    refresh_worker_contracts(updated, canonical)
    secure_account_services(updated, canonical, directory)
    if 'document-scanner' in updated['services']:
        updated['services']['document-scanner']['image'] = release['images']['scanner']
    original_images = {kind:document['services'][service]['image'] for kind, service in
        [('app', 'web'), ('database', 'db'), ('ingress', 'ingress')]}
    replacements = {value:release['images'][kind] for kind, value in original_images.items()}
    code_binds = {'/opt/dnr/migrations': root / 'migrations',
        '/opt/dnr/bin/migrate': root / 'scripts/migrate.sh',
        '/opt/dnr/bin/configure_database_privileges': root / 'scripts/configure_database_privileges.sh'}
    manifest = {}
    sources = {}
    qualified_sources = {volume['source']: code_binds[volume['target']]
        for service in document['services'].values() for volume in service.get('volumes', [])
        if volume['type'] == 'bind' and volume['target'] in code_binds}
    # These HTTP/PHP policies are release code too. Keeping old frozen copies
    # can silently omit backup-job/download routes despite a new application image.
    for name in ('backup', 'downloads'):
        if name not in document['services']:
            continue
        for template in canonical['services'][name].get('volumes', []):
            if template['type'] != 'bind' or template['target'] not in (
                    '/etc/apache2/sites-enabled/000-default.conf', '/usr/local/etc/php/conf.d/zzz-dnr-downloads.ini'):
                continue
            matches = [volume for volume in document['services'][name].get('volumes', [])
                       if volume['target'] == template['target']]
            if len(matches) != 1 or matches[0]['type'] != 'bind' or not matches[0].get('read_only'):
                raise ValueError('Account release requires a frozen service policy bind: ' + name)
            qualified_sources[matches[0]['source']] = Path(template['source'])
    # The gateway policy is release code, not an account setting. Regenerate it
    # while retaining the old frozen copy for the verified recovery snapshot.
    policy_binds = [volume for volume in document['services']['ingress'].get('volumes', [])
        if volume['type'] == 'bind' and volume['target'] == '/etc/apache2/conf-enabled/zy-dnr-account-security.conf']
    if len(policy_binds) != 1 or not policy_binds[0].get('read_only'):
        raise ValueError('Account release requires one frozen gateway policy bind')
    environment = document['services']['web']['environment']
    generated = {policy_binds[0]['source']: ingress_security_configuration(
        environment['DNR_ACCOUNT_KEY'], environment['DNR_PUBLIC_BASE_URL'])}
    for relative in document['x-moed-frozen-configuration']:
        original = directory / relative
        source = qualified_sources.get(str(original), original)
        target = directory / 'runtime-config' / ('release-' + release['commit']) / Path(relative).name
        if str(original) in generated:
            configuration_digest(original)
            content = generated[str(original)]
            if target.exists():
                configuration_digest(target)
                if target.read_text() != content or target.stat().st_mode & 0o777 != original.stat().st_mode & 0o777:
                    raise ValueError('Existing Account release staging differs from the qualified configuration')
            else:
                target.parent.mkdir(parents=True, exist_ok=True, mode=0o700)
                target.write_text(content)
                shutil.copymode(original, target)
        elif target.exists():
            if configuration_digest(target) != configuration_digest(source):
                raise ValueError('Existing Account release staging differs from the qualified configuration')
        else:
            target.parent.mkdir(parents=True, exist_ok=True, mode=0o700)
            if source.is_dir(): shutil.copytree(source, target)
            else: shutil.copy2(source, target)
        sources[str(original)] = target
    for service in updated['services'].values():
        service.pop('build', None)
        if service.get('image') in replacements:
            service['image'] = replacements[service['image']]
            environment = service.setdefault('environment', {})
            environment.update(DNR_BUILD_COMMIT=release['commit'], DNR_BUILD_TIMESTAMP=timestamp)
        for volume in service.get('volumes', []):
            if volume['type'] != 'bind' or volume['source'] not in sources:
                continue
            target = sources[volume['source']]
            volume['source'] = str(target)
    for target in sources.values():
        manifest[str(target.relative_to(directory))] = configuration_digest(target)
    updated['x-moed-frozen-configuration'] = manifest
    return updated


def apply_members(root, members, release, timestamp):
    from account_production import private_file, qualify_runtime, validate_active_services
    for member in members:
        if not member.get('backup', {}).get('restore_verified'):
            raise ValueError('A fresh restore-verified Account backup is required')
        document = stage_runtime(root, member['directory'], member['document'], release, timestamp)
        metadata = {**member['metadata'], 'commit': release['commit']}
        qualify_runtime(member['directory'], document, metadata)
        private_file(member['directory'] / 'runtime.compose.json', json.dumps(document, indent=2))
        metadata['runtime_sha256'] = sha(member['directory'] / 'runtime.compose.json')
        private_file(member['directory'] / 'deployment.json', json.dumps(metadata, indent=2))
        member['document'] = document
        member['active'] = validate_active_services(document)
        member['metadata'] = metadata
        compose(member, 'up', '-d', '--no-build', '--no-deps', '--wait', 'db')
        compose(member, 'run', '--rm', '--no-deps', 'migrator')
        compose(member, 'run', '--rm', '--no-deps', 'file-migrator')
        if protected_identity(member['project']) != member['protected_identity']:
            raise ValueError('Account settings or authentication identities changed during release')


def start_and_verify_members(members, config, release, probe_options=(), *, before_retry=None):
    from account_production import control
    from account_lifecycle_local import inspect
    results = []
    for member in members:
        start_services(partial(compose, member), before_retry, member)
        for service in ['db', *member['active']]:
            image = member['document']['services'][service]['image']
            expected_id = inspect(image)['Id']
            identifiers = compose(member, 'ps', '-aq', service).splitlines()
            if not identifiers: raise ValueError('Account service did not start: ' + service)
            for identifier in identifiers:
                state = inspect(identifier)
                if state['Image'] != expected_id or state['State'].get('Health', {}).get('Status') != 'healthy':
                    raise ValueError('Account service failed release/image verification: ' + service)
        url = member['document']['services']['web']['environment']['DNR_PUBLIC_BASE_URL']
        control(config['primary_web'], 'probe', member['key'], url, release['commit'])
        ready = json.loads(subprocess.check_output(['curl', '--fail', '--silent', '--show-error',
            '--max-time', '20', *probe_options, url.rstrip('/') + '/ready.php'], text=True))
        if ready.get('status') != 'ready' or ready.get('version') != release['version']:
            raise ValueError('Account public readiness/version differs from the qualified release')
        results.append(dict(account_key=member['key'], commit=release['commit'], version=release['version'],
                            status='ready', public_ready_at=public_login_available(url, probe_options)))
    return results


def public_login_available(url, probe_options=()):
    # Member Accounts redirect sign-in to the primary gateway. Follow that
    # short HTTPS chain so the timestamp reflects the form users actually reach.
    page = subprocess.check_output(['curl', '--fail', '--silent', '--show-error', '--location',
                                    '--max-redirs', '3', '--proto-redir', '=https', '--max-time', '20',
                                    *probe_options, url.rstrip('/') + '/login.php'], text=True)
    if 'name="username"' not in page or 'name="password"' not in page:
        raise ValueError('Public login form is unavailable: ' + url)
    return time.time()
