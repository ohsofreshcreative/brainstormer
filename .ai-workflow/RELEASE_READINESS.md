# RELEASE_READINESS — Brainstormer (etap 13, 2026-11-10)

**Werdykt:**
- **Gotowość lokalna: TAK** (scope local, wszystkie krytyczne scenariusze PASS na danych syntetycznych).
- **Gotowość live: NIE**. AI live jest `not_configured`, a FigJam live `blocked / not_verified`. Oba blockery wymagają działań operatora (sekcja 3).
- Nic nie zostało wdrożone, wypchnięte ani opublikowane. Zmiany w repozytorium nie są zacommitowane.

## 1. Macierz local / contract / live
| Obszar | Local (lokalnie, syntetycznie) | Contract (kontrakt bez usługi zewnętrznej) | Live (realna usługa) | Dowód |
|---|---|---|---|---|
| Projekty, role, członkostwo, IDOR, CSRF | PASS | — | n/d | regresja: integration, http_smoke, http_* wszystkich etapów; e2e X1–X3 |
| Materiały: upload, walidacja, parsowanie PDF/TXT/obrazy, limity | PASS | — | n/d | sources_integration, http_sources, pdf_real, ui_stage03 |
| Wiedza: rewizje, źródła, konflikty, snapshoty | PASS | — | n/d | knowledge_integration, http_knowledge |
| Discovery w aplikacji | PASS | — | n/d | discovery_integration, e2e A1–A3 (A3: synteza z odpowiedzi w aplikacji) |
| FigJam: plik wymiany v1, podgląd, import, no-op reimport, mapa node ID | PASS | PASS (schemat `Exchange::SCHEMA`, plugin z fixture board) | **BLOCKED / NOT_VERIFIED** | figjam_integration, figjam_connector, figjam_contract, http_figjam, e2e B1–B3; STAGE-07 blocker |
| Synteza i przegląd propozycji (pochodzenie, idempotencja) | PASS | — | n/d | synthesis_integration, e2e A3, B3 |
| UX Strategy / Marketing Strategy niezależnie (oba warianty workflow) | PASS (FIXTURE) | PASS (schematy wyjścia, walidator) | **NOT_CONFIGURED** (AI) | strategy_ux_integration, marketing_integration, e2e A4, B4–B6 |
| Wspólny fakt → stale w obu raportach, ręczne poprawki zachowane | PASS | — | n/d | e2e B7 (hashe treści przed/po) |
| Edytor plansz: autosave, 409, historia, undo/redo | PASS | — | n/d | editor_integration, http_editor, ui_stage11, e2e A5–A7 |
| Szablony i tła (dziedziczenie, wyjątki, assety prywatne) | PASS | — | n/d | export_integration T1–T10, ui_stage12 |
| Eksport PDF (renderer izolowany, bez sieci, overflow blokuje) | PASS | PASS (przypięty renderer 158.0.8127.18) | n/d (lokalny renderer) | export_integration, http_export, e2e A8–A10, B9–B10 |
| Joby: restart workera, osierocone, anulowanie, duplikaty | PASS | — | n/d | worker_restart.sh (SIGKILL), e2e B8, B10 |
| Backup / restore na dodatkowym środowisku | PASS | — | n/d | STAGE-13 (bstorm_restore_env: migrate + integralność SHA) |
| Wydajność na datasecie syntetycznym | ZMIERZONE (budżet w AUDIT.md) | — | n/d | samples/stage13/perf-*.json |
| UI / klawiatura 1440/1024/768/375 | PASS | — | n/d | ui_check, ui_stage02–ui_stage12 (headless) |

`n/d` oznacza, że obszar nie korzysta z usługi zewnętrznej, więc gotowość lokalna jest równoznaczna z gotowością funkcji.

## 2. Krytyczne scenariusze E2E (etap 13)
| Scenariusz | Wynik | Dowód |
|---|---|---|
| a) materiały lokalne → Discovery w aplikacji → synteza → **tylko UX** → edycja → PDF | PASS (A1–A10) | `tests/brainstormer/e2e_workflows.php`; `samples/stage13/e2e-a-ux.pdf` (22 str.) |
| b) eksport FigJam → import odpowiedzi → reimport no-op → **marketing** → potem UX z tego samego snapshotu → oba PDF | PASS (B1–B10), **fixture boardu** — nie live | `samples/stage13/e2e-b-marketing.pdf` (26 str.), `e2e-b-ux.pdf` (22 str.) |
| Zmiana wspólnego faktu → stale w UX i marketingu, ręczne poprawki nietknięte | PASS (B7) | hashe rewizji przed i po identyczne; sekcje stale z zależnością |
| Restart workera w trakcie joba / anulowanie eksportu | PASS (B8, B10, W0–W5) | `worker_restart.sh` (realny SIGKILL) |
| Izolacja projektów, viewer bez zapisu, 0 połączeń wychodzących | PASS (X1–X3) | e2e; http_* |
| Przegląd wizualny wszystkich 70 stron trzech PDF | PASS | `ui-reference/stage13/sheet-e2e-*.png` |

## 3. Blockery live (właściciel i kolejny krok)
| Blocker | Właściciel | Kolejny krok | Jak potwierdzić |
|---|---|---|---|
| **AI live nieskonfigurowane** (`wp bstorm ai status`: brak FORMAT, ENDPOINT, API_KEY, MODEL, cen, budżetów, DATA_SCOPE_ACK) | właściciel produktu / operator | wybór dostawcy, akceptacja zakresu danych i polityki, ustalenie budżetu dziennego (globalnie i per projekt), stałe w `wp-config.php` poza repo | `wp bstorm ai contract` → PASS (`{"ok":true}`); potem generacja jednej sekcji na danych syntetycznych |
| **FigJam live round-trip niezweryfikowany** (etap 07) | operator | testowy pusty board + zgoda na zapis karteczek; import `connectors/figjam/manifest.json` w Figma desktop | scenariusz z `FIGJAM_CONNECTOR.md` → „Akceptacja live” (6 kroków, screenshoty, oba pliki JSON bez danych klienta) |

Do czasu wykonania tych kroków pełna gotowość live ma status **NOT_VERIFIED / BLOCKED**. Agent nie konfiguruje kluczy, nie wysyła materiałów do zewnętrznego modelu i nie zapisuje do FigJam.

## 4. Znane ograniczenia
1. Pickery projektów w innych modułach pobierają do 200 projektów bez komunikatu. Lista projektów i lista wiedzy są stronicowane (24 i 100 na stronę). Materiały (≤ 100 na projekt) i pytania (≤ 200 na sesję) mają twarde limity zamiast paginacji.
2. Sesja Discovery z 200 pytaniami to około 0,8 MB HTML (100 pytań = 383 KB). Działa, ale przy dalszym wzroście należałoby stronicować sekcje.
3. Plakietki pochodzenia (np. FIXTURE, „z badań”) są drukowane na blokach PDF, także na okładce. To decyzja do potwierdzenia przez właściciela.
4. Treść generowana w trybie FIXTURE jest syntetyczna i ogólna. Jakość merytoryczną raportów da się ocenić dopiero z AI live.
5. Brak automatycznego dzielenia tabel na plansze „(cd.)”: przepełnienie blokuje eksport do czasu ręcznego podziału.
6. Ustawienia szablonu projektu nie są wersjonowane w rewizji dokumentu. Eksport korzysta z zamrożonego snapshotu, ale przywrócenie rewizji nie przywraca starego szablonu.
7. Renderer korzysta z chrome-headless-shell z cache Playwright użytkownika. Na serwerze trzeba zainstalować przypiętą rewizję albo ustawić `BSTORM_CHROME_BIN`.
8. Joby wykonuje także WP-Cron przy dowolnym żądaniu. Na produkcji zalecany jest systemowy cron albo launchd z `jobs work` oraz `DISABLE_WP_CRON`.
9. Automatyczne czyszczenie logów jobów, AI i aktywności nie jest wdrożone (propozycja 90 dni do decyzji). Logi nie zawierają treści dokumentów ani sekretów.
10. Usługi strony Local (mysqld, php-fpm, nginx) uruchomiono w etapach 12–13 ręcznie w tle. Po restarcie komputera stronę uruchamia się w Local.
11. Plik `key` (prywatny klucz OpenSSH) jest śledzony w Git. Ryzyko istnieje od etapu 00, poza zakresem roadmapy. Decyzja o usunięciu lub rotacji należy do właściciela.

## 5. Dowody i sposób powtórzenia
- Raport etapu: `reports/STAGE-13.md` i `.json` (testy z kodami wyjścia, migracja 0010 z backupem i restore).
- Komendy: `TEST_COMMANDS.md`. Operacje: `OPERATIONS.md`. Użytkownik: `USER_GUIDE.md`.
- Próbki PDF: `samples/stage13/`, `samples/stage12/`. Zrzuty UI: `ui-reference/stage02…stage13/`.
- Dane testowe są wyłącznie syntetyczne (`TEST-*`, konta `bstorm_test_*`), bez materiałów Vakpol w próbkach i zrzutach.
