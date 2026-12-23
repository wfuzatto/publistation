#!/usr/bin/env python3
"""Publish the PubliStation runtime over plain FTP, with backups and read-back checks."""
from __future__ import annotations

import argparse
import ftplib
import hashlib
import io
import os
from pathlib import Path, PurePosixPath
from datetime import datetime, timezone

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


def deployment_path(value: str) -> str:
    path = PurePosixPath(value)
    if not value.startswith("/") or ".." in path.parts or value.strip("/") == "":
        raise RuntimeError("FTP_PATH must be a non-root absolute directory without '..'.")
    return "/" + "/".join(part for part in path.parts if part not in ("/", "")) + "/"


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
