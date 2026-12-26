"""Offline regressions for parallel CI and batched deployment verification."""
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import call, patch

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'scripts'))
import ci_fetch
import deployment_backup


class BackupBatches(unittest.TestCase):
    def test_each_table_is_counted_and_checksummed_in_bounded_sessions(self):
        tables = [f't_{n:03d}' for n in range(165)]
        results = ['\n'.join(tables)]
        statements = []
        for checksum in (False, True):
            for start in range(0, len(tables), 64):
                batch = tables[start:start + 64]
                statements.append(call('fixture', ';\n'.join(
                    f'CHECKSUM TABLE dnr.`{name}`' if checksum else
                    f"SELECT 'dnr.{name}', COUNT(*) FROM dnr.`{name}`" for name in batch)))
                results.append('\n'.join(f'dnr.{name}\t{i + 1000 * checksum}'
                                         for i, name in enumerate(batch, start)))
        with patch.object(deployment_backup, 'query', side_effect=results + ['ledger', 'triggers', 'routines']) as query:
            snapshot = deployment_backup.fingerprint('fixture')
        self.assertEqual(query.call_count, 10)
        self.assertEqual(query.call_args_list[1:7], statements)
        self.assertEqual(snapshot, dict(row_counts={k: i for i, k in enumerate(tables)},
            table_checksums={k: str(1000 + i) for i, k in enumerate(tables)},
            migrations='ledger', triggers='triggers', routines='routines'))

    def test_malformed_inventory_or_partial_results_fail_closed(self):
        good = 'dnr.a\t1\ndnr.b\t2'
        for names in ('', 'a\na', '__', 'a\ninvalid`name', 'a\nb;'):
            with self.subTest(names=names), patch.object(deployment_backup, 'query', side_effect=[names]), \
                    self.assertRaises(ValueError):
                deployment_backup.fingerprint('fixture')
        for invalid in ('', 'dnr.a\t1', good + '\ndnr.c\t3', 'dnr.b\t2\ndnr.a\t1',
                        'dnr.a\t1\ndnr.a\t2', 'dnr.a\tNULL\ndnr.b\t1', good + '\t3', good + 'x'):
            for prior in ([], [good]):
                with self.subTest(invalid=invalid, prior=prior), \
                        patch.object(deployment_backup, 'query', side_effect=['a\nb', *prior, invalid]), \
                        self.assertRaises(ValueError):
                    deployment_backup.fingerprint('fixture')
        failure = subprocess.CalledProcessError(1, ['mysql'])
        with patch.object(deployment_backup, 'query', side_effect=['a\nb', good, failure]) as query, \
                self.assertRaises(subprocess.CalledProcessError):
            deployment_backup.fingerprint('fixture')
        self.assertEqual(query.call_count, 3)


class IntegrationGroups(unittest.TestCase):
    def test_discovery_is_an_exact_ordered_partition(self):
        runner = ['sh', 'scripts/run_integration_tests.sh', 'list']
        def suites(*group):
            return subprocess.check_output([*runner, *group], cwd=ROOT, text=True).splitlines()
        all_files, database, storage = suites(), suites('database'), suites('storage')
        expected = {str(p.relative_to(ROOT)) for pattern in ('*_integration_test.php', 'integration_*_test.php')
                    for p in (ROOT / 'tests').glob(pattern)}
        self.assertEqual(sorted(database + storage), sorted(expected))
        self.assertEqual(set(all_files), expected)
        self.assertEqual(storage, ['tests/database_backup_integration_test.php',
                                   'tests/file_storage_maintenance_integration_test.php',
                                   'tests/persistent_file_storage_integration_test.php'])
        self.assertEqual(database, [f for f in all_files if f not in storage])
        self.assertEqual(database[0], 'tests/speaker_deployment_integration_test.php')
        self.assertNotEqual(subprocess.run([*runner, 'typo'], cwd=ROOT, capture_output=True).returncode, 0)


class Downloads(unittest.TestCase):
    def test_only_temporary_index_failures_can_select_another_mirror(self):
        command = ['sudo', 'apt-get', '-o', 'APT::Update::Error-Mode=any', 'update']
        for reason, status in ((b'503 Service Unavailable', 75), (b'GPG error: bad signature', 1),
                               (b'403 Forbidden', 1), (b'unknown error', 1)):
            failure = subprocess.CompletedProcess(command, 1, b'', reason)
            with self.subTest(reason=reason), patch.object(ci_fetch, 'fetch', return_value=failure), \
                    patch('sys.stderr'), patch('sys.stdout'):
                self.assertEqual(ci_fetch.main(command), status)

    def test_only_transient_downloads_retry_and_attempts_are_bounded(self):
        command = ['docker', 'pull', 'fixture']
        ok = subprocess.CompletedProcess(command, 0, b'ok', b'')
        for message in (b'TLS handshake timeout', b'503 Service Unavailable',
                        b'File has unexpected size (111 != 222). Mirror sync in progress?'):
            error = subprocess.CompletedProcess(command, 1, b'', message)
            for last in (error, ok):
                with self.subTest(message=message, result=last.returncode), \
                        patch.object(subprocess, 'run', side_effect=[error, error, last]) as execute, \
                        patch.object(ci_fetch.time, 'sleep') as sleep, patch('sys.stderr'):
                    self.assertIs(ci_fetch.fetch(command), last)
                    self.assertEqual(execute.call_count, 3)
                    self.assertEqual(sleep.call_args_list, [call(5), call(10)])
        for message in (b'401 unauthorized', b'denied', b'invalid signature', b'Hash Sum mismatch',
                        b'certificate expired', b'digest mismatch', b'unknown error'):
            error = subprocess.CompletedProcess(command, 1, b'', message + (b'' if message == b'unknown error' else b'\ni/o timeout'))
            with self.subTest(message=message), patch.object(subprocess, 'run', side_effect=[error]):
                self.assertIs(ci_fetch.fetch(command), error)
        for command in (['docker', 'push', 'image'], ['sh', 'scripts/migrate.sh'], ['sudo', 'apt-get', 'install', 'anything']):
            with self.assertRaises(ValueError), patch.object(subprocess, 'run') as execute:
                ci_fetch.main(command)
            execute.assert_not_called()


class CandidateBuilds(unittest.TestCase):
    def build(self, folder, error):
        # Neither worker can finish unless the other has started. No Docker
        # daemon, registry, release directory or actual Git ref is used.
        (folder / 'scripts').symlink_to(ROOT / 'scripts')
        (folder / 'VERSION').write_text('1.2.3\n')
        git = folder / 'git'
        git.write_text('''#!/bin/sh
if [ "$1" = show ]; then echo "2026-11-18T13:00:00+00:00"; else echo "$GITHUB_SHA"; fi
''')
        docker = folder / 'docker'
        docker.write_text('''#!/bin/sh
set -eu
for arg do image=$arg; done
repo=${image%:*}
kind=${repo##*/}
echo "$1 $kind" >> log
case "$1" in
    manifest)
        if [ "$kind" = app ] || [ "$kind" = bridge ]; then
            touch "$kind"
            i=0
            until [ -f bridge ] && [ -f app ]; do
                i=$((i+1)); [ "$i" -lt 100 ] || exit 1; sleep 0.05
            done
        fi
        if [ "$ERROR" = registry ] && [ "$kind" = app ]; then echo "unauthorized: manifest not found" >&2; exit 1; fi
        if [ "$kind" = bridge ] && [ -f interrupted ]; then
            case "$ERROR" in
                published) exit 0 ;;
                unavailable) echo "unauthorized" >&2; exit 1 ;;
            esac
        fi
        if [ "$kind" = bridge ]; then echo "no such manifest: $image" >&2; exit 1; fi ;;
    build) [ "$ERROR" != build ] ;;
    push)
        case "$ERROR" in
            interrupted|persistent|published|unavailable)
                if [ "$ERROR" = interrupted ] && [ -f interrupted ]; then exit 0; fi
                touch interrupted
                echo 'failed to copy: failed to do request: Put "https://ghcr.io/v2/example/dnr/bridge/blobs/upload/fixture": write tcp: use of closed network connection' >&2
                exit 1 ;;
            push) exit 1 ;;
        esac ;;
    pull) [ "$ERROR" != "$kind" ] ;;
    inspect)
        case "$3" in
            *RepoDigests*) if [ "$ERROR" = digest ]; then repo=wrong; fi
                           printf '%s@sha256:%064d\\n' "$repo" 1 ;;
            *) if [ "$ERROR" = label ]; then exit 1; fi
               echo "$GITHUB_SHA 1.2.3 linux/amd64" ;;
        esac ;;
    *) exit 1 ;;
esac
''')
        for exe in (git, docker):
            exe.chmod(0o700)
        env = dict(os.environ, GITHUB_REPOSITORY='Example/DNR', GITHUB_SHA='a' * 40,
                   PATH=str(folder) + os.pathsep + os.environ['PATH'], ERROR=error)
        return subprocess.run(['sh', 'scripts/build_release_images.sh'], cwd=folder, env=env,
                              capture_output=True, text=True, timeout=20)

    def test_interrupted_upload_retries_once_only_when_tag_is_still_missing(self):
        for error, pushes in (('interrupted', 2), ('persistent', 2), ('published', 1), ('unavailable', 1), ('push', 1)):
            with self.subTest(error=error), tempfile.TemporaryDirectory() as directory:
                folder = Path(directory)
                result = self.build(folder, error)
                log = (folder / 'log').read_text().splitlines()
                self.assertEqual(log.count('push bridge'), pushes, result.stderr)
                self.assertEqual(log.count('manifest bridge'), 1 if error == 'push' else 2)
                self.assertEqual(result.returncode == 0, error == 'interrupted', result.stderr)
                self.assertEqual('Temporary registry transfer failure for ' in result.stderr, error == 'persistent')
                self.assertNotIn('/blobs/upload/', result.stderr)
                self.assertEqual((folder / 'release/images.json').exists(), error == 'interrupted')

    def test_workers_overlap_and_both_must_succeed(self):
        for error in ('', 'build', 'push', 'bridge', 'app', 'registry', 'digest', 'label'):
            with self.subTest(error=error), tempfile.TemporaryDirectory() as directory:
                folder = Path(directory)
                result = self.build(folder, error)
                self.assertEqual(result.returncode == 0, not error, result.stderr)
                inventory = folder / 'release/images.json'
                self.assertEqual(inventory.exists(), not error)
                self.assertEqual((folder / 'release/images.env').exists(), not error)
                log = (folder / 'log').read_text().splitlines()
                self.assertNotIn('push app', log)
                if not error:
                    self.assertEqual(set(json.loads(inventory.read_text())), {'app', 'bridge', 'database', 'ingress', 'scanner'})
                    self.assertEqual(log.count('push bridge'), 1)
                    self.assertEqual(sum(row.startswith('pull ') for row in log), 5)


if __name__ == '__main__':
    unittest.main()
