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
        return $json([['email' => 'ALA@example.org']], ['next_cursor' => null]);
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
check(['ala@example.org' => ['Zaangażowani 2025']] === $membership, 'członkostwo w segmentach (e-mail znormalizowany)');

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
$planner = new Planner($map);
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
    ['mailerlite', 'newsletter', 'ml-otwieral', 'ml-grupa-szkolenia-i-wydarzenia', 'ml-segment-zaangazowani-2025'], 0, true, new DateTimeImmutable('2024-03-01 10:00:00')));
check(!$again->hasChanges(), 'ponowne uruchomienie po imporcie → bez zmian (idempotentne)');

$active = $planner->plan($subs['ala@example.org'], new ContactSnapshot(10, [], [], Planner::DNC_UNSUBSCRIBED, true, null));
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

echo PHP_EOL.($fail ? "BŁĘDÓW: $fail" : 'Wszystko OK').PHP_EOL;
exit($fail ? 1 : 0);
