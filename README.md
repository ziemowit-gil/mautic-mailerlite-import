# MailerLite Import dla Mautica 5 i 6

Plugin dodaje komendę `mautic:mailerlite:import`. Przenosi z MailerLite do Mautica kontakty, grupy, segmenty, kampanie i maile automatyzacji, a przy kolejnych uruchomieniach synchronizuje kontakty. Przy okazji scala duplikaty i porządkuje zapis imion i e-maili.

Do MailerLite komenda wysyła wyłącznie zapytania GET, więc niczego tam nie zmienia.

## Co przenosi

### Kontakty

- **Bez dubli.** Kontakt jest szukany po e-mailu, więc komendę można uruchamiać dowolnie wiele razy, także z crona.
- **Wszystkie statusy:** `active`, `unsubscribed`, `unconfirmed`, `bounced` i `junk`.
- **Pola.** Pola standardowe trafiają do pól Mautica (imię, nazwisko, firma, miasto, województwo, kod, kraj, telefon). Pola własne i dane MailerLite trafiają do pól `ml_…`: ID, źródło, daty zapisu, wypisania i potwierdzenia, IP, liczba wysłanych, otwarć i kliknięć, % otwarć i kliknięć, lista grup i segmentów. Brakujące pola komenda zakłada sama.
- **Do Not Contact.** `unsubscribed` daje blokadę „wypisany”, `junk` (zgłoszenie spamu) też „wypisany”, z komentarzem, a `bounced` daje „odbity”. Kontakt dostaje też tag `ml-wypisany`, `ml-spam`, `ml-odbity` albo `ml-niepotwierdzony`. **Import nigdy nie zdejmuje blokady.** Zdjąć ją można tylko ręcznie w Mauticu.
- **Segment newslettera.** Aktywni trafiają do statycznego segmentu „Newsletter (MailerLite)” (`newsletter-mailerlite`).
- **Data dodania** kontaktu cofa się do daty zapisu w MailerLite, jeśli ta jest wcześniejsza.

### Grupy i segmenty

- **Grupy.** Każda grupa staje się tagiem `ml-grupa-<nazwa>` i dynamicznym segmentem „MailerLite grupa: …” z filtrem po tym tagu.
- **Segmenty.** Każdy segment staje się tagiem `ml-segment-<nazwa>` i segmentem „MailerLite segment: …”. Członkowie są pobierani we wszystkich statusach, więc wypisani i odbici też w nim są.
- **Reguły segmentów.** API MailerLite podaje tylko nazwę i członków segmentu, bez jego reguł. Dlatego segment w Mauticu filtruje po tagu, a tag odświeża każdy import. Po wyłączeniu MailerLite zostaje skład z ostatniego importu, a na bieżąco działają gotowe podziały.

### Gotowe podziały

Komenda nadaje tagi i zakłada z nich dynamiczne segmenty „MailerLite: …”:

| Segment | Kto w nim jest |
|---|---|
| aktywni zaangażowani | klikali albo otwierali maile |
| aktywni klikający | klikali w linki |
| aktywni otwierający, bez kliknięć | otwierali, ale nie klikali |
| do reaktywacji | dostawali maile, ale żadnego nie otworzyli |
| bez wysyłek | nie dostali jeszcze żadnego maila |
| nowi (do 3 miesięcy) | zapisani w ostatnich 3 miesiącach |
| na liście od 3 do 12 miesięcy | zapisani 3–12 miesięcy temu |
| na liście ponad rok | zapisani ponad rok temu |
| niepotwierdzeni | nie potwierdzili zapisu |
| wykluczenia | wypisani, odbici i zgłoszenia spamu |
| źródło zapisu „…” | po jednym segmencie na każde źródło (formularz, import, API…) |

Segmenty dla aktywnych pomijają kontakty z tagami wypisania, odbicia, spamu i braku potwierdzenia. Opierają się na tagach zaangażowania (`ml-klikal`, `ml-otwieral`, `ml-nieaktywny`, `ml-bez-wysylek`), stażu (`ml-staz-…`) i źródła (`ml-zrodlo-…`). Staż liczy się w chwili importu, więc po wyłączeniu MailerLite segmenty „nowi” i „na liście…” przestają się zmieniać.

Gdy w Mauticu są już segmenty z wcześniejszej wersji importu, które robią to samo (`ml-klikajacy`, `ml-otwierajacy`, `ml-nowi`, `ml-nieaktywni`), komenda nie zakłada drugiego takiego samego.

### Podział tematyczny

Grupy w MailerLite zwykle powstają pod jedno wydarzenie: webinar z 2023 roku, zapisy na projekt, lista rezerwowa. Po kilku latach jest ich kilkanaście i trudno wysłać coś „do wszystkich zainteresowanych ADHD”. Dlatego komenda czyta nazwy grup i przypisuje kontaktom tematy:

| Temat | Słowa w nazwie grupy |
|---|---|
| Niepełnosprawność i dostępność | niepełnospraw…, dostępn…, WCAG, ETR, głuch…, niewidom… |
| ADHD i neuroróżnorodność | ADHD, autyz…, spektrum, Asperger |
| Webinary | webinar… |
| Szkolenia i kursy | szkoleni…, kurs…, warsztat… |
| Wydarzenia i konferencje | wydarzeni…, konferencj…, forum, spotkani…, gala |
| Wolontariat | wolontari… |
| Organizacje pozarządowe | NGO, pozarząd…, stowarzysz… |
| Szkoły i edukacja | szkoła, nauczyciel…, uczni…, edukac…, przedszkol… |
| Partnerzy i współpraca | współprac…, partner… |
| Kraków | Kraków, MJO |

Słowo musi zaczynać wyraz, więc „ETR” nie łapie „Metro”. Kod projektu w nazwie grupy (np. `19A-GMK-AHD`) daje temat „Projekt 19A-GMK-AHD” i jeden z dwóch podtematów: lista rezerwowa albo uczestnicy i zapisani. Kontakt dostaje tag `ml-temat-<temat>`, a każdy temat ma segment „Temat: …” z aktywnymi bez blokad. Jedna grupa może dać kilka tematów („Zainteresowani webinarami o niepełnosprawności” trafia do webinarów i do niepełnosprawności). Tematy zmieniają się razem z grupami przy każdym imporcie.

Własne tematy dopisuje się w pliku JSON podanym w `--themes-file`. Ten sam klucz zastępuje temat domyślny, a `"enabled": false` go wyłącza:

```json
{
  "kultura": {"name": "Kultura", "keywords": ["teatr", "kino", "muzeum"]},
  "krakow": {"enabled": false}
}
```

Druga oś podziału to typ adresu, rozpoznawany po domenie e-maila: adres prywatny (Gmail, WP, Onet, Interia…), urząd i instytucja publiczna (`gov.pl`, urzędy miast, MOPS, PFRON…), szkoła i uczelnia (`edu.pl`, szkoły, uniwersytety), organizacja pozarządowa (`org.pl`, fundacje, stowarzyszenia) oraz firma i inne. Tag `ml-typ-<typ>` i segment „Typ adresu: …”. Rozpoznanie po domenie bywa nieścisłe: ktoś z urzędu może pisać z Gmaila.

### Kampanie i automatyzacje

- **Kampanie.** Każda wysłana kampania staje się nieopublikowanym mailem segmentowym Mautica „MailerLite: <nazwa> (<data>)”. Treść HTML pochodzi z publicznego podglądu MailerLite (klucz API nie jest tam wysyłany). Gdy podglądu nie ma, mail dostaje treść z wersji tekstowej. Odbiorcami są segmenty grup i segmentów MailerLite, do których kampania poszła. Opis maila podaje datę wysyłki, liczbę wysłanych oraz % otwarć i kliknięć.
- **Automatyzacje.** Każdy mail z automatyzacji staje się szablonem maila Mautica „MailerLite automatyzacja: <nazwa> — <nr>. <temat>”. Opis podaje, co uruchamia automatyzację (np. dołączenie do grupy), i jej przebieg: maile, odstępy, warunki. Kampanię w kreatorze Mautica trzeba złożyć z tych maili ręcznie, bo API nie podaje pełnej logiki warunków.

### Czego nie przenosi

- Pojedynczych otwarć i kliknięć, czyli historii aktywności kontaktu. Sumy trafiają do pól `ml_…`, tagów zaangażowania i opisów maili.
- Formularzy: API MailerLite nie podaje ich w postaci, którą da się odtworzyć. Formularze trzeba zrobić w Mauticu od nowa i podpiąć pod segment newslettera.

## Porządki w kontaktach

- **Scalanie duplikatów.** Przed importem komenda szuka w Mauticu kontaktów z tym samym e-mailem, różniących się wielkością liter albo spacjami, i scala je w najstarszy mechanizmem scalania Mautica. Potem zapisuje wszystkie e-maile małymi literami, bez spacji.
- **Wielkość liter.** Imię, nazwisko i miasto zapisane samymi wielkimi albo samymi małymi literami dostają poprawną wielkość liter (JAN → Jan). Zapis mieszany zostaje bez zmian (McDonald). Gdy w Mauticu jest „ALA”, a w MailerLite „ala”, komenda poprawia to na „Ala” także bez `--overwrite`.
- **Spacje.** Zbędne spacje w polach znikają.

## Porządki w segmentach

Po imporcie komenda przegląda segmenty grup i segmentów MailerLite (`ml-grupa-…`, `ml-segment-…`) i archiwizuje te, które nic już nie dają:

- puste,
- z grupą albo segmentem, którego w MailerLite już nie ma,
- obejmujące całą listę newslettera, więc niczego nie dzielą,
- zastąpione segmentem tematycznym (np. „Webinar ADHD 2024” po pojawieniu się „Temat: ADHD i neuroróżnorodność”).

Archiwizacja niczego nie usuwa. Segment zostaje nieopublikowany, dostaje w nazwie „[Archiwum]”, a w opisie datę i powód. Tagi kontaktów zostają, więc wystarczy opublikować segment z powrotem. Segmentów używanych w mailu, kampanii, formularzu albo w filtrze innego segmentu komenda nie rusza i wypisuje w podsumowaniu, gdzie są używane. Segmentów zrobionych ręcznie i tematów z centrum preferencji (`temat-…`) też nie dotyka. Tryb próbny pokazuje pełną listę z powodami.

## Zasady przy istniejących kontaktach

| Dane | Zachowanie |
|---|---|
| Imię, nazwisko i inne pola zwykłe | Komenda uzupełnia tylko **puste** pola. Inne wartości w Mauticu zostają, a raport wymienia je w kolumnie `pola_zostawione`. `--overwrite` nadpisuje. |
| Pola `ml_…` ze statystykami, statusem, datami, grupami i segmentami | Zawsze aktualizowane, bo to lustro MailerLite. |
| Tagi `ml-…` (grupy, segmenty, zaangażowanie, staż, źródło) | Komenda ustawia je tak, jak jest teraz w MailerLite, i usuwa nieaktualne. Innych tagów nie dotyka. |
| Do Not Contact | Komenda tylko dodaje blokady. Wypisania w Mauticu nie zmienia na „odbity”. Kogoś, kto jest aktywny w MailerLite, a zablokowany w Mauticu, zostawia zablokowanego i tylko liczy go w raporcie. |
| Segmenty Mautica założone wcześniej | Nie są nadpisywane, więc zmiany z panelu zostają. |
| Kampanie i maile automatyzacji | Gdy mail o tej nazwie już jest w Mauticu, komenda go pomija. |
| Duplikaty | Wygrywa najstarszy kontakt. **Scalenia nie da się cofnąć**, więc najpierw `--dry-run`. |

## Instalacja

Mautic 5 albo 6, PHP 8.1 lub nowszy:

```bash
cd /ścieżka/do/mautica/plugins
git clone https://github.com/ziemowit-gil/mautic-mailerlite-import.git MauticMailerLiteImportBundle
cd ..
php bin/console cache:clear
php bin/console mautic:plugins:reload
```

Katalog musi się nazywać `MauticMailerLiteImportBundle`. Aktualizacja: `git -C plugins/MauticMailerLiteImportBundle pull` i `cache:clear`.

Na marketing.feer.org.pl (MyDevil s89) katalog `plugins` jest w `~/domains/marketing.feer.org.pl/public_html`, a zamiast `php bin/console` używa się `~/mautic/bin/console`.

### Klucz API

Klucz tworzy się w MailerLite: Integrations → MailerLite API → Generate new token. To klucz nowego API (`connect.mailerlite.com`). Komenda szuka go kolejno w tych miejscach:

1. `--key-file=/ścieżka`,
2. zmienna `MAILERLITE_API_KEY`,
3. `~/mautic/secrets/mailerlite-api-key`.

Klucza nie wpisuj do repozytorium. Zapisz go na serwerze:

```bash
umask 077; printf '%s' 'TU-KLUCZ' > ~/mautic/secrets/mailerlite-api-key
```

Instalacja na marketing.feer.org.pl (5.12.2026):

![Instalacja: git clone, cache:clear, mautic:plugins:reload, mautic:feer:clear-cache](docs/instalacja.png)

Uwaga: w Mauticu 6.0.10 `mautic:plugins:reload` wywraca się przy aktualizacji wersji pluginu bez encji Doctrine (`PluginUpdateEvent … $metadata … null given`). Obejście: przed `mautic:plugins:reload` ustawić nową wersję w bazie, np. `~/mautic/bin/console dbal:run-sql "UPDATE plugins SET version = '1.1.0' WHERE bundle = 'MauticMailerLiteImportBundle'"`.

## Użycie

Najpierw zawsze tryb próbny z raportem. Pokaże, ile duplikatów zostałoby scalonych, ile kontaktów, segmentów i maili powstałoby:

```bash
~/mautic/bin/console mautic:mailerlite:import --dry-run --report=$HOME/mautic/logs/ml-proba.csv -v
```

`-v` pokazuje też mapowanie pól. Gdy wynik się zgadza, uruchom import naprawdę:

```bash
~/mautic/bin/console mautic:mailerlite:import --report=$HOME/mautic/logs/ml-import.csv
```

Najważniejsze opcje:

| Opcja | Znaczenie |
|---|---|
| `--dry-run` | Tylko odczyt i raport. |
| `--report=plik.csv` | Raport z wierszem na każdy kontakt: akcja, pola, tagi, segment, DNC. |
| `--file=eksport.tsv` | Czyta eksport CSV albo TSV z MailerLite zamiast API. Rozpoznaje kolumny Subscriber/Email, Status, Sent, Opens, Clicks, Subscribed i Groups, a pozostałe traktuje jako pola. Z pliku nie da się przenieść segmentów, kampanii ani automatyzacji. |
| `--status=active,unsubscribed` | Przetwarza tylko wybrane statusy. Domyślnie wszystkie. |
| `--overwrite` | Nadpisuje wypełnione pola zwykłe. |
| `--map=klucz=alias` | Własne mapowanie, np. `--map=organizacja=company`. Pusty alias (`--map=phone=`) pomija pole. Pseudo-pola: `_id`, `_source`, `_status`, `_subscribed_at`, `_unsubscribed_at`, `_opted_in_at`, `_ip`, `_optin_ip`, `_sent`, `_opens`, `_clicks`, `_open_rate`, `_click_rate`, `_groups`, `_segments`. |
| `--no-create-fields` | Nie zakłada pól `ml_…`. Pola bez odpowiednika są wtedy pomijane i wymienione w podsumowaniu. |
| `--no-group-segments` | Same tagi, bez segmentów Mautica dla grup i segmentów MailerLite. |
| `--no-ml-segments` | Nie pobiera członkostwa w segmentach MailerLite. |
| `--no-engagement` | Bez tagów zaangażowania. |
| `--no-splits` | Bez tagów stażu i źródła i bez gotowych podziałów. |
| `--no-themes` | Bez tematów z nazw grup. |
| `--themes-file=tematy.json` | Własne tematy (patrz Podział tematyczny). |
| `--no-domain-types` | Bez typu adresu po domenie. |
| `--no-cleanup` | Bez archiwizacji zbędnych segmentów grup. |
| `--no-tidy` | Bez poprawiania wielkości liter w imionach i e-mailach. |
| `--no-merge-duplicates` | Bez scalania duplikatów. |
| `--no-campaigns` | Bez przenoszenia kampanii. |
| `--no-automations` | Bez przenoszenia maili automatyzacji. |
| `--segment=alias` | Inny statyczny segment dla aktywnych. Pusta wartość (`--segment=`) wyłącza dopisywanie. |
| `--tag=x --tag=y` | Tagi dla aktywnych zamiast `mailerlite` i `newsletter`. |
| `--limit=20` | Tylko pierwszych N subskrybentów, do testów. |

Komenda ma blokadę, więc dwa importy naraz się nie uruchomią. Kod wyjścia jest różny od 0, gdy przy którymś kontakcie albo mailu wystąpił błąd. Szczegóły błędów i podsumowanie trafiają do logu Mautica (`var/logs`).

### Cyklicznie (opcjonalnie)

Dopóki MailerLite działa równolegle, import można uruchamiać np. raz na dobę:

```cron
30 3 * * * $HOME/mautic/bin/console mautic:mailerlite:import --report=$HOME/mautic/logs/ml-import.csv >/dev/null 2>&1
```

Członków nowych segmentów Mautic przelicza w zwykłym cronie `mautic:segments:update`.

## Uwagi

- Kontakty wypisane, odbite i zgłaszające spam też są tworzone w Mauticu, od razu z blokadą DNC. Dzięki temu działają jak lista wykluczeń przy późniejszych importach z innych źródeł.
- Kontakty `unconfirmed`, czyli bez potwierdzonego zapisu, dostają tag `ml-niepotwierdzony` i nie trafiają do segmentu newslettera. Jeśli nie chcesz ich w Mauticu wcale, dodaj `--status=active,unsubscribed,bounced,junk`.
- Limit API MailerLite to 120 zapytań na minutę. Przy odpowiedzi 429 komenda czeka tyle, ile każe nagłówek Retry-After.

## Testy bez Mautica

```bash
cd Tests && composer install && php smoke.php
```

Test sprawdza klienta API na atrapie HTTP (stronicowanie, 429, grupy, segmenty we wszystkich statusach, kampanie, automatyzacje, adres podglądu), odczyt pliku TSV, planowanie zmian (w tym ponowne uruchomienie bez zmian), podziały, porządkowanie imion, filtry gotowych segmentów i raport CSV.

## Licencja

GPL-3.0-or-later. Autor: Ziemowit Gil <ziemowit.gil@gmail.com>.
