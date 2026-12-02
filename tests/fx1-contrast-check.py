#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
tests/fx1-contrast-check.py - WCAG contrast check for assets/css/fx1-tokens.css

CLI only, Python standard library only, no network, writes nothing.

  python tests/fx1-contrast-check.py                 # checks assets/css/fx1-tokens.css
  python tests/fx1-contrast-check.py path/to/file.css
  python tests/fx1-contrast-check.py --quiet         # only failures + summary

What it does
  1. Reads every "pair:" line from the CSS comments, e.g.
         /* pair: --fx-text on --fx-bg */            text, needs 4.5:1
         /* pair: --fx-line-control on --fx-bg @3 */ large text / UI border, needs 3:1
  2. Builds the token table three times:
         light = :root { ... }
         dark  = light + :root[data-theme="dark"] { ... }
         auto  = light + the block inside @media (prefers-color-scheme: dark)
                 whose selector carries data-fx-theme="auto"
     var(--x) and var(--x, fallback) are resolved; a cycle or a missing token
     is an error.
  3. Prints each pair with its ratio in light and dark, and fails (exit 1) when
       - a pair is under its minimum in any theme,
       - a pair names a token that does not resolve to an opaque colour,
       - the "auto" dark block and the data-theme="dark" block disagree
         (they must be the same set so both doors give the same dark mode),
       - the file contains a selector other than the :root forms and .fx-num
         (the token file must not restyle existing pages).

Exit codes: 0 all pass, 1 a check failed, 2 usage / file problem.
"""
import os
import re
import sys

ALLOWED_SELECTOR = re.compile(
    r'^(:root(\[data-(theme|fx-theme|motion)="[a-z]+"\])*(:not\(\[data-theme="[a-z]+"\]\))?|\.fx-num)$'
)
PAIR = re.compile(r'pair:\s*(--[\w-]+)\s+on\s+(--[\w-]+)(?:\s+@\s*([\d.]+))?')
DECL = re.compile(r'(--[\w-]+)\s*:\s*([^;{}]+)')
VAR = re.compile(r'var\(\s*(--[\w-]+)\s*(?:,\s*([^()]*(?:\([^()]*\)[^()]*)*))?\)')


def blocks(css):
    """Yield (media, selector, body) for every rule, one level of @media deep."""
    i, n, depth, start, media, sel = 0, len(css), 0, 0, '', ''
    stack = []
    while i < n:
        c = css[i]
        if c == '{':
            head = css[start:i].strip()
            if head.startswith('@'):
                stack.append(('at', head))
            else:
                stack.append(('rule', head, i + 1))
            start = i + 1
        elif c == '}':
            if not stack:
                raise ValueError('unbalanced } at offset %d' % i)
            top = stack.pop()
            if top[0] == 'rule':
                media = ' '.join(s[1] for s in stack if s[0] == 'at')
                yield media, top[1], css[top[2]:i]
            start = i + 1
        i += 1
    if stack:
        raise ValueError('unbalanced { in file')


def parse_color(v):
    """'#rgb' / '#rrggbb' / 'rgb(r,g,b)' -> (r,g,b) 0..255, else None (alpha is refused)."""
    v = v.strip().lower()
    m = re.fullmatch(r'#([0-9a-f]{3})', v)
    if m:
        return tuple(int(ch * 2, 16) for ch in m.group(1))
    m = re.fullmatch(r'#([0-9a-f]{6})', v)
    if m:
        h = m.group(1)
        return tuple(int(h[k:k + 2], 16) for k in (0, 2, 4))
    m = re.fullmatch(r'rgb\(\s*(\d+)\s*[, ]\s*(\d+)\s*[, ]\s*(\d+)\s*\)', v)
    if m:
        return tuple(min(255, int(g)) for g in m.groups())
    return None


def resolve(name, table, seen=()):
    if name in seen:
        raise KeyError('cycle: ' + ' -> '.join(seen + (name,)))
    if name not in table:
        raise KeyError('token not defined: ' + name)
    val = table[name].strip()
    for _ in range(12):
        m = VAR.search(val)
        if not m:
            break
        try:
            rep = resolve(m.group(1), table, seen + (name,))
        except KeyError:
            if m.group(2) is None:
                raise
            rep = m.group(2).strip()
        val = val[:m.start()] + rep + val[m.end():]
    return val.strip()


def luminance(rgb):
    def lin(c):
        c = c / 255.0
        return c / 12.92 if c <= 0.03928 else ((c + 0.055) / 1.055) ** 2.4
    r, g, b = (lin(c) for c in rgb)
    return 0.2126 * r + 0.7152 * g + 0.0722 * b


def ratio(a, b):
    la, lb = luminance(a), luminance(b)
    hi, lo = (la, lb) if la >= lb else (lb, la)
    return (hi + 0.05) / (lo + 0.05)


def main(argv):
    quiet = '--quiet' in argv
    args = [a for a in argv[1:] if not a.startswith('--')]
    here = os.path.dirname(os.path.abspath(__file__))
    path = args[0] if args else os.path.join(here, '..', 'assets', 'css', 'fx1-tokens.css')
    try:
        with open(path, 'r', encoding='utf-8') as fh:
            raw = fh.read()
    except OSError as e:
        print('cannot read %s: %s' % (path, e))
        return 2

    comments = re.findall(r'/\*.*?\*/', raw, flags=re.S)
    pairs, seen_pairs = [], set()
    for c in comments:
        for m in PAIR.finditer(c):
            key = (m.group(1), m.group(2))
            if key in seen_pairs:
                continue
            seen_pairs.add(key)
            pairs.append((m.group(1), m.group(2), float(m.group(3)) if m.group(3) else 4.5))
    css = re.sub(r'/\*.*?\*/', '', raw, flags=re.S)

    light, dark, auto, problems = {}, {}, {}, []
    try:
        for media, selector, body in blocks(css):
            decls = dict((k, v.strip()) for k, v in DECL.findall(body))
            for part in (p.strip() for p in selector.split(',')):
                if not ALLOWED_SELECTOR.match(part):
                    problems.append('selector not allowed in a token file: %s' % part)
            # custom properties only (the .fx-num helper is the one exception)
            if selector.strip() != '.fx-num':
                for prop in re.findall(r'(?:^|;)\s*([a-zA-Z-]+)\s*:', body):
                    if not prop.startswith('--'):
                        problems.append('plain property "%s" in %s' % (prop, selector.strip()))
            if 'prefers-color-scheme' in media and 'dark' in media:
                if 'data-fx-theme="auto"' in selector:
                    auto.update(decls)
                else:
                    problems.append('dark media block without the data-fx-theme="auto" guard: %s' % selector)
            elif media:
                continue                      # reduced-motion etc.: no colours
            elif selector.strip() == ':root':
                light.update(decls)
            elif selector.strip() == ':root[data-theme="dark"]':
                dark.update(decls)
    except ValueError as e:
        print('CSS parse error: %s' % e)
        return 2

    for k in light:
        if not k.startswith('--fx-'):
            problems.append('token without the --fx- prefix: %s' % k)
    if dark != auto:
        only_d = sorted(set(dark) - set(auto))
        only_a = sorted(set(auto) - set(dark))
        diff = sorted(k for k in set(dark) & set(auto) if dark[k] != auto[k])
        problems.append('dark blocks disagree: only in data-theme=dark %s; only in auto %s; different %s'
                        % (only_d, only_a, diff))
    if not pairs:
        problems.append('no "pair:" lines found in the comments')

    themes = (('light', light), ('dark', dict(light, **dark)))
    rows, fails, worst = [], 0, None
    for fg, bg, need in pairs:
        cells, bad = [], False
        for tname, table in themes:
            try:
                f, b = resolve(fg, table), resolve(bg, table)
            except KeyError as e:
                cells.append('ERR'); bad = True
                problems.append('%s on %s (%s): %s' % (fg, bg, tname, e))
                continue
            cf, cb = parse_color(f), parse_color(b)
            if cf is None or cb is None:
                cells.append('ERR'); bad = True
                problems.append('%s on %s (%s): not an opaque colour (%s / %s)' % (fg, bg, tname, f, b))
                continue
            r = ratio(cf, cb)
            ok = r + 1e-9 >= need
            cells.append('%5.2f%s' % (r, '' if ok else '!'))
            if not ok:
                bad = True
            margin = r / need
            if worst is None or margin < worst[0]:
                worst = (margin, fg, bg, tname, r, need, f, b)
        if bad:
            fails += 1
        rows.append((fg, bg, need, cells, bad))

    w1 = max([len(r[0]) for r in rows] + [10])
    w2 = max([len(r[1]) for r in rows] + [10])
    print('fx1 contrast check: %s' % os.path.normpath(path))
    print('%-*s  %-*s  %4s  %7s  %7s  %s' % (w1, 'foreground', w2, 'background', 'min', 'light', 'dark', 'result'))
    for fg, bg, need, cells, bad in rows:
        if quiet and not bad:
            continue
        print('%-*s  %-*s  %4.1f  %7s  %7s  %s' % (w1, fg, w2, bg, need, cells[0], cells[1], 'FAIL' if bad else 'ok'))
    for p in problems:
        print('PROBLEM: ' + p)
    print('%d pairs x 2 themes checked, %d failing pair(s), %d other problem(s); %d light tokens, %d dark overrides'
          % (len(rows), fails, len(problems), len(light), len(dark)))
    if worst:
        print('closest to its limit: %s on %s (%s) = %.2f:1, needs %.1f:1  [%s on %s]'
              % (worst[1], worst[2], worst[3], worst[4], worst[5], worst[6], worst[7]))
    rc = 1 if (fails or problems) else 0
    if not args:                       # default run also checks the sajilo homes
        rc = max(rc, sajilo_check(here, light, dark, quiet))
    return rc


# ---- sajilo homes (2 Dec 2026): assets/css/sajilo.css --------------------------
# The --sj-* tokens sit on .sj and fall back fx1-tokens -> ds.css -> hex, so every
# pair is checked on four pages: admin light/dark (fx1-tokens.css) and SPA
# light/dark (ds.css only). "driver" pairs are checked with the always-dark
# .sj--dark block on top of each of the four. Same "pair:" syntax as above.
SJ_PAIRS = """
pair: --sj-ink on --sj-bg
pair: --sj-ink on --sj-surface
pair: --sj-ink on --sj-surface-2
pair: --sj-muted on --sj-bg
pair: --sj-muted on --sj-surface
pair: --sj-muted on --sj-surface-2
pair: --sj-primary on --sj-bg
pair: --sj-primary on --sj-surface
pair: --sj-on-primary on --sj-primary
pair: --sj-on-accent on --sj-accent
pair: --sj-on-success on --sj-success
pair: --sj-on-violet on --sj-violet
pair: --sj-on-danger on --sj-danger
pair: --sj-on-navy on --sj-navy
pair: --sj-on-navy on --sj-royal
pair: --sj-success on --sj-surface
pair: --sj-accent-text on --sj-surface
pair: --sj-surface on --sj-ink
pair: --sj-booked-ink on --sj-booked
pair: --sj-ladies-ink on --sj-ladies
pair: --sj-ladies-line on --sj-surface @3
pair: --sj-line-ctl on --sj-surface @3
pair: --sj-focus on --sj-surface @3
pair: --sj-ink on --sj-bg driver
pair: --sj-ink on --sj-surface driver
pair: --sj-ink on --sj-surface-2 driver
pair: --sj-muted on --sj-bg driver
pair: --sj-muted on --sj-surface driver
pair: --sj-success on --sj-surface driver
pair: --sj-accent-text on --sj-surface driver
pair: --sj-on-success on --sj-success driver
pair: --sj-on-accent on --sj-accent driver
pair: --sj-on-primary on --sj-primary driver
pair: --sj-on-danger on --sj-danger driver
pair: --sj-danger on --sj-bg @3 driver
pair: --sj-on-navy on --sj-navy driver
pair: --sj-on-navy on --sj-royal driver
pair: --sj-line-ctl on --sj-surface @3 driver
"""
SJ_PAIR = re.compile(r'pair:\s*(--[\w-]+)\s+on\s+(--[\w-]+)(?:\s+@\s*([\d.]+))?(\s+driver)?')
SJ_BASE, SJ_DARK, SJ_DRIVER = '.sj', ':root[data-theme="dark"] .sj', ':root .sj.sj--dark.sj--dark'


def split_top(sel):
    """split a selector list on top-level commas only (keeps :where(a,b) whole)"""
    out, depth, cur = [], 0, ''
    for ch in sel:
        depth += (ch == '(') - (ch == ')')
        if ch == ',' and depth == 0:
            out.append(cur); cur = ''
        else:
            cur += ch
    return out + [cur]


def sajilo_check(here, fx_light, fx_dark, quiet):
    css_dir = os.path.join(here, '..', 'assets', 'css')
    try:
        with open(os.path.join(css_dir, 'sajilo.css'), 'r', encoding='utf-8') as fh:
            sj = re.sub(r'/\*.*?\*/', '', fh.read(), flags=re.S)
        with open(os.path.join(css_dir, 'ds.css'), 'r', encoding='utf-8') as fh:
            ds = re.sub(r'/\*.*?\*/', '', fh.read(), flags=re.S)
    except OSError as e:
        print('sajilo: cannot read css: %s' % e)
        return 2
    toks, problems = {SJ_BASE: {}, SJ_DARK: {}, SJ_DRIVER: {}}, []
    try:
        for media, selector, body in blocks(sj):
            sel = selector.strip()
            if not media and sel in toks:
                toks[sel].update((k, v.strip()) for k, v in DECL.findall(body))
            if '@keyframes' in media:
                continue
            for part in (p.strip() for p in split_top(sel)):   # .sj root or a .sj-* class only
                if not re.match(r'^(:root(\[[^\]]+\])*\s+)?\.sj([\s.:>\[-]|$)', part):
                    problems.append('selector outside .sj: %s' % part)
                # the ratios above only hold if component colours win the cascade: a bare
                # element under .sj (.sj button = 0,1,1) beats .sj-cta/.sj-tile/.sj-sos (0,1,0)
                bare = re.sub(r':where\([^)]*\)', '', part)
                if re.match(r'^(:root\S*\s+)?\.sj(\.sj--[\w-]+)*\s+(button|input|select|textarea|a)(?![\w-])', bare) \
                        and re.search(r'(^|;)\s*(color|background)\s*:', body):
                    problems.append('element selector out-weighs component colours (use :where()): %s' % part)
    except ValueError as e:
        print('sajilo: CSS parse error: %s' % e)
        return 2
    m_l = re.search(r':root,:root\[data-theme="light"\]\{([^}]*)\}', ds)
    m_d = re.search(r'(?m)^:root\[data-theme="dark"\]\{([^}]*)\}', ds)
    if not (m_l and m_d):
        print('sajilo: ds.css :root blocks not found')
        return 2
    ds_light = dict((k, v.strip()) for k, v in DECL.findall(m_l.group(1)))
    ds_dark = dict(ds_light, **dict((k, v.strip()) for k, v in DECL.findall(m_d.group(1))))
    if '--sj-violet' not in toks[SJ_BASE] or '--sj-violet' not in toks[SJ_DARK]:
        problems.append('--sj-violet needs a light (.sj) and a dark value')
    pages = (('adm-l', fx_light, False), ('adm-d', dict(fx_light, **fx_dark), True),
             ('spa-l', ds_light, False), ('spa-d', ds_dark, True))
    rows, fails = [], 0
    for m in SJ_PAIR.finditer(SJ_PAIRS):
        fg, bg, need, drv = m.group(1), m.group(2), float(m.group(3) or 4.5), bool(m.group(4))
        cells, bad = [], False
        for pname, base, is_dark in pages:
            table = dict(base)
            table.update(toks[SJ_BASE])
            if is_dark:
                table.update(toks[SJ_DARK])
            if drv:
                table.update(toks[SJ_DRIVER])
            try:
                cf, cb = parse_color(resolve(fg, table)), parse_color(resolve(bg, table))
            except KeyError as e:
                cf = cb = None
                problems.append('%s on %s (%s): %s' % (fg, bg, pname, e))
            if cf is None or cb is None:
                cells.append('  ERR'); bad = True
                continue
            r = ratio(cf, cb)
            cells.append('%5.2f%s' % (r, '' if r + 1e-9 >= need else '!'))
            bad = bad or r + 1e-9 < need
        fails += 1 if bad else 0
        rows.append((fg, bg + (' [driver]' if drv else ''), need, cells, bad))
    print('')
    print('sajilo contrast check: assets/css/sajilo.css (admin = fx1-tokens.css, spa = ds.css)')
    print('%-18s  %-26s  %4s  %6s  %6s  %6s  %6s  %s' % ('foreground', 'background', 'min', 'adm-l', 'adm-d', 'spa-l', 'spa-d', 'result'))
    for fg, bg, need, cells, bad in rows:
        if quiet and not bad:
            continue
        print('%-18s  %-26s  %4.1f  %6s  %6s  %6s  %6s  %s' % ((fg, bg, need) + tuple(cells) + ('FAIL' if bad else 'ok',)))
    for p in problems:
        print('PROBLEM: ' + p)
    print('%d sajilo pairs x 4 pages checked, %d failing pair(s), %d other problem(s)' % (len(rows), fails, len(problems)))
    return 1 if (fails or problems) else 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
