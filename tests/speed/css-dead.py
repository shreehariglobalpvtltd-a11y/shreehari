# css-dead.py ROOT - lists CSS rules that can never match: every selector needs a class or id that no page, script or
# template of the site contains (whole word), and no code builds it from a prefix or suffix. Used by css-strip.py (css1, 19 Dec 2026).
import re, subprocess, sys, os, json, gzip
ROOT = sys.argv[1]; os.chdir(ROOT)
files = subprocess.check_output(['git','ls-files'], text=True).split('\n')
skip = re.compile(r'^(_archive|assets/m/|docs/|tests/|node_modules/|_SHG|_UPLOAD|_promo|_agent-videos|_prompts)')
corpus = []
for f in files:
    if not f or skip.match(f) or f.endswith('.css'): continue
    if not re.search(r'\.(php|js|html?|json|txt|svg|xml|webmanifest)$', f): continue
    try: corpus.append(open(f, encoding='utf8', errors='ignore').read())
    except Exception: pass
extra = sys.argv[2] if len(sys.argv) > 2 else None
if extra and os.path.exists(extra): corpus.append(open(extra, encoding='utf8', errors='ignore').read())
C = '\n'.join(corpus)
ALLOW = re.compile(r'^(maplibregl|mapboxgl|leaflet|pdfjs|textLayer|annotationLayer|chartjs|swiper|grecaptcha|g-recaptcha|goog|gm-|pac-|hljs|qr)')
words = set(re.findall(r'[A-Za-z_][\w-]*', C))
dyn_prefix = set(m for m in re.findall(r'([A-Za-z_][\w-]*[-_])(?=[\'"`$<]|\s*\+|\{)', C))
suf_cache = {}
def dyn_suffix(sfx):
    if sfx not in suf_cache:
        suf_cache[sfx] = bool(re.search(r'(?:\}|\?>|\+\s*[\'"`]|\$\w+)' + re.escape(sfx) + r'(?![\w-])', C))
    return suf_cache[sfx]
cache = {}
def alive(tok):
    if tok in cache: return cache[tok]
    r = tok in words or bool(ALLOW.match(tok))
    if not r:
        for i, ch in enumerate(tok):
            if ch in '-_' and tok[:i+1] in dyn_prefix: r = True; break
        if not r:
            for i, ch in enumerate(tok):
                if ch in '-_' and i > 0 and dyn_suffix(tok[i:]): r = True; break
    cache[tok] = r; return r
def strip_fn(sel):
    out, i, depth = [], 0, 0
    # drop contents of :not(...), :is(), :where(), :has(), and [...] and strings
    s = re.sub(r'"[^"]*"|\'[^\']*\'', '""', sel)
    res = ''
    i = 0
    while i < len(s):
        m = re.match(r':(not|is|where|has|matches|-webkit-any|host|host-context|nth-child|nth-last-child)\(', s[i:])
        if m:
            j = i + len(m.group(0)); d = 1
            while j < len(s) and d: d += (s[j] == '(') - (s[j] == ')'); j += 1
            res += ' '; i = j; continue
        if s[i] == '[':
            j = s.find(']', i); res += ' '; i = (j + 1) if j >= 0 else len(s); continue
        res += s[i]; i += 1
    return res
def sel_dead(sel):
    t = strip_fn(sel)
    toks = re.findall(r'[.#](-?[A-Za-z_][\w-]*)', t)
    toks = [x for x in toks if not re.match(r'^\d', x)]
    bad = [x for x in toks if not alive(x)]
    return bad
def split_top(s):
    parts, d, cur = [], 0, ''
    for ch in s:
        if ch in '([': d += 1
        elif ch in ')]': d -= 1
        if ch == ',' and d == 0: parts.append(cur); cur = ''
        else: cur += ch
    parts.append(cur); return [p.strip() for p in parts if p.strip()]
def walk(src, i, end, ctx, out):
    # returns list of (start,end,prelude,ctx)
    while i < end:
        while i < end and src[i] in ' \t\r\n;': i += 1
        if i >= end: break
        if src.startswith('/*', i):
            j = src.find('*/', i + 2); i = j + 2; continue
        # find prelude end
        j = i; d = 0; q = None
        while j < end:
            c = src[j]
            if q:
                if c == '\\': j += 2; continue
                if c == q: q = None
            elif c in '"\'': q = c
            elif src.startswith('/*', j): j = src.find('*/', j + 2) + 2; continue
            elif c == '(': d += 1
            elif c == ')': d -= 1
            elif d == 0 and c in '{;': break
            j += 1
        if j >= end: break
        pre = re.sub(r'/\*.*?\*/', '', src[i:j], flags=re.S).strip()
        if src[j] == ';': i = j + 1; continue
        # find matching }
        k = j + 1; d = 1; q = None
        while k < end and d:
            c = src[k]
            if q:
                if c == '\\': k += 2; continue
                if c == q: q = None
            elif c in '"\'': q = c
            elif src.startswith('/*', k): k = src.find('*/', k + 2) + 2; continue
            elif c == '{': d += 1
            elif c == '}': d -= 1
            k += 1
        if pre.startswith('@'):
            name = pre.split()[0].lower()
            if name in ('@media', '@supports', '@layer', '@container', '@document'):
                walk(src, j + 1, k - 1, ctx + [pre], out)
            else:
                out.append((i, k, pre, ctx, 'at'))
        else:
            out.append((i, k, pre, ctx, 'rule'))
        i = k
    return out
report = {}
for f in sorted(x for x in files if x.startswith('assets/css/') and x.endswith('.css')):
    src = open(f, encoding='utf8').read()
    rules = walk(src, 0, len(src), [], [])
    dead = []; partial = []
    for (a, b, pre, ctx, kind) in rules:
        if kind != 'rule': continue
        sels = split_top(pre)
        bads = [sel_dead(s) for s in sels]
        if all(bads): dead.append((a, b, pre, sorted(set(sum(bads, [])))))
        elif any(bads): partial.append((pre, [s for s, bd in zip(sels, bads) if bd]))
    db = sum(b - a for a, b, _, _ in dead)
    report[f] = {'size': len(src), 'rules': sum(1 for r in rules if r[4] == 'rule'), 'dead': len(dead), 'dead_bytes': db, 'partial': len(partial),
                 'tokens': sorted(set(t for d in dead for t in d[3]))}
    json.dump({'dead': dead, 'partial': partial}, open(os.devnull, 'w'), ensure_ascii=False)
tot = sum(r['size'] for r in report.values()); td = sum(r['dead_bytes'] for r in report.values())
for f, r in sorted(report.items(), key=lambda x: -x[1]['dead_bytes']):
    print(f"{r['dead_bytes']:7d}/{r['size']:7d} {r['dead']:4d}/{r['rules']:5d} dead rules, {r['partial']:3d} partial  {f}")
print('TOTAL dead bytes', td, 'of', tot)
json.dump(report, open(os.devnull, 'w'), ensure_ascii=False, indent=1)
