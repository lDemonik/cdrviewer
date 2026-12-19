"""Linux/root integration test. All account files are disposable fixtures."""
import json
import os
from pathlib import Path
import pty
import pwd
import select
import signal
import subprocess
import tempfile
import time

APP = Path(__file__).resolve().parents[1]
SCRIPT = APP / "deploy/reset-admin.sh"


def run_reset(directory, answers=(), interrupt=False):
    master, slave = pty.openpty()
    process = subprocess.Popen(
        ["bash", str(SCRIPT)], stdin=slave, stdout=slave, stderr=slave,
        env={**os.environ, "CDRVIEWER_DATA_DIR": str(directory)},
    )
    os.close(slave)
    output = b""
    prompts = ["Новый пароль admin: ".encode(), "Повторите пароль: ".encode()]
    sent = 0
    deadline = time.monotonic() + 15
    try:
        while True:
            if time.monotonic() > deadline:
                raise AssertionError("Reset exceeded timeout")
            ready, _, _ = select.select([master], [], [], 0.1)
            if ready:
                try:
                    chunk = os.read(master, 8192)
                except OSError:
                    break
                if not chunk:
                    break
                output += chunk
            if sent < len(prompts) and prompts[sent] in output:
                if interrupt:
                    process.send_signal(signal.SIGINT)
                    sent = len(prompts)
                elif sent < len(answers):
                    os.write(master, answers[sent].encode() + b"\n")
                    sent += 1
            if process.poll() is not None and not ready:
                break
        code = process.wait(timeout=3)
        for answer in answers:
            assert answer.encode() not in output, "Password was echoed"
        return code
    finally:
        if process.poll() is None:
            process.kill()
            process.wait()
        os.close(master)


def main():
    assert os.geteuid() == 0, "Run this isolated test as root"
    web = pwd.getpwnam("www-data")
    with tempfile.TemporaryDirectory(prefix="cdr-reset-test-") as temporary:
        directory = Path(temporary)
        env = {**os.environ, "CDRVIEWER_DATA_DIR": temporary}
        fixture = (
            'require $argv[1] . "/src/auth.php";'
            'cdr_setup_admin("fixture-initial");'
            'cdr_user_save(["create"=>true,"login"=>"op1","name"=>"Operator",'
            '"extension"=>"1001","password"=>"fixture-operator"], null);'
        )
        subprocess.run(["php", "-r", fixture, str(APP)], env=env, check=True, capture_output=True)
        os.chown(directory, 0, web.pw_gid)
        os.chmod(directory, 0o770)
        for path in directory.iterdir():
            os.chown(path, web.pw_uid, web.pw_gid)
            os.chmod(path, 0o660)
        store = directory / "operators.json"
        before = store.read_bytes()
        assert run_reset(directory, ["fixture-first", "fixture-second"]) != 0
        assert store.read_bytes() == before, "Mismatch changed accounts"
        assert run_reset(directory, ["abc", "abc"]) != 0
        assert store.read_bytes() == before, "Invalid password changed accounts"
        assert run_reset(directory, interrupt=True) != 0
        assert store.read_bytes() == before, "Interrupt changed accounts"
        assert run_reset(directory, ["fixture-recovered", "fixture-recovered"]) == 0
        data = json.loads(store.read_text())["users"]
        original = json.loads(before)["users"]
        assert data["op1"] == original["op1"], "Operator changed"
        assert data["admin"]["token"] != original["admin"]["token"]
        assert (store.stat().st_uid, store.stat().st_gid) == (web.pw_uid, web.pw_gid)
        assert store.stat().st_mode & 0o777 == 0o660
        verify = (
            'require $argv[1] . "/src/auth.php";'
            'if (cdr_authenticate("admin","fixture-recovered") !== "admin"'
            ' || cdr_authenticate("admin","fixture-initial") !== null) exit(1);'
            'cdr_users_update(function (array &$users) {});'
        )
        subprocess.run(
            ["runuser", "-u", "www-data", "--", "env", f"CDRVIEWER_DATA_DIR={temporary}",
             "php", "-r", verify, str(APP)], check=True, capture_output=True,
        )
        os.chown(store, 0, web.pw_gid)
        assert run_reset(directory, ["fixture-rootowner", "fixture-rootowner"]) == 0
        assert (store.stat().st_uid, store.stat().st_gid) == (0, web.pw_gid)
        refused = subprocess.run(
            ["bash", str(SCRIPT)], input=b"", env=env, capture_output=True,
        )
        assert refused.returncode != 0, "Non-interactive input accepted"
        refused = subprocess.run(
            ["bash", str(SCRIPT), "not-a-password"], env=env, capture_output=True,
        )
        assert refused.returncode != 0, "Arguments accepted"
        refused = subprocess.run(
            ["runuser", "-u", "www-data", "--", "bash", str(SCRIPT)],
            env=env, capture_output=True,
        )
        assert refused.returncode != 0, "Non-root execution accepted"
        store.unlink()
        assert run_reset(directory) != 0, "Missing store accepted"
        assert not store.exists(), "Missing store recreated"
    print("Admin reset CLI checks passed (isolated data, hidden input, ownership, cancellation)")


if __name__ == "__main__":
    main()
