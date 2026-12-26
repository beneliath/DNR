"""Private, content-bound release records. Never cache a deployment or CI approval."""
import hashlib
from importlib import metadata
import json
import os
from pathlib import Path
import sys
import tempfile


def write_json(path, value):
    path.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
    with tempfile.NamedTemporaryFile(mode='w', dir=path.parent, delete=False) as tmp:
        json.dump(value, tmp, indent=2, sort_keys=True)
        tmp.write('\n')
        tmp.flush()
        os.fsync(tmp.fileno())
    os.replace(tmp.name, path)


def read_json(path):
    try:
        result = json.loads(path.read_text())
        return result if isinstance(result, dict) else {}
    except (OSError, ValueError):
        return {}


def fingerprint(root, paths):
    digest = hashlib.sha256()
    for relative in sorted(set(paths)):
        path = root / relative
        items = sorted(path.rglob('*')) if path.is_dir() else [path]
        for item in items:
            if '__pycache__' in item.parts or item.name == '.DS_Store' or item.is_dir():
                continue
            digest.update(str(item.relative_to(root)).encode() + b'\0')
            with item.open('rb') as stream:
                digest.update(hashlib.file_digest(stream, 'sha256').digest())
    return digest.hexdigest()


def guide_proof(root, name):
    """Bind a prior successful verification to the exact inputs AND installed outputs."""
    monkey = name == 'message-monkey'
    data = 'docs/message-monkey-user-guide' if monkey else 'docs/user-manual'
    paths = ['VERSION', data, 'scripts/manual', 'scripts/build-asset-manifest.mjs']
    if monkey:
        paths += ['scripts/message-monkey-manual', 'src/templates/audience/manual-content.php',
                  'src/assets/audience-logo-transparent.svg', 'src/assets/docs/message-monkey-comprehensive-user-guide.pdf']
    else:
        paths += ['scripts/ai_help/index_comprehensive_manual.py', 'src/assets/dnr-logo.svg',
                  'src/assets/docs/moed-comprehensive-user-manual.pdf', 'src/data/ai-coach-comprehensive-manual.json']
    version = (root / 'VERSION').read_text().strip()
    report = read_json(root / data / 'build-report.json')
    verification = read_json(root / data / 'verification.json')
    quality = verification if monkey else verification.get('screenshot_quality', {})
    if (report.get('version') != version or quality.get('source_capture_dpi') != 460
            or quality.get('minimum_effective_dpi', 0) < 460):
        raise ValueError('Missing matching 460 dpi verification for ' + name)
    fonts = Path('/System/Library/Fonts/Supplemental')
    faces = ['Arial.ttf', 'Arial Bold.ttf', 'Arial Italic.ttf']
    return {'version': version, 'digest': fingerprint(root, paths), 'python': sys.version,
            'fonts': fingerprint(fonts, [name for name in faces if (fonts / name).is_file()]),
            'tools': {p: metadata.version(p) for p in ('reportlab', 'pypdf', 'lxml', 'Pillow')}}


def guide_cached(root, path, name):
    previous = read_json(path)
    if not previous:
        return False
    try:
        return previous == guide_proof(root, name)
    except (ValueError, OSError, TypeError, metadata.PackageNotFoundError):
        return False
