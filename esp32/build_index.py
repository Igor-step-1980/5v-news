#!/usr/bin/env python3
"""Checks every article and writes index.json (list of files with hashes). Run before each commit."""
import datetime, glob, hashlib, json, os, re, sys
os.chdir(os.path.dirname(os.path.abspath(__file__)))
items, bad = [], []
for f in sorted(glob.glob('20*/*/*.json'), reverse=True):
    raw = open(f, 'rb').read()
    try:
        d = json.loads(raw)
    except ValueError as e:
        bad.append(f'{f}: {e}'); continue
    slug = d.get('slug', '')
    if not re.fullmatch(r'[a-z0-9-]{3,90}', slug) or os.path.basename(f) != slug + '.json': bad.append(f'{f}: slug must equal the file name')
    for l in ('en', 'uk', 'ru', 'pl', 'de'):
        t = d.get('i18n', {}).get(l, {})
        for k in ('title', 'desc', 'html'):
            if not t.get(k): bad.append(f'{f}: {l}.{k} is empty')
        if len(t.get('desc', '')) > 170: bad.append(f'{f}: {l}.desc is longer than 170 characters')
    if len(d.get('sources', [])) < 2: bad.append(f'{f}: at least 2 sources')
    if any(not s.get('url', '').startswith('https://') for s in d.get('sources', [])): bad.append(f'{f}: source without https')
    img = d.get('image', '')
    if not img or not os.path.exists(img): bad.append(f'{f}: image is missing')
    elif os.path.getsize(img) > 400_000: bad.append(f'{f}: image is larger than 400 KB')
    h = hashlib.sha1(raw + (open(img, 'rb').read() if img and os.path.exists(img) else b'')).hexdigest()[:16]
    it = {'f': f, 'h': h}
    if d.get('publish_at'):
        try:
            it['t'] = int(datetime.datetime.fromisoformat(d['publish_at']).timestamp())
        except ValueError:
            bad.append(f'{f}: publish_at must look like 2026-12-29T09:00:00+02:00')
    items.append(it)
if bad:
    print('\n'.join(bad)); sys.exit(1)
json.dump({'items': items[:200]}, open('index.json', 'w'), indent=0)
print(len(items), 'articles, index.json updated')
