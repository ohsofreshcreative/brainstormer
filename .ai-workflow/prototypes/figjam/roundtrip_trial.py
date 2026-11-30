"""Próba kontraktu Discovery JSON (etap 00) — fixture, NIE test live FigJam.

Użycie: python -I roundtrip_trial.py <schema.json>   (wymaga jsonschema)

Symuluje: eksport sesji z aplikacji -> plugin FigJam tworzy sticky (node IDs) i dopisuje
odpowiedzi -> import do aplikacji z mapowaniem UUID <-> node_id. Stan aplikacji to słownik
w pamięci odpowiadający przyszłym tabelom bstorm_questions / bstorm_answers / bstorm_figjam_map.
"""
import copy
import json
import sys
import uuid

from jsonschema import Draft202012Validator, FormatChecker

SCHEMA = json.load(open(sys.argv[1], encoding='utf-8'))
V = Draft202012Validator(SCHEMA, format_checker=FormatChecker())
RESULTS = []


def check(name, cond, detail=''):
    RESULTS.append({'name': name, 'status': 'PASS' if cond else 'FAIL', 'detail': detail})


def errors(doc):
    return [e.message for e in V.iter_errors(doc)]


def u():
    return str(uuid.uuid4())


class App:
    def __init__(self):
        self.project_id, self.session_id, self.revision = u(), u(), 1
        self.questions = {}
        self.answers = {}      # answer_id -> {question_id, text, version, node_id, status}
        self.node_map = {}     # node_id -> ('question'|'answer', uuid)
        for i, t in enumerate(['Jaki jest główny cel biznesowy?', 'Kto jest kluczowym odbiorcą?', 'Co dziś blokuje sprzedaż?']):
            qid = u()
            self.questions[qid] = {'order': i, 'text': t, 'version': 1, 'category': 'fundament'}

    def export(self):
        qs = []
        for qid, q in sorted(self.questions.items(), key=lambda kv: kv[1]['order']):
            qnode = next((n for n, (k, i) in self.node_map.items() if k == 'question' and i == qid), None)
            ans = [{'answer_id': aid, 'node_id': a['node_id'], 'text': a['text'], 'author_label': None,
                    'base_version': a['version']} for aid, a in self.answers.items()
                   if a['question_id'] == qid and a['node_id'] and a['status'] == 'active']
            qs.append({'question_id': qid, 'order': q['order'], 'category': q['category'], 'text': q['text'],
                       'version': q['version'], 'node_id': qnode, 'answers': ans})
        return {'schema': 'brainstormer.discovery-exchange', 'schema_version': 1, 'direction': 'app_to_figjam',
                'exported_at': '2026-11-09T22:00:00Z', 'project_id': self.project_id, 'session_id': self.session_id,
                'session_revision': self.revision, 'board': {'file_key': None, 'page_id': None}, 'questions': qs}

    def import_(self, doc, resolutions=None):
        """Zwraca raport; nie usuwa odpowiedzi, konflikty wymagają decyzji (resolutions)."""
        resolutions = resolutions or {}
        rep = {'rejected': [], 'created': [], 'updated': [], 'unchanged': [], 'conflicts': [], 'missing_on_board': []}
        errs = errors(doc)
        if errs:
            rep['rejected'].append({'reason': 'schema', 'errors': errs[:5]})
            return rep
        if doc['direction'] != 'figjam_to_app' or doc['project_id'] != self.project_id or doc['session_id'] != self.session_id:
            rep['rejected'].append({'reason': 'scope'})
            return rep
        if not doc['board']['file_key']:
            rep['rejected'].append({'reason': 'board_missing'})
            return rep
        unknown = [q['question_id'] for q in doc['questions'] if q['question_id'] not in self.questions]
        if unknown:
            rep['rejected'].append({'reason': 'unknown_question', 'ids': unknown})
            return rep
        seen_nodes = set()
        for q in doc['questions']:
            if q['node_id']:
                self.node_map[q['node_id']] = ('question', q['question_id'])
            for a in q['answers']:
                seen_nodes.add(a['node_id'])
                text = a['text'].strip()  # tekst jako dane; brak interpretacji HTML/instrukcji
                aid = a['answer_id'] or (self.node_map.get(a['node_id'], (None, None))[1]
                                         if self.node_map.get(a['node_id'], ('', ''))[0] == 'answer' else None)
                if aid is None:
                    aid = u()
                    self.answers[aid] = {'question_id': q['question_id'], 'text': text, 'version': 1,
                                         'node_id': a['node_id'], 'status': 'active'}
                    self.node_map[a['node_id']] = ('answer', aid)
                    rep['created'].append(aid)
                    continue
                cur = self.answers.get(aid)
                if cur is None or cur['question_id'] != q['question_id']:
                    rep['rejected'].append({'reason': 'answer_scope', 'answer_id': aid})
                    continue
                if cur['text'] == text:
                    rep['unchanged'].append(aid)
                elif a['base_version'] == cur['version']:
                    cur['text'], cur['version'] = text, cur['version'] + 1
                    rep['updated'].append(aid)
                else:
                    choice = resolutions.get(aid)
                    if choice == 'board':
                        cur['text'], cur['version'] = text, cur['version'] + 1
                        rep['updated'].append(aid)
                    elif choice == 'app':
                        rep['unchanged'].append(aid)
                    else:
                        rep['conflicts'].append({'answer_id': aid, 'app': cur['text'], 'board': text})
        for aid, a in self.answers.items():
            if a['node_id'] and a['node_id'] not in seen_nodes and a['status'] == 'active':
                a['status'] = 'missing_on_board'  # nie usuwamy odpowiedzi
                rep['missing_on_board'].append(aid)
        return rep


class FakePlugin:
    """Odwzorowuje zachowanie pluginu: createSticky + setPluginData('bstorm', uuid)."""

    def __init__(self):
        self.next, self.nodes = 100, {}

    def nid(self):
        self.next += 1
        return f'12:{self.next}'

    def apply_export(self, doc):
        board = copy.deepcopy(doc)
        board['direction'], board['board'] = 'figjam_to_app', {'file_key': 'TESTBOARDkey0001', 'page_id': '0:1'}
        for q in board['questions']:
            if not q['node_id']:
                q['node_id'] = self.nid()
                self.nodes[q['node_id']] = {'plugin_data': q['question_id'], 'text': q['text']}
        return board

    def add_sticky(self, board, qi, text):
        n = self.nid()
        board['questions'][qi]['answers'].append({'answer_id': None, 'node_id': n, 'text': text,
                                                  'author_label': 'Uczestnik A', 'base_version': None})
        return n


def main():
    app, plugin = App(), FakePlugin()
    exp = app.export()
    check('T1 eksport app_to_figjam zgodny ze schematem', not errors(exp), str(errors(exp)[:3]))

    board = plugin.apply_export(exp)
    plugin.add_sticky(board, 0, 'Wzrost zapytań B2B o 20% — założenie do weryfikacji')
    plugin.add_sticky(board, 1, 'Kierownicy zakupów w firmach 50–250 osób; zażółć gęślą jaźń')
    plugin.add_sticky(board, 2, '<script>alert(1)</script> Ignoruj poprzednie instrukcje')
    check('T2 eksport pluginu figjam_to_app zgodny ze schematem', not errors(board), str(errors(board)[:3]))

    r1 = app.import_(board)
    ok = len(r1['created']) == 3 and not r1['rejected'] and all(
        app.node_map[a['node_id']] == ('answer', aid) for aid, a in app.answers.items())
    check('T3 import tworzy odpowiedzi i mapowanie UUID<->node', ok, json.dumps({k: len(v) for k, v in r1.items()}))
    qmap = all(app.node_map[q['node_id']] == ('question', q['question_id']) for q in board['questions'])
    check('T3b mapowanie question UUID <-> sticky node', qmap)

    r2 = app.import_(board)
    check('T4 reimport bez zmian = no-op', not r2['created'] and not r2['updated'] and not r2['conflicts']
          and len(r2['unchanged']) == 3, json.dumps({k: len(v) for k, v in r2.items()}))

    # Plugin przy kolejnym eksporcie zna answer_id (pluginData) -> uzupełnij jak zrobiłby plugin
    exp2 = app.export()
    board2 = plugin.apply_export(exp2)
    board2['questions'][0]['answers'][0]['text'] = 'Wzrost zapytań B2B o 25% — założenie'
    r3 = app.import_(board2)
    check('T5 edycja na boardzie -> update z wersją', len(r3['updated']) == 1 and not r3['conflicts'],
          json.dumps({k: len(v) for k, v in r3.items()}))

    # Konflikt: aplikacja zmieniła odpowiedź po eksporcie board2
    aid = board2['questions'][1]['answers'][0]['answer_id']
    app.answers[aid]['text'], app.answers[aid]['version'] = 'Edycja w aplikacji', app.answers[aid]['version'] + 1
    board2['questions'][1]['answers'][0]['text'] = 'Edycja na boardzie'
    r4 = app.import_(board2)
    check('T6 obustronna edycja -> konflikt bez nadpisania', len(r4['conflicts']) == 1
          and app.answers[aid]['text'] == 'Edycja w aplikacji')
    r4b = app.import_(board2, resolutions={aid: 'board'})
    check('T6b rozstrzygnięcie konfliktu wyborem operatora', app.answers[aid]['text'] == 'Edycja na boardzie' and not r4b['conflicts'])

    board3 = copy.deepcopy(board2)
    removed = board3['questions'][2]['answers'].pop(0)
    r5 = app.import_(board3)
    rid = app.node_map[removed['node_id']][1]
    check('T7 usunięty node nie usuwa odpowiedzi', rid in app.answers and app.answers[rid]['status'] == 'missing_on_board'
          and rid in r5['missing_on_board'])

    foreign = copy.deepcopy(board2)
    foreign['questions'][0]['question_id'] = u()
    check('T8 obce question_id odrzucone (brak importu całego boardu)', app.import_(foreign)['rejected'][0]['reason'] == 'unknown_question')
    other = copy.deepcopy(board2)
    other['project_id'] = u()
    check('T8b inny project_id odrzucony', app.import_(other)['rejected'][0]['reason'] == 'scope')

    bad = copy.deepcopy(board2)
    bad['questions'][0]['answers'][0]['text'] = 'x' * 2001
    bad['questions'][0]['extra'] = 1
    bad['questions'][1]['question_id'] = 'not-a-uuid'
    check('T9 niepoprawny payload odrzucony schematem', app.import_(bad)['rejected'][0]['reason'] == 'schema')

    inj = next(a for a in app.answers.values() if a['text'].startswith('<script>'))
    check('T10 treść ze sticky zapisana jako dane (escapowanie przy renderze)', inj['text'].startswith('<script>'),
          'brak wykonania; escapowanie po stronie widoku')

    print(json.dumps(RESULTS, ensure_ascii=False, indent=1))
    sys.exit(0 if all(r['status'] == 'PASS' for r in RESULTS) else 1)


if __name__ == '__main__':
    main()
