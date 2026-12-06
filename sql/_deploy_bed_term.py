# -*- coding: utf-8 -*-
"""Deploy 床→ベッド terminology files to prod."""
from pathlib import Path
import hashlib
import paramiko

ROOT = Path(r"c:\Users\n00218\my-workspace")
LOCAL = ROOT / "栽培予測システム"
REMOTE = "/home/love-media/www/greenfarm/forecast"
FILES = [
    "docs/合意仕様.md",
    "agent.php",
    "beds.php",
    "capacity.php",
    "inventory.php",
    "today.php",
    "data_entry/harvest.php",
    "lib/break_sim.php",
    "lib/cohort_adjust.php",
    "lib/mgmt_alerts.php",
    "lib/plant_calib.php",
    "lib/repredict_ops.php",
    "lib/supply_ops.php",
]


def read_env(name: str) -> dict[str, str]:
    vals: dict[str, str] = {}
    for line in (ROOT / ".secrets" / name).read_text(encoding="utf-8").splitlines():
        line = line.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        k, v = line.split("=", 1)
        vals[k.strip()] = v.strip().strip('"').strip("'")
    return vals


def main() -> int:
    env = read_env("sakura_ssh.env")
    ssh = paramiko.SSHClient()
    ssh.set_missing_host_key_policy(paramiko.AutoAddPolicy())
    ssh.connect(
        env.get("SAKURA_SSH_HOST", "love-media.sakura.ne.jp"),
        username=env.get("SAKURA_SSH_USER", "love-media"),
        password=env["SAKURA_SSH_PASS"],
        timeout=45,
    )
    sftp = ssh.open_sftp()
    for rel in FILES:
        data = (LOCAL / rel).read_bytes()
        with sftp.file(f"{REMOTE}/{rel}", "wb") as f:
            f.write(data)
        print(f"PUT {rel} {hashlib.sha256(data).hexdigest()[:10]}")
    sftp.close()
    _i, o, e = ssh.exec_command(
        f"cd {REMOTE} && php sql/_assert_inventory_canon.php",
        timeout=120,
    )
    print(o.read().decode("utf-8", "replace"))
    err = e.read().decode("utf-8", "replace")
    if err.strip():
        print("STDERR", err[:1000])
    # smoke: no leftover 床 in key UI (except フロア none in these)
    _i, o, e = ssh.exec_command(
        f"cd {REMOTE} && grep -n '床' inventory.php capacity.php today.php lib/mgmt_alerts.php | head -20 || true",
        timeout=30,
    )
    print("GREP leftover:", o.read().decode("utf-8", "replace") or "(none)")
    ssh.close()
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
