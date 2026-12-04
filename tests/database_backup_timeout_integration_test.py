"""Check the real Apache/PHP timeout policy in an isolated, networkless image."""
import json
import os
from pathlib import Path
import subprocess
import tempfile
import time
import unittest
import uuid

ROOT = Path(__file__).resolve().parents[1]


@unittest.skipUnless(os.environ.get('DNR_TEST_APP_IMAGE'), 'Requires a qualified application image')
class BackupDownloadTimeoutTest(unittest.TestCase):
    def test_download_can_remove_control_request_deadline(self):
        image = os.environ['DNR_TEST_APP_IMAGE']
        name = 'dnr-backup-timeout-test-' + uuid.uuid4().hex[:12]
        with tempfile.TemporaryDirectory(prefix='dnr-backup-timeout-') as directory:
            probe = Path(directory) / 'export.php'
            probe.write_text('''<?php
header('Content-Type: application/json');
$before = (int) ini_get('max_execution_time');
$download = ($_GET['operation'] ?? '') === 'download';
$changed = set_time_limit($download ? 0 : 30);
echo json_encode(['before' => $before, 'changed' => $changed,
    'after' => (int) ini_get('max_execution_time')]);
''')
            os.chmod(directory, 0o755)
            probe.chmod(0o644)
            try:
                subprocess.run([
                    'docker', 'run', '-d', '--name', name, '--network', 'none',
                    '--read-only', '--memory', '256m', '--cpus', '1', '--pids-limit', '64',
                    '--tmpfs', '/tmp:rw,noexec,nosuid,size=16m',
                    '--tmpfs', '/var/run/apache2:rw,noexec,nosuid,size=1m',
                    '--tmpfs', '/var/lock/apache2:rw,noexec,nosuid,size=1m',
                    '-v', f'{ROOT / "docker/apache-backup.conf"}:/etc/apache2/sites-enabled/000-default.conf:ro',
                    '-v', f'{directory}:/opt/dnr/backup-public:ro',
                    '--entrypoint', 'docker-php-entrypoint', image, 'apache2-foreground',
                ], check=True, capture_output=True, text=True)
                for attempt in range(30):
                    ready = subprocess.run(['docker', 'exec', name, 'php', '-r',
                        'exit(@file_get_contents("http://127.0.0.1/export.php")===false?1:0);'],
                        capture_output=True)
                    if ready.returncode == 0:
                        break
                    time.sleep(0.2)
                else:
                    self.fail('Isolated Apache did not start')
                for operation, limit in [('status', 30), ('download', 0), ('status', 30)]:
                    with self.subTest(operation=operation, limit=limit):
                        result = subprocess.run(['docker', 'exec', name, 'php', '-r',
                            f'echo file_get_contents("http://127.0.0.1/export.php?operation={operation}");'],
                            check=True, capture_output=True, text=True)
                        policy = json.loads(result.stdout)
                        self.assertEqual(policy, {'before': 30, 'changed': True, 'after': limit})
            finally:
                subprocess.run(['docker', 'rm', '-f', name], capture_output=True)


if __name__ == '__main__':
    unittest.main()
