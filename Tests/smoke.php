<?php

// Test bez Mautica: klient API na atrapie HTTP, odczyt pliku TSV, planowanie zmian i raport.
// Uruchom: cd Tests && composer install && php smoke.php

declare(strict_types=1);

require __DIR__.'/vendor/autoload.php';

use MauticPlugin\MauticMailerLiteImportBundle\Import\ApiSource;
use MauticPlugin\MauticMailerLiteImportBundle\Import\ContactSnapshot;
use MauticPlugin\MauticMailerLiteImportBundle\Import\FileSource;
use MauticPlugin\MauticMailerLiteImportBundle\Import\Planner;
use MauticPlugin\MauticMailerLiteImportBundle\Import\Report;
use MauticPlugin\MauticMailerLiteImportBundle\Import\DomainType;
use MauticPlugin\MauticMailerLiteImportBundle\Import\SegmentCatalog;
use MauticPlugin\MauticMailerLiteImportBundle\Import\SegmentCleanup;
use MauticPlugin\MauticMailerLiteImportBundle\Import\Themes;
use MauticPlugin\MauticMailerLiteImportBundle\Import\Subscriber;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

$fail = 0;
function check(bool $ok, string $what): void
{
    global $fail;
    echo ($ok ? '  ok   ' : '  BŁĄD ').$what.PHP_EOL;
    $fail += $ok ? 0 : 1;
}

// ---------- API ----------
$sub = static fn (string $id, string $email, string $status, array $extra = []) => $extra + [
    'id' => $id, 'email' => $email, 'status' => $status, 'source' => 'form', 'sent' => 4, 'opens_count' => 2, 'clicks_count' => 0,
    'open_rate' => 0.5, 'click_rate' => 0, 'ip_address' => null, 'subscribed_at' => '2024-03-01 10:00:00', 'unsubscribed_at' => null,
    'created_at' => '2024-03-01 10:00:00', 'updated_at' => '2025-01-01 10:00:00', 'opted_in_at' => null, 'optin_ip' => null,
    'fields' => ['name' => 'Ala', 'last_name' => 'Kot', 'organizacja' => 'FEER', 'city' => null],
    'groups' => [['id' => '1', 'name' => 'Szkolenia i wydarzenia']],
];
$json = static fn (array $data, array $meta = []) => new MockResponse(json_encode(['data' => $data, 'meta' => $meta], JSON_THROW_ON_ERROR));

$seen = [];
$retried = false;
$mock = new MockHttpClient(function (string $method, string $url) use (&$seen, &$retried, $json, $sub) {
    $seen[] = urldecode($url);
    $q = [];
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    $path = (string) parse_url($url, PHP_URL_PATH);
    if (str_ends_with($path, '/fields')) {
        return $json([['id' => '1', 'name' => 'Organizacja', 'key' => 'organizacja', 'type' => 'text'], ['id' => '2', 'name' => 'Name', 'key' => 'name', 'type' => 'text']], ['last_page' => 1]);
    }
    if (str_ends_with($path, '/groups')) {
        return $json([['id' => '1', 'name' => 'Szkolenia i wydarzenia', 'active_count' => 1]], ['last_page' => 1]);
    }
    if (str_ends_with($path, '/segments')) {
        return $json([['id' => '9', 'name' => 'Zaangażowani 2025', 'total' => 1]], ['last_page' => 1]);
    }
    if (str_ends_with($path, '/segments/9/subscribers')) {
        return match ($q['filter']['status'] ?? '') {
            'active'       => $json([['email' => 'ALA@example.org']], ['next_cursor' => null]),
            'unsubscribed' => $json([['email' => 'wypisany@example.org']], ['next_cursor' => null]),
            default        => $json([], ['next_cursor' => null]),
        };
    }
    if (str_ends_with($path, '/campaigns')) {
        return $json([[
            'id' => '77', 'name' => 'Newsletter listopad', 'status' => 'sent', 'finished_at' => '2026-11-20 09:00:00',
            'filter' => [[['operator' => 'in_any', 'args' => ['groups', ['1']]]], [['operator' => 'in_any', 'args' => ['segments', ['9']]]]],
            'filter_for_humans' => [['In any group: Szkolenia i wydarzenia']],
            'emails' => [['subject' => 'Co nowego', 'from' => 'fundacja@example.org', 'from_name' => 'FEER', 'plain_text' => 'Treść <b>', 'preview_url' => 'https://preview.mailerlite.io/x/1',
                'stats' => ['sent' => 120, 'open_rate' => ['float' => 0.42], 'click_rate' => ['float' => 0.05]]]],
        ]], ['last_page' => 1]);
    }
    if (str_ends_with($path, '/automations')) {
        return $json([['id' => '5', 'name' => 'Powitanie']], ['last_page' => 1]);
    }
    if (str_ends_with($path, '/automations/5')) {
        return new MockResponse(json_encode(['data' => [
            'id' => '5', 'name' => 'Powitanie', 'enabled' => true,
            'triggers' => [['type' => 'subscriber_joins_group', 'group_ids' => ['1']]],
            'steps' => [
                ['id' => 's1', 'type' => 'email', 'subject' => 'Witaj', 'from' => 'fundacja@example.org', 'from_name' => 'FEER', 'email' => ['plain_text' => 'Cześć', 'preview_url' => 'https://evil.example.com/x']],
                ['id' => 's2', 'type' => 'delay', 'value' => 3, 'unit' => 'days'],
                ['id' => 's3', 'type' => 'email', 'subject' => 'Jak możemy pomóc', 'email' => ['plain_text' => 'Hej']],
            ],
        ]], JSON_THROW_ON_ERROR));
    }
    if (str_ends_with($path, '/subscribers')) {
        $status = $q['filter']['status'] ?? '';
        if ('active' === $status && !isset($q['cursor'])) {
            if (!$retried) {
                $retried = true;

                return new MockResponse('{"message":"Too Many Attempts."}', ['http_code' => 429, 'response_headers' => ['Retry-After: 1']]);
            }

            return $json([$sub('1', 'ALA@example.org', 'active')], ['next_cursor' => 'c2']);
        }
        if ('active' === $status && 'c2' === ($q['cursor'] ?? null)) {
            return $json([$sub('2', 'nowy@example.org', 'active', ['sent' => 0, 'opens_count' => 0, 'groups' => []]), ['email' => 'zly-adres', 'status' => 'active']], ['next_cursor' => null]);
        }
        if ('unsubscribed' === $status) {
            return $json([$sub('3', 'wypisany@example.org', 'unsubscribed', ['unsubscribed_at' => '2025-05-05 08:00:00'])], ['next_cursor' => null]);
        }
        if ('bounced' === $status) {
            return $json([$sub('4', 'odbity@example.org', 'bounced')], ['next_cursor' => null]);
        }
        if ('junk' === $status) {
            return $json([$sub('5', 'spam@example.org', 'junk')], ['next_cursor' => null]);
        }

        return $json([], ['next_cursor' => null]);
    }

    return new MockResponse('{}', ['http_code' => 404]);
});

$slept = [];
$api = new ApiSource(ApiSource::createHttpClient('klucz-testowy', $mock), static function (int $s) use (&$slept) { $slept[] = $s; });
echo "API\n";
check(isset($api->fields()['organizacja']), 'pola MailerLite');
check(['1' => ['name' => 'Szkolenia i wydarzenia', 'active' => 1]] === $api->groups(), 'grupy');
$segs = $api->segments();
$membership = $api->segmentMembership($segs);
check(['ala@example.org' => ['Zaangażowani 2025'], 'wypisany@example.org' => ['Zaangażowani 2025']] === $membership, 'członkostwo w segmentach we wszystkich statusach (e-mail znormalizowany)');

$camps = $api->campaigns();
$c0 = $camps[0] ?? null;
check(1 === count($camps) && 'MailerLite: Newsletter listopad (2026-11-20)' === $c0->mauticName() && ['1'] === $c0->groupIds && ['9'] === $c0->segmentIds, 'kampania: nazwa z datą, grupy i segmenty odbiorców');
check(str_contains($c0->description, 'wysłano: 120') && str_contains($c0->description, 'otwarcia: 42%') && str_contains($c0->description, 'Szkolenia i wydarzenia'), 'kampania: statystyka i odbiorcy w opisie');
check(str_contains($c0->fallbackHtml(), 'Treść &lt;b&gt;'), 'kampania: zapasowy HTML z tekstu (escapowany)');
$auto = $api->automationMails($api->groups());
check(2 === count($auto) && 'MailerLite automatyzacja: Powitanie — 1. Witaj' === $auto[0]->mauticName(), 'automatyzacja: 2 maile z numerem kroku');
check(str_contains($auto[0]->description, 'subscriber_joins_group (Szkolenia i wydarzenia)') && str_contains($auto[0]->description, 'mail 1: Witaj → czekaj 3 dni → mail 2: Jak możemy pomóc'), 'automatyzacja: start i przebieg w opisie');
check(null === $api->previewHtml('https://evil.example.com/x') && null === $api->previewHtml('http://preview.mailerlite.io/x'), 'podgląd HTML tylko z https MailerLite');

$subs = [];
$invalid = [];
foreach ($api->subscribers(Subscriber::STATUSES) as $s) {
    if (is_string($s)) {
        $invalid[] = $s;
        continue;
    }
    $subs[$s->email] = $s->withSegments($membership[$s->email] ?? []);
}
check([1] === $slept, '429 → odczekanie Retry-After i ponowienie');
check(5 === count($subs) && ['zly-adres'] === $invalid, '5 subskrybentów ze wszystkich statusów, błędny adres odłożony');
check(in_array('https://connect.mailerlite.com/api/subscribers?filter[status]=active&limit=1000&include=groups&cursor=c2', $seen, true), 'stronicowanie kursorem + include=groups');
$ala = $subs['ala@example.org'];
check('Ala' === $ala->fields['name'] && !isset($ala->fields['city']) && '1' === $ala->fields['_id'] && '50' === $ala->fields['_open_rate'], 'pola, puste pominięte, pseudo-pola (_id, _open_rate %)');
check(['Szkolenia i wydarzenia'] === $ala->groups && '2024-03-01' === $ala->subscribedAt?->format('Y-m-d'), 'grupy i data zapisu');

// ---------- Planowanie (tryb próbny na atrapie bazy Mautica) ----------
echo "Planowanie\n";
$map = ['name' => 'firstname', 'last_name' => 'lastname', 'organizacja' => 'ml_organizacja', '_id' => 'ml_id', '_sent' => 'ml_sent', '_opens' => 'ml_opens'];
$planner = new Planner($map, now: new DateTimeImmutable('2026-12-05'));
$existing = [
    'ala@example.org' => new ContactSnapshot(10, ['firstname' => 'Alicja', 'lastname' => '', 'ml_sent' => '3'], ['mailerlite', 'ml-grupa-stara', 'ml-klikal'], 0, true, new DateTimeImmutable('2026-11-26 23:00:00')),
    'wypisany@example.org' => new ContactSnapshot(11, [], ['mailerlite'], 0, false, null),
    'odbity@example.org' => new ContactSnapshot(12, [], [], Planner::DNC_UNSUBSCRIBED, false, null),
];
$reportPath = sys_get_temp_dir().'/ml-smoke-'.getmypid().'.csv';
$report = new Report($reportPath);
$plans = [];
foreach ($subs as $email => $s) {
    $plans[$email] = $p = $planner->plan($s, $existing[$email] ?? null);
    $report->add($p);
}
$report->close();

$p = $plans['ala@example.org'];
check(!$p->create && !isset($p->fields['firstname']) && in_array('firstname', $p->keptFields, true), 'imię różne w Mauticu → zostawione (bez --overwrite)');
check('Kot' === ($p->fields['lastname'] ?? null) && '4' === ($p->fields['ml_sent'] ?? null), 'puste nazwisko uzupełnione, statystyka _sent zaktualizowana');
check(in_array('ml-grupa-szkolenia-i-wydarzenia', $p->addTags, true) && in_array('ml-segment-zaangazowani-2025', $p->addTags, true), 'tagi grupy i segmentu (slug z polskimi znakami)');
check(in_array('ml-grupa-stara', $p->removeTags, true) && in_array('ml-klikal', $p->removeTags, true) && in_array('ml-otwieral', $p->addTags, true), 'usunięta stara grupa, przeliczone zaangażowanie');
check(!$p->addToSegment && '2024-03-01' === $p->dateAdded?->format('Y-m-d'), 'już w segmencie; data dodania cofnięta do daty zapisu');

$p = $plans['nowy@example.org'];
check($p->create && $p->addToSegment && in_array('ml-bez-wysylek', $p->addTags, true) && in_array('newsletter', $p->addTags, true), 'nowy kontakt: segment, newsletter, ml-bez-wysylek');

$p = $plans['wypisany@example.org'];
check(Planner::DNC_UNSUBSCRIBED === $p->dncReason && str_contains($p->dncComment, '2025-05-05') && !$p->addToSegment && in_array('ml-wypisany', $p->addTags, true), 'wypisany → DNC wypisany, bez segmentu');
check(null === $plans['odbity@example.org']->dncReason, 'odbity, ale w Mauticu już wypisany → bez zmiany (wypisanie wygrywa)');
check(Planner::DNC_UNSUBSCRIBED === $plans['spam@example.org']->dncReason && str_contains($plans['spam@example.org']->dncComment, 'spam'), 'junk → DNC wypisany z komentarzem o spamie');

$again = $planner->plan($subs['ala@example.org'], new ContactSnapshot(10, ['firstname' => 'Alicja', 'lastname' => 'Kot', 'ml_organizacja' => 'FEER', 'ml_id' => '1', 'ml_sent' => '4', 'ml_opens' => '2'],
    ['mailerlite', 'newsletter', 'ml-otwieral', 'ml-grupa-szkolenia-i-wydarzenia', 'ml-segment-zaangazowani-2025', 'ml-staz-ponad-rok', 'ml-zrodlo-form', 'ml-typ-organizacja'], 0, true, new DateTimeImmutable('2024-03-01 10:00:00')));
check(!$again->hasChanges(), 'ponowne uruchomienie po imporcie → bez zmian (idempotentne)');

$active = $planner->plan($subs['ala@example.org'], new ContactSnapshot(10, [], [], Planner::DNC_UNSUBSCRIBED, true, null));
check(in_array('ml-staz-ponad-rok', $plans['ala@example.org']->addTags, true) && in_array('ml-zrodlo-form', $plans['ala@example.org']->addTags, true), 'podziały: staż i źródło zapisu');

echo "Porządki\n";
check('Jan Kowalski-Nowak' === Planner::tidyName('jan kowalski-nowak') && 'Jan Kowalski' === Planner::tidyName('  JAN   KOWALSKI '), 'imię: wielkość liter i spacje');
check('McDonald' === Planner::tidyName('McDonald'), 'imię zapisane mieszanie zostaje bez zmian');
$messy = new Subscriber('ala@example.org', 'active', ['name' => 'ala'], [], [], new DateTimeImmutable('2026-11-01'));
$tp = (new Planner(['name' => 'firstname'], now: new DateTimeImmutable('2026-12-05')))->plan($messy, new ContactSnapshot(10, ['firstname' => 'ALA'], [], 0, true, null));
check('Ala' === ($tp->fields['firstname'] ?? null) && in_array('ml-staz-do-3-mies', $tp->addTags, true), 'ALA w Mauticu i ala w MailerLite → Ala; nowy zapis → ml-staz-do-3-mies');

echo "Segmenty\n";
$cat = SegmentCatalog::standard(['ml-zrodlo-form' => 'form']);
$byAlias = array_column($cat, null, 'alias');
check(isset($byAlias['ml-aktywni-zaangazowani'], $byAlias['ml-do-reaktywacji'], $byAlias['ml-wykluczenia'], $byAlias['ml-zrodlo-form']), 'gotowe podziały + źródło zapisu');
$f = SegmentCatalog::filters($byAlias['ml-aktywni-zaangazowani'], ['mailerlite' => 1, 'ml-klikal' => 2, 'ml-otwieral' => 3, 'ml-wypisany' => 4]);
check(3 === count($f) && ['2', '3'] === $f[1]['properties']['filter'] && '!in' === $f[2]['operator'] && ['4'] === $f[2]['properties']['filter'], 'filtry: wszystkie / którykolwiek / żaden');
check(null === SegmentCatalog::filters($byAlias['ml-do-reaktywacji'], ['mailerlite' => 1]), 'brak tagu → segment pominięty');

check($active->blockedInMautic && null === $active->dncReason, 'aktywny w MailerLite, wypisany w Mauticu → blokada zostaje');

$csv = array_map(static fn ($l) => str_getcsv($l, ',', '"', ''), file($reportPath, FILE_IGNORE_NEW_LINES));
check(6 === count($csv) && 'akcja' === $csv[0][2], 'raport CSV: nagłówek + 5 wierszy');
check(!isset($report->counts['nowe blokady DNC: odbity']), 'bez nowej blokady „odbity” (już wypisany)');
check(2 === ($report->counts['nowe blokady DNC: wypisany'] ?? 0), '2 nowe blokady „wypisany” (unsubscribed + junk)');
@unlink($reportPath);

// ---------- Plik TSV (format starego eksportu) ----------
echo "Plik\n";
$tsv = sys_get_temp_dir().'/ml-smoke-'.getmypid().'.tsv';
file_put_contents($tsv, "\xEF\xBB\xBFSubscriber\tSent\tOpens\tClicks\tSubscribed\tLocation\nJan@Example.org\t5\t1\t1\t2023-02-01 09:00:00\tPoland\nnie-mail\t0\t0\t0\t2023-01-01\t\n");
$rows = iterator_to_array((new FileSource($tsv))->subscribers(), false);
@unlink($tsv);
check(2 === count($rows) && 'nie-mail' === $rows[1], 'TSV: BOM, tabulator, błędny adres');
$jan = $rows[0];
check($jan instanceof Subscriber && 'jan@example.org' === $jan->email && 'active' === $jan->status && 1 === $jan->clicks && 'Poland' === $jan->fields['country'] && null === $jan->groups, 'TSV: e-mail, statystyki, Location → country, grupy nieznane');
check(in_array('ml-klikal', $planner->plan($jan, null)->addTags, true), 'TSV: tag zaangażowania');


// ---------- Tematy, typ adresu, porządki ----------
echo "Tematy\n";
$th = new Themes();
$t1 = $th->forGroup('Zainteresowani webinarami o niepełnosprawności');
check(isset($t1['ml-temat-webinary'], $t1['ml-temat-niepelnosprawnosc']) && 2 === count($t1), 'grupa → webinary + niepełnosprawność');
$t2 = $th->forGroup('Webinar ADHD 2024');
check(isset($t2['ml-temat-adhd'], $t2['ml-temat-webinary']), 'ADHD + webinary');
$t3 = $th->forGroup('19A-GMK-AHD lista rezerwowa');
check(isset($t3['ml-temat-projekt-19a-gmk-ahd'], $t3['ml-temat-projekt-19a-gmk-ahd-rezerwa']) && !isset($t3['ml-temat-projekt-19a-gmk-ahd-uczestnicy']), 'kod projektu + lista rezerwowa');
check([] === $th->forGroup('Aktualności - strona'), 'bez dopasowania → bez tematu');
check(!isset($th->forGroup('Petrecenie')['ml-temat-adhd']) && [] === $th->forGroup('Metro'), 'słowa kluczowe od początku słowa (etr ≠ Metro)');
$json = sys_get_temp_dir().'/ml-themes-'.getmypid().'.json';
file_put_contents($json, '{"kultura": {"name": "Kultura", "keywords": ["teatr", "kino"]}, "krakow": {"enabled": false}}');
$tf = Themes::fromFile($json);
@unlink($json);
check(isset($tf->forGroup('Kino FEER')['ml-temat-kultura']) && [] === $tf->forGroup('MJO Kraków'), 'plik tematów: nowy temat, wyłączony domyślny');

check('prywatny' === DomainType::classify('a@Gmail.com') && 'urzad' === DomainType::classify('b@um.krakow.pl') && 'urzad' === DomainType::classify('c@mops.gdansk.pl'), 'typ: prywatny, urząd');
check('edukacja' === DomainType::classify('d@uj.edu.pl') && 'edukacja' === DomainType::classify('e@sp12.krakow.pl') && 'urzad' === DomainType::classify('h@pfron.org.pl') && 'urzad' === DomainType::classify('i@uw.gov.pl'), 'typ: edukacja przed urzędem, gov.pl zawsze urząd');
check('organizacja' === DomainType::classify('f@feer.org.pl') && 'firma' === DomainType::classify('g@acme.pl') && null === DomainType::classify('zly'), 'typ: organizacja, firma, błędny');

$pt = new Planner(['name' => 'firstname'], themes: $th, now: new DateTimeImmutable('2026-12-05'));
$tp = $pt->plan(new Subscriber('x@uj.edu.pl', 'active', [], ['Webinar ADHD 2024']), new ContactSnapshot(1, [], ['ml-temat-wolontariat', 'ml-typ-firma', 'ml-grupa-webinar-adhd-2024'], 0, true, null));
check(in_array('ml-temat-adhd', $tp->addTags, true) && in_array('ml-typ-edukacja', $tp->addTags, true), 'planner: tagi tematu i typu');
check(in_array('ml-temat-wolontariat', $tp->removeTags, true) && in_array('ml-typ-firma', $tp->removeTags, true), 'planner: nieaktualny temat i typ zdjęte');
$tn = $pt->plan(new Subscriber('x@uj.edu.pl', 'active'), new ContactSnapshot(1, [], ['ml-temat-wolontariat'], 0, true, null));
check(!in_array('ml-temat-wolontariat', $tn->removeTags, true), 'grupy nieznane (plik) → tematów nie ruszamy');

$topics = SegmentCatalog::topics(['ml-temat-adhd' => 'ADHD i neuroróżnorodność'], ['ml-typ-urzad' => 'urząd']);
check(2 === count($topics) && 'Temat: ADHD i neuroróżnorodność' === $topics[0]['name'] && 'ml-typ-urzad' === $topics[1]['alias'], 'segmenty tematów i typów');
check(!in_array('ml-nowi', array_column(SegmentCatalog::standard(), 'alias'), true) && ['ml-nowi'] === SegmentCatalog::EQUIVALENTS['ml-bez-wysylek'], 'katalog bez kolizji z ml-nowi');

$seg = static fn (int $id, string $alias, int $count, array $used = [], bool $pub = true, string $name = '') => ['id' => $id, 'alias' => $alias, 'name' => $name ?: $alias, 'published' => $pub, 'count' => $count, 'used' => $used];
$ch = SegmentCleanup::choose([
    $seg(1, 'ml-grupa-pusta', 0),
    $seg(2, 'ml-grupa-stara', 5),
    $seg(3, 'ml-segment-ngo', 664),
    $seg(4, 'ml-grupa-webinar-adhd-2024', 40),
    $seg(5, 'ml-grupa-aktualnosci-strona', 62),
    $seg(6, 'ml-grupa-uzywana', 0, ['mail „X”']),
    $seg(7, 'ml-klikajacy', 0),
    $seg(8, 'ml-grupa-pusta2', 0, [], false),
    $seg(9, 'ml-grupa-arch', 0, [], true, '[Archiwum] x'),
], 664, ['ml-grupa-pusta' => 'a', 'ml-segment-ngo' => 'NGO', 'ml-grupa-webinar-adhd-2024' => 'W', 'ml-grupa-aktualnosci-strona' => 'A', 'ml-grupa-uzywana' => 'U'], ['ml-grupa-webinar-adhd-2024' => ['Webinary']]);
check([1, 2, 3, 4] === array_column($ch, 'id'), 'porządki: pusty, nieistniejący, cała lista, zastąpiony tematem');
check(str_contains($ch[3]['reason'], 'Webinary') && 'pusty' === $ch[0]['reason'], 'porządki: powody');

echo PHP_EOL.($fail ? "BŁĘDÓW: $fail" : 'Wszystko OK').PHP_EOL;
exit($fail ? 1 : 0);
