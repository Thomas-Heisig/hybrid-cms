#!/usr/bin/env python3
import importlib.util
import os
import tempfile
import unittest
import zipfile
from pathlib import Path

spec = importlib.util.spec_from_file_location('hosting', Path(__file__).resolve().parents[1] / 'tools/static-project-hosting.py')
h = importlib.util.module_from_spec(spec)
spec.loader.exec_module(h)


class StaticHosting(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.root = Path(self.temp.name)
        self.src = self.root / 'build'
        self.host = self.root / 'host'
        self.src.mkdir()
        self.host.mkdir()
        (self.src / 'index.html').write_text('<h1>Public app</h1>', encoding='utf-8')
        (self.src / 'app.js').write_text('console.log(1)', encoding='utf-8')

    def tearDown(self):
        self.temp.cleanup()

    def stage(self, source=None, digest=None, app='https://app.example.org'):
        source = self.src if source is None else source
        digest = h.inspect(source)['approved_sha256'] if digest is None else digest
        return h.stage(source, self.host, digest, app, 'https://cms.example.org')

    def test_build_integrity_and_rollback(self):
        first = self.stage()
        self.assertEqual(h.verify(first, first.name)['entries']['index.html']['size'], 19)
        (self.src / 'app.js').write_text('console.log(2)', encoding='utf-8')
        second = self.stage()
        self.assertNotEqual(first, second)
        if os.name != 'nt':
            h.activate(self.host, first.name)
            self.assertEqual((self.host / 'current' / 'app.js').read_text(), 'console.log(1)')
            h.activate(self.host, second.name)
            self.assertEqual((self.host / 'current' / 'app.js').read_text(), 'console.log(2)')
            h.activate(self.host, first.name)
            self.assertEqual((self.host / 'current' / 'app.js').read_text(), 'console.log(1)')
        (second / 'public' / 'app.js').write_text('tamper', encoding='utf-8')
        with self.assertRaises(ValueError):
            h.verify(second, second.name)

    def test_zip_original_and_private_manifest(self):
        package = self.root / 'site.zip'
        with zipfile.ZipFile(package, 'w') as z:
            z.write(self.src / 'index.html', 'index.html')
            z.write(self.src / 'app.js', 'app.js')
        release = self.stage(package)
        self.assertTrue((release / 'source.zip').is_file())
        self.assertEqual(set(x.name for x in (release / 'public').iterdir()), {'index.html','app.js'})
        h.verify(release, release.name)
        (release / 'source.zip').write_bytes(b'tamper')
        with self.assertRaises(ValueError):
            h.verify(release, release.name)

    def test_deny_unsafe_sources(self):
        for name in ('evil.php', 'foo.php.html', '.htaccess', '.env', 'auth.sql', 'backup.json.bak'):
            path = self.src / name
            path.write_text('private', encoding='utf-8')
            with self.assertRaises(ValueError):
                h.inspect(self.src)
            path.unlink()
        if os.name != 'nt':
            (self.src / 'link.txt').symlink_to(self.src / 'index.html')
            with self.assertRaises(ValueError):
                h.inspect(self.src)
        for index, name in enumerate(('../outside.html', '/absolute.js', 'private/a.json', 'x\\y.js', 'INDEX.HTML')):
            package = self.root / f'bad{index}.zip'
            with zipfile.ZipFile(package, 'w') as z:
                z.writestr('index.html', 'ok')
                z.writestr(name.replace('\\', '/'), 'bad')
            if '\\' in name:
                # Preserve raw ZIP name bytes; Python normalizes host separators on Windows.
                package.write_bytes(package.read_bytes().replace(name.replace('\\', '/').encode(), name.encode()))
            with self.subTest(name=name), self.assertRaises(ValueError):
                h.inspect(package)
        self.assertFalse((self.root / 'outside.html').exists())

    def test_no_activation_without_approval_or_same_origin(self):
        with self.assertRaises(ValueError):
            self.stage(digest='0'*64)
        with self.assertRaises(ValueError):
            self.stage(app='https://cms.example.org')
        self.assertEqual(list((self.host / 'releases').iterdir()), [])
        self.assertFalse((self.host / 'current').exists())
        if os.name != 'nt':
            release = self.stage()
            (self.host / 'current').mkdir()
            with self.assertRaises(ValueError):
                h.activate(self.host, release.name)


if __name__ == '__main__':
    unittest.main()
