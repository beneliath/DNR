"""Stage only the two file worker credentials. Never rotate existing credentials."""
from pathlib import Path
import argparse
import os
import re
import secrets


def prepare(directory, *, member=False):
    if directory.is_symlink() or not directory.is_dir() or directory.stat().st_mode & 0o077:
        raise ValueError('Use an existing private account or secrets directory (mode 0700)')
    paths = {}
    for role in ('file_monitor', 'file_migrator'):
        name = 'mysql_' + role
        path = directory / (name if member else name + '_password')
        if not path.exists():
            with path.open('x') as handle:
                handle.write(secrets.token_hex(32))
                handle.flush()
                os.fsync(handle.fileno())
            path.chmod(0o444)
        if path.is_symlink() or not path.is_file() or not re.fullmatch('[a-zA-Z0-9]{32,}', path.read_text().strip()):
            raise ValueError('Invalid storage worker credential')
        paths['dnr_' + name + '_password'] = path
    if len({p.read_text().strip() for p in paths.values()}) != 2:
        raise ValueError('Storage credentials must be distinct')
    return paths


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('directory', type=Path)
    parser.add_argument('--member', action='store_true')
    args = parser.parse_args()
    os.umask(0o077)
    prepare(args.directory, member=args.member)
    print('Storage worker credentials ready.')
