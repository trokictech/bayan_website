"""Build only the private portal's public files. Run from the repository root."""
import hashlib
from pathlib import Path
import secrets
import zipfile

project = Path(__file__).resolve().parent
site = project.parent
private = project / "private"
private.mkdir(mode=0o700, exist_ok=True)
setup = private / "coach-setup.txt"
if not setup.exists():
    with setup.open("x", encoding="utf-8") as f:
        f.write("Simply Bayan | Private coach access for Jenny\n\n"
                "Keep this file private. Anyone with the unused code can claim coach access.\n"
                "Open https://worthy-royalblue-yak-24.hostingersite.com/?view=activate\n"
                "Enter the code below and choose a password. Save the recovery code shown after setup.\n"
                "After setup sign in at https://worthy-royalblue-yak-24.hostingersite.com/ with jenny@simplybayan.com.\n\n"
                "One-time setup code\n" + secrets.token_urlsafe(32) + "\n")
digest = hashlib.sha256(setup.read_text(encoding="utf-8").splitlines()[-1].encode()).hexdigest()
output = site / "_site" / "portal"
output.mkdir(parents=True, exist_ok=True)
with zipfile.ZipFile(output / "portal.zip", "w", zipfile.ZIP_DEFLATED) as archive:
    for filename in [".htaccess", "account.php", "index.php", "ledger.php", "views.php", "portal.css", "portal.js",
                     "checkout.php", "checkout.css", "checkout.js"]:
        archive.write(project / "public" / filename, filename)
    archive.writestr("bootstrap.php", f"<?php return '{digest}';\n")
    for filename in [
        "styles.css",
        "assets/simply-bayan.svg",
        "assets/simply-bayan-mark.svg",
        "assets/swoosh-gradient.svg",
        "assets/manrope-latin-wght-normal.woff2",
        "assets/newsreader-latin-wght-normal.woff2",
        "assets/newsreader-latin-wght-italic.woff2",
    ]:
        archive.write(site / filename, filename)
    print("Portal archive built with", len(archive.namelist()), "files.")
