<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMailerLiteImportBundle\Import;

/**
 * Liczniki i (opcjonalnie) wiersze raportu CSV.
 */
final class Report
{
    /** @var array<string, int> */
    public array $counts = [];
    /** @var array<string, int> klucz pola => liczba kontaktów z wartością */
    public array $unmapped = [];
    /** @var list<string> */
    public array $invalid = [];
    /** @var list<string> */
    public array $errors = [];
    /** @var list<string> */
    public array $notes = [];

    /** @var resource|null */
    private $csv;

    public function __construct(?string $csvPath = null)
    {
        if (null !== $csvPath) {
            $fh = @fopen($csvPath, 'w');
            if (false === $fh) {
                throw new \RuntimeException('Nie mogę zapisać raportu '.$csvPath);
            }
            $this->csv = $fh;
            fputcsv($this->csv, ['email', 'status_mailerlite', 'akcja', 'pola', 'pola_zostawione', 'tagi_dodane', 'tagi_usuniete', 'segment', 'dnc', 'uwagi'], ',', '"', '');
        }
    }

    public function inc(string $key, int $by = 1): void
    {
        $this->counts[$key] = ($this->counts[$key] ?? 0) + $by;
    }

    public function add(Plan $p, string $note = ''): void
    {
        $this->inc('status: '.$p->status);
        $this->inc('akcja: '.$p->action());
        if ([] !== $p->fields) {
            $this->inc('kontakty z uzupełnionymi polami');
        }
        if ([] !== $p->keptFields) {
            $this->inc('kontakty z polami zostawionymi (inna wartość w Mauticu)');
        }
        if ($p->addToSegment) {
            $this->inc('dopisani do segmentu newslettera');
        }
        if (null !== $p->dncReason) {
            $this->inc('nowe blokady DNC: '.match ($p->dncReason) {
                Planner::DNC_UNSUBSCRIBED => 'wypisany',
                Planner::DNC_BOUNCED      => 'odbity',
                default                   => 'ręczna',
            });
        }
        if ($p->blockedInMautic) {
            $this->inc('aktywni w MailerLite, zablokowani w Mauticu (zostają zablokowani)');
        }
        foreach ($p->addTags as $t) {
            $this->inc('tag +'.$t);
        }
        foreach ($p->removeTags as $t) {
            $this->inc('tag −'.$t);
        }
        foreach (array_unique($p->unmappedFields) as $k) {
            $this->unmapped[$k] = ($this->unmapped[$k] ?? 0) + 1;
        }

        if (null !== $this->csv) {
            fputcsv($this->csv, [
                $p->email,
                $p->status,
                $p->action(),
                implode('; ', array_map(static fn ($k, $v) => $k.'='.$v, array_keys($p->fields), $p->fields)),
                implode('; ', $p->keptFields),
                implode(' ', $p->addTags),
                implode(' ', $p->removeTags),
                $p->addToSegment ? 'tak' : '',
                null !== $p->dncReason ? $p->dncReason.' '.$p->dncComment : ($p->blockedInMautic ? 'już zablokowany' : ''),
                $note,
            ], ',', '"', '');
        }
    }

    public function close(): void
    {
        if (null !== $this->csv) {
            fclose($this->csv);
            $this->csv = null;
        }
    }
}
