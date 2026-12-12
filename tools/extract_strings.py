"""Lists the translatable strings of the module and writes translations/<lang>.php
from tools/i18n/<lang>.json (source string -> translation). Prints the missing ones."""
import hashlib, json, pathlib, re, sys
root = pathlib.Path(__file__).resolve().parent.parent
mod = root / "tbodoowebhook"
strings = []  # (file key, source)
for f in sorted(mod.rglob("*.php")) + sorted(mod.rglob("*.tpl")):
    text = f.read_text()
    pat = r"\$this->l\('((?:[^'\\]|\\.)*)'\)" if f.suffix == ".php" else r"\{l s='((?:[^'\\]|\\.)*)' mod='tbodoowebhook'\}"
    for m in re.finditer(pat, text):
        key = (f.stem.lower(), m.group(1).replace("\\'", "'"))
        if key not in strings:
            strings.append(key)
for lang in sys.argv[1:]:
    tr = json.loads((root / "tools" / "i18n" / f"{lang}.json").read_text())
    out = ["<?php", "", "global $_MODULE;", "$_MODULE = array();"]
    missing = [s for _, s in strings if s not in tr]
    for stem, src in strings:
        if src in tr:
            val = tr[src].replace("\\", "\\\\").replace("'", "\\'")
            out.append(f"$_MODULE['<{{tbodoowebhook}}prestashop>{stem}_{hashlib.md5(src.encode()).hexdigest()}'] = '{val}';")
    (mod / "translations" / f"{lang}.php").write_text("\n".join(out) + "\n")
    print(lang, len(strings) - len(missing), "/", len(strings), "missing:", missing)
if not sys.argv[1:]:
    print(json.dumps({s: "" for _, s in strings}, ensure_ascii=False, indent=1))
