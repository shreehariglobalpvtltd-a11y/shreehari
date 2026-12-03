#!/usr/bin/env python3
"""navinfo.py - place details (phone, website, opening hours) for SHARI NAV's place card.

    python3 navinfo.py info.geojsonseq info.tsv

g4c, 3 Dec 2026 (owner: "Google Maps jasto sabai"). Input: osmium export of the
objects that carry phone / website / opening_hours (02-build.sh info). Output
TSV columns:  osm_ref  name  lat  lng  phone  website  hours
osm_ref is the same "n123" / "w456" / "r789" as navplaces.py, so a row can be
matched to nav_places. Only public business facts OpenStreetMap publishes
(ODbL) - no personal data is added here.
"""
import json
import re
import sys

PHONE_KEYS = ('phone', 'contact:phone', 'contact:mobile', 'mobile')
WEB_KEYS = ('website', 'contact:website', 'url')


def point(geom):
    t, c = geom['type'], geom['coordinates']
    if t == 'Point':
        return c
    if t == 'LineString':
        return c[len(c) // 2]
    if t == 'Polygon':
        ring = c[0]
        xs = [p[0] for p in ring]
        ys = [p[1] for p in ring]
        return [(min(xs) + max(xs)) / 2, (min(ys) + max(ys)) / 2]
    return None


def clean(s, n):
    s = re.sub(r'[\t\r\n]+', ' ', str(s or '')).strip()
    return s[:n]


def phone_of(p):
    for k in PHONE_KEYS:
        v = p.get(k)
        if not v:
            continue
        for one in re.split(r'[;,/]', str(v)):
            d = re.sub(r'[^\d+]', '', one)
            d = d[:1] + d[1:].replace('+', '')
            if 7 <= len(d.lstrip('+')) <= 15:
                return d
    return ''


def web_of(p):
    for k in WEB_KEYS:
        v = clean(p.get(k), 300).split(';')[0].strip()
        if not v or ' ' in v:
            continue
        if not re.match(r'^https?://', v, re.I):
            if not re.match(r'^[\w.-]+\.[a-z]{2,}(/|$)', v, re.I):
                continue
            v = 'https://' + v
        if len(v) <= 200:
            return v
    return ''


def main(src, dst):
    n = 0
    with open(src, encoding='utf-8') as f, open(dst, 'w', encoding='utf-8', newline='\n') as out:
        for line in f:
            line = line.strip().lstrip('\x1e')
            if not line:
                continue
            try:
                ft = json.loads(line)
            except ValueError:
                continue
            p = ft.get('properties') or {}
            g = ft.get('geometry')
            c = point(g) if g else None
            if not c:
                continue
            phone, web, hours = phone_of(p), web_of(p), clean(p.get('opening_hours'), 160)
            if not (phone or web or hours):
                continue
            name = clean(p.get('name') or p.get('name:en'), 150)
            ref = (p.get('@type') or '?')[:1] + str(p.get('@id') or '')
            out.write('\t'.join([ref, name, '%.6f' % c[1], '%.6f' % c[0], phone, web, hours]) + '\n')
            n += 1
    print('info rows: %d' % n)


if __name__ == '__main__':
    main(sys.argv[1], sys.argv[2])
