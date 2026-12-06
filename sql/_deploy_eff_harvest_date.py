# -*- coding: utf-8 -*-
"""Deploy ② harvest-date fix + 収穫日後倒 label; assert + N1 check."""
from pathlib import Path
import hashlib
import paramiko

ROOT = Path(r"c:\Users\n00218\my-workspace")
LOCAL = ROOT / "栽培予測システム"
REMOTE = "/home/love-media/www/greenfarm/forecast"
FILES = [
    "docs/合意仕様.md",
    "lib/supply_ops.php",
    "inventory.php",
    "sql/_assert_inventory_canon.php",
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
        remote = f"{REMOTE}/{rel}"
        with sftp.file(remote, "wb") as f:
            f.write(data)
        print(f"PUT {rel} sha={hashlib.sha256(data).hexdigest()[:12]}")
    sftp.close()

    php = r"""<?php
require 'db.php';
require_once __DIR__ . '/../lib/supply_ops.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
foreach (supply_open_effective_cycle_rows($link) as $r) {
    if (!in_array($r['bed_name'], ['N1-1','N1-2'], true)) continue;
    echo sprintf(
        "%s plant=%s ①=%.1f ②=%.1f exp=%s week=%s kind=%s\n",
        $r['bed_name'], $r['plant_date'],
        (float)$r['pred_days_plant'], (float)$r['pred_days_latest'],
        $r['expected_harvest'], $r['week_start_date'], $r['delay_kind']
    );
}
$src = file_get_contents(__DIR__ . '/../inventory.php');
echo (strpos($src, '収穫日後倒') !== false ? "LABEL ok 収穫日後倒\n" : "LABEL MISSING\n");
echo (strpos($src, '生物遅れ') === false ? "LABEL old gone\n" : "LABEL old still present\n");
"""
    path = f"{REMOTE}/jobs/_verify_eff_date.php"
    sftp = ssh.open_sftp()
    with sftp.file(path, "w") as f:
        f.write(php)
    sftp.close()

    for c in [
        f"cd {REMOTE} && php sql/_assert_inventory_canon.php",
        f"cd {REMOTE} && php jobs/_verify_eff_date.php; rm -f jobs/_verify_eff_date.php",
    ]:
        print("====", c)
        _i, o, e = ssh.exec_command(c, timeout=180)
        print(o.read().decode("utf-8", "replace"))
        err = e.read().decode("utf-8", "replace")
        if err.strip():
            print("STDERR", err[:1500])
    ssh.close()
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
