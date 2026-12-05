# MailerLite Import dla Mautica 5/6

Plugin dodaje komendę `mautic:mailerlite:import`, która przenosi z MailerLite do Mautica kontakty, grupy, segmenty, kampanie i maile automatyzacji, a przy kolejnych uruchomieniach synchronizuje kontakty. Przy okazji scala duplikaty i porządkuje zapis imion i e-maili.

- **Bez dubli.** Kontakt jest szukany po e-mailu, więc komendę można uruchamiać dowolnie wiele razy, także z crona.
- **Wszystkie statusy.** Komenda pobiera statusy `active`, `unsubscribed`, `unconfirmed`, `bounced` i `junk`.
- **Pola.** Pola standardowe trafiają do pól Mautica (imię, nazwisko, firma, miasto, województwo, kod, kraj, telefon). Pola własne i dane MailerLite (ID, źródło, daty zapisu, wypisania i potwierdzenia, IP, liczba wysłanych, otwarć i kliknięć, % otwarć i kliknięć, lista grup i segmentów) trafiają do pól `ml_…`. Brakujące pola komenda zakłada sama.
- **Grupy MailerLite.** Każda grupa staje się tagiem `ml-grupa-<nazwa>` i dynamicznym segmentem Mautica „MailerLite grupa: …” z filtrem po tym tagu.
- **Segmenty MailerLite.** Każdy segment staje się tagiem `ml-segment-<nazwa>` i segmentem „MailerLite segment: …”. Członków komenda pobiera we wszystkich statusach, więc wypisani i odbici też są w segmencie. API MailerLite podaje tylko nazwę i członków segmentu, bez jego reguł. Dlatego segment w Mauticu filtruje po tagu, a tag odświeża każdy import. Po wyłączeniu MailerLite zostaje skład z ostatniego importu. Na bieżąco działają wtedy gotowe podziały.
- **Gotowe podziały.** Komenda zakłada dynamiczne segmenty: aktywni zaangażowani, klikający, otwierający bez kliknięć, do reaktywacji, bez wysyłek, nowi (do 3 miesięcy), na liście 3–12 miesięcy, ponad rok, niepotwierdzeni, wykluczenia (wypisani, odbici, spam) i po jednym na każde źródło zapisu. Segmenty dla aktywnych pomijają kontakty z tagami wypisania, odbicia, spamu i braku potwierdzenia. Opierają się na tagach `ml-staz-…` i `ml-zrodlo-…`, które nadaje import.
- **Scalanie duplikatów.** Przed importem komenda szuka w Mauticu kontaktów z tym samym e-mailem, różniących się wielkością liter albo spacjami, i scala je w najstarszy mechanizmem scalania Mautica. Potem zapisuje wszystkie e-maile małymi literami, bez spacji.
- **Porządki w danych.** Imię, nazwisko i miasto zapisane samymi wielkimi albo samymi małymi literami dostają poprawną wielkość liter (JAN → Jan). Zapis mieszany zostaje bez zmian (McDonald). Gdy w Mauticu jest „ALA”, a w MailerLite „ala”, komenda poprawia to na „Ala” także bez `--overwrite`. Zbędne spacje znikają.
- **Kampanie.** Każda wysłana kampania staje się nieopublikowanym mailem segmentowym Mautica „MailerLite: <nazwa> (<data>)”. Treść HTML pochodzi z publicznego podglądu MailerLite, do którego klucz API nie jest wysyłany. Gdy podglądu nie ma, mail dostaje treść z wersji tekstowej. Odbiorcami są segmenty grup i segmentów MailerLite, do których kampania poszła. Opis maila podaje datę wysyłki, liczbę wysłanych oraz % otwarć i kliknięć.
- **Automatyzacje.** Każdy mail z automatyzacji staje się szablonem maila Mautica „MailerLite automatyzacja: <nazwa> — <nr>. <temat>”. Opis podaje start automatyzacji (np. dołączenie do grupy) i przebieg kroków: maile, odstępy, warunki. Kampanię w kreatorze Mautica składasz z tych maili ręcznie, bo API nie podaje pełnej logiki warunków.
- **Zaangażowanie.** Komenda nadaje jeden z rozłącznych tagów: `ml-klikal`, `ml-otwieral`, `ml-nieaktywny` albo `ml-bez-wysylek`. Na tych tagach opierają się segmenty fal 3–6.
- **Statusy jako Do Not Contact.** `unsubscribed` → DNC „wypisany”, `junk` (zgłoszenie spamu) → DNC „wypisany” z komentarzem, `bounced` → DNC „odbity”. Dodatkowo kontakt dostaje tag `ml-wypisany`, `ml-spam`, `ml-odbity` albo `ml-niepotwierdzony`. **Import nigdy nie zdejmuje blokady.** Zrobisz to tylko ręcznie w Mauticu.
- **Segment newslettera.** Aktywni trafiają do statycznego segmentu `newsletter-mailerlite`, czyli „Newsletter (MailerLite)”.
- **Data dodania kontaktu.** Komenda cofa ją do daty zapisu w MailerLite, jeśli ta jest wcześniejsza.
- **Tryb próbny i raport.** `--dry-run` niczego nie zapisuje. Podsumowanie pokazuje, co by się stało, a `--report` zapisuje plik CSV z wierszem na każdy kontakt.

Do MailerLite komenda wysyła wyłącznie zapytania GET, więc niczego tam nie zmienia.

## Zasady przy istniejących kontaktach

| Dane | Zachowanie |
|---|---|
| Imię, nazwisko i inne pola zwykłe | Komenda uzupełnia tylko **puste** pola. Inne wartości w Mauticu zostają, a raport wymienia je w kolumnie `pola_zostawione`. `--overwrite` nadpisuje. |
| Pola `ml_…` ze statystykami, statusem, datami, grupami i segmentami | Zawsze aktualizowane, bo to lustro MailerLite. |
| Tagi `ml-grupa-…`, `ml-segment-…` i `ml-<zaangażowanie>` | Komenda ustawia je tak, jak jest teraz w MailerLite, i usuwa nieaktualne. Innych tagów nie dotyka. |
| Do Not Contact | Komenda tylko dodaje blokady. Wypisania w Mauticu nie zmienia na „odbity”. Kogoś, kto jest aktywny w MailerLite, a zablokowany w Mauticu, zostawia zablokowanego i tylko liczy go w raporcie. |
| Segmenty Mautica założone wcześniej | Nie są nadpisywane, więc zmiany z panelu zostają. |
| Kampanie i maile automatyzacji | Gdy mail o tej nazwie już jest w Mauticu, komenda go pomija. |
| Duplikaty | Wygrywa najstarszy kontakt. Scalenia nie da się cofnąć, więc najpierw `--dry-run`. |

## Instalacja

Mautic 6, PHP 8.1 lub nowszy:

```bash
cd /ścieżka/do/mautica/plugins
git clone https://github.com/ziemowit-gil/mautic-mailerlite-import.git MauticMailerLiteImportBundle
cd ..
php bin/console cache:clear
php bin/console mautic:plugins:reload
```

Katalog musi się nazywać `MauticMailerLiteImportBundle`. Na marketing.feer.org.pl (MyDevil s89) zamiast `php bin/console` użyj `~/mautic/bin/console`.

### Klucz API

Klucz utworzysz w MailerLite: Integrations → MailerLite API → Generate new token. To klucz nowego API (`connect.mailerlite.com`). Komenda szuka go kolejno w tych miejscach:

1. `--key-file=/ścieżka`,
2. zmienna `MAILERLITE_API_KEY`,
3. `~/mautic/secrets/mailerlite-api-key`.

Klucza nie wpisuj do repozytorium. Zapisz go na serwerze:

```bash
umask 077; printf '%s' 'TU-KLUCZ' > ~/mautic/secrets/mailerlite-api-key
```

## Użycie

Najpierw zawsze tryb próbny z raportem:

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
| `--file=eksport.tsv` | Czyta eksport CSV albo TSV z MailerLite zamiast API. Rozpozna kolumny Subscriber/Email, Status, Sent, Opens, Clicks, Subscribed, Groups i pozostałe jako pola. |
| `--status=active,unsubscribed` | Przetwarza tylko wybrane statusy. Domyślnie wszystkie. |
| `--overwrite` | Nadpisuje wypełnione pola zwykłe. |
| `--map=klucz=alias` | Własne mapowanie, np. `--map=organizacja=company`. Pusty alias (`--map=phone=`) pomija pole. Pseudo-pola: `_id`, `_source`, `_status`, `_subscribed_at`, `_unsubscribed_at`, `_opted_in_at`, `_ip`, `_optin_ip`, `_sent`, `_opens`, `_clicks`, `_open_rate`, `_click_rate`, `_groups`, `_segments`. |
| `--no-create-fields` | Nie zakłada pól `ml_…`. Pola bez odpowiednika są wtedy pomijane i wymienione w podsumowaniu. |
| `--no-group-segments` | Same tagi, bez segmentów Mautica dla grup i segmentów MailerLite. |
| `--no-ml-segments` | Nie pobiera członkostwa w segmentach MailerLite. |
| `--no-engagement` | Bez tagów zaangażowania. |
| `--no-splits` | Bez tagów stażu i źródła i bez gotowych podziałów. |
| `--no-tidy` | Bez poprawiania wielkości liter w imionach i e-mailach. |
| `--no-merge-duplicates` | Bez scalania duplikatów. |
| `--no-campaigns` | Bez przenoszenia kampanii. |
| `--no-automations` | Bez przenoszenia maili automatyzacji. |
| `--segment=alias` | Inny statyczny segment dla aktywnych. Pusta wartość (`--segment=`) wyłącza dopisywanie. |
| `--tag=x --tag=y` | Tagi dla aktywnych zamiast `mailerlite` i `newsletter`. |
| `--limit=20` | Tylko pierwszych N subskrybentów, do testów. |

Komenda ma blokadę, więc dwa importy naraz się nie uruchomią. Kod wyjścia jest różny od 0, gdy przy którymś kontakcie wystąpił błąd. Szczegóły błędów i podsumowanie trafiają do logu Mautica (`var/logs`).

### Cyklicznie (opcjonalnie)

Dopóki MailerLite działa równolegle, import można uruchamiać np. raz na dobę:

```cron
30 3 * * * $HOME/mautic/bin/console mautic:mailerlite:import --report=$HOME/mautic/logs/ml-import.csv >/dev/null 2>&1
```

Nowe segmenty grup Mautic przeliczy w zwykłym cronie `mautic:segments:update`.

## Uwagi

- Kontakty wypisane, odbite i zgłaszające spam też są tworzone w Mauticu, od razu z blokadą DNC. Dzięki temu działają jak lista wykluczeń przy późniejszych importach z innych źródeł.
- Kontakty `unconfirmed`, czyli bez potwierdzonego zapisu, dostają tag `ml-niepotwierdzony` i nie trafiają do segmentu newslettera. Jeśli nie chcesz ich w Mauticu wcale, dodaj `--status=active,unsubscribed,bounced,junk`.
- Komenda nie przenosi pojedynczych otwarć i kliknięć, czyli historii aktywności kontaktu. Sumy trafiają do pól `ml_…`, tagów zaangażowania i opisów maili.
- Formularzy MailerLite API nie podaje w postaci, którą da się odtworzyć. Formularze zrób w Mauticu od nowa i podepnij pod segment newslettera.
- Limit API MailerLite to 120 zapytań na minutę. Przy odpowiedzi 429 komenda czeka tyle, ile każe Retry-After.

## Testy bez Mautica

```bash
cd Tests && composer install && php smoke.php
```

Test sprawdza klienta API na atrapie HTTP (stronicowanie, 429, grupy, segmenty), odczyt pliku TSV, planowanie zmian, w tym ponowne uruchomienie bez zmian, oraz raport CSV.

## Licencja

GPL-3.0-or-later, Fundacja FEER.
