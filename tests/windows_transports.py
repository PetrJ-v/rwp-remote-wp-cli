"""End-to-end test of rwp's file commands and transports on Windows.

Starts throwaway servers on 127.0.0.1: SFTP (asyncssh, password and key login), FTP and
FTPS (pyftpdlib). Then it runs `rwp ls/get/put` (single files and -r) against them and
against the `local` transport, and checks every result by SHA-256. It also checks agent
upload bytes, Credential Manager storage, `< NUL` handling, UTF-8 output to pipes, a
changed SFTP host key and `get -` redirection through cmd.exe.

Requirements (Windows only):
    py -3 -m pip install asyncssh pyftpdlib pyopenssl
    OpenSSH client (sftp.exe, ssh-keygen.exe), as shipped with Windows 10/11.

Run it in a session that logged in with a password (a normal desktop session). In an SSH
session that logged in with a key, Credential Manager is unavailable (error 1312) and the
password-based transports fail.

    py -3 tests\\windows_transports.py

Changes outside the temp folder, all undone at the end: ~/.ssh/known_hosts is backed up
and restored, a test key ~/.ssh/rwp_test_key* is created and removed, and Credential
Manager entries rwp:rwptest-*:ftp are created and removed. On failure the temp folder
is kept for inspection. Exit code 0 means everything passed.
"""
import datetime
import hashlib
import importlib.machinery
import importlib.util
import os
import shutil
import socket
import subprocess
import sys
import tempfile
import time

if sys.platform != "win32":
    sys.exit("This test is for Windows.")

# The test's own report has non-ASCII text (→, Cyrillic names). When its output goes to a
# pipe in cp1252 (GitHub Actions, a redirect), print() would crash. Only this process is
# switched: the rwp children still run without PYTHONIOENCODING/PYTHONUTF8 (child_env).
for _s in (sys.stdout, sys.stderr):
    _s.reconfigure(encoding="utf-8", errors="replace")

REPO = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
RWP = os.path.join(REPO, "rwp")
RWP_CMD = os.path.join(REPO, "rwp.cmd")
TEMPLATE = os.path.join(REPO, "agent", "rwp-agent.template.php")
W = tempfile.mkdtemp(prefix="rwp-wintest-")
SRV = os.path.join(W, "srv")
CFG = os.path.join(W, "cfg")
PW = 'Пароль %^&!"\\ ü'
CYR_DIR = "Папка с пробелом"
CYR_FILE = "файл [1].txt"
BIG = "big.bin"
AGENT_TEST = "rwp-bytes-test.php"
results = []


def check(name, ok, detail=""):
    results.append(ok)
    print(("PASS " if ok else "FAIL ") + name
          + ("" if ok or not detail else "\n     " + detail.replace("\n", "\n     ")[:1500]), flush=True)


def sha(p):
    h = hashlib.sha256()
    with open(p, "rb") as f:
        for b in iter(lambda: f.read(1 << 20), b""):
            h.update(b)
    return h.hexdigest()


def tree_hashes(root):
    out = {}
    for dp, dns, fns in os.walk(root):
        for d in dns:
            out[os.path.relpath(os.path.join(dp, d), root).replace("\\", "/") + "/"] = "dir"
        for f in fns:
            p = os.path.join(dp, f)
            out[os.path.relpath(p, root).replace("\\", "/")] = sha(p)
    return out


def child_env():
    # Without these, a cp1252 pipe crash or the NUL-isatty bug would stay hidden.
    env = dict(os.environ, RWP_CONFIG=CFG)
    for k in ("PYTHONIOENCODING", "PYTHONUTF8"):
        env.pop(k, None)
    return env


def rwp(*args, timeout=600):
    r = subprocess.run([sys.executable, RWP, *args], capture_output=True, env=child_env(), timeout=timeout,
                       stdin=subprocess.DEVNULL)
    return r.returncode, r.stdout, r.stderr.decode("utf-8", "replace")


def text(b):
    return b.decode("utf-8", "replace")


def free_port():
    with socket.socket() as s:
        s.bind(("127.0.0.1", 0))
        return s.getsockname()[1]


# ------------------------------------------------------------------ fixtures
os.makedirs(SRV)
with open(os.path.join(SRV, "wp-load.php"), "w") as f:
    f.write("<?php // dummy\n")
T = os.path.join(SRV, "tree")
weird = os.path.join(T, CYR_DIR)
os.makedirs(os.path.join(weird, "вложенная [x]"))
os.makedirs(os.path.join(T, "sub", "empty"))
with open(os.path.join(weird, CYR_FILE), "wb") as f:
    f.write("привет\nLF only\n".encode())
with open(os.path.join(weird, "вложенная [x]", "#%&'!^ (2).txt"), "wb") as f:  # Windows forbids * and ?
    f.write(b"crlf\r\nmixed\n")
with open(os.path.join(T, "sub", "a.txt"), "wb") as f:
    f.write(b"a" * 1000)
with open(os.path.join(T, BIG), "wb") as f:
    f.write(os.urandom(20 * 1024 * 1024))
SRC_TREE = tree_hashes(T)

# The key goes in ~/.ssh: OpenSSH refuses a private key whose ACL is too open (e.g. under C:\).
ssh_dir = os.path.expanduser(r"~\.ssh")
os.makedirs(ssh_dir, exist_ok=True)
KEY = os.path.join(ssh_dir, "rwp_test_key")
KH = os.path.join(ssh_dir, "known_hosts")
KH_BACKUP = os.path.join(W, "known_hosts.backup")
had_kh = os.path.exists(KH)
if had_kh:
    shutil.copy2(KH, KH_BACKUP)
for suf in ("", ".pub"):
    if os.path.exists(KEY + suf):
        os.remove(KEY + suf)
subprocess.run(["ssh-keygen", "-q", "-t", "ed25519", "-N", "", "-f", KEY], check=True)

from cryptography import x509
from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import rsa
from cryptography.x509.oid import NameOID

pk = rsa.generate_private_key(public_exponent=65537, key_size=2048)
nm = x509.Name([x509.NameAttribute(NameOID.COMMON_NAME, "127.0.0.1")])
now = datetime.datetime.now(datetime.timezone.utc)
cert = (x509.CertificateBuilder().subject_name(nm).issuer_name(nm).public_key(pk.public_key())
        .serial_number(1).not_valid_before(now - datetime.timedelta(days=1))
        .not_valid_after(now + datetime.timedelta(days=2)).sign(pk, hashes.SHA256()))
CERT = os.path.join(W, "cert.pem")
with open(CERT, "wb") as f:
    f.write(pk.private_bytes(serialization.Encoding.PEM, serialization.PrivateFormat.TraditionalOpenSSL,
                             serialization.NoEncryption()))
    f.write(cert.public_bytes(serialization.Encoding.PEM))

# ------------------------------------------------------------------ servers
SFTP_SRV = r'''
import asyncio, asyncssh, sys
root, port, pw, pub = sys.argv[1], int(sys.argv[2]), sys.argv[3], sys.argv[4]
class S(asyncssh.SSHServer):
    def begin_auth(self, u): return True
    def password_auth_supported(self): return True
    def validate_password(self, u, p): return p == pw
async def main():
    await asyncssh.create_server(S, "127.0.0.1", port, server_host_keys=[asyncssh.generate_private_key("ssh-ed25519")],
                                 authorized_client_keys=pub,
                                 sftp_factory=lambda chan: asyncssh.SFTPServer(chan, chroot=root))
    await asyncio.Future()
asyncio.run(main())
'''
FTP_SRV = r'''
import sys
from pyftpdlib.authorizers import DummyAuthorizer
from pyftpdlib.handlers import FTPHandler, TLS_FTPHandler
from pyftpdlib.servers import FTPServer
root, port, pw, tls, cert = sys.argv[1], int(sys.argv[2]), sys.argv[3], sys.argv[4] == "1", sys.argv[5]
a = DummyAuthorizer(); a.add_user("u", pw, root, perm="elradfmwMT")
h = TLS_FTPHandler if tls else FTPHandler
h.authorizer = a
if tls:
    h.certfile = cert; h.tls_control_required = True; h.tls_data_required = True
FTPServer(("127.0.0.1", port), h).serve_forever()
'''
sftp_py, ftp_py = os.path.join(W, "sftp_srv.py"), os.path.join(W, "ftp_srv.py")
with open(sftp_py, "w", encoding="utf-8") as f:
    f.write(SFTP_SRV)
with open(ftp_py, "w", encoding="utf-8") as f:
    f.write(FTP_SRV)
P_SFTP, P_FTP, P_FTPS = free_port(), free_port(), free_port()
logs = open(os.path.join(W, "servers.log"), "w")
procs = [
    subprocess.Popen([sys.executable, sftp_py, SRV, str(P_SFTP), PW, KEY + ".pub"], stdout=logs, stderr=logs),
    subprocess.Popen([sys.executable, ftp_py, SRV, str(P_FTP), PW, "0", CERT], stdout=logs, stderr=logs),
    subprocess.Popen([sys.executable, ftp_py, SRV, str(P_FTPS), PW, "1", CERT], stdout=logs, stderr=logs),
]
time.sleep(4)

# rwp as a module, to pre-store passwords (site add asks for them only on a terminal)
os.environ["RWP_CONFIG"] = CFG
ld = importlib.machinery.SourceFileLoader("rwpmod", RWP)
spec = importlib.util.spec_from_loader("rwpmod", ld)
m = importlib.util.module_from_spec(spec)
ld.exec_module(m)

SFTP_OPTS = ["--transport", "sftp", "--ftp-host", "127.0.0.1", "--ftp-port", str(P_SFTP), "--ftp-user", "u",
             "--remote-dir", ""]
SITES = {
    "rwptest-sftppw": SFTP_OPTS,
    "rwptest-sftpkey": SFTP_OPTS + ["--ssh-key", KEY],
    "rwptest-ftp": ["--transport", "ftp", "--ftp-host", "127.0.0.1", "--ftp-port", str(P_FTP), "--ftp-user", "u",
                    "--remote-dir", ""],
    "rwptest-ftps": ["--transport", "ftps", "--ftp-host", "127.0.0.1", "--ftp-port", str(P_FTPS), "--ftp-user", "u",
                     "--remote-dir", ""],
    "rwptest-local": ["--transport", "local", "--local-dir", SRV],
}
WITH_PASSWORD = ("rwptest-sftppw", "rwptest-ftp", "rwptest-ftps")

try:
    # Credential Manager round trip
    try:
        m.secret_set("rwptest-cred:ftp", PW)
        check("Credential Manager: set/get/delete", m.secret_get("rwptest-cred:ftp") == PW
              and (m.secret_del("rwptest-cred:ftp") or m.secret_get("rwptest-cred:ftp") is None))
    except m.RwpError as e:
        check("Credential Manager: set/get/delete", False, str(e))

    # A wrong host key for the test server must give a clear error, not just "Connection closed".
    with open(KEY + ".pub") as f:
        bogus = f.read().split()[:2]
    with open(KH, "w") as f:
        f.write(f"[127.0.0.1]:{P_SFTP} {bogus[0]} {bogus[1]}\n")
    rc, out, err = rwp("site", "add", "rwptest-hk", "--url", "https://example.invalid", *SFTP_OPTS, "--ssh-key", KEY)
    check("changed host key → clear error", rc != 0 and "IDENTIFICATION HAS CHANGED" in text(out) + err,
          text(out) + err)
    os.remove(KH)

    for name, opts in SITES.items():
        print(f"\n=== {name}", flush=True)
        if name in WITH_PASSWORD:
            m.secret_set(f"{name}:ftp", PW)
        # stdin is NUL here: site add must not prompt (isatty() is true for NUL on Windows)
        rc, out, err = rwp("site", "add", name, "--url", "https://example.invalid", *opts)
        check(f"{name}: site add (stdin NUL)", rc == 0, text(out) + err)
        if rc != 0:
            continue

        rc, out, err = rwp(name, "ls")
        check(f"{name}: ls", rc == 0 and "tree" in text(out), text(out) + err)
        rc, out, err = rwp(name, "ls", f"tree/{CYR_DIR}")
        check(f"{name}: ls cyrillic folder (piped stdout)", rc == 0 and CYR_FILE in text(out), text(out) + err)

        dl = os.path.join(W, "dl_" + name)
        os.makedirs(dl)
        rc, out, err = rwp(name, "get", f"tree/{CYR_DIR}/{CYR_FILE}", dl + "\\")
        got = os.path.join(dl, CYR_FILE)
        check(f"{name}: get single cyrillic file", rc == 0 and os.path.isfile(got)
              and sha(got) == SRC_TREE[f"{CYR_DIR}/{CYR_FILE}"], err)
        rc, out, err = rwp(name, "get", f"tree/{BIG}", "-")
        check(f"{name}: get 20MB to stdout, bytes intact", rc == 0 and hashlib.sha256(out).hexdigest() == SRC_TREE[BIG],
              f"rc={rc} len={len(out)} {err}")

        up = os.path.join(W, f"загрузка {name} [2].txt")
        with open(up, "wb") as f:
            f.write(b"upload\r\ntest\n")
        rc, out, err = rwp(name, "put", up, "--write")
        srvf = os.path.join(SRV, os.path.basename(up))
        check(f"{name}: put single cyrillic file", rc == 0 and os.path.isfile(srvf) and sha(srvf) == sha(up), err)
        rc, out, err = rwp(name, "put", up, "--write")
        check(f"{name}: put refuses overwrite without --force", rc == 2, err)

        rc, out, err = rwp(name, "get", "-r", "tree", dl)
        diff = set(tree_hashes(os.path.join(dl, "tree")).items()) ^ set(SRC_TREE.items())
        check(f"{name}: get -r tree, all hashes equal", rc == 0 and not diff, err + "\n" + str(diff)[:800])
        rc, out, err = rwp(name, "get", "-r", "tree", dl)
        check(f"{name}: get -r rerun skips all", rc == 0 and "unchanged" in err and "downloaded 0 file" in err, err)
        with open(os.path.join(dl, "tree", "sub", "a.txt"), "ab") as f:
            f.write(b"x")
        rc, out, err = rwp(name, "get", "-r", "tree", dl)
        check(f"{name}: get -r conflict → exit 2", rc == 2 and "sub/a.txt" in err, err)
        ex = os.path.join(W, "ex_" + name)
        os.makedirs(ex)
        rc, out, err = rwp(name, "get", "-r", "tree", ex, "--exclude", "*.bin", "--exclude", "вложенная*")
        h = tree_hashes(os.path.join(ex, "tree"))
        check(f"{name}: get -r --exclude", rc == 0 and BIG not in h and not any("вложенная" in k for k in h)
              and "sub/a.txt" in h, err + str(sorted(h)))

        src = os.path.join(W, "src_" + name, "дерево [up]")
        shutil.copytree(T, src)
        os.makedirs(os.path.join(SRV, "pr_" + name))
        rc, out, err = rwp(name, "put", "-r", src, "pr_" + name)
        check(f"{name}: put -r without --write → exit 2", rc == 2, err)
        rc, out, err = rwp(name, "put", "-r", src, "pr_" + name, "--dry-run")
        check(f"{name}: put -r --dry-run (piped cyrillic list)", rc == 0 and "would upload" in err
              and CYR_FILE in text(out), text(out)[:500] + err)
        rc, out, err = rwp(name, "put", "-r", src, "pr_" + name, "--write")
        dst = os.path.join(SRV, "pr_" + name, "дерево [up]")
        diff = set(tree_hashes(dst).items()) ^ set(SRC_TREE.items()) if os.path.isdir(dst) else {"no dst"}
        check(f"{name}: put -r, all hashes equal", rc == 0 and not diff, err + "\n" + str(diff)[:800])
        rc, out, err = rwp(name, "put", "-r", src, "pr_" + name, "--write")
        check(f"{name}: put -r rerun skips all", rc == 0 and "uploaded 0 file" in err, err)

    # The agent file must be written byte-exact (LF, UTF-8) by every transport.
    print("\n=== agent upload bytes", flush=True)
    with open(TEMPLATE, "rb") as f:
        tpl = f.read()
    for name in SITES:
        try:
            site = m.get_site(name)
        except m.RwpError:
            continue
        site["name"] = name
        try:
            m.transport_put(site, AGENT_TEST, tpl.decode("utf-8"))
            with open(os.path.join(SRV, AGENT_TEST), "rb") as f:
                got = f.read()
            has_cr = b"\r" in got
            check(f"{name}: agent bytes identical (no CRLF)", got == tpl,
                  f"len {len(got)} vs {len(tpl)}, CR in got: {has_cr}")
            still = m.transport_delete(site, AGENT_TEST)
            check(f"{name}: agent delete", not still and not os.path.exists(os.path.join(SRV, AGENT_TEST)))
        except Exception as e:
            check(f"{name}: agent put/delete", False, repr(e))

    # stdout redirection through the shells people use
    print("\n=== shell redirection of get -", flush=True)
    o1 = os.path.join(W, "cmd_redirect.bin")
    subprocess.run(f'cmd /c ""{RWP_CMD}" rwptest-local get tree/{BIG} - > "{o1}""', shell=True, env=child_env())
    check("cmd.exe: rwp.cmd ... get - > file keeps bytes", os.path.isfile(o1) and sha(o1) == SRC_TREE[BIG])
    o2 = os.path.join(W, "ps_redirect.bin")
    subprocess.run(["powershell", "-NoProfile", "-Command", f"& '{RWP_CMD}' rwptest-local get tree/{BIG} - > '{o2}'"],
                   env=child_env())
    check("PowerShell 5.1: get - > file corrupts bytes (expected, documented in README)",
          os.path.isfile(o2) and sha(o2) != SRC_TREE[BIG])
finally:
    for p in procs:
        p.kill()
    logs.close()
    for name in WITH_PASSWORD + ("rwptest-cred",):
        try:
            m.secret_del(f"{name}:ftp")
        except Exception:
            pass
    if had_kh:
        shutil.copy2(KH_BACKUP, KH)
    elif os.path.exists(KH):
        os.remove(KH)
    for suf in ("", ".pub"):
        if os.path.exists(KEY + suf):
            os.remove(KEY + suf)

ok = all(results)
print(f"\n{sum(results)}/{len(results)} passed", flush=True)
if ok:
    shutil.rmtree(W, ignore_errors=True)
else:
    print(f"Kept for inspection: {W}", flush=True)
sys.exit(0 if ok else 1)
