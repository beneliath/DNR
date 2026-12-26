"""Bounded retries for transient failures in read-only CI downloads."""
import re
import subprocess
import sys
import time


TRANSIENT = re.compile(
    r'temporary failure (?:resolving|in name resolution)|connection reset by peer|'
    r'connection timed out|TLS handshake timeout|i/o timeout|use of closed network connection|\bunexpected EOF\b|'
    r'\b(?:502 Bad Gateway|503 Service Unavailable|504 Gateway Timeout)\b|'
    r'File has unexpected size .*Mirror sync in progress', re.I)
FATAL = re.compile(
    r'\b(?:401|403|unauthorized|forbidden|denied|NO_PUBKEY|BADSIG|EXPKEYSIG|GPG error)\b|'
    r'authentication required|certificate|signature|hash sum mismatch|'
    r'digest mismatch|checksum mismatch|not signed|invalid digest|verification failed', re.I)


def temporary_error(message):
    return not FATAL.search(message) and bool(TRANSIENT.search(message))


def transient(result):
    return temporary_error((result.stderr + result.stdout).decode(errors='replace'))


def interrupted_layer(message, repository):
    # Classify a failed layer transfer only. Never replay a manifest write.
    prefix = 'failed to copy: failed to do request: Put "https://ghcr.io/v2/' + repository + '/blobs/upload'
    return (message.startswith(prefix) and '\n' not in message and temporary_error(message)
            and '/manifests/' not in message)


def fetch(command, *, timeout=180):
    for attempt in range(3):
        try:
            result = subprocess.run(command, capture_output=True, timeout=timeout)
        except subprocess.TimeoutExpired as error:
            # A timed-out read never counts as a missing image or a successful pull.
            result = subprocess.CompletedProcess(command, 124, error.stdout or b'',
                                                 (error.stderr or b'') + b'\ni/o timeout')
        if result.returncode == 0:
            return result
        if attempt == 2 or not transient(result):
            return result
        print(f'Transient download failure, retry {attempt + 1}/2', file=sys.stderr)
        time.sleep(5 * (attempt + 1))


def main(command):
    manifest = len(command) == 4 and command[:3] == ['docker', 'manifest', 'inspect']
    index = command[:2] == ['sudo', 'apt-get'] and command[-3:] == ['-o', 'APT::Update::Error-Mode=any', 'update']
    if not (manifest or index or (len(command) == 3 and command[:2] == ['docker', 'pull'])):
        raise ValueError('Only registry reads and signed package index downloads can be retried')
    result = fetch(command)
    if manifest and result.returncode:
        message = result.stderr.decode(errors='replace').strip()
        # A missing manifest is the only reason to allow a new build.
        if (not FATAL.search(message) and not TRANSIENT.search(message)
                and re.fullmatch(r'(?:no such manifest|manifest unknown)(?:: [^\n]+)?', message, re.I)):
            return 44
    sys.stdout.buffer.write(result.stdout)
    sys.stderr.buffer.write(result.stderr)
    if result.returncode and transient(result):
        return 75  # Temporary failure only. An unavailable registry is never an absent tag.
    return 1 if result.returncode else 0


if __name__ == '__main__':
    if len(sys.argv) == 3 and sys.argv[1] == '--interrupted-layer':
        sys.exit(0 if interrupted_layer(sys.stdin.read().strip(), sys.argv[2]) else 1)
    sys.exit(main(sys.argv[1:]))
