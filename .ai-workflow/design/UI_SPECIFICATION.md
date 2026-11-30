# Brainstormer — Design Assets

## Cel i źródło prawdy

Paczka wizualna do implementacji przez Claude Code. Nie jest roadmapą.
`dashboard.png` to oryginalny mockup dostarczony przez użytkownika, 1536 × 1024 px. Jest nadrzędną referencją kompozycji, kolorów, proporcji i treści. Nie zastępować aplikacji pojedynczym screenshotem: nawigacja, przyciski, miniatury, edytor i inspektor muszą być prawdziwymi komponentami.

`character.jpg` to oryginalna postać razem z ciemnym tłem i neonowym glow, wykadrowana bez generowania z lewego dolnego obszaru mockupu (x=0, y=500, szerokość=256, wysokość=524 px). JPEG najwyższej jakości, bez przezroczystości. Nie używać wcześniejszego character.png. Zachowano oryginalny wygląd postaci i światła. Rozdzielczość odpowiada skali sidebara w dashboardzie; nie powiększać znacząco ponad 256 CSS px.

## Geometria referencyjna — desktop 1536 × 1024

Współrzędne w pikselach, początek w lewym górnym rogu. Wartości przybliżone na podstawie obrazu, bez źródłowego pliku projektowego.

| Obszar | x / y | szerokość / wysokość |
| --- | --- | --- |
| Ciemny sidebar | 0 / 0 | 256 / 1024 |
| Nagłówek i zakładki | 256 / 0 | 1280 / 165 |
| Panel „Strony raportu” | 272 / 191 | 223 / 817 |
| Główna kolumna edytora | 515 / 181 | 660 / pozostała wysokość |
| Okładka raportu | 515 / 239 | 660 / 429 |
| Następna strona raportu | 516 / 691 | 660 / 316 widoczne |
| Inspektor po prawej | 1191 / 182 | 337 / pozostała wysokość |

Odstępy między kolumnami około 16–20 px, promienie dużych kart 16 px, kontrolek 10–12 px. Jasne panele mają subtelną obwódkę i delikatny cień, bez ciężkich kontrastowych ramek. Główna powierzchnia ma bardzo jasny lawendowy odcień i miękkie rozświetlenia.

## Kolory i typografia

Przybliżone tokeny startowe; porównać wizualnie z dashboardem po implementacji:

| Token | Wartość |
| --- | --- |
| sidebar / ciemne CTA | #11101F |
| tło aplikacji | #F4F1FF |
| powierzchnia paneli | #FAF8FF |
| tekst podstawowy | #111018 |
| tekst pomocniczy | #49445F |
| fiolet główny | #7028FF |
| fiolet jasny / zaznaczenie | #E3D6FF |
| obwódka | #E7E0F5 |
| sukces | #A5F5DD |

Sans-serif o wyglądzie Inter/Arial, z pełnymi polskimi znakami. Oryginalna rodzina fontu nie jest znana. Nagłówek aplikacji około 32 px / 700, nawigacja 16 px, etykiety 14 px, podpisy 11–12 px. W okładce „VACUUM” około 66 px / 800 i „UX Strategy” około 58 px / 400. Dopasować metryki i łamanie tekstu do referencji.

## Sidebar i postać

Logo: fioletowo-różowy promienisty znak, biały napis „Brainstormer” i podpis „Creative Strategy Studio”. Nie mylić dekoracyjnego znaku z ikoną funkcji. Pozycje nawigacji: Projekty, Discovery, UX Strategy, Marketing Strategy, Szablony, Baza wiedzy, Ustawienia. Ikony liniowe około 20 px. Aktywna pozycja „Projekty” ma lawendowe, półprzezroczyste tło, margines 12 px i wysokość około 47 px.

Postać wraz z ciemnym tłem jest zakotwiczona do dolnej krawędzi sidebara. Używać `character.jpg`, bez wycinania i bez dodatkowego generowanego glow. Obraz ma 256 × 524 px i odpowiada fragmentowi oryginału od y=500 do dolnej krawędzi. Container: position: relative; overflow: hidden. Obraz: position: absolute; bottom: 0; left: 0; width: 100%; height: auto; display: block; pointer-events: none; alt="". Przy szerokości sidebara 256 px wyświetlić obraz w skali 1:1. Zachować ciemne, granatowo-fioletowe tło sidebara widoczne w dashboardzie; dopasować gradient górnej części do górnej krawędzi zdjęcia, aby uniknąć widocznego łączenia. Przy potrzebie wygładzenia przejścia zastosować wąski gradient wyłącznie na pustym pasie nad włosami, bez przyciemniania postaci i neonowego łuku. Nie umieszczać jasnych marginesów wokół JPG. Ilustracja nie zasłania linków. Na niskich ekranach zmniejszyć lub ukryć dekorację, pozostawiając dostępną całą nawigację.

## Nagłówek

Breadcrumb „Projekty / VACUUM / UX Strategy”, poniżej „UX Strategy · VACUUM” i lawendowa kapsuła „Wersja robocza”. Po prawej grupa avatarów z „+3”, przycisk „Udostępnij”, ciemny „Eksportuj PDF” i menu wielokropka. Dolny pasek etapów: Discovery z zielonym znacznikiem ukończenia, aktywne UX Strategy z fioletowym podkreśleniem, Marketing Strategy. Wysokość obszaru nagłówka około 165 px.

## Lista stron

Tytuł „Strony raportu” i przycisk plus. Pięć miniatur: „VACUUM UX Strategy”, „Spis treści”, „Fundament biznesowy”, „Grupa docelowa”, „Customer Journey”. Numer strony w prawym dolnym rogu, poza pierwszą miniaturą, gdzie jest po lewej. Pierwsza miniatura zaznaczona podwójną fioletową obwódką. Na dole przycisk „Dodaj stronę”. Miniatury są reprezentacjami rzeczywistych stron raportu, nie losowymi obrazkami.

## Edytor raportu

Nad płótnem po prawej ikony cofania i ponawiania. Okładka: prawie czarne tło, świetlista abstrakcyjna fala w fioletach, różach i błękicie; „OhSoFresh°” w lewym górnym rogu; „VACUUM”, „UX Strategy”; opis „Strategia doświadczeń użytkownika, architektury informacji i rozwoju serwisu.”; stopka: Projekt VACUUM, Wersja 1.0, Data 12.03.2025. Data jest treścią przykładową mockupu, nie bieżącą datą systemową. Zachować marginesy około 44–48 px i białą typografię. Drobne narożne znaczniki są dekoracją.

Niżej jasna strona z numerem „01”, tytułem „Fundament biznesowy”, tekstem „Kim jest klient, jakie ma cele i w jakim kierunku rozwija swój biznes.” oraz fotografią metalowej części przemysłowej po prawej, w organicznej masce. Nie kopiować całej strony jako płaskiego obrazu, jeśli jej tekst ma być edytowalny.

Paczka nie zawiera oddzielnych źródeł fal, zdjęcia przemysłowego, avatarów ani logo. Widać je w dashboardzie jako referencje. Nie zakładać istnienia tych plików i nie przedstawiać przybliżonych zamienników jako oryginałów. Tła raportów powinny być osobną warstwą pod edytowalnym tekstem.

## Inspektor „Styl”

Zakładki „Treść”, aktywna „Styl”, „Układ”. Sekcja „Tło strony”; przełącznik „Okładka sekcji” / „Strona wewnętrzna”; podgląd tła z edycją i usunięciem; przyciski „Zmień tło” i „Biblioteka teł”. Sekcja „Kolor tła”: pięć okrągłych próbek i plus. „Nakładka”: Brak, Gradient, Ziarno, Siatka; aktywne Brak. „Ustawienia”: suwak „Przezroczystość” z wartością 70% i włączony przełącznik „Przyciemnij teksturę”. Zachować układ i wyraźny fioletowy stan aktywny.

## Zachowanie implementacyjne

- Kliknięcie miniatury wybiera stronę; treść inspektora odpowiada zaznaczonej stronie.
- Style, kolor, nakładka i przezroczystość aktualizują podgląd wybranej strony. Ustalić jednoznacznie, czy suwak reguluje krycie nakładki czy tła; etykieta ma to wyjaśniać.
- Dodawanie strony, usuwanie/zmiana tła, cofanie i ponawianie wymagają rzeczywistego stanu aplikacji. Nie pozorować ukończonej operacji.
- Menu, udostępnianie i eksport PDF podłączyć do istniejącej logiki aplikacji; przy braku integracji pokazać uczciwy stan niedostępności.
- Wszystkie kontrolki mają etykiety dostępności, obsługę klawiatury i widoczny focus. Aktywności nie komunikować wyłącznie kolorem.

## Responsywność — zalecenia, niewidoczne w mockupie

Desktop 1440–1600 px: zachować trzy kolumny robocze i sidebar. Główna kolumna jest elastyczna, proporcja okładki około 1.54:1. Przy mniejszej szerokości najpierw zwijać inspektor do wysuwanego panelu, potem listę stron do szuflady; sidebar przechodzi w zwijaną nawigację. Na telefonie prezentować jedną stronę z dostępem do stron i stylów z paska narzędzi. Postać można ukryć. Nie pomniejszać całej aplikacji transform: scale. Zapobiec nakładaniu paneli i poziomemu przewijaniu całego interfejsu; płótno może mieć własny kontrolowany zoom.

## Odbiór wizualny

Porównać implementację ze screenshotem przy viewport 1536 × 1024 i skali 100%. Zweryfikować szerokość sidebara, osie kolumn, pozycję postaci, wymiary okładki, polskie teksty, proporcje fontów, odstępy i stan „Styl”. Następnie sprawdzić węższy desktop i telefon, obsługę klawiatury oraz działanie kontrolek. `dashboard.png` służy do porównania, nie jako tło całego interfejsu.

## Pochodzenie osobnej postaci

Bez generowania AI: dokładny kadr oryginalnego dashboardu, zapisany jako JPEG z ciemnym tłem. Wymiary 256 × 524 px. Oryginalna ilustracja i neonowy łuk zachowane; brak kanału alpha jest zamierzony.
