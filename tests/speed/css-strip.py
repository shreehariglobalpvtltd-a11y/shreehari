# css-strip.py ROOT : removes the rules dead.py proved unmatchable, then empty @media/@supports blocks; checks the rest is unchanged
import json, os, re, sys, importlib.util
ROOT = sys.argv[1]; HERE = os.path.dirname(os.path.abspath(__file__))
spec = importlib.util.spec_from_file_location('dead', os.path.join(HERE, 'css-dead.py'))
sys.argv = [os.path.join(HERE, 'css-dead.py'), ROOT]
import io, contextlib
with contextlib.redirect_stdout(io.StringIO()):
    dead = importlib.util.module_from_spec(spec); spec.loader.exec_module(dead)
os.chdir(ROOT)
def rules_of(src):
    return dead.walk(src, 0, len(src), [], [])
total_before = total_after = 0
for f in sorted(x for x in dead.files if x.startswith('assets/css/') and x.endswith('.css') and not x.endswith('fx1-tokens.css')):
    raw = open(f, 'rb').read(); crlf = b'\r\n' in raw
    src = raw.decode('utf8')
    rs = rules_of(src)
    cut = []
    for (a, b, pre, ctx, kind) in rs:
        if kind == 'rule':
            sels = dead.split_top(pre)
            if all(dead.sel_dead(s) for s in sels): cut.append((a, b))
    if not cut: continue
    out = []; pos = 0
    for a, b in cut:
        ls = src.rfind('\n', 0, a) + 1
        if src[ls:a].strip() == '': a = ls
        e = b
        m = re.match(r'[ \t]*\r?\n', src[e:])
        if m: e += m.end()
        out.append(src[pos:a]); pos = e
    out.append(src[pos:]); new = ''.join(out)
    # drop @media/@supports blocks left with nothing but whitespace/comments
    for _ in range(4):
        new2 = re.sub(r'(?m)^[ \t]*@(media|supports)[^{;]*\{(?:\s|/\*(?:(?!\*/).)*?\*/)*\}[ \t]*\r?\n?', '', new, flags=re.S)
        if new2 == new: break
        new = new2
    keep_old = [(pre, src[a:b], tuple(ctx)) for (a, b, pre, ctx, kind) in rs if (a, b) not in set(cut)]
    keep_new = [(pre, new[a:b], tuple(ctx)) for (a, b, pre, ctx, kind) in rules_of(new)]
    norm = lambda L: [(re.sub(r'\s+', ' ', p), re.sub(r'\s+', ' ', t), tuple(re.sub(r'\s+', ' ', c) for c in x)) for p, t, x in L]
    if norm(keep_old) != norm(keep_new):
        print('MISMATCH', f); continue
    open(f, 'wb').write(new.encode('utf8'))
    total_before += len(src); total_after += len(new)
    print(f'{f}: {len(cut)} rules, {len(src)} -> {len(new)}')
print('total', total_before, '->', total_after)
