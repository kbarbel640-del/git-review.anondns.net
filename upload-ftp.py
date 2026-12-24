#!/usr/bin/env python3
"""Phase A per FTP auf git-review.anondns.net laden.
Liest die Zugangsdaten aus ftp.env auf der SD-Karte, gibt sie nie aus.
"""
import ftplib, pathlib
root = pathlib.Path("/media/ckmaenn/SDHC/_WORKING/git-review.anondns.net")
app = root / "app-v1"
env = {}
for line in (root / "ftp.env").read_text().splitlines():
    if "=" in line:
        k, v = line.split("=", 1)
        env[k.strip()] = v.strip().strip('"').strip("'")
ftp = ftplib.FTP(env["FTP_HOST"], timeout=30)
ftp.login(env["FTP_USER"], env["FTP_PASS"])
ftp.set_pasv(True)
target = env.get("FTP_DIR", "").strip("/")
if target:
    try:
        ftp.cwd(target)
    except ftplib.error_perm:
        pass  # Konto startet evtl. schon im Zielordner
print("FTP-Ordner vorher:", ftp.nlst())
for name in ["index.php", "config.php", ".htaccess"]:
    with open(app / name, "rb") as f:
        ftp.storbinary("STOR " + name, f)
    print("hochgeladen:", name)
try:
    ftp.mkd("data")
except ftplib.error_perm:
    pass
with open(app / "data/.htaccess", "rb") as f:
    ftp.storbinary("STOR data/.htaccess", f)
print("hochgeladen: data/.htaccess")
print("FTP-Ordner nachher:", ftp.nlst())
ftp.quit()
