"""Serializuje formularz POST zawierający pole lock_version z pliku HTML (input/textarea/select) do pliku curl --data (urlencoded).
Użycie: python3 -I form_post.py <page.html> <out.txt> [nazwa=wartość ...]  (nadpisania pól)."""
import sys
from html.parser import HTMLParser
from urllib.parse import quote


class Form(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.forms, self.fields, self.inside, self.done, self.text, self.select, self.opt = [], [], False, False, None, None, None

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag == 'form' and (a.get('method') or '').lower() == 'post':
            self.inside, self.fields = True, []
        if not self.inside:
            return
        if tag == 'option':
            if self.select is not None:
                self.opt = a
            return
        if 'name' not in a:
            return
        if tag == 'input':
            t = a.get('type', 'text')
            if t in ('checkbox', 'radio') and 'checked' not in a:
                return
            if t not in ('submit', 'button'):
                self.fields.append([a['name'], a.get('value', '')])
        elif tag == 'textarea':
            self.text = [a['name'], '']
        elif tag == 'select':
            self.select = [a['name'], None, None]

    def handle_startendtag(self, tag, attrs):
        self.handle_starttag(tag, attrs)

    def handle_data(self, data):
        if self.text is not None:
            self.text[1] += data

    def handle_endtag(self, tag):
        if tag == 'textarea' and self.text is not None:
            v = self.text[1][1:] if self.text[1].startswith('\n') else self.text[1]
            self.fields.append([self.text[0], v])
            self.text = None
        elif tag == 'option' and self.select is not None and self.opt is not None:
            if self.select[2] is None:
                self.select[2] = self.opt.get('value', '')
            if 'selected' in self.opt:
                self.select[1] = self.opt.get('value', '')
            self.opt = None
        elif tag == 'select' and self.select is not None:
            self.fields.append([self.select[0], self.select[1] if self.select[1] is not None else self.select[2] or ''])
            self.select = None
        elif tag == 'form' and self.inside:
            self.inside = False
            self.forms.append(self.fields)


f = Form()
f.feed(open(sys.argv[1], encoding='utf-8').read())
over = dict(x.split('=', 1) for x in sys.argv[3:])
fields = next(x for x in f.forms if any(k == 'lock_version' for k, _ in x))
out = [[k, over.pop(k) if k in over else v] for k, v in fields] + [[k, v] for k, v in over.items()]
open(sys.argv[2], 'w').write('&'.join(quote(k) + '=' + quote(v) for k, v in out))
print(len(out))
