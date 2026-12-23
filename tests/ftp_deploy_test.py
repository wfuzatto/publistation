from __future__ import annotations

import sys
import unittest
import io
import posixpath
import base64
from pathlib import Path
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'bin'))
import ftp_deploy


class RuntimeKeyTests(unittest.TestCase):
    def test_guarded_runtime_configuration_roundtrips(self) -> None:
        env = b'APP_KEY="' + b'a' * 64 + b'"\nDB_PASSWORD="qa-password"\n'
        config = ftp_deploy.runtime_php(env)
        self.assertIn(b'http_response_code(404)', config)
        self.assertNotIn(b'qa-password', config)
        self.assertEqual(ftp_deploy.env_value(ftp_deploy.config_as_env(config), 'APP_KEY'), 'a' * 64)
        backup = ftp_deploy.protected_backup(env)
        self.assertIn(b'exit; __halt_compiler()', backup)
        self.assertEqual(base64.b64decode(backup.splitlines()[1]), env)

    def test_worker_token_is_stable_and_scoped(self) -> None:
        self.assertEqual(ftp_deploy.worker_token('qa-password'), ftp_deploy.worker_token('qa-password'))
        self.assertNotEqual(ftp_deploy.worker_token('qa-password'), ftp_deploy.worker_token('other-password'))
        with self.assertRaises(RuntimeError):
            ftp_deploy.worker_token('')

    def test_reuses_existing_key_when_actions_does_not_supply_one(self) -> None:
        old_key = 'c' * 64
        result = ftp_deploy.with_stable_app_key(b'APP_KEY=""\nAPP_URL="https://example.test"\n', f'APP_KEY="{old_key}"\n'.encode())
        self.assertEqual(ftp_deploy.env_value(result, 'APP_KEY'), old_key)

    def test_generates_and_persists_key_for_first_deployment(self) -> None:
        result = ftp_deploy.with_stable_app_key(b'APP_KEY=""\n', None)
        key = ftp_deploy.env_value(result, 'APP_KEY')
        self.assertEqual(len(key), 64)
        self.assertTrue(all(character in '0123456789abcdef' for character in key))

    def test_explicit_secret_takes_precedence_and_short_key_is_rejected(self) -> None:
        requested = 'a' * 64
        result = ftp_deploy.with_stable_app_key(f'APP_KEY="{requested}"\n'.encode(), f'APP_KEY="{"b" * 64}"\n'.encode())
        self.assertEqual(ftp_deploy.env_value(result, 'APP_KEY'), requested)
        with self.assertRaises(RuntimeError):
            ftp_deploy.with_stable_app_key(b'APP_KEY="short"\n', None)


class AppUrlTests(unittest.TestCase):
    def test_normalizes_http_and_bare_host_to_https(self) -> None:
        self.assertEqual(ftp_deploy.normalize_app_url('http://example.test/publistation/'), 'https://example.test/publistation')
        self.assertEqual(ftp_deploy.normalize_app_url('example.test/publistation'), 'https://example.test/publistation')

    def test_rejects_unsafe_url_components(self) -> None:
        for value in ['ftp://example.test/app', 'https://user@example.test/app', 'https://example.test/app?x=1', '']:
            with self.subTest(value=value), self.assertRaises(RuntimeError):
                ftp_deploy.normalize_app_url(value)

    def test_uses_preview_until_canonical_tls_is_available(self) -> None:
        self.assertEqual(ftp_deploy.select_app_url('https://hotel.test', 'https://preview.test', lambda _: False), 'https://preview.test')
        self.assertEqual(ftp_deploy.select_app_url('https://hotel.test', 'https://preview.test', lambda _: True), 'https://hotel.test')


class FakeFtp:
    def __init__(self) -> None:
        self.current = '/home/hotel/'
        self.directories = {'/', '/home', '/home/hotel', '/home/hotel/public_html', '/home/hotel/storage'}
        self.files: dict[str, bytes] = {}

    def pwd(self) -> str:
        return self.current

    def path(self, value: str) -> str:
        return posixpath.normpath(posixpath.join(self.current, value))

    def cwd(self, value: str) -> None:
        path = self.path(value)
        if path not in self.directories:
            raise ftp_deploy.ftplib.error_perm('550 not found')
        self.current = path + ('/' if path != '/' else '')

    def mkd(self, value: str) -> None:
        self.directories.add(self.path(value))

    def storbinary(self, command: str, stream: io.BytesIO) -> None:
        self.files[self.path(command.removeprefix('STOR '))] = stream.read()

    def delete(self, value: str) -> None:
        del self.files[self.path(value)]


class DocumentRootTests(unittest.TestCase):
    def test_discovers_only_a_directory_proven_by_https_and_restores_cwd(self) -> None:
        ftp = FakeFtp()
        def probe(_: FakeFtp, directory: str, preview: str) -> bool:
            return directory == '/home/hotel/public_html/'
        self.assertEqual(ftp_deploy.discover_document_root(ftp, '/wrong', 'https://preview.test', probe=probe), '/home/hotel/public_html/')
        self.assertEqual(ftp.pwd(), '/home/hotel/')

    def test_explicit_path_never_falls_back(self) -> None:
        ftp = FakeFtp()
        with self.assertRaises(RuntimeError):
            ftp_deploy.discover_document_root(ftp, '/wrong', 'https://preview.test', explicit=True, probe=lambda *_: False)
        self.assertEqual(ftp.pwd(), '/home/hotel/')

    def test_probe_removes_temporary_files_after_success_or_failure(self) -> None:
        ftp = FakeFtp()
        def fetch(url: str) -> tuple[int, bytes]:
            filename = url.rsplit('/', 1)[1]
            return 200, ftp.files.get(ftp.path(filename), b'')
        self.assertTrue(ftp_deploy.probe_document_root(ftp, '/home/hotel/', 'https://preview.test', fetch))
        self.assertEqual(ftp.files, {})
        with patch.object(ftp_deploy.time, 'sleep'):
            self.assertFalse(ftp_deploy.probe_document_root(ftp, '/home/hotel/', 'https://preview.test', lambda _: (403, b'')))
        self.assertEqual(ftp.files, {})

    def test_private_path_check_fails_closed_and_cleans_up(self) -> None:
        ftp = FakeFtp()
        def executed(url: str) -> tuple[int, bytes]:
            name=url.rsplit('/', 1)[1]
            source=ftp.files[ftp.path('/home/hotel/' + name)]
            return 200, source.split(b"'")[1]
        ftp_deploy.verify_private_paths(ftp, '/home/hotel/', 'https://preview.test', executed)
        self.assertEqual(ftp.files, {})
        with self.assertRaises(RuntimeError):
            ftp_deploy.verify_private_paths(ftp, '/home/hotel/', 'https://preview.test', lambda _: (200, b'<?php source'))
        self.assertEqual(ftp.files, {})
        ftp_deploy.verify_guarded_config('https://preview.test', lambda _: (404, b''))
        with self.assertRaises(RuntimeError):
            ftp_deploy.verify_guarded_config('https://preview.test', lambda _: (200, b'<?php source'))

    def test_rejects_invalid_remote_paths(self) -> None:
        for path in ['relative', '/home/../other', '//server/path', '/home/user\nQUIT']:
            with self.subTest(path=path), self.assertRaises(RuntimeError):
                ftp_deploy.remote_directory(path)


if __name__ == '__main__':
    unittest.main()
