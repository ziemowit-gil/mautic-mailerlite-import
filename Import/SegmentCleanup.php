<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMailerLiteImportBundle\Import;

/**
 * Wybiera segmenty z poprzednich importów do archiwizacji. Niczego nie usuwa: archiwum = segment nieopublikowany
 * z dopiskiem „[Archiwum]” w nazwie. Tagi zostają, więc segment można zawsze opublikować z powrotem.
 */
final class SegmentCleanup
{
    public const ARCHIVE_PREFIX = '[Archiwum] ';

    /** Tylko segmenty zakładane przez import grup i segmentów MailerLite. */
    private const PREFIXES = [Planner::GROUP_PREFIX, Planner::SEGMENT_PREFIX];

    /**
     * @param list<array{id: int, alias: string, name: string, published: bool, count: int, used: list<string>}> $segments
     * @param int                   $listSize      liczba aktywnych na liście newslettera
     * @param array<string, string> $currentTags   tag grupy/segmentu, który jest w MailerLite teraz => nazwa
     * @param array<string, list<string>> $themesByTag tag grupy => nazwy tematów, które ją zastępują
     *
     * @return list<array{id: int, alias: string, name: string, reason: string}>
     */
    public static function choose(array $segments, int $listSize, array $currentTags, array $themesByTag): array
    {
        $out = [];
        foreach ($segments as $s) {
            if (!$s['published'] || str_starts_with($s['name'], self::ARCHIVE_PREFIX)) {
                continue;
            }
            $ours = false;
            foreach (self::PREFIXES as $p) {
                $ours = $ours || str_starts_with($s['alias'], $p);
            }
            if (!$ours || [] !== $s['used']) {
                continue;
            }
            $reason = match (true) {
                0 === $s['count']                                 => 'pusty',
                !isset($currentTags[$s['alias']])                 => 'grupy albo segmentu nie ma już w MailerLite',
                $listSize > 0 && $s['count'] >= $listSize         => 'obejmuje całą listę newslettera, więc nic nie dzieli',
                [] !== ($themesByTag[$s['alias']] ?? [])          => 'zastępuje go segment tematyczny: '.implode(', ', $themesByTag[$s['alias']]),
                default                                           => null,
            };
            if (null !== $reason) {
                $out[] = ['id' => $s['id'], 'alias' => $s['alias'], 'name' => $s['name'], 'reason' => $reason];
            }
        }

        return $out;
    }
}
