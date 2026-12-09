from contextlib import redirect_stdout
import errno
from http.client import IncompleteRead, RemoteDisconnected
import io
import json
from pathlib import Path
import socket
import ssl
import sys
import unittest
from unittest.mock import call, patch
from urllib.error import HTTPError, URLError

sys.path.insert(0, str(Path(__file__).resolve().parent.parent / 'scripts'))
from deployment_retention_storage import Registry, metadata

HOST = 'ghcr.io'
REPO = 'beneliath/dnr/database'
RAW = b'{"schemaVersion":2}'
DIGEST = 'sha256:' + metadata(RAW)['sha256']


class Response(io.BytesIO):
    def __init__(self, body, headers=None):
        super().__init__(body)
        self.headers = headers or {}


class InterruptedResponse(Response):
    def __init__(self, partial, failure):
        super().__init__(partial)
        self.failure = failure
        self.started = False

    def read(self, size=-1):
        if self.started:
            raise self.failure
        self.started = True
        return super().read(size)


class RegistryDownloadTest(unittest.TestCase):
    def setUp(self):
        self.registry = Registry()
        self.registry.tokens[HOST, REPO] = 'private-token'
        self.log = io.StringIO()
        self.enterContext(redirect_stdout(self.log))
        self.sleep = self.enterContext(patch('deployment_retention_storage.time.sleep'))

    def manifest(self):
        return self.registry.manifest(HOST, REPO, DIGEST)

    def test_tls_timeout_during_token_fetch_retries_authentication_and_manifest(self):
        self.registry.tokens.clear()
        token = Response(b'{"token":"private-token"}')
        manifest = Response(RAW)
        with patch('deployment_retention_storage.request.urlopen', side_effect=[
                URLError(TimeoutError('_ssl.c: handshake timed out')), token, manifest]) as opening:
            self.assertEqual(self.manifest(), (RAW, json.loads(RAW)))
        self.assertEqual(opening.call_count, 3)
        self.sleep.assert_called_once_with(5)
        self.assertTrue(token.closed and manifest.closed)
        self.assertIn('timeout; attempt 2/4', self.log.getvalue())
        self.assertNotIn('private-token', self.log.getvalue())

    def test_transient_transport_and_http_errors_retry(self):
        failures = [
            TimeoutError(), URLError(ConnectionResetError(errno.ECONNRESET, 'reset')),
            URLError(socket.gaierror(socket.EAI_AGAIN, 'temporary lookup failure')),
            OSError(errno.ENETUNREACH, 'unreachable'), RemoteDisconnected(),
            ssl.SSLEOFError(), IncompleteRead(b'private response', 20),
        ]
        failures += [HTTPError('https://private-url/?signed-secret', code, 'error', {}, io.BytesIO())
                     for code in (408, 429, 500, 502, 503, 504)]
        for failure in failures:
            with self.subTest(failure=type(failure).__name__, status=getattr(failure, 'code', None)):
                self.sleep.reset_mock()
                with patch.object(self.registry, 'get', side_effect=[failure, Response(RAW)]) as get:
                    self.assertEqual(self.manifest()[0], RAW)
                self.assertEqual(get.call_count, 2)
                self.sleep.assert_called_once_with(5)
        self.assertNotIn('signed-secret', self.log.getvalue())
        self.assertNotIn('private response', self.log.getvalue())

    def test_permanent_errors_fail_without_transport_retries(self):
        failures = [
            URLError(ssl.SSLCertVerificationError(1, 'certificate invalid')),
            ssl.SSLError(1, 'protocol error'),
            URLError(socket.gaierror(socket.EAI_NONAME, 'unknown hostname')),
            OSError(errno.ENOSPC, 'disk full'),
            HTTPError('https://private-url', 401, 'unauthorized', {}, io.BytesIO()),
            HTTPError('https://private-url', 403, 'forbidden', {}, io.BytesIO()),
            HTTPError('https://private-url', 404, 'not found', {}, io.BytesIO()),
            HTTPError('https://private-url', 501, 'not implemented', {}, io.BytesIO()),
        ]
        for failure in failures:
            with self.subTest(failure=type(failure).__name__, status=getattr(failure, 'code', None)):
                with patch.object(self.registry, 'get', side_effect=failure) as get:
                    with self.assertRaises(type(failure)):
                        self.manifest()
                get.assert_called_once()
        self.sleep.assert_not_called()

    def test_retries_stop_after_four_attempts_and_report_exhaustion(self):
        failure = URLError(TimeoutError('timed out'))
        with patch.object(self.registry, 'get', side_effect=failure) as get:
            with self.assertRaises(URLError):
                self.manifest()
        self.assertEqual(get.call_count, 4)
        self.assertEqual(self.sleep.call_args_list, [call(5), call(15), call(30)])
        self.assertIn('exhausted 4 attempts', self.log.getvalue())

    def test_retry_after_is_bounded(self):
        for value, delay in [('40', 40), ('3600', 60), ('-1', 5), ('invalid', 5)]:
            with self.subTest(retry_after=value):
                self.sleep.reset_mock()
                failure = HTTPError('https://private-url', 429, 'busy', {'Retry-After': value}, io.BytesIO())
                with patch.object(self.registry, 'get', side_effect=[failure, Response(RAW)]):
                    self.manifest()
                self.sleep.assert_called_once_with(delay)

    def test_existing_one_time_authentication_refresh_is_preserved(self):
        with patch('deployment_retention_storage.request.urlopen', side_effect=[
                HTTPError('https://private-url', 401, 'expired', {}, io.BytesIO()),
                Response(b'{"token":"new-private-token"}'), Response(RAW)]) as opening:
            self.assertEqual(self.manifest()[0], RAW)
        self.assertEqual(opening.call_count, 3)
        self.assertEqual(self.registry.tokens[HOST, REPO], 'new-private-token')
        self.sleep.assert_not_called()

    def test_repeated_authentication_rejection_does_not_start_transport_retries(self):
        with patch('deployment_retention_storage.request.urlopen', side_effect=[
                HTTPError('https://private-url', 401, 'expired', {}, io.BytesIO()),
                Response(b'{"token":"new-private-token"}'),
                HTTPError('https://private-url', 401, 'unauthorized', {}, io.BytesIO())]) as opening:
            with self.assertRaises(HTTPError):
                self.manifest()
        self.assertEqual(opening.call_count, 3)
        self.sleep.assert_not_called()

    def test_truncated_manifest_response_restarts_and_verifies_digest(self):
        with patch.object(self.registry, 'get', side_effect=[
                Response(RAW[:4], {'Content-Length': str(len(RAW))}), Response(RAW)]) as get:
            self.assertEqual(self.manifest()[0], RAW)
        self.assertEqual(get.call_count, 2)
        self.sleep.assert_called_once_with(5)

    def test_complete_manifest_with_wrong_checksum_is_not_retried(self):
        with patch.object(self.registry, 'get', return_value=Response(b'corrupt')) as get:
            with self.assertRaisesRegex(ValueError, 'checksum'):
                self.manifest()
        get.assert_called_once()
        self.sleep.assert_not_called()

    def test_interrupted_blob_restarts_without_appending_or_retaining_old_bytes(self):
        for interrupted in [
                InterruptedResponse(b'long partial contents from first attempt', ConnectionResetError(errno.ECONNRESET, 'reset')),
                InterruptedResponse(b'partial', TimeoutError()), Response(b'short')]:
            with self.subTest(response=type(interrupted).__name__):
                self.sleep.reset_mock()
                with io.BytesIO() as handle, patch.object(self.registry, 'get', side_effect=[
                        interrupted, Response(RAW)]) as get:
                    self.registry.blob(HOST, REPO, DIGEST, handle, len(RAW))
                    self.assertEqual(handle.getvalue(), RAW)
                self.assertEqual(get.call_count, 2)
                self.assertTrue(interrupted.closed)
                self.sleep.assert_called_once_with(5)


if __name__ == '__main__':
    unittest.main()
