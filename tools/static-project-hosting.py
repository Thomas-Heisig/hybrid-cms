#!/usr/bin/env python3
"""Operator-only, immutable public static application releases. No code execution."""
from __future__ import annotations

import argparse
import hashlib
import json
import os
import re
import shutil
import stat
import tempfile
import zipfile
from pathlib import Path, PurePosixPath
from urllib.parse import urlsplit

MAX_FILES = 4000
MAX_FILE_BYTES = 64 * 1024**2
MAX_TOTAL_BYTES = 512 * 1024**2
ALLOWED_SUFFIXES = {'.html', '.htm', '.css', '.js', '.mjs', '.json', '.webmanifest',
                    '.txt', '.xml', '.png', '.jpg', '.jpeg', '.gif', '.webp', '.avif',
                    '.ico', '.svg', '.woff', '.woff2', '.ttf', '.otf', '.mp3', '.ogg',
                    '.wav', '.mp4', '.webm', '.wasm'}
RESERVED = {'private', 'secret', 'secrets', 'config', 'credentials', 'backup', 'backups',
            'node_modules', 'vendor', 'sessions', 'database', 'databases', 'uploads'}
SEGMENT = re.compile(r'[A-Za-z0-9][A-Za-z0-9_.-]{0,127}\Z')
DIGEST = re.compile(r'[0-9a-f]{64}\Z')


def require(condition, message):
    if not condition:
        raise ValueError(message)


def is_link(path: Path) -> bool:
    return path.is_symlink() or bool(getattr(path, 'is_junction', lambda: False)())


def origin(value: str) -> str:
    p = urlsplit(value)
    host = p.hostname or ''
    require(p.scheme == 'https' and p.netloc == host and '.' in host and
            len(host) <= 253 and all(re.fullmatch(r'[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?', x) for x in host.split('.'))
            and not host.split('.')[-1].isdigit() and p.path in ('', '/') and not p.query and not p.fragment,
            'An explicit HTTPS hostname without port, path or credentials is required.')
    return 'https://' + host


def safe_path(name: str) -> str:
    require(isinstance(name, str) and len(name) <= 512 and '\\' not in name, 'Invalid package path')
    parts = name.split('/')
    require(len(parts) <= 16 and all(SEGMENT.fullmatch(p) and not p.endswith('.') and
                                    p.lower() not in RESERVED and not p.lower().split('.')[0] in
                                    {'con','prn','aux','nul',*(f'com{i}' for i in range(1,10)),*(f'lpt{i}' for i in range(1,10))}
                                    for p in parts), 'Unsafe or private package path')
    return name


def valid_file(name: str) -> str:
    name = safe_path(name)
    require(PurePosixPath(name).stem.lower() not in RESERVED, 'Private package filename')
    require(PurePosixPath(name).suffix.lower() in ALLOWED_SUFFIXES, 'Unsupported public file type')
    # Reject common server-executable suffixes even as a double extension.
    require(not any(re.search(r'\.(?:php[0-9]*|phtml|phar|cgi|pl|py|asp|aspx|jsp|sql|ini|env|bak|pem|key)(?:\.|$)', p, re.I)
                    for p in name.split('/')), 'Executable or sensitive package file')
    return name


def canonical(entries):
    return (json.dumps(entries, sort_keys=True, separators=(',', ':'), ensure_ascii=True) + '\n').encode()


def inspect_and_copy(source: Path, dest: Path | None = None):
    """Hash exactly the bytes read and optionally materialize them once."""
    require(not is_link(source), 'Source may not be a symbolic link')
    entries, seen, directories = {}, set(), {}
    total = 0

    def add(name, size, reader):
        nonlocal total
        name = valid_file(name)
        folded = name.casefold()
        parents = [str(p) for p in PurePosixPath(name).parents if str(p) != '.']
        require(folded not in seen and folded not in directories and not ({p.casefold() for p in parents} & seen), 'Conflicting package paths')
        require(all(directories.get(p.casefold(), p) == p for p in parents), 'Conflicting directory capitalization')
        seen.add(folded)
        directories.update({p.casefold(): p for p in parents})
        require(len(entries) < MAX_FILES and 0 <= size <= MAX_FILE_BYTES and total + size <= MAX_TOTAL_BYTES,
                'Package exceeds configured limits')
        total += size
        h = hashlib.sha256()
        copied = 0
        target = None
        if dest is not None:
            path = dest / name
            path.parent.mkdir(parents=True, exist_ok=True)
            target = path.open('xb')
        try:
            while b := reader.read(1024 * 1024):
                copied += len(b)
                require(copied <= size, 'Package entry size changed')
                h.update(b)
                if target is not None:
                    target.write(b)
        finally:
            if target is not None:
                target.close()
        require(copied == size, 'Package entry size changed')
        entries[name] = {'size': copied, 'sha256': h.hexdigest()}

    if source.is_dir():
        for path in sorted(source.rglob('*')):
            name = path.relative_to(source).as_posix()
            safe_path(name)
            mode = path.lstat().st_mode
            require(not is_link(path) and not stat.S_ISLNK(mode), 'Symbolic links are not permitted')
            if stat.S_ISDIR(mode):
                continue
            require(stat.S_ISREG(mode), 'Only regular files are permitted')
            with path.open('rb') as f:
                require(stat.S_ISREG(os.fstat(f.fileno()).st_mode), 'File changed during inspection')
                add(name, os.fstat(f.fileno()).st_size, f)
        package_kind = 'directory'
    else:
        require(source.is_file() and source.suffix.lower() == '.zip', 'Source must be a public build directory or ZIP')
        require(source.stat().st_size <= MAX_TOTAL_BYTES, 'ZIP exceeds package size limit')
        with zipfile.ZipFile(source) as archive:
            require(len(archive.infolist()) <= MAX_FILES * 2, 'Too many ZIP entries')
            names = set()
            for item in archive.infolist():
                require(item.orig_filename == item.filename, 'Noncanonical ZIP entry name')
                name = item.filename.rstrip('/') if item.is_dir() else item.filename
                safe_path(name)
                require(name.casefold() not in names, 'Duplicate ZIP entry')
                names.add(name.casefold())
                mode = (item.external_attr >> 16) & 0xFFFF
                require(stat.S_IFMT(mode) in (0, stat.S_IFDIR if item.is_dir() else stat.S_IFREG), 'Nonregular ZIP entry')
                require(not item.flag_bits & 1, 'Encrypted ZIP entries not permitted')
                if item.is_dir():
                    continue
                with archive.open(item) as f:
                    add(name, item.file_size, f)
        package_kind = 'zip'
    require('index.html' in entries, 'Public package must contain index.html at its root')
    return package_kind, dict(sorted(entries.items()))


def package_digest(source: Path, package_kind: str, entries: dict) -> str:
    if package_kind == 'zip':
        # The approved ZIP is bounded separately; read in blocks without the per-entry limit.
        h = hashlib.sha256()
        size = 0
        with source.open('rb') as f:
            while b := f.read(1024 * 1024):
                size += len(b)
                require(size <= MAX_TOTAL_BYTES, 'ZIP exceeds package size limit')
                h.update(b)
        return h.hexdigest()
    return hashlib.sha256(canonical(entries)).hexdigest()


def inspect(source):
    require(not is_link(source), 'Source may not be a symbolic link')
    before = package_digest(source, 'zip', {}) if source.is_file() else None
    kind, entries = inspect_and_copy(source)
    sha = package_digest(source, kind, entries)
    require(before is None or before == sha, 'ZIP changed during inspection')
    return {'package_kind': kind, 'approved_sha256': sha, 'files': len(entries),
            'bytes': sum(x['size'] for x in entries.values()), 'entries': entries}


def stage(source: Path, root: Path, approved: str, app_origin: str, cms_origin: str):
    require(DIGEST.fullmatch(approved), 'Expected SHA-256 approval is required')
    app, cms = origin(app_origin), origin(cms_origin)
    require(app != cms, 'Project must use a separate HTTPS origin from the CMS')
    require(not is_link(root) and root.is_dir(), 'Use a pre-created dedicated deployment root')
    root = root.resolve()
    source = source.absolute()
    if source.is_dir():
        require(not root.is_relative_to(source.resolve()) and not source.resolve().is_relative_to(root), 'Source and release roots must be disjoint')
    releases = root / 'releases'
    require(not is_link(releases), 'Unsafe release directory')
    releases.mkdir(exist_ok=True)
    require(releases.is_dir(), 'Unsafe release directory')
    final = releases / approved
    require(not final.exists() and not is_link(final), 'Release already exists; verify it instead')
    tmp = Path(tempfile.mkdtemp(prefix='.stage-', dir=releases))
    try:
        public = tmp / 'public'
        public.mkdir()
        if source.is_file():
            require(not is_link(source) and source.suffix.lower() == '.zip', 'Source ZIP must be a regular file')
            # Keep the approved original outside the hosted document root for future verification.
            require(source.stat().st_size <= MAX_TOTAL_BYTES, 'ZIP exceeds package size limit')
            archive = tmp / 'source.zip'
            with source.open('rb') as src, archive.open('xb') as dst:
                count = 0
                while chunk := src.read(1024 * 1024):
                    count += len(chunk)
                    require(count <= MAX_TOTAL_BYTES, 'ZIP exceeds package size limit')
                    dst.write(chunk)
            require(package_digest(archive, 'zip', {}) == approved, 'ZIP differs from approved digest')
            source = archive
        kind, entries = inspect_and_copy(source, public)
        actual = package_digest(source, kind, entries)
        require(actual == approved, 'Package differs from approved digest')
        manifest = {'schema': 1, 'package_kind': kind, 'approved_sha256': approved,
                    'project_origin': app, 'cms_origin': cms, 'entries': entries}
        (tmp / 'manifest.json').write_bytes(canonical(manifest))
        verify(tmp, approved)
        os.rename(tmp, final)
        return final
    finally:
        if tmp.exists():
            shutil.rmtree(tmp)


def verify(release: Path, approved: str):
    require(DIGEST.fullmatch(approved), 'Invalid release digest')
    require(release.is_dir() and not is_link(release), 'Release directory missing or unsafe')
    manifest_file = release / 'manifest.json'
    require(manifest_file.is_file() and not is_link(manifest_file) and manifest_file.stat().st_size <= 4 * 1024**2,
            'Manifest missing or unsafe')
    manifest = json.loads(manifest_file.read_bytes())
    require(set(manifest) == {'schema','package_kind','approved_sha256','project_origin','cms_origin','entries'} and
            manifest['schema'] == 1 and manifest['package_kind'] in ('directory','zip') and
            manifest['approved_sha256'] == approved and origin(manifest['project_origin']) != origin(manifest['cms_origin']),
            'Release manifest invalid')
    kind, entries = inspect_and_copy(release / 'public')
    require(entries == manifest['entries'], 'Release file integrity mismatch')
    if manifest['package_kind'] == 'directory':
        require(hashlib.sha256(canonical(entries)).hexdigest() == approved, 'Release digest mismatch')
    else:
        archive = release / 'source.zip'
        require(archive.is_file() and not is_link(archive) and package_digest(archive, 'zip', {}) == approved, 'Approved ZIP missing or altered')
        require(inspect_and_copy(archive)[1] == entries, 'Released content differs from approved ZIP')
    return manifest


def activate(root: Path, approved: str):
    """Explicit host operation; previous immutable releases remain for rollback."""
    require(os.name != 'nt', 'On Windows, switch the isolated host document root to the verified release manually')
    require(not is_link(root) and root.is_dir(), 'Invalid deployment root')
    require(DIGEST.fullmatch(approved), 'Invalid release digest')
    require(not is_link(root / 'releases'), 'Unsafe release directory')
    verify(root / 'releases' / approved, approved)
    current = root / 'current'
    require(not current.exists() or current.is_symlink(), 'Refusing to overwrite an existing non-link path')
    if current.is_symlink():
        link = os.readlink(current)
        require(re.fullmatch(r'releases/[0-9a-f]{64}/public', link), 'Refusing to replace foreign current link')
    # New link is constructed in private staging, then atomically swapped on same filesystem.
    with tempfile.TemporaryDirectory(prefix='.switch-', dir=root) as temp:
        ptr = Path(temp) / 'current'
        ptr.symlink_to('releases/' + approved + '/public', target_is_directory=True)
        os.replace(ptr, current)
    return current


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    sub = parser.add_subparsers(dest='command', required=True)
    p = sub.add_parser('inspect'); p.add_argument('source', type=Path)
    p = sub.add_parser('stage'); p.add_argument('source', type=Path); p.add_argument('root', type=Path)
    p.add_argument('--approved-sha256', required=True); p.add_argument('--project-origin', required=True); p.add_argument('--cms-origin', required=True)
    for cmd in ('verify','activate'):
        p = sub.add_parser(cmd); p.add_argument('root', type=Path); p.add_argument('sha256')
    args = parser.parse_args()
    try:
        if args.command == 'inspect':
            data = inspect(args.source)
            print(json.dumps(data, indent=2, sort_keys=True))
        elif args.command == 'stage':
            print(stage(args.source, args.root, args.approved_sha256, args.project_origin, args.cms_origin))
        elif args.command == 'verify':
            require(DIGEST.fullmatch(args.sha256), 'Invalid release digest')
            data = verify(args.root / 'releases' / args.sha256, args.sha256)
            print(json.dumps({'verified': True, 'approved_sha256': data['approved_sha256'], 'files': len(data['entries'])}))
        else:
            print(activate(args.root, args.sha256))
    except (ValueError, OSError, zipfile.BadZipFile, RuntimeError) as error:
        parser.exit(1, 'Rejected: ' + str(error) + '\n')


if __name__ == '__main__':
    main()
