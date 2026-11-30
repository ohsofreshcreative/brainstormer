"""Próba PDF (etap 00): syntetyczne plansze 16:9 -> HTML -> headless Chromium -> PDF.

Prototyp, nie kod aplikacji. Użycie:
  python -I render_trial.py <chrome-headless-shell> <fonts_dir> <out_dir>

- dane wyłącznie syntetyczne (bez treści klientów),
- fonty i obraz wstawiane jako data: URI (renderer nie pobiera nic z sieci ani z dowolnych ścieżek),
- sieć renderera zablokowana (proxy na martwy port + host-resolver-rules),
- dwa przebiegi: --dump-dom (raport overflow liczony skryptem szablonu) i --print-to-pdf,
- wariant "unsplit" celowo przepełnia planszę -> eksport musi zostać zablokowany,
- wariant "split" dzieli długą tabelę na plansze kontynuacji -> overflow = 0.
"""
import base64
import json
import os
import struct
import subprocess
import sys
import time
import zlib

W, H = 1280, 720  # 16:9 w px CSS -> 960x540 pt w PDF
ROWS_PER_TABLE_SLIDE = 10
OVERFLOW_TOLERANCE_PX = 1
TIMEOUT_S = 60


def png_gradient(w=640, h=360):
    raw = b''
    for y in range(h):
        raw += b'\x00' + bytes(
            v for x in range(w) for v in (int(116 + 80 * x / w), int(82 * y / h), int(232 - 60 * y / h))
        )

    def chunk(t, d):
        return struct.pack('>I', len(d)) + t + d + struct.pack('>I', zlib.crc32(t + d) & 0xffffffff)

    return b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', w, h, 8, 2, 0, 0, 0)) + chunk(
        b'IDAT', zlib.compress(raw, 9)) + chunk(b'IEND', b'')


def b64(path_or_bytes, mime):
    data = path_or_bytes if isinstance(path_or_bytes, bytes) else open(path_or_bytes, 'rb').read()
    return f'data:{mime};base64,' + base64.b64encode(data).decode()


def esc(s):
    return s.replace('&', '&amp;').replace('<', '&lt;').replace('>', '&gt;')


def table_rows(n):
    words = ['Zażółć gęślą jaźń', 'Źródło: warsztat', 'Łódź, Kraków, Gdańsk', 'Ćwiczenie ścieżki', 'Ńiska konwersja']
    return [[f'{i + 1}', words[i % 5], f'Hipoteza {i + 1}: użytkownik szuka ofert w ciągu {i % 7 + 1} dni', f'{(i * 13) % 100}%'] for i in range(n)]


def slides(split):
    rows = table_rows(34)
    out = [
        {'id': 'cover', 'type': 'cover', 'title': 'Strategia UX — próba renderera', 'subtitle': 'Zażółć gęślą jaźń · ŻÓŁĆ GĘŚLĄ JAŹŃ · ąćęłńóśźż'},
        {'id': 'content-img', 'type': 'content', 'title': 'Plansza z obrazem i tłem', 'image': True,
         'text': 'Treść syntetyczna z polskimi znakami: źdźbło, żółw, łąka, gęś, ćma, ńaście. ' * 3},
    ]
    if split:
        for k in range(0, len(rows), ROWS_PER_TABLE_SLIDE):
            part = rows[k:k + ROWS_PER_TABLE_SLIDE]
            out.append({'id': f'table-{k // ROWS_PER_TABLE_SLIDE + 1}', 'type': 'content',
                        'title': 'Długa tabela' + (' (cd.)' if k else ''), 'table': part})
    else:
        out.append({'id': 'table-1', 'type': 'content', 'title': 'Długa tabela (bez podziału)', 'table': rows})
    return out


def html(split, fonts_dir):
    ff = ''
    # Pierwszy przebieg z zakresem tylko U+0000-00FF dał fallback Arial dla "—" (U+2014):
    # zakres musi obejmować interpunkcję ogólną, tak jak podzbiór latin fontsource.
    for sub, rng in (('latin', 'U+0000-00FF,U+0131,U+0152-0153,U+02BB-02BC,U+02C6,U+02DA,U+02DC,U+0304,U+0308,U+0329,U+2000-206F,U+20AC,U+2122,U+2191,U+2193,U+2212,U+2215,U+FEFF,U+FFFD'),
                     ('latin-ext', 'U+0100-02BA,U+02BD-02C5,U+02C7-02CC,U+02CE-02D7,U+02DD-02FF,U+0304,U+0308,U+0329,U+1D00-1DBF,U+1E00-1E9F,U+1EF2-1EFF,U+2020,U+20A0-20AB,U+20AD-20C0,U+2113,U+2C60-2C7F,U+A720-A7FF')):
        for w in (400, 700):
            ff += (f"@font-face{{font-family:'InterLocal';font-weight:{w};unicode-range:{rng};"
                   f"src:url({b64(os.path.join(fonts_dir, f'inter-{sub}-{w}.woff2'), 'font/woff2')}) format('woff2')}}\n")
    img = b64(png_gradient(), 'image/png')
    body = ''
    for n, s in enumerate(slides(split), 1):
        cls = 'cover' if s['type'] == 'cover' else 'content'
        inner = f"<h1>{esc(s['title'])}</h1>"
        if s.get('subtitle'):
            inner += f"<p class='sub'>{esc(s['subtitle'])}</p>"
        if s.get('image'):
            inner += f"<div class='cols'><img src='{img}' alt=''><p>{esc(s['text'])}</p></div>"
        if s.get('table'):
            inner += '<table><thead><tr><th>#</th><th>Źródło</th><th>Hipoteza</th><th>Pewność</th></tr></thead><tbody>'
            inner += ''.join('<tr>' + ''.join(f'<td>{esc(c)}</td>' for c in r) + '</tr>' for r in s['table'])
            inner += '</tbody></table>'
        body += (f"<section class='slide {cls}' data-slide='{s['id']}'><div class='frame'>{inner}</div>"
                 f"<footer>Brainstormer · {n}</footer></section>")
    css = f"""{ff}
@page {{ size: {W}px {H}px; margin: 0; }}
* {{ box-sizing: border-box; -webkit-print-color-adjust: exact; print-color-adjust: exact; }}
html, body {{ margin: 0; font-family: 'InterLocal', sans-serif; color: #211D32; }}
.slide {{ width: {W}px; height: {H}px; position: relative; overflow: hidden; page-break-after: always; break-after: page; }}
.cover {{ background: linear-gradient(135deg, #171525 0%, #7452E8 100%); color: #fff; }}
.content {{ background: #F5F4F8; }}
.frame {{ position: absolute; inset: 56px 64px 72px 64px; overflow: hidden; }}
h1 {{ font-weight: 700; font-size: 40px; margin: 0 0 24px; }}
.sub {{ font-size: 24px; }}
.cols {{ display: grid; grid-template-columns: 1fr 1fr; gap: 32px; }}
img {{ width: 100%; border-radius: 16px; display: block; }}
table {{ width: 100%; border-collapse: collapse; font-size: 15px; background: #fff; }}
th, td {{ border: 1px solid #E5E1ED; padding: 8px 10px; text-align: left; }}
footer {{ position: absolute; left: 64px; bottom: 28px; font-size: 13px; color: #6D687D; }}
.cover footer {{ color: #fff; }}
"""
    # Skrypt należy do szablonu renderera (zaufany), nie pochodzi od klienta.
    script = """
document.fonts.ready.then(() => {
  const r = [...document.querySelectorAll('.slide')].map(s => {
    const f = s.querySelector('.frame');
    return { id: s.dataset.slide, overflow_px: Math.max(0, f.scrollHeight - f.clientHeight) };
  });
  const fonts = [...document.fonts].filter(f => f.status === 'loaded').map(f => f.family + ':' + f.weight);
  const pre = document.createElement('pre'); pre.id = 'bstorm-report'; pre.style.display = 'none';
  pre.textContent = JSON.stringify({ slides: r, fonts_loaded: fonts });
  document.body.appendChild(pre);
});
"""
    return f"<!doctype html><html lang='pl'><head><meta charset='utf-8'><style>{css}</style></head><body>{body}<script>{script}</script></body></html>"


def chrome(binary, args, out_dir, tag):
    profile = os.path.join(out_dir, f'profile-{tag}')
    cmd = ['/usr/bin/time', '-l', binary, '--headless', '--no-sandbox', '--disable-gpu', '--no-first-run',
           '--disable-extensions', '--disable-background-networking', '--disable-sync',
           '--proxy-server=http://127.0.0.1:9', '--host-resolver-rules=MAP * ~NOTFOUND',
           '--js-flags=--max-old-space-size=256', f'--user-data-dir={profile}', '--virtual-time-budget=5000'] + args
    t = time.time()
    p = subprocess.run(cmd, capture_output=True, timeout=TIMEOUT_S)
    rss = None
    for line in p.stderr.decode(errors='replace').splitlines():
        if 'maximum resident set size' in line:
            rss = int(line.split()[0])
    return p, round(time.time() - t, 2), rss


def main():
    binary, fonts_dir, out_dir = sys.argv[1:4]
    os.makedirs(out_dir, exist_ok=True)
    summary = {}
    for split in (False, True):
        tag = 'split' if split else 'unsplit'
        src = os.path.join(out_dir, f'trial-{tag}.html')
        open(src, 'w', encoding='utf-8').write(html(split, fonts_dir))
        url = 'file://' + src
        p, secs, rss = chrome(binary, ['--dump-dom', url], out_dir, tag + '-dom')
        dom = p.stdout.decode('utf-8', errors='replace')
        start = dom.find('<pre id="bstorm-report"')
        report = None
        if start >= 0:
            j = dom[dom.find('>', start) + 1:dom.find('</pre>', start)]
            report = json.loads(j.replace('&quot;', '"').replace('&amp;', '&'))
        over = [s for s in (report or {}).get('slides', []) if s['overflow_px'] > OVERFLOW_TOLERANCE_PX]
        entry = {'dom_exit': p.returncode, 'dom_seconds': secs, 'dom_peak_rss_bytes': rss, 'report': report,
                 'overflowing_slides': over, 'export_allowed': report is not None and not over}
        if entry['export_allowed']:
            pdf = os.path.join(out_dir, f'trial-{tag}.pdf')
            p2, secs2, rss2 = chrome(binary, ['--no-pdf-header-footer', f'--print-to-pdf={pdf}', url], out_dir, tag + '-pdf')
            entry.update({'pdf_exit': p2.returncode, 'pdf_seconds': secs2, 'pdf_peak_rss_bytes': rss2,
                          'pdf': pdf if os.path.exists(pdf) else None})
        summary[tag] = entry
    print(json.dumps(summary, ensure_ascii=False, indent=1))


if __name__ == '__main__':
    main()
