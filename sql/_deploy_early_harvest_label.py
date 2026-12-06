# -*- coding: utf-8 -*-
"""Deploy early-harvest label fix + mgmt alert; run assert."""
from pathlib import Path
import hashlib
import paramiko

ROOT = Path(r"c:\Users\n00218\my-workspace")
LOCAL = ROOT / "栽培予測システム"
REMOTE = "/home/love-media/www/greenfarm/forecast"
FILES = [
    "docs/合意仕様.md",
    "lib/supply_ops.php",
    "lib/mgmt_alerts.php",
    "lib/plant_calib.php",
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
    ssh_e = read_env("sakura_ssh.env")
    ssh = paramiko.SSHClient()
    ssh.set_missing_host_key_policy(paramiko.AutoAddPolicy())
    ssh.connect(
        ssh_e.get("SAKURA_SSH_HOST", "love-media.sakura.ne.jp"),
        username=ssh_e.get("SAKURA_SSH_USER", "love-media"),
        password=ssh_e["SAKURA_SSH_PASS"],
        timeout=45,
    )
    sftp = ssh.open_sftp()
    for rel in FILES:
        local = LOCAL / rel
        remote = f"{REMOTE}/{rel.replace(chr(92), '/')}"
        data = local.read_bytes()
        digest = hashlib.sha256(data).hexdigest()[:12]
        # ensure remote dir
        rdir = remote.rsplit("/", 1)[0]
        try:
            sftp.stat(rdir)
        except OSError:
            ssh.exec_command(f"mkdir -p {rdir}", timeout=30)
        with sftp.file(remote, "wb") as f:
            f.write(data)
        print(f"PUT {rel} sha={digest}")
    sftp.close()

    cmds = [
        f"cd {REMOTE} && php sql/_assert_inventory_canon.php",
        (
            f"cd {REMOTE} && php -r '"
            "require \"db.php\"; require \"lib/supply_ops.php\"; require \"lib/mgmt_alerts.php\";"
            "$early=0; $bio=0; $ontime=0; $hold=0; $other=0;"
            "foreach (supply_open_effective_cycle_rows($link) as $r) {"
            "  if (($r[\"harvest_start\"]??null)===null || $r[\"harvest_start\"]===\"\") {"
            "    $k=$r[\"delay_kind\"]??\"\";"
            "    if ($k===\"early\") $early++;"
            "    elseif ($k===\"bio\") $bio++;"
            "    elseif ($k===\"on_time\") $ontime++;"
            "    elseif ($k===\"hold\") $hold++;"
            "    else $other++;"
            "  }"
            "}"
            "echo \"open_unharvested early=$early bio=$bio on_time=$ontime hold=$hold other=$other\\n\";"
            "$eh=supply_recent_early_harvest_cycles($link,21,20);"
            "echo \"recent_early_completed=\".count($eh).PHP_EOL;"
            "foreach (array_slice($eh,0,8) as $x) {"
            "  echo \"  \".$x[\"bed_name\"].\" act=\".$x[\"act_days\"].\" ready=\".$x[\"ready_days\"].PHP_EOL;"
            "}"
            "$b=gf_mgmt_alerts_bundle($link);"
            "foreach ($b[\"items\"] as $it) {"
            "  if (($it[\"id\"]??\"\")===\"early_harvest\") {"
            "    echo \"ALERT \".$it[\"severity\"].\" \".$it[\"title\"].\" | \".$it[\"detail\"].PHP_EOL;"
            "  }"
            "}"
            "'"
        ),
    ]
    for c in cmds:
        print("==== CMD")
        _i, o, e = ssh.exec_command(c, timeout=180)
        print(o.read().decode("utf-8", "replace"))
        err = e.read().decode("utf-8", "replace")
        if err.strip():
            print("STDERR", err[:1500])
    ssh.close()
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
