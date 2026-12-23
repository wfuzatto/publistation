from __future__ import annotations

import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'bin'))
import ftp_deploy


class RuntimeKeyTests(unittest.TestCase):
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


if __name__ == '__main__':
    unittest.main()
