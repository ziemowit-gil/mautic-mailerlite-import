<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMailerLiteImportBundle\Import;

/**
 * Odczyt eksportu MailerLite z pliku CSV/TSV (zapas, gdy nie ma klucza API).
 *
 * Kolumny rozpoznawane po nagłówku (bez względu na wielkość liter):
 *   e-mail: Subscriber, Email, E-mail · status: Status · statystyki: Sent, Opens, Clicks ·
 *   data zapisu: Subscribed, Subscribed at, Date subscribed · grupy: Groups (rozdzielone „|” albo „,”).
 * Pozostałe kolumny trafiają jako pola o kluczu z nagłówka („Last name” → last_name, „ZIP” → z_i_p).
 */
final class FileSource
{
    private const EMAIL   = ['subscriber', 'email', 'e-mail', 'email address'];
    private const STATUS  = ['status', 'type'];
    private const SENT    = ['sent', 'sent_count'];
    private const OPENS   = ['opens', 'opens_count', 'opened'];
    private const CLICKS  = ['clicks', 'clicks_count', 'clicked'];
    private const SUBSCR  = ['subscribed', 'subscribed at', 'subscribed_at', 'date subscribed', 'signup date'];
    private const UNSUB   = ['unsubscribed', 'unsubscribed at', 'unsubscribed_at', 'date unsubscribed'];
    private const GROUPS  = ['groups', 'group'];
    private const ALIASES = ['first name' => 'name', 'firstname' => 'name', 'surname' => 'last_name', 'lastname' => 'last_name', 'zip' => 'z_i_p', 'zip code' => 'z_i_p', 'location' => 'country'];

    public function __construct(private string $path)
    {
    }

    /**
     * @return \Generator<Subscriber|string>
     */
    public function subscribers(): \Generator
    {
        $fh = @fopen($this->path, 'r');
        if (false === $fh) {
            throw new \RuntimeException('Nie mogę otworzyć pliku '.$this->path);
        }

        $first = (string) fgets($fh);
        $first = preg_replace('/^\xEF\xBB\xBF/', '', $first) ?? $first; // BOM
        $delim = self::detectDelimiter($first);
        $head  = array_map(static fn ($h) => mb_strtolower(trim((string) $h)), str_getcsv(rtrim($first, "\r\n"), $delim, '"', ''));

        $col = static function (array $names) use ($head): ?int {
            foreach ($head as $i => $h) {
                if (in_array($h, $names, true)) {
                    return $i;
                }
            }

            return null;
        };
        $iEmail = $col(self::EMAIL) ?? 0;
        $known  = [$iEmail, $iStatus = $col(self::STATUS), $iSent = $col(self::SENT), $iOpens = $col(self::OPENS),
            $iClicks = $col(self::CLICKS), $iSub = $col(self::SUBSCR), $iUnsub = $col(self::UNSUB), $iGroups = $col(self::GROUPS)];

        while (($row = fgetcsv($fh, 0, $delim, '"', '')) !== false) {
            if ([null] === $row || !isset($row[$iEmail])) {
                continue;
            }
            $email = Subscriber::normalizeEmail((string) $row[$iEmail]);
            if (null === $email) {
                yield (string) $row[$iEmail];
                continue;
            }

            $fields = [];
            foreach ($head as $i => $h) {
                if (in_array($i, $known, true) || !isset($row[$i]) || '' === trim($row[$i]) || '' === $h) {
                    continue;
                }
                $fields[self::fieldKey($h)] = trim($row[$i]);
            }

            $status = null !== $iStatus ? strtolower(trim((string) ($row[$iStatus] ?? ''))) : 'active';
            $status = in_array($status, Subscriber::STATUSES, true) ? $status : 'active';

            $groups = null;
            if (null !== $iGroups) {
                $raw    = trim((string) ($row[$iGroups] ?? ''));
                $groups = '' === $raw ? [] : array_values(array_filter(array_map('trim', preg_split('/[|,;]/', $raw) ?: [])));
            }

            $int = static fn (?int $i) => null !== $i && isset($row[$i]) && '' !== trim($row[$i]) ? (int) $row[$i] : null;

            $sent = $int($iSent);
            $opens = $int($iOpens);
            $clicks = $int($iClicks);
            foreach (['_sent' => $sent, '_opens' => $opens, '_clicks' => $clicks, '_status' => $status] as $k => $v) {
                if (null !== $v) {
                    $fields[$k] = (string) $v;
                }
            }
            $subAt = null !== $iSub ? Subscriber::parseDate($row[$iSub] ?? null) : null;
            if (null !== $subAt) {
                $fields['_subscribed_at'] = $subAt->format('Y-m-d H:i:s');
            }
            if (null !== $groups) {
                $fields['_groups'] = implode(', ', $groups);
            }

            yield new Subscriber(
                email: $email,
                status: $status,
                fields: $fields,
                groups: $groups,
                subscribedAt: $subAt,
                unsubscribedAt: null !== $iUnsub ? Subscriber::parseDate($row[$iUnsub] ?? null) : null,
                sent: $sent,
                opens: $opens,
                clicks: $clicks,
            );
        }
        fclose($fh);
    }

    public static function fieldKey(string $header): string
    {
        $h = mb_strtolower(trim($header));
        if (isset(self::ALIASES[$h])) {
            return self::ALIASES[$h];
        }

        return trim((string) preg_replace('/[^a-z0-9]+/', '_', Slug::make($h, '_')), '_');
    }

    private static function detectDelimiter(string $line): string
    {
        $best = "\t";
        $max  = -1;
        foreach (["\t", ';', ','] as $d) {
            $n = substr_count($line, $d);
            if ($n > $max) {
                $max  = $n;
                $best = $d;
            }
        }

        return $best;
    }
}
