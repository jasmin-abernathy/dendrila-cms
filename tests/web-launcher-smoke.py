#!/usr/bin/env python3
"""Install the packaged CMS on a fixed public_html using only the HTTP wizard."""
import base64
from contextlib import contextmanager
import hashlib
import hmac
from http.cookiejar import CookieJar
import os
from pathlib import Path
import re
import secrets
import socket
import struct
import subprocess
import sys
import tempfile
import time
from urllib.error import HTTPError, URLError
from urllib.parse import urlencode
from urllib.request import build_opener, HTTPCookieProcessor


def request(opener, base, path, fields=None):
    data = None if fields is None else urlencode(fields, doseq=True).encode()
    try:
        response = opener.open(base + path, data=data, timeout=20)
    except HTTPError as error:
        response = error
    with response:
        return response.status, response.read().decode("utf-8", errors="replace")


def submit(opener, base, path, fields):
    status, page = request(opener, base, path)
    assert status == 200
    csrf = re.search(r'name="csrf" value="([a-f0-9]{64})"', page)[1]
    return request(opener, base, path, {**fields, "csrf": csrf})


def totp(secret, step_offset=0):
    key = base64.b32decode(secret + "=" * ((8 - len(secret) % 8) % 8))
    digest = hmac.new(key, struct.pack(">Q", int(time.time()) // 30 + step_offset), hashlib.sha1).digest()
    offset = digest[-1] & 15
    return str((struct.unpack(">I", digest[offset:offset+4])[0] & 0x7fffffff) % 1000000).zfill(6)


@contextmanager
def hosting(root, restricted=False, nested=False):
    public = root / ("public_html/addon" if nested else "public_html")
    public.mkdir(parents=True)
    sessions = root / "sessions"
    sessions.mkdir()
    router = root / "router-fixture.php"
    router.write_text("""<?php
$router = $_SERVER['DOCUMENT_ROOT'] . '/router.php';
return is_file($router) ? require $router : false;
""")
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    base = f"http://127.0.0.1:{port}"
    env = {**os.environ, "APP_ENV": "local"}
    for key in ("DENDRILA_SITE_ID", "DENDRILA_CONFIG", "DB_DSN", "DB_USERNAME", "DB_PASSWORD"):
        env.pop(key, None)
    command = [env.get("PHP_BINARY", "php"), "-d", f"session.save_path={sessions}"]
    if restricted:
        command += ["-d", f"open_basedir={public}:{sessions}:{router}"]
    command += ["-S", f"127.0.0.1:{port}", "-t", str(public), str(router)]
    with (root / "server.log").open("w+") as log:
        proc = subprocess.Popen(command, env=env, stdout=log, stderr=log)
        try:
            opener = build_opener(HTTPCookieProcessor(CookieJar()))
            for attempt in range(50):
                try:
                    request(opener, base, "/")
                    break
                except URLError:
                    if proc.poll() is not None:
                        raise
                    time.sleep(0.1)
            else:
                raise AssertionError("PHP server failed to start")
            yield public, base, opener
        except Exception:
            log.seek(0)
            print(log.read()[-6000:], file=sys.stderr)
            raise
        finally:
            proc.terminate()
            proc.wait(timeout=5)


def run(preparer):
    html = preparer.read_text(encoding="utf-8")
    source = base64.b64decode(re.search(r'<textarea hidden id="template">([^<]+)</textarea>', html)[1]).decode("utf-8")
    code = secrets.token_hex(24)
    launcher = source.replace("@ACTIVATION_HASH@", hashlib.sha256(code.encode()).hexdigest()).replace(
        "@ACTIVATION_EXPIRY@", str(int(time.time()) + 600),
    )
    with tempfile.TemporaryDirectory(prefix="dendrila-launcher-") as scratch:
        root = Path(scratch)
        with hosting(root) as (public, base, opener):
            (public / "installer.php").write_text(launcher)
            certificate = public / ".well-known"
            certificate.mkdir()
            (certificate / "test.txt").write_text("reserved for certificates")
            (public / "cgi-bin").mkdir()
            assert submit(opener, base, "/installer.php", {"code": secrets.token_hex(24)})[0] == 403
            assert not list(root.glob(".dendrila-*"))

            existing = public / "index.html"
            existing.write_text("existing site fixture")
            status, body = submit(opener, base, "/installer.php", {"code": code})
            assert status == 422 and "contient déjà des fichiers" in body
            assert existing.read_text() == "existing site fixture" and not list(root.glob(".dendrila-*"))
            existing.unlink()

            status, theme = submit(opener, base, "/installer.php", {"code": code})
            assert status == 200 and theme.count('name="theme"') == 6
            assert 'value="quiet-elegant" checked' in theme
            assert (certificate / "test.txt").read_text() == "reserved for certificates"
            private, = root.glob(".dendrila-*")
            assert (private / "vendor/autoload.php").is_file()
            assert not any((public / d).exists() for d in ("config", "vendor", "storage", "src"))
            assert request(opener, base, "/preflight.php")[0] == 200
            (private / "config/private-fixture.txt").write_text("PRIVATE_INSTALL_FIXTURE")
            for path in ("/config/local.php", "/vendor/autoload.php", "/src/Installation/Installer.php"):
                assert request(opener, base, path)[0] in (404, 503)
            assert "PRIVATE_INSTALL_FIXTURE" not in request(opener, base, "/config/private-fixture.txt")[1]

            # Resume the same prepared site through the package code in a new browser session.
            resumed = build_opener(HTTPCookieProcessor(CookieJar()))
            assert 'name="code"' in request(resumed, base, "/install.php")[1]
            assert submit(resumed, base, "/installer.php", {"code": code})[0] == 200
            status, modules = submit(resumed, base, "/install.php", {"theme": "quiet-elegant"})
            assert status == 200 and 'value="media" checked' in modules
            assert submit(resumed, base, "/install.php", {"addons[]": ["media"]})[0] == 200
            status, account = submit(resumed, base, "/install.php", {
                "host": "127.0.0.1", "port": os.environ.get("PACKAGE_DB_PORT", "3306"),
                "name": os.environ["PACKAGE_LAUNCHER_DB_NAME"], "user": os.environ["PACKAGE_DB_USER"],
                "password": os.environ["PACKAGE_DB_PASSWORD"],
            })
            assert status == 200 and 'name="code"' in account
            secret = re.search(r'<code class="secret">([^<]+)', account)[1]
            credentials = {"email": "browser-setup@example.test", "password": secrets.token_urlsafe(24)}
            status, completed = submit(resumed, base, "/install.php", {
                **credentials, "code": totp(secret), "name": "Installation navigateur", "url": "https://browser.example.test",
            })
            assert status == 200 and "Votre site est prêt" in completed
            assert (private / "config/local.php").is_file()
            assert request(resumed, base, "/installer.php")[0] == 410
            assert request(resumed, base, "/install.php")[0] == 410
            assert 'data-dendrila-theme="quiet-elegant"' in request(resumed, base, "/")[1]
            assert request(resumed, base, "/config/local.php")[0] == 404
            status, admin = submit(resumed, base, "/admin/login.php", {**credentials, "code": totp(secret, 1)})
            assert status == 200 and 'data-admin-theme="quiet-elegant"' in admin
            status, media = request(resumed, base, "/admin/?section=medias")
            assert status == 200 and 'name="action" value="upload_media"' in media

    with tempfile.TemporaryDirectory(prefix="dendrila-nested-") as scratch:
        root = Path(scratch)
        with hosting(root, nested=True) as (public, base, opener):
            (public / "installer.php").write_text(launcher)
            assert submit(opener, base, "/installer.php", {"code": code})[0] == 200
            assert list(root.glob(".dendrila-*"))
            assert not list((root / "public_html").glob(".dendrila-*"))

    with tempfile.TemporaryDirectory(prefix="dendrila-restricted-") as scratch:
        root = Path(scratch)
        with hosting(root, restricted=True) as (public, base, opener):
            (public / "installer.php").write_text(launcher)
            status, body = submit(opener, base, "/installer.php", {"code": code})
            assert status == 422 and "ne peut pas créer le dossier privé" in body
            assert sorted(p.name for p in public.iterdir()) == ["installer.php"]
            assert not list(root.glob(".dendrila-*"))
    print("PASS: browser setup, private storage, fixed public root, protected resume, six themes, DB and admin")


if __name__ == "__main__":
    run(Path(sys.argv[1]))
