#!/usr/bin/env python3
"""Übersetzungsprüfung: jeder Text aus ->T()/->Translate() und jede caption/confirm/label der form.json hat einen
de-Eintrag in locale.json; keine überzähligen Einträge, kein en-Teil, keine Umlaute in Schlüsseln, Platzhalter gleich."""
import json, re, sys
from pathlib import Path

root = Path(__file__).resolve().parent.parent
fail = 0
for mod in sorted(p for p in root.iterdir() if (p / 'module.json').exists()):
    src = (mod / 'module.php').read_text(encoding='utf-8')
    # eingebundene Traits aus libs/ gehören zum Modul
    for lib in re.findall(r"require_once __DIR__ \. '/\.\./libs/(\w+\.php)'", src):
        src += (root / 'libs' / lib).read_text(encoding='utf-8')
    keys = set(m.group(2).replace("\\'", "'") for m in re.finditer(r"->(T|Translate)\(\s*'((?:[^'\\]|\\.)*)'", src))
    def walk(o):
        if isinstance(o, dict):
            for k in ('caption', 'confirm', 'label', 'closeCaption'):
                if isinstance(o.get(k), str) and o[k] != '':
                    keys.add(o[k])
            for v in o.values():
                walk(v)
        elif isinstance(o, list):
            for v in o:
                walk(v)
    walk(json.loads((mod / 'form.json').read_text(encoding='utf-8')))
    loc = json.loads((mod / 'locale.json').read_text(encoding='utf-8'))
    tr = loc.get('translations', {})
    errs = []
    if 'en' in tr:
        errs.append('en-Teil vorhanden')
    de = tr.get('de', {})
    for k in sorted(keys):
        if k not in de:
            errs.append('fehlt: ' + k)
        elif sorted(re.findall(r'%\d?\$?[sd]', k)) != sorted(re.findall(r'%\d?\$?[sd]', de[k])):
            errs.append('Platzhalter: ' + k)
        if re.search('[äöüÄÖÜß]', k):
            errs.append('Umlaut im Schlüssel: ' + k)
    for k in de:
        if k not in keys:
            errs.append('überzählig: ' + k)
    print(f"{mod.name}: {len(keys)} Texte, {'ok' if not errs else 'FEHLER'}")
    for e in errs:
        print('   ', e)
    fail += len(errs)
sys.exit(1 if fail else 0)
