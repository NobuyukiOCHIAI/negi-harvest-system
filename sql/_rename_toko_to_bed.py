# -*- coding: utf-8 -*-
"""Replace 床(bed counter/term) with ベッド in forecast UI/docs/comments. Keep フロア."""
from __future__ import annotations

from pathlib import Path

ROOT = Path(r"c:\Users\n00218\my-workspace\栽培予測システム")
EXTS = {".php", ".md"}
# longer phrases first
REPLACEMENTS = [
    ("空き全床", "空き全ベッド"),
    ("空き床", "空きベッド"),
    ("空床", "空きベッド"),
    ("完了床", "完了ベッド"),
    ("証拠床数", "証拠ベッド数"),
    ("証拠床", "証拠ベッド"),
    ("意図在庫床", "意図在庫ベッド"),
    ("複数床", "複数ベッド"),
    ("感度収量/床", "感度収量/ベッド"),
    ("収量/床", "収量/ベッド"),
    ("kg/床", "kg/ベッド"),
    ("床空き日", "ベッド空き日"),
    ("床を空けて", "ベッドを空けて"),
    ("床名", "ベッド名"),
    ("床数", "ベッド数"),
    ("その床", "そのベッド"),
    ("閉じた床", "閉じたベッド"),
    ("始まっている床", "始まっているベッド"),
    ("終わっていない床", "終わっていないベッド"),
    ("走っていない床", "走っていないベッド"),
    ("2床未満", "2ベッド未満"),
    ("2床以上", "2ベッド以上"),
    ("1床だけ", "1ベッドだけ"),
    ("1床で", "1ベッドで"),
]


def transform(text: str) -> str:
    # protect mathematical フロア
    text = text.replace("フロア", "\0FLOOR\0")
    for a, b in REPLACEMENTS:
        text = text.replace(a, b)
    # remaining counter/unit 床 (not part of ベッド already)
    # e.g. "47床" " %d 床" "?>床" "床）"
    import re

    text = re.sub(r"(?<!ベ)(?<!ッ)床", "ベッド", text)
    text = text.replace("\0FLOOR\0", "フロア")
    # fix accidental ベッドッド if any double
    text = text.replace("ベッドッド", "ベッド")
    text = text.replace("ベベッド", "ベッド")
    return text


def main() -> int:
    n_files = 0
    for path in ROOT.rglob("*"):
        if path.suffix.lower() not in EXTS:
            continue
        if "node_modules" in path.parts or "ml/artifacts" in str(path).replace("\\", "/"):
            continue
        if path.name.startswith("_ut_") or path.suffix == ".html":
            continue
        raw = path.read_text(encoding="utf-8")
        if "床" not in raw:
            continue
        new = transform(raw)
        if new != raw:
            path.write_text(new, encoding="utf-8", newline="\n")
            n_files += 1
            print("UPD", path.relative_to(ROOT))
    # skill outside repo
    skill = Path(r"c:\Users\n00218\my-workspace\.cursor\skills\greenfarm-forecast\SKILL.md")
    if skill.is_file():
        raw = skill.read_text(encoding="utf-8")
        new = transform(raw)
        if new != raw:
            skill.write_text(new, encoding="utf-8", newline="\n")
            print("UPD skill", skill)
            n_files += 1
    rule = Path(r"c:\Users\n00218\my-workspace\.cursor\rules\greenfarm-forecast.mdc")
    if rule.is_file():
        raw = rule.read_text(encoding="utf-8")
        new = transform(raw)
        if new != raw:
            rule.write_text(new, encoding="utf-8", newline="\n")
            print("UPD rule", rule)
            n_files += 1
    print("files", n_files)
    # leftover check
    left = []
    for path in ROOT.rglob("*"):
        if path.suffix.lower() not in EXTS:
            continue
        t = path.read_text(encoding="utf-8")
        if "床" in t and "フロア" not in t.replace("フロア", ""):
            # any 床 not in フロア
            import re

            if re.search(r"(?<!フ)(?<!ロ)床", t.replace("フロア", "XX")):
                left.append(str(path.relative_to(ROOT)))
        elif "床" in t:
            import re

            tmp = t.replace("フロア", "")
            if "床" in tmp:
                left.append(str(path.relative_to(ROOT)))
    if left:
        print("LEFT", left)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
