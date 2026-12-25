#!/usr/bin/env python3
"""Prints "yes" when no article comes out today (Kyiv) and none is waiting in the queue."""
import datetime, glob, json, os
from zoneinfo import ZoneInfo
os.chdir(os.path.dirname(os.path.abspath(__file__)))
today = datetime.datetime.now(ZoneInfo('Europe/Kyiv')).date().isoformat()
days = []
for f in glob.glob('20*/*/*.json'):
    d = json.load(open(f, encoding='utf8')); days.append((d.get('publish_at') or d.get('date', ''))[:10])
print('no' if any(x >= today for x in days) else 'yes')
