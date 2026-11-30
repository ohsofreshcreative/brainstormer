import sys, json, hashlib
from pypdf import PdfReader
p=sys.argv[1]; r=PdfReader(p)
fonts=set(); imgs=0; sizes=set(); txt=[]
for pg in r.pages:
    sizes.add((round(float(pg.mediabox.width)),round(float(pg.mediabox.height))))
    res=pg.get('/Resources') or {}
    for f in (res.get('/Font') or {}).values(): fonts.add(str(f.get_object().get('/BaseFont')))
    for x in (res.get('/XObject') or {}).values():
        if x.get_object().get('/Subtype')=='/Image': imgs+=1
    txt.append(pg.extract_text())
all_t='\n'.join(txt)
need='ąćęłńóśźżŻÓŁĆĘŚĄŹŃ'
print(json.dumps({'pages':len(r.pages),'sizes_pt':sorted(sizes),'fonts':sorted(fonts),'images':imgs,
 'polish_missing':[c for c in need if c not in all_t],'has_cover_title':'Strategia UX' in all_t,
 'table_last_row_present':'Hipoteza 34:' in all_t,'table_rows_found':sum(f'Hipoteza {i}:' in all_t for i in range(1,35)),
 'sha256':hashlib.sha256(open(p,'rb').read()).hexdigest(),'bytes':len(open(p,'rb').read())},ensure_ascii=False))
