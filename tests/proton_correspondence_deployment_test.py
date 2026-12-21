"""Render the real Compose profiles with fixture identities, without starting services."""
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]


@unittest.skipUnless(shutil.which('docker'), 'Docker Compose is required to render the profiles')
class CorrespondenceDeployment(unittest.TestCase):
    def test_second_bridge_is_opt_in_and_cannot_replace_the_gateway(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / 'scripts').mkdir()
            shutil.copy(ROOT / 'scripts/compose_with_provenance.sh', root / 'scripts')
            for source in ROOT.glob('docker-compose*.yaml'):
                shutil.copy(source, root)
            env = {key: value for key, value in os.environ.items() if not key.startswith(('DNR_', 'COMPOSE_'))}
            env.update(DNR_BUILD_COMMIT='a'*40, DNR_BUILD_TIMESTAMP='2026-12-01T00:00:00Z',
                       COMPOSE_PROJECT_NAME='fixture', DNR_IMAP_USERNAME='gateway@example.test')

            def render(username, donor_file=''):
                (root / '.env').write_text('DNR_CORRESPONDENCE_IMAP_USERNAME=' + username +
                                           '\nDNR_DONOR_CORRESPONDENCE_FILE=' + donor_file + '\n')
                result = subprocess.check_output(['sh', 'scripts/compose_with_provenance.sh',
                    'production-ubuntu-proton-mattermost', 'config', '--format', 'json'],
                    env=env, cwd=root, text=True)
                return json.loads(result.split('\n', 1)[1])

            default = render('')
            enabled = render('personal@example.test')
            original = default['services']
            services = enabled['services']
            self.assertEqual(set(services) - set(original), {'correspondence-bridge', 'correspondence-ingest'})
            self.assertEqual(default['networks'], enabled['networks'])
            for name in original:
                self.assertEqual(original[name], services[name], name)
            bridge, worker = services['correspondence-bridge'], services['correspondence-ingest']
            self.assertEqual(bridge['image'], services['proton-bridge']['image'])
            self.assertEqual(worker['image'], services['mail-ingest']['image'])
            self.assertEqual(bridge['volumes'][0]['source'], 'proton_correspondence_data')
            self.assertNotEqual(bridge['volumes'], services['proton-bridge']['volumes'])
            self.assertEqual(set(bridge['networks']), {'backend', 'egress'})
            self.assertFalse(any((endpoint or {}).get('ipv4_address') for endpoint in bridge['networks'].values()))
            self.assertFalse(bridge.get('ports') or worker.get('ports') or worker.get('networks'))
            self.assertEqual(worker['network_mode'], 'service:correspondence-bridge')
            self.assertIn('--correspondence-only', worker['entrypoint'])
            self.assertIn('correspondence-ingest', worker['healthcheck']['test'])
            self.assertEqual(worker['environment']['DNR_CORRESPONDENCE_IMAP_USERNAME'], 'personal@example.test')
            self.assertNotIn('DNR_IMAP_USERNAME', worker['environment'])
            for service, definition in services.items():
                secrets = {item['source'] for item in definition.get('secrets', [])}
                self.assertEqual('dnr_correspondence_imap_password' in secrets, service == 'correspondence-ingest')
                if service.startswith('correspondence-'):
                    self.assertTrue(secrets.isdisjoint({'dnr_imap_password', 'dnr_smtp_password'}))

            private = root / 'private.json'
            private.write_text('{"password":"fixture-private-value"}')
            augmented = render('personal@example.test', str(private))
            self.assertEqual(enabled['networks'], augmented['networks'])
            self.assertEqual(set(services), set(augmented['services']))
            self.assertNotIn('fixture-private-value', json.dumps(augmented))
            for name, service in augmented['services'].items():
                if name != 'correspondence-ingest':
                    self.assertEqual(service, services[name], name)
                    continue
                self.assertEqual(service['environment'].pop('DNR_DONOR_CORRESPONDENCE_FILE'),
                                 '/run/secrets/dnr_donor_correspondence')
                self.assertEqual(service['secrets'].pop()['source'], 'dnr_donor_correspondence')
                self.assertEqual(service, worker)


if __name__ == '__main__':
    unittest.main()
