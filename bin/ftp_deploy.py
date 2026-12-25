#!/usr/bin/env python3
"""Publish the PubliStation runtime over plain FTP, with backups and read-back checks."""
from __future__ import annotations

import argparse
import base64
import ftplib
import hashlib
import hmac
import io
import json
import os
import secrets
import http.client
import ssl
import time
from pathlib import Path, PurePosixPath
from datetime import datetime, timezone
from urllib.parse import urlsplit, urlunsplit
from urllib.error import HTTPError, URLError
from urllib.request import Request, urlopen

ROOT = Path(__file__).resolve().parents[1]
RUNTIME_FILES = [
    Path(".htaccess"),
    Path("storage/.htaccess"),
    Path("data/municipalities.csv"),
    Path("data/LICENSE-municipalities.txt"),
    Path("app/bootstrap.php"),
    Path("app/ai_migrations.php"),
    Path("app/ai_providers.php"),
    Path("app/ai_campaigns.php"),
    Path("app/ai_actions.php"),
    Path("app/ai_studio.php"),
    Path("app/campaigns.php"),
    Path("app/landing_ai.php"),
    Path("app/production_smoke.php"),
    Path("app/zapapi_sync.php"),
    Path("app/opportunity.php"),
    Path("app/radar_discovery.php"),
    Path("app/radar_panel.php"),
    Path("app/worker.php"),
    Path("app/pages.php"),
    Path("app/city_census_panel.php"),
    Path("app/opportunity_table.php"),
    Path("app/public_landing.php"),
    Path("assets/app.css"),
    Path("worker.php"),
    Path("cron.php"),
    Path("scheduler.php"),
    Path("index.php"),
    Path("asset.php"),
]


def worker_token(ftp_password: str) -> str:
    if not ftp_password:
        raise RuntimeError("FTP_PASSWORD is required to derive the worker token.")
    return hmac.new(ftp_password.encode("utf-8"), b"publistation-worker-v1", hashlib.sha256).hexdigest()


def release_files(runtime_env: str | None) -> dict[str, bytes]:
    files: dict[str, bytes] = {}
    env_content: bytes | None = None
    if runtime_env:
        env_path = Path(runtime_env).resolve()
        if not env_path.is_file():
            raise RuntimeError("Generated runtime configuration is unavailable.")
        env_content = env_path.read_bytes()
        files["app/runtime-config.php"] = env_content
    for relative in RUNTIME_FILES:
        path = ROOT / relative
        if not path.is_file():
            raise RuntimeError(f"Runtime file is missing: {relative.as_posix()}")
        files[relative.as_posix()] = path.read_bytes()
    return files


def runtime_php(env_content: bytes) -> bytes:
    values = {}
    for line in env_content.decode("utf-8-sig").splitlines():
        if not line or line.startswith("#") or "=" not in line:
            continue
        key, raw = line.split("=", 1)
        if not key.replace("_", "").isalnum() or not key.isupper():
            raise RuntimeError("Invalid runtime configuration key.")
        value = json.loads(raw)
        if not isinstance(value, str):
            raise RuntimeError("Runtime configuration values must be strings.")
        values[key] = value
    payload = base64.b64encode(json.dumps(values, ensure_ascii=True, separators=(",", ":")).encode()).decode()
    return ("<?php\ndeclare(strict_types=1);\n"
            "if (isset($_SERVER['SCRIPT_FILENAME']) && realpath((string)$_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; }\n"
            f"return json_decode(base64_decode('{payload}'), true, 512, JSON_THROW_ON_ERROR);\n").encode()


def config_as_env(config: bytes | None) -> bytes | None:
    if not config:
        return None
    import re
    match = re.search(rb"return json_decode\(base64_decode\('([A-Za-z0-9+/=]+)'\), true, 512, JSON_THROW_ON_ERROR\);", config)
    if not match:
        raise RuntimeError("Existing runtime configuration has an unrecognized format.")
    values = json.loads(base64.b64decode(match.group(1), validate=True))
    return ("".join(key + "=" + json.dumps(value, ensure_ascii=False) + "\n" for key, value in values.items())).encode()


def protected_backup(content: bytes) -> bytes:
    return b"<?php http_response_code(404); exit; __halt_compiler();\n" + base64.b64encode(content) + b"\n"


def env_value(content: bytes | None, key: str) -> str:
    if content is None:
        return ""
    for line in content.decode("utf-8-sig").splitlines():
        if line.startswith(key + "="):
            raw = line.split("=", 1)[1].strip()
            try:
                value = json.loads(raw)
            except json.JSONDecodeError:
                value = raw.strip("\"'")
            return value if isinstance(value, str) else str(value)
    return ""


def with_stable_app_key(runtime_env: bytes, existing_env: bytes | None) -> bytes:
    requested_key = env_value(runtime_env, "APP_KEY")
    previous_key = env_value(existing_env, "APP_KEY")
    app_key = requested_key or previous_key or secrets.token_hex(32)
    if len(app_key) < 32:
        raise RuntimeError("APP_KEY must contain at least 32 characters.")
    lines = runtime_env.decode("utf-8-sig").splitlines()
    replacement = "APP_KEY=" + json.dumps(app_key, ensure_ascii=False)
    found = False
    for index, line in enumerate(lines):
        if line.startswith("APP_KEY="):
            lines[index] = replacement
            found = True
            break
    if not found:
        lines.append(replacement)
    return ("\n".join(lines) + "\n").encode("utf-8")


def deployment_path(value: str) -> str:
    path = PurePosixPath(value)
    if not value.startswith("/") or ".." in path.parts or value.strip("/") == "":
        raise RuntimeError("FTP_PATH must be a non-root absolute directory without '..'.")
    return "/" + "/".join(part for part in path.parts if part not in ("/", "")) + "/"


def normalize_app_url(value: str) -> str:
    url = value.strip()
    if "://" not in url:
        url = "https://" + url.lstrip("/")
    try:
        parsed = urlsplit(url)
        _ = parsed.port
    except ValueError as exc:
        raise RuntimeError("APP_URL must be a valid public HTTP(S) base URL.") from exc
    if parsed.scheme.lower() not in ("http", "https") or not parsed.hostname or parsed.username or parsed.password or parsed.query or parsed.fragment or any(c.isspace() for c in url):
        raise RuntimeError("APP_URL must be a public HTTP(S) base URL without credentials, query or fragment.")
    return urlunsplit(("https", parsed.netloc, parsed.path.rstrip("/"), "", ""))


def https_available(url: str) -> bool:
    """Check DNS and certificate validation before choosing the canonical host."""
    parsed = urlsplit(normalize_app_url(url))
    connection = http.client.HTTPSConnection(
        parsed.hostname, parsed.port or 443, timeout=8, context=ssl.create_default_context()
    )
    try:
        connection.connect()
        return True
    except (OSError, http.client.HTTPException):
        return False
    finally:
        connection.close()


def select_app_url(canonical: str, preview: str, available=https_available) -> str:
    canonical, preview = normalize_app_url(canonical), normalize_app_url(preview)
    return canonical if available(canonical) else preview


def public_status(url: str) -> tuple[int, bytes]:
    request = Request(url, headers={"User-Agent": "PubliStation-Deploy/1.0", "Cache-Control": "no-cache"})
    origin = urlsplit(url)[:2]
    try:
        with urlopen(request, timeout=15) as response:
            if urlsplit(response.geturl())[:2] != origin:
                return 0, b""
            return response.status, response.read(256)
    except HTTPError as exc:
        if urlsplit(exc.geturl())[:2] != origin:
            return 0, b""
        return exc.code, b""
    except (URLError, OSError):
        return 0, b""


def remote_directory(value: str) -> str:
    if not value.startswith("/") or value.startswith("//") or ".." in PurePosixPath(value).parts or any(c in value for c in "\r\n\0"):
        raise RuntimeError("FTP returned an invalid working directory.")
    return "/" + "/".join(p for p in PurePosixPath(value).parts if p not in ("/", "")) + ("/" if value.strip("/") else "")


def probe_document_root(ftp: ftplib.FTP, directory: str, preview_url: str, fetch=public_status) -> bool:
    """Prove that a directory serves the preview host using a disposable, non-secret file."""
    name = "publistation-probe-" + secrets.token_hex(16) + ".txt"
    content = secrets.token_hex(24).encode("ascii")
    try:
        ftp.cwd(directory)
    except ftplib.error_perm as exc:
        if str(exc).startswith("550"):
            return False
        raise
    try:
        ftp.storbinary("STOR " + name, io.BytesIO(content))
    except ftplib.error_perm as exc:
        if str(exc).startswith("550"):
            return False
        raise
    try:
        for attempt in range(3):
            status, body = fetch(preview_url + "/" + name)
            if status == 200 and body == content:
                return True
            if attempt < 2:
                time.sleep(1)
        return False
    finally:
        ftp.delete(name)


def discover_document_root(ftp: ftplib.FTP, configured: str, preview: str, explicit: bool = False, probe=probe_document_root) -> str:
    preview = normalize_app_url(preview)
    initial = remote_directory(ftp.pwd())
    candidates = []
    if configured:
        candidates.append(remote_directory(configured))
    if not explicit:
        candidates.extend([initial, remote_directory(initial + "public_html")])
    if explicit and not configured:
        raise RuntimeError("An explicit FTP path was requested without a directory.")
    try:
        for candidate in dict.fromkeys(candidates):
            if probe(ftp, candidate, preview):
                return candidate
    finally:
        ftp.cwd(initial)
    raise RuntimeError("No FTP directory was verified against the HTTPS preview. Check the Locaweb document root and preview URL.")


def ensure_remote_directory(ftp: ftplib.FTP, path: str) -> None:
    ftp.cwd("/")
    for part in [part for part in path.split("/") if part]:
        try:
            ftp.cwd(part)
        except ftplib.error_perm:
            ftp.mkd(part)
            ftp.cwd(part)


def retrieve(ftp: ftplib.FTP, path: str) -> bytes | None:
    content = io.BytesIO()
    try:
        ftp.retrbinary("RETR " + path, content.write)
    except ftplib.error_perm as exc:
        if str(exc).startswith("550"):
            return None
        raise
    return content.getvalue()


def upload_verified(ftp: ftplib.FTP, remote: str, content: bytes) -> None:
    temporary = remote + ".publistation-uploading"
    try:
        ftp.storbinary("STOR " + temporary, io.BytesIO(content))
        readback = retrieve(ftp, temporary)
        if readback is None or hashlib.sha256(readback).digest() != hashlib.sha256(content).digest():
            raise RuntimeError("Remote checksum verification failed for a release file.")
        try:
            ftp.delete(remote)
        except ftplib.error_perm as exc:
            if not str(exc).startswith("550"):
                raise
        ftp.rename(temporary, remote)
    except Exception:
        try:
            ftp.delete(temporary)
        except ftplib.all_errors:
            pass
        raise


def verify_private_paths(ftp: ftplib.FTP, target: str, preview: str, fetch=public_status) -> None:
    """Confirm PHP execution before transferring guarded configuration and backups."""
    suffix = secrets.token_hex(16)
    name = "publistation-probe-" + suffix + ".php"
    content = ("<?php echo '" + suffix + "';").encode()
    ftp.storbinary("STOR " + target + name, io.BytesIO(content))
    try:
        status, body = fetch(preview + "/" + name)
        if status != 200 or body != suffix.encode():
            raise RuntimeError(f"PHP execution could not be verified at the document root (HTTP {status}).")
    finally:
        ftp.delete(target + name)


def verify_guarded_config(preview: str, fetch=public_status) -> None:
    status, body = fetch(preview + "/app/runtime-config.php")
    if status not in (403, 404) and not (status == 200 and body == b""):
        raise RuntimeError(f"Direct access to the guarded configuration was not denied (HTTP {status}).")


def publish(files: dict[str, bytes]) -> None:
    protocol = os.getenv("FTP_PROTOCOL", "ftp").lower()
    if protocol != "ftp":
        raise RuntimeError("This deployment accepts FTP protocol only, on port 21.")
    if os.getenv("FTP_PORT", "21") != "21":
        raise RuntimeError("The configured FTP port must be 21.")
    host = os.getenv("FTP_HOST") or os.getenv("FTP_SERVER", "")
    username = os.getenv("FTP_USERNAME", "")
    password = os.getenv("FTP_PASSWORD", "")
    if not host or not username or not password:
        raise RuntimeError("FTP_HOST/FTP_SERVER, FTP_USERNAME and FTP_PASSWORD are required.")
    if "://" in host or "/" in host or any(char.isspace() for char in host):
        raise RuntimeError("FTP host must be a hostname without a URL scheme or path.")
    preview = os.getenv("LOCAWEB_PREVIEW_URL", "")
    if not preview:
        raise RuntimeError("LOCAWEB_PREVIEW_URL is required to verify the FTP document root.")
    preview = normalize_app_url(preview)
    ftp = ftplib.FTP(timeout=30)
    try:
        ftp.connect(host, 21)
        ftp.login(username, password)
        ftp.set_pasv(True)
        target = discover_document_root(ftp, os.getenv("FTP_PATH", ""), preview, os.getenv("FTP_PATH_EXPLICIT") == "1")
        stamp = datetime.now(timezone.utc).strftime("%Y%m%dT%H%M%SZ")
        backup = target + "storage/deploy-backups/" + stamp + "/"
        ensure_remote_directory(ftp, target)
        legacy_env = retrieve(ftp, target + ".env")
        if "app/runtime-config.php" in files:
            previous = config_as_env(retrieve(ftp, target + "app/runtime-config.php")) or legacy_env
            files["app/runtime-config.php"] = runtime_php(with_stable_app_key(files["app/runtime-config.php"], previous))

        # Read the existing release before changing any public files.
        backups: dict[str, bytes] = {}
        for relative in files:
            existing = retrieve(ftp, target + relative)
            if existing is not None:
                backups[relative] = existing
        if legacy_env is not None:
            backups[".env"] = legacy_env

        def restore_access_rules() -> None:
            for relative in ("storage/.htaccess", ".htaccess"):
                if relative in backups:
                    upload_verified(ftp, target + relative, backups[relative])
                else:
                    try:
                        ftp.delete(target + relative)
                    except ftplib.error_perm as exc:
                        if not str(exc).startswith("550"):
                            raise

        # Verify PHP execution before writing any secrets under the web root.
        try:
            upload_verified(ftp, target + ".htaccess", files[".htaccess"])
            ensure_remote_directory(ftp, target + "storage/")
            upload_verified(ftp, target + "storage/.htaccess", files["storage/.htaccess"])
            verify_private_paths(ftp, target, preview)
        except Exception:
            restore_access_rules()
            raise

        # Store backups as PHP files that terminate before emitting their contents.
        try:
            if backups:
                ensure_remote_directory(ftp, backup)
                for relative, content in backups.items():
                    parent = str(PurePosixPath(relative).parent)
                    remote_parent = backup + ("" if parent == "." else parent + "/")
                    if parent != ".":
                        ensure_remote_directory(ftp, remote_parent)
                    upload_verified(ftp, backup + relative + ".php", protected_backup(content))
        except Exception:
            restore_access_rules()
            raise

        touched: list[str] = []
        try:
            for relative, content in files.items():
                if relative in (".htaccess", "storage/.htaccess"):
                    print(f"Uploaded and verified {relative}")
                    continue
                parent = str(PurePosixPath(relative).parent)
                if parent != ".":
                    ensure_remote_directory(ftp, target + parent + "/")
                touched.append(relative)
                upload_verified(ftp, target + relative, content)
                if relative == "app/runtime-config.php":
                    verify_guarded_config(preview)
                print(f"Uploaded and verified {relative} ({len(content)} bytes)")
        except Exception as exc:
            rollback_failed = False
            for relative in reversed(touched):
                try:
                    if relative in backups:
                        upload_verified(ftp, target + relative, backups[relative])
                    else:
                        try:
                            ftp.delete(target + relative)
                        except ftplib.error_perm as missing:
                            if not str(missing).startswith("550"):
                                raise
                except Exception:
                    rollback_failed = True
            if rollback_failed:
                raise RuntimeError("Deployment failed and rollback was incomplete. Access protections remain installed. Restore the verified backup.") from exc
            restore_access_rules()
            raise
        if legacy_env is not None:
            ftp.delete(target + ".env")
            if retrieve(ftp, target + ".env") is not None:
                raise RuntimeError("The legacy environment file could not be removed.")
        print("Plain FTP deployment completed to the verified document root.")
    finally:
        try:
            ftp.quit()
        except ftplib.all_errors:
            ftp.close()


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--runtime-env", help="Temporary .env generated by GitHub Actions")
    parser.add_argument("--dry-run", action="store_true", help="Validate files without connecting")
    args = parser.parse_args()
    try:
        files = release_files(args.runtime_env)
        if args.dry_run:
            for relative, content in files.items():
                print(f"Ready {relative} sha256={hashlib.sha256(content).hexdigest()}")
            print("Dry run complete. No FTP connection was opened.")
            return 0
        publish(files)
    except Exception as exc:  # Never print connection arguments, credentials, or file contents.
        print(f"Deployment failed: {exc}", file=__import__("sys").stderr)
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
