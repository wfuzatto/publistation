#!/usr/bin/env python3
"""Publish the PubliStation runtime over plain FTP, with backups and read-back checks."""
from __future__ import annotations

import argparse
import ftplib
import hashlib
import io
import json
import os
import secrets
from pathlib import Path, PurePosixPath
from datetime import datetime, timezone
from urllib.parse import urlsplit, urlunsplit

ROOT = Path(__file__).resolve().parents[1]
RUNTIME_FILES = [
    Path(".htaccess"),
    Path("app/bootstrap.php"),
    Path("app/campaigns.php"),
    Path("app/opportunity.php"),
    Path("app/pages.php"),
    Path("app/public_landing.php"),
    Path("assets/app.css"),
    Path("worker.php"),
    Path("index.php"),
]


def release_files(runtime_env: str | None) -> dict[str, bytes]:
    files: dict[str, bytes] = {}
    env_content: bytes | None = None
    if runtime_env:
        env_path = Path(runtime_env).resolve()
        if not env_path.is_file():
            raise RuntimeError("Generated runtime configuration is unavailable.")
        env_content = env_path.read_bytes()
    for relative in RUNTIME_FILES:
        if relative == Path("index.php") and env_content is not None:
            files[".env"] = env_content
        path = ROOT / relative
        if not path.is_file():
            raise RuntimeError(f"Runtime file is missing: {relative.as_posix()}")
        files[relative.as_posix()] = path.read_bytes()
    return files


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
    parsed = urlsplit(url)
    if parsed.scheme.lower() not in ("http", "https") or not parsed.netloc or parsed.username or parsed.password or parsed.query or parsed.fragment:
        raise RuntimeError("APP_URL must be a public HTTP(S) base URL without credentials, query or fragment.")
    return urlunsplit(("https", parsed.netloc, parsed.path.rstrip("/"), "", ""))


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
    ftp.storbinary("STOR " + temporary, io.BytesIO(content))
    readback = retrieve(ftp, temporary)
    if readback is None or hashlib.sha256(readback).digest() != hashlib.sha256(content).digest():
        try:
            ftp.delete(temporary)
        except ftplib.all_errors:
            pass
        raise RuntimeError("Remote checksum verification failed for a release file.")
    try:
        ftp.delete(remote)
    except ftplib.error_perm as exc:
        if not str(exc).startswith("550"):
            raise
    ftp.rename(temporary, remote)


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
    target = deployment_path(os.getenv("FTP_PATH", "/public_html/publistation"))
    stamp = datetime.now(timezone.utc).strftime("%Y%m%dT%H%M%SZ")
    backup = target + "storage/deploy-backups/" + stamp + "/"
    ftp = ftplib.FTP(timeout=30)
    try:
        ftp.connect(host, 21)
        ftp.login(username, password)
        ftp.set_pasv(True)
        ensure_remote_directory(ftp, target)
        if ".env" in files:
            files[".env"] = with_stable_app_key(files[".env"], retrieve(ftp, target + ".env"))

        # Back up only paths this release will replace. Never remove unrelated site files.
        backups: dict[str, bytes] = {}
        for relative in files:
            existing = retrieve(ftp, target + relative)
            if existing is not None:
                backups[relative] = existing
        if backups:
            ensure_remote_directory(ftp, backup)
            for relative, content in backups.items():
                parent = str(PurePosixPath(relative).parent)
                remote_parent = backup + ("" if parent == "." else parent + "/")
                if parent != ".":
                    ensure_remote_directory(ftp, remote_parent)
                upload_verified(ftp, backup + relative, content)

        for relative, content in files.items():
            parent = str(PurePosixPath(relative).parent)
            if parent != ".":
                ensure_remote_directory(ftp, target + parent + "/")
            upload_verified(ftp, target + relative, content)
            print(f"Uploaded and verified {relative} ({len(content)} bytes)")
        print(f"Plain FTP deployment completed to {target}")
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
