<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMailerLiteImportBundle\Import;

/**
 * Decyduje, co zrobić z jednym subskrybentem — bez dostępu do bazy (łatwo testować i liczyć tryb próbny).
 */
final class Planner
{
    // Te same wartości co Mautic\LeadBundle\Entity\DoNotContact.
    public const DNC_NONE         = 0;
    public const DNC_UNSUBSCRIBED = 1;
    public const DNC_BOUNCED      = 2;
    public const DNC_MANUAL       = 3;

    public const ENGAGEMENT_TAGS = ['ml-klikal', 'ml-otwieral', 'ml-nieaktywny', 'ml-bez-wysylek'];

    public const STATUS_TAGS = [
        'unsubscribed' => 'ml-wypisany',
        'bounced'      => 'ml-odbity',
        'junk'         => 'ml-spam',
        'unconfirmed'  => 'ml-niepotwierdzony',
    ];

    public const GROUP_PREFIX   = 'ml-grupa-';
    public const SEGMENT_PREFIX = 'ml-segment-';
    public const SOURCE_PREFIX  = 'ml-zrodlo-';

    /** Staż na liście (rozłączne). */
    public const TENURE_TAGS = ['ml-staz-do-3-mies', 'ml-staz-do-roku', 'ml-staz-ponad-rok'];

    /** Pola, w których porządkujemy wielkość liter (JAN KOWALSKI / jan kowalski → Jan Kowalski). */
    public const TIDY_ALIASES = ['firstname', 'lastname', 'city'];

    /**
     * @param array<string, string> $fieldMap  klucz pola MailerLite => alias pola Mautica
     * @param list<string>          $baseTags  tagi dla aktywnych (np. mailerlite, newsletter)
     */
    public function __construct(
        private array $fieldMap,
        private array $baseTags = ['mailerlite', 'newsletter'],
        private bool $overwrite = false,
        private bool $engagement = true,
        private bool $statusTags = true,
        private bool $splits = true,
        private bool $tidy = true,
        private ?\DateTimeImmutable $now = null,
        private ?Themes $themes = null,
        private bool $domainTypes = true,
    ) {
        $this->now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public static function tidyName(string $v): string
    {
        $v = trim((string) preg_replace('/\s+/u', ' ', $v));
        if (!preg_match('/\p{L}/u', $v)) {
            return $v;
        }
        if ($v === mb_strtoupper($v) || $v === mb_strtolower($v)) {
            $v = mb_convert_case(mb_strtolower($v), MB_CASE_TITLE, 'UTF-8');
        }

        return $v;
    }

    public function plan(Subscriber $s, ?ContactSnapshot $c): Plan
    {
        $p          = new Plan($s->email, $s->status);
        $p->create  = null === $c;
        $p->contactId = $c?->id;

        // Pola. Pseudo-pola „_…” należą do MailerLite (statystyki, daty, status) — zawsze aktualne.
        $values = $s->fields;
        // Ktoś wypadł ze wszystkich grup/segmentów — wyczyść pole z ich listą.
        foreach (['_groups' => $s->groups, '_segments' => $s->segments] as $key => $names) {
            if ([] === $names && !isset($values[$key])) {
                $values[$key] = '';
            }
        }

        foreach ($values as $key => $value) {
            $alias = $this->fieldMap[$key] ?? null;
            if (null === $alias) {
                if (!str_starts_with($key, '_')) {
                    $p->unmappedFields[] = $key;
                }
                continue;
            }
            $current = null !== $c ? trim((string) ($c->fields[$alias] ?? '')) : '';
            $tidyField = $this->tidy && in_array($alias, self::TIDY_ALIASES, true);
            if ($tidyField) {
                $value = self::tidyName($value);
            } elseif (!str_starts_with($key, '_')) {
                $value = trim((string) preg_replace('/[ \t]+/u', ' ', $value));
            }
            if (self::same($current, $value) || ('' === $value && null === $c)) {
                continue;
            }
            // Ta sama wartość, tylko źle zapisana w Mauticu (JAN / jan) — poprawiamy.
            $sameButMessy = $tidyField && '' !== $current && mb_strtolower($current) === mb_strtolower($value) && self::tidyName($current) !== $current;
            if ('' === $current || $this->overwrite || $sameButMessy || str_starts_with($key, '_')) {
                $p->fields[$alias] = $value;
            } else {
                $p->keptFields[] = $alias;
            }
        }

        // Tagi.
        $has = $c?->tags ?? [];
        $add = ['mailerlite'];
        $rem = [];
        if ('active' === $s->status) {
            $add = array_merge($add, $this->baseTags);
            $rem[] = self::STATUS_TAGS['unconfirmed'];
        } elseif ($this->statusTags && isset(self::STATUS_TAGS[$s->status])) {
            $add[] = self::STATUS_TAGS[$s->status];
        }

        if ($this->engagement && null !== $s->sent) {
            $tag = ($s->clicks ?? 0) > 0 ? 'ml-klikal' : (($s->opens ?? 0) > 0 ? 'ml-otwieral' : ($s->sent > 0 ? 'ml-nieaktywny' : 'ml-bez-wysylek'));
            $add[] = $tag;
            $rem   = array_merge($rem, array_diff(self::ENGAGEMENT_TAGS, [$tag]));
        }

        $sources = null;
        if ($this->splits) {
            if (null !== $s->subscribedAt) {
                $days = (int) floor(($this->now->getTimestamp() - $s->subscribedAt->getTimestamp()) / 86400);
                $tag  = $days <= 92 ? self::TENURE_TAGS[0] : ($days <= 365 ? self::TENURE_TAGS[1] : self::TENURE_TAGS[2]);
                $add[] = $tag;
                $rem   = array_merge($rem, array_diff(self::TENURE_TAGS, [$tag]));
            }
            $src = trim((string) ($s->fields['_source'] ?? ''));
            if ('' !== $src) {
                $sources = [$src];
            }
        }

        foreach ([[$s->groups, self::GROUP_PREFIX], [$s->segments, self::SEGMENT_PREFIX], [$sources, self::SOURCE_PREFIX]] as [$names, $prefix]) {
            if (null === $names) {
                continue; // źródło nie zna przynależności — nie ruszamy
            }
            $want = [];
            foreach ($names as $name) {
                $slug = Slug::make($name);
                if ('' !== $slug) {
                    $want[] = $prefix.$slug;
                }
            }
            $add = array_merge($add, $want);
            foreach ($has as $t) {
                if (str_starts_with($t, $prefix) && !in_array($t, $want, true)) {
                    $rem[] = $t;
                }
            }
        }

        // Tematy z nazw grup (ml-temat-*) i typ adresu po domenie (ml-typ-*).
        if ($this->splits && null !== $this->themes && null !== $s->groups) {
            $want = array_keys($this->themes->forGroups($s->groups));
            $add  = array_merge($add, $want);
            foreach ($has as $t) {
                if (str_starts_with($t, Themes::PREFIX) && !in_array($t, $want, true)) {
                    $rem[] = $t;
                }
            }
        }
        if ($this->splits && $this->domainTypes && null !== ($type = DomainType::classify($s->email))) {
            $tag   = DomainType::tag($type);
            $add[] = $tag;
            foreach ($has as $t) {
                if (str_starts_with($t, DomainType::PREFIX) && $t !== $tag) {
                    $rem[] = $t;
                }
            }
        }

        $add      = array_values(array_unique($add));
        $p->addTags    = array_values(array_diff($add, $has));
        $p->removeTags = array_values(array_intersect(array_diff(array_unique($rem), $add), $has));

        // Segment newslettera — tylko aktywni.
        $p->addToSegment = 'active' === $s->status && !($c?->inSegment ?? false);

        // Do Not Contact — tylko dodajemy, nigdy nie zdejmujemy.
        $current = $c?->dncReason ?? self::DNC_NONE;
        [$reason, $comment] = match ($s->status) {
            'unsubscribed' => [self::DNC_UNSUBSCRIBED, 'MailerLite: wypisany'.self::on($s->unsubscribedAt)],
            'junk'         => [self::DNC_UNSUBSCRIBED, 'MailerLite: zgłoszenie spamu (junk)'],
            'bounced'      => [self::DNC_BOUNCED, 'MailerLite: adres odbity (bounced)'],
            default        => [self::DNC_NONE, ''],
        };
        if (self::DNC_NONE !== $reason) {
            // Mautic nie nadpisuje wypisania innym powodem; ten sam powód = nic do zrobienia.
            if (self::DNC_NONE === $current || ($current !== $reason && self::DNC_UNSUBSCRIBED !== $current)) {
                $p->dncReason  = $reason;
                $p->dncComment = $comment;
            }
        } elseif ('active' === $s->status && self::DNC_NONE !== $current) {
            $p->blockedInMautic = true;
        }

        // Data dodania = data zapisu w MailerLite, jeśli wcześniejsza.
        if (null !== $s->subscribedAt && (null === $c?->dateAdded || $s->subscribedAt < $c->dateAdded)) {
            $p->dateAdded = $s->subscribedAt;
        }

        return $p;
    }

    private static function on(?\DateTimeImmutable $d): string
    {
        return null !== $d ? ' '.$d->format('Y-m-d') : '';
    }

    private static function same(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }
        if (is_numeric($a) && is_numeric($b)) {
            return abs((float) $a - (float) $b) < 0.0001;
        }
        $da = strtotime($a);
        $db = strtotime($b);

        return false !== $da && false !== $db && preg_match('/^\d{4}-\d\d-\d\d/', $a) && preg_match('/^\d{4}-\d\d-\d\d/', $b) && $da === $db;
    }
}
