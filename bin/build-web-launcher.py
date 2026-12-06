#!/usr/bin/env python3
"""Build the offline preparer from the tested Dendrila installation ZIP."""
import argparse
import base64
import gzip
import hashlib
import json
from pathlib import Path
from zipfile import ZipFile


def launcher_template(archive: Path) -> str:
    with ZipFile(archive) as package:
        files = {
            entry.filename.removeprefix("dendrila-cms/"): base64.b64encode(package.read(entry)).decode("ascii")
            for entry in package.infolist()
            if entry.filename.startswith("dendrila-cms/") and not entry.is_dir()
        }
    data = json.dumps(files, ensure_ascii=True, separators=(",", ":"), sort_keys=True).encode("ascii")
    compressed = gzip.compress(data, compresslevel=9, mtime=0)
    if "public/install.php" not in files or "bootstrap.php" not in files or len(data) > 32 * 1024 * 1024:
        raise ValueError("Invalid archive for the browser installer")
    template = Path(__file__).with_name("web-launcher.php").read_text(encoding="utf-8")
    return template.replace("@PACKAGE_DATA@", base64.b64encode(compressed).decode("ascii")).replace(
        "@PACKAGE_HASH@", hashlib.sha256(compressed).hexdigest(),
    )


SCRIPT = """
const prepare = document.querySelector('#prepare');
const output = document.querySelector('#prepared');
const download = document.querySelector('#download');
const error = document.querySelector('#error');
const hex = bytes => Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
let objectUrl;
prepare.addEventListener('click', async () => {
    prepare.disabled = true;
    error.textContent = '';
    try {
        const code = hex(crypto.getRandomValues(new Uint8Array(24)));
        const digest = hex(new Uint8Array(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(code))));
        const expiry = Math.floor(Date.now() / 1000) + 48 * 60 * 60;
        const source = atob(document.querySelector('#template').value)
            .replace('@ACTIVATION_HASH@', digest)
            .replace('@ACTIVATION_EXPIRY@', String(expiry));
        const nextUrl = URL.createObjectURL(new Blob([Uint8Array.from(source, char => char.charCodeAt(0))],
            {type: 'application/octet-stream'}));
        if (objectUrl) URL.revokeObjectURL(objectUrl);
        objectUrl = nextUrl;
        download.href = objectUrl;
        document.querySelector('#code').textContent = code;
        output.hidden = false;
        document.querySelector('#code').focus();
    } catch {
        error.textContent = 'La préparation a échoué. Ouvrez cette page dans un navigateur à jour.';
    } finally {
        prepare.disabled = false;
    }
});
"""


def build(archive: Path, output: Path) -> None:
    template = base64.b64encode(launcher_template(archive).encode("utf-8")).decode("ascii")
    script_digest = base64.b64encode(hashlib.sha256(SCRIPT.encode("utf-8")).digest()).decode("ascii")
    output.parent.mkdir(parents=True, exist_ok=True)
    output.write_text(f"""<!doctype html>
<html lang="fr">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="Content-Security-Policy"
      content="default-src 'none'; style-src 'unsafe-inline'; script-src 'sha256-{script_digest}'; base-uri 'none'; form-action 'none'">
<title>Préparer l’installation de Dendrila CMS</title>
<style>
body {{ background: #f9f8f2; color: #242323; margin: 0; font: 1.05rem/1.6 system-ui, sans-serif; }}
main {{ max-width: 38rem; margin: 3rem auto; padding: 1rem; }}
button, a {{ display: inline-block; padding: .6rem .9rem; font: inherit; }}
button {{ border: 0; background: #305741; color: white; border-radius: .35rem; cursor: pointer; }}
a {{ color: #244835; padding-inline: 0; }}
code {{ display: block; padding: .75rem; background: #e9eee4; overflow-wrap: anywhere; user-select: all; }}
:focus-visible {{ outline: 3px solid #305741; outline-offset: 3px; }}
</style>
<main>
<h1>Préparer l’installation de Dendrila CMS</h1>
<p>Cette page prépare sur votre appareil un fichier et un code d’activation propres à votre installation.</p>
<button id="prepare">Préparer mon fichier</button>
<p id="error" role="alert"></p>
<section id="prepared" hidden>
  <h2>Installer le site</h2>
  <p>Gardez ce code pour démarrer dans les 48 heures ou reprendre l’installation si vous fermez le navigateur.</p>
  <code id="code" tabindex="-1"></code>
  <a id="download" download="installer.php">Télécharger installer.php</a>
  <p>Déposez ce fichier à la racine publique d’un domaine neuf dans le gestionnaire de fichiers de votre hébergement.
  Ouvrez ensuite <code>https://votre-domaine/installer.php</code> et saisissez le code.</p>
</section>
<noscript><p>Activez JavaScript pour préparer le fichier sur votre appareil.</p></noscript>
<textarea hidden id="template">{template}</textarea>
</main>
<script>{SCRIPT}</script>
</html>
""", encoding="utf-8")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("archive", type=Path)
    parser.add_argument("output", type=Path)
    args = parser.parse_args()
    build(args.archive, args.output)
