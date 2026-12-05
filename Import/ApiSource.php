<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMailerLiteImportBundle\Import;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Odczyt z API MailerLite (connect.mailerlite.com, nowe API). Tylko GET — nic w MailerLite nie zmienia.
 *
 * Limit API: 120 zapytań na minutę; przy 429 czekamy tyle, ile mówi Retry-After.
 */
final class ApiSource
{
    public const BASE_URI = 'https://connect.mailerlite.com/api/';

    /** Pseudo-pola z obiektu subskrybenta (poza „fields”), mapowane jak zwykłe pola. */
    public const META_FIELDS = [
        '_id'              => ['MailerLite: ID', 'text'],
        '_source'          => ['MailerLite: źródło zapisu', 'text'],
        '_status'          => ['MailerLite: status', 'text'],
        '_subscribed_at'   => ['MailerLite: data zapisu', 'datetime'],
        '_unsubscribed_at' => ['MailerLite: data wypisania', 'datetime'],
        '_opted_in_at'     => ['MailerLite: data potwierdzenia', 'datetime'],
        '_ip'              => ['MailerLite: IP zapisu', 'text'],
        '_optin_ip'        => ['MailerLite: IP potwierdzenia', 'text'],
        '_sent'            => ['MailerLite: wysłane maile', 'number'],
        '_opens'           => ['MailerLite: otwarcia', 'number'],
        '_clicks'          => ['MailerLite: kliknięcia', 'number'],
        '_open_rate'       => ['MailerLite: % otwarć', 'number'],
        '_click_rate'      => ['MailerLite: % kliknięć', 'number'],
        '_groups'          => ['MailerLite: grupy', 'text'],
        '_segments'        => ['MailerLite: segmenty', 'text'],
    ];

    private int $requests = 0;

    private ?HttpClientInterface $previewHttp = null;

    /** @var \Closure(int): void */
    private \Closure $sleeper;

    public function __construct(private HttpClientInterface $http, ?\Closure $sleeper = null, ?HttpClientInterface $previewHttp = null)
    {
        $this->previewHttp = $previewHttp;
        $this->sleeper = $sleeper ?? static function (int $s): void { sleep($s); };
    }

    public static function createHttpClient(string $apiKey, ?HttpClientInterface $base = null): HttpClientInterface
    {
        $base ??= \Symfony\Component\HttpClient\HttpClient::create();

        return $base->withOptions([
            'base_uri' => self::BASE_URI,
            'timeout'  => 60,
            'headers'  => [
                'Authorization' => 'Bearer '.trim($apiKey),
                'Accept'        => 'application/json',
                'Content-Type'  => 'application/json',
            ],
        ]);
    }

    public function requestCount(): int
    {
        return $this->requests;
    }

    /**
     * Pola zdefiniowane w MailerLite.
     *
     * @return array<string, array{name: string, type: string}> klucz => opis
     */
    public function fields(): array
    {
        $out = [];
        foreach ($this->paged('fields', ['limit' => 1000]) as $f) {
            $out[(string) $f['key']] = ['name' => (string) ($f['name'] ?? $f['key']), 'type' => (string) ($f['type'] ?? 'text')];
        }

        return $out;
    }

    /**
     * @return array<string, array{name: string, active: int}> id => grupa
     */
    public function groups(): array
    {
        $out = [];
        foreach ($this->paged('groups', ['limit' => 1000]) as $g) {
            $out[(string) $g['id']] = ['name' => (string) $g['name'], 'active' => (int) ($g['active_count'] ?? 0)];
        }

        return $out;
    }

    /**
     * @return array<string, array{name: string, total: int}> id => segment
     */
    public function segments(): array
    {
        $out = [];
        foreach ($this->paged('segments', ['limit' => 250]) as $s) {
            $out[(string) $s['id']] = ['name' => (string) $s['name'], 'total' => (int) ($s['total'] ?? 0)];
        }

        return $out;
    }

    /**
     * Członkostwo w segmentach MailerLite we wszystkich podanych statusach (domyślnie API daje tylko aktywnych).
     *
     * @param array<string, array{name: string, total: int}> $segments
     * @param list<string>                                    $statuses
     *
     * @return array<string, list<string>> e-mail => nazwy segmentów
     */
    public function segmentMembership(array $segments, array $statuses = Subscriber::STATUSES): array
    {
        $out = [];
        foreach ($segments as $id => $seg) {
            foreach ($statuses as $status) {
                foreach ($this->cursor('segments/'.$id.'/subscribers', ['filter[status]' => $status, 'limit' => 1000]) as $row) {
                    $email = Subscriber::normalizeEmail((string) ($row['email'] ?? ''));
                    if (null !== $email && !in_array($seg['name'], $out[$email] ?? [], true)) {
                        $out[$email][] = $seg['name'];
                    }
                }
            }
        }

        return $out;
    }

    /**
     * Wysłane kampanie MailerLite.
     *
     * @return list<MailItem>
     */
    public function campaigns(): array
    {
        $out = [];
        foreach ($this->paged('campaigns', ['filter[status]' => 'sent', 'limit' => 100]) as $row) {
            if (null !== $item = self::campaignToMail($row)) {
                $out[] = $item;
            }
        }

        return $out;
    }

    /**
     * Maile ze wszystkich automatyzacji MailerLite (z opisem przebiegu automatyzacji).
     *
     * @param array<string, array{name: string, active: int}> $groups
     *
     * @return list<MailItem>
     */
    public function automationMails(array $groups = []): array
    {
        $out = [];
        foreach ($this->paged('automations', ['limit' => 100]) as $row) {
            $detail = $this->get('automations/'.$row['id'], [])['data'] ?? $row;
            array_push($out, ...self::automationToMails((array) $detail, $groups));
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function campaignToMail(array $row): ?MailItem
    {
        $email = (array) (($row['emails'] ?? [])[0] ?? []);
        if ([] === $email) {
            return null;
        }
        $groupIds = $segmentIds = [];
        foreach ((array) ($row['filter'] ?? []) as $and) {
            foreach ((array) $and as $rule) {
                $args = (array) ($rule['args'] ?? []);
                if (!in_array($rule['operator'] ?? '', ['in_any', 'in_all', 'in'], true) || !isset($args[0], $args[1])) {
                    continue;
                }
                $ids = array_map('strval', (array) $args[1]);
                match ($args[0]) {
                    'groups'   => array_push($groupIds, ...$ids),
                    'segments' => array_push($segmentIds, ...$ids),
                    default    => null,
                };
            }
        }
        $stats = (array) ($email['stats'] ?? $row['stats'] ?? []);
        $sentAt = Subscriber::parseDate($row['finished_at'] ?? null) ?? Subscriber::parseDate($row['scheduled_for'] ?? null) ?? Subscriber::parseDate($row['created_at'] ?? null);

        $desc = ['MailerLite: kampania '.($row['id'] ?? '?')];
        if (null !== $sentAt) {
            $desc[] = 'wysłana '.$sentAt->format('Y-m-d H:i');
        }
        if (isset($stats['sent'])) {
            $desc[] = 'wysłano: '.(int) $stats['sent'];
        }
        foreach (['open_rate' => 'otwarcia', 'click_rate' => 'kliknięcia'] as $k => $label) {
            if (null !== $r = self::rate($stats[$k] ?? null)) {
                $desc[] = $label.': '.$r.'%';
            }
        }
        $who = $row['filter_for_humans'] ?? '';
        if (is_array($who)) {
            $parts = [];
            array_walk_recursive($who, static function ($v) use (&$parts): void { $parts[] = (string) $v; });
            $who = implode(', ', $parts);
        }
        if ('' !== $who = trim((string) $who)) {
            $desc[] = 'odbiorcy: '.$who;
        }

        return new MailItem(
            kind: 'campaign',
            mlId: (string) ($row['id'] ?? ''),
            name: (string) ($row['name'] ?? $email['subject'] ?? 'Kampania'),
            subject: (string) ($email['subject'] ?? ''),
            fromEmail: (string) ($email['from'] ?? ''),
            fromName: (string) ($email['from_name'] ?? ''),
            previewUrl: (string) ($email['preview_url'] ?? ''),
            plainText: (string) ($email['plain_text'] ?? ''),
            sentAt: $sentAt,
            groupIds: array_values(array_unique($groupIds)),
            segmentIds: array_values(array_unique($segmentIds)),
            description: implode(' · ', $desc),
        );
    }

    /**
     * @param array<string, mixed>                            $a
     * @param array<string, array{name: string, active: int}> $groups
     *
     * @return list<MailItem>
     */
    public static function automationToMails(array $a, array $groups = []): array
    {
        $trigger = [];
        $groupIds = [];
        foreach ((array) ($a['triggers'] ?? []) as $t) {
            $names = [];
            foreach ((array) ($t['group_ids'] ?? []) as $gid) {
                $groupIds[] = (string) $gid;
                $names[]    = $groups[(string) $gid]['name'] ?? (string) $gid;
            }
            foreach ((array) ($t['groups'] ?? []) as $g) {
                if (is_array($g) && isset($g['name']) && !in_array($g['name'], $names, true)) {
                    $names[] = (string) $g['name'];
                }
            }
            $trigger[] = (string) ($t['type'] ?? '?').([] !== $names ? ' ('.implode(', ', $names).')' : '');
        }

        $flow = [];
        $mails = [];
        foreach ((array) ($a['steps'] ?? []) as $step) {
            $type = (string) ($step['type'] ?? '');
            if ('delay' === $type) {
                $flow[] = 'czekaj '.($step['value'] ?? '?').' '.match ($step['unit'] ?? '') {
                    'minutes' => 'min', 'hours' => 'godz.', 'days' => 'dni', 'weeks' => 'tyg.', default => (string) ($step['unit'] ?? ''),
                };
            } elseif ('condition' === $type) {
                $flow[] = 'warunek'.('' !== trim((string) ($step['description'] ?? '')) ? ': '.trim((string) $step['description']) : '');
            } elseif ('email' === $type) {
                $email = (array) ($step['email'] ?? []);
                $mails[] = [$step, $email, count($mails) + 1];
                $flow[]  = 'mail '.count($mails).': '.($step['subject'] ?? $email['subject'] ?? '');
            } elseif ('' !== $type) {
                $flow[] = $type;
            }
        }

        $base = sprintf('MailerLite: automatyzacja %s „%s”%s · start: %s · przebieg: %s',
            $a['id'] ?? '?', $a['name'] ?? '', !empty($a['enabled']) ? ' (włączona)' : ' (wyłączona)',
            implode('; ', $trigger) ?: '—', implode(' → ', $flow) ?: '—');

        $out = [];
        foreach ($mails as [$step, $email, $n]) {
            $out[] = new MailItem(
                kind: 'automation',
                mlId: (string) ($a['id'] ?? '').'#'.(string) ($step['id'] ?? $n),
                name: sprintf('%s — %d. %s', (string) ($a['name'] ?? 'Automatyzacja'), $n, (string) ($step['subject'] ?? $email['subject'] ?? '')),
                subject: (string) ($step['subject'] ?? $email['subject'] ?? ''),
                fromEmail: (string) ($step['from'] ?? $email['from'] ?? ''),
                fromName: (string) ($step['from_name'] ?? $email['from_name'] ?? ''),
                previewUrl: (string) ($email['preview_url'] ?? ''),
                plainText: (string) ($email['plain_text'] ?? ''),
                sentAt: null,
                groupIds: array_values(array_unique($groupIds)),
                segmentIds: [],
                description: $base,
            );
        }

        return $out;
    }

    /**
     * Treść HTML maila z publicznego podglądu MailerLite. Klucz API nie jest wysyłany.
     */
    public function previewHtml(string $url): ?string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $ok   = 'https' === parse_url($url, PHP_URL_SCHEME) && (bool) preg_match('/(^|\.)(mailerlite\.(com|io|app)|mlsend\.com|mlcdn\.com)$/', $host);
        if (!$ok) {
            return null;
        }
        try {
            $response = ($this->previewHttp ??= \Symfony\Component\HttpClient\HttpClient::create(['timeout' => 30]))->request('GET', $url);
            $html     = 200 === $response->getStatusCode() ? $response->getContent(false) : '';
        } catch (\Throwable) {
            return null;
        }

        return str_contains(strtolower($html), '<html') || str_contains(strtolower($html), '<table') ? $html : null;
    }

    /**
     * @param list<string> $statuses
     *
     * @return \Generator<Subscriber|string> Subscriber albo napis z błędnym adresem
     */
    public function subscribers(array $statuses): \Generator
    {
        foreach ($statuses as $status) {
            $query = ['filter[status]' => $status, 'limit' => 1000, 'include' => 'groups'];
            foreach ($this->cursor('subscribers', $query) as $row) {
                $sub = self::toSubscriber($row);
                yield $sub ?? (string) ($row['email'] ?? '');
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function toSubscriber(array $row): ?Subscriber
    {
        $email = Subscriber::normalizeEmail((string) ($row['email'] ?? ''));
        if (null === $email) {
            return null;
        }

        $fields = [];
        foreach ((array) ($row['fields'] ?? []) as $key => $value) {
            if (is_array($value)) { // with_fields=1 → {name, value, type}
                $value = $value['value'] ?? null;
            }
            if (null !== $value && '' !== trim((string) $value)) {
                $fields[(string) $key] = trim((string) $value);
            }
        }

        $groups = null;
        if (array_key_exists('groups', $row) && is_array($row['groups'])) {
            $groups = [];
            foreach ($row['groups'] as $g) {
                $name = is_array($g) ? (string) ($g['name'] ?? '') : (string) $g;
                if ('' !== $name) {
                    $groups[] = $name;
                }
            }
        }

        $meta = [
            '_id'              => $row['id'] ?? null,
            '_source'          => $row['source'] ?? null,
            '_status'          => $row['status'] ?? null,
            '_subscribed_at'   => $row['subscribed_at'] ?? null,
            '_unsubscribed_at' => $row['unsubscribed_at'] ?? null,
            '_opted_in_at'     => $row['opted_in_at'] ?? null,
            '_ip'              => $row['ip_address'] ?? null,
            '_optin_ip'        => $row['optin_ip'] ?? null,
            '_sent'            => $row['sent'] ?? null,
            '_opens'           => $row['opens_count'] ?? null,
            '_clicks'          => $row['clicks_count'] ?? null,
            '_open_rate'       => self::rate($row['open_rate'] ?? null),
            '_click_rate'      => self::rate($row['click_rate'] ?? null),
            '_groups'          => null !== $groups ? implode(', ', $groups) : null,
        ];
        foreach ($meta as $key => $value) {
            if (null !== $value && '' !== trim((string) $value)) {
                $fields[$key] = trim((string) $value);
            }
        }

        $status = strtolower((string) ($row['status'] ?? 'active'));

        return new Subscriber(
            email: $email,
            status: in_array($status, Subscriber::STATUSES, true) ? $status : 'active',
            fields: $fields,
            groups: $groups,
            subscribedAt: Subscriber::parseDate($row['subscribed_at'] ?? null) ?? Subscriber::parseDate($row['created_at'] ?? null),
            unsubscribedAt: Subscriber::parseDate($row['unsubscribed_at'] ?? null),
            sent: isset($row['sent']) ? (int) $row['sent'] : null,
            opens: isset($row['opens_count']) ? (int) $row['opens_count'] : null,
            clicks: isset($row['clicks_count']) ? (int) $row['clicks_count'] : null,
        );
    }

    private static function rate(mixed $v): ?string
    {
        if (is_array($v)) {
            $v = $v['float'] ?? null;
        }
        if (null === $v || '' === $v) {
            return null;
        }
        $f = (float) $v;

        return (string) round($f <= 1 ? $f * 100 : $f, 1);
    }

    /**
     * Stronicowanie numerem strony (fields, groups, segments).
     *
     * @param array<string, scalar> $query
     *
     * @return \Generator<array<string, mixed>>
     */
    private function paged(string $path, array $query): \Generator
    {
        $page = 1;
        do {
            $json = $this->get($path, $query + ['page' => $page]);
            foreach ((array) ($json['data'] ?? []) as $row) {
                yield $row;
            }
            $last = (int) ($json['meta']['last_page'] ?? 1);
            ++$page;
        } while ($page <= $last);
    }

    /**
     * Stronicowanie kursorem (subscribers, segments/{id}/subscribers).
     *
     * @param array<string, scalar> $query
     *
     * @return \Generator<array<string, mixed>>
     */
    private function cursor(string $path, array $query): \Generator
    {
        $cursor = null;
        do {
            $json = $this->get($path, $query + (null !== $cursor ? ['cursor' => $cursor] : []));
            foreach ((array) ($json['data'] ?? []) as $row) {
                yield $row;
            }
            $cursor = $json['meta']['next_cursor'] ?? null;
        } while (is_string($cursor) && '' !== $cursor);
    }

    /**
     * @param array<string, scalar> $query
     *
     * @return array<string, mixed>
     */
    private function get(string $path, array $query): array
    {
        for ($attempt = 1; ; ++$attempt) {
            ++$this->requests;
            $response = $this->http->request('GET', $path, ['query' => $query]);
            $code     = $response->getStatusCode();

            if (429 === $code || $code >= 500) {
                if ($attempt >= 5) {
                    throw new \RuntimeException(sprintf('MailerLite %s: HTTP %d po %d próbach', $path, $code, $attempt));
                }
                $retry = (int) ($response->getHeaders(false)['retry-after'][0] ?? 0);
                ($this->sleeper)(max(1, min(130, $retry ?: 5 * $attempt)));
                continue;
            }
            if (401 === $code || 403 === $code) {
                throw new \RuntimeException('MailerLite odrzucił klucz API (HTTP '.$code.'). Sprawdź, czy to klucz nowego API (connect.mailerlite.com).');
            }
            if ($code >= 400) {
                $body = substr($response->getContent(false), 0, 300);
                throw new \RuntimeException(sprintf('MailerLite %s: HTTP %d %s', $path, $code, $body));
            }

            return $response->toArray(false);
        }
    }
}
