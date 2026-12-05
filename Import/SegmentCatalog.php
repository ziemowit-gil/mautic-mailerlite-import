<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMailerLiteImportBundle\Import;

/**
 * Gotowe podziały kontaktów z MailerLite jako dynamiczne segmenty Mautica (filtry po tagach nadawanych przy imporcie).
 *
 * all  — kontakt ma każdy z tagów,
 * any  — kontakt ma co najmniej jeden z tagów,
 * none — kontakt nie ma żadnego z tagów.
 */
final class SegmentCatalog
{
    /** Segmenty z wcześniejszych wersji importu, które robią to samo: gdy istnieją, nowego nie zakładamy. */
    public const EQUIVALENTS = [
        'ml-aktywni-klikajacy'   => ['ml-klikajacy'],
        'ml-aktywni-otwierajacy' => ['ml-otwierajacy'],
        'ml-bez-wysylek'         => ['ml-nowi'],
        'ml-do-reaktywacji'      => ['ml-nieaktywni'],
    ];

    /**
     * Segmenty tematyczne (ml-temat-*) i typu adresu (ml-typ-*), tylko aktywni bez blokad.
     *
     * @param array<string, string> $themes tag => nazwa tematu
     * @param array<string, string> $types  tag => nazwa typu
     *
     * @return list<array{alias: string, name: string, description: string, all: list<string>, any: list<string>, none: list<string>}>
     */
    public static function topics(array $themes, array $types = []): array
    {
        $blocked = array_values(Planner::STATUS_TAGS);
        $out     = [];
        ksort($themes);
        foreach ($themes as $tag => $name) {
            $out[] = ['alias' => substr($tag, 0, 190), 'name' => 'Temat: '.$name, 'description' => 'Aktywni z grup MailerLite o temacie „'.$name.'” (słowa kluczowe w nazwie grupy).', 'all' => ['mailerlite'], 'any' => [$tag], 'none' => $blocked];
        }
        ksort($types);
        foreach ($types as $tag => $name) {
            $out[] = ['alias' => $tag, 'name' => 'Typ adresu: '.$name, 'description' => 'Aktywni, których adres e-mail wskazuje na: '.$name.' (rozpoznane po domenie, bywa nieścisłe).', 'all' => ['mailerlite'], 'any' => [$tag], 'none' => $blocked];
        }

        return $out;
    }

    /**
     * @param array<string, string> $sources tag źródła => nazwa źródła z MailerLite
     *
     * @return list<array{alias: string, name: string, description: string, all: list<string>, any: list<string>, none: list<string>}>
     */
    public static function standard(array $sources = []): array
    {
        $blocked = array_values(Planner::STATUS_TAGS);
        $out     = [];
        $add     = static function (string $alias, string $name, string $desc, array $any, array $none = [], array $all = ['mailerlite']) use (&$out): void {
            $out[] = ['alias' => $alias, 'name' => 'MailerLite: '.$name, 'description' => $desc, 'all' => $all, 'any' => $any, 'none' => $none];
        };

        $add('ml-aktywni-zaangazowani', 'aktywni zaangażowani', 'Aktywni, którzy klikali albo otwierali maile. Najlepsza grupa do ważnych wysyłek.', ['ml-klikal', 'ml-otwieral'], $blocked);
        $add('ml-aktywni-klikajacy', 'aktywni klikający', 'Aktywni, którzy klikali w linki.', ['ml-klikal'], $blocked);
        $add('ml-aktywni-otwierajacy', 'aktywni otwierający, bez kliknięć', 'Aktywni, którzy otwierali maile, ale nie klikali.', ['ml-otwieral'], $blocked);
        $add('ml-do-reaktywacji', 'do reaktywacji', 'Aktywni, którzy dostawali maile, ale żadnego nie otworzyli.', ['ml-nieaktywny'], $blocked);
        $add('ml-bez-wysylek', 'bez wysyłek', 'Aktywni, którzy nie dostali jeszcze żadnego maila (np. świeżo zapisani). Dobrzy na powitanie.', ['ml-bez-wysylek'], $blocked);
        $add('ml-staz-do-3-mies', 'nowi (do 3 miesięcy)', 'Aktywni zapisani w ostatnich 3 miesiącach (stan z ostatniego importu).', ['ml-staz-do-3-mies'], $blocked);
        $add('ml-staz-do-roku', 'na liście od 3 do 12 miesięcy', 'Aktywni zapisani od 3 do 12 miesięcy temu (stan z ostatniego importu).', ['ml-staz-do-roku'], $blocked);
        $add('ml-staz-ponad-rok', 'na liście ponad rok', 'Aktywni zapisani ponad rok temu (stan z ostatniego importu).', ['ml-staz-ponad-rok'], $blocked);
        $add('ml-niepotwierdzeni', 'niepotwierdzeni', 'Zapisali się, ale nie potwierdzili zapisu. Nie wysyłaj im newslettera.', ['ml-niepotwierdzony']);
        $add('ml-wykluczenia', 'wykluczenia (wypisani, odbici, spam)', 'Lista wykluczeń: wypisani, adresy odbite i zgłoszenia spamu. Mają blokadę Do Not Contact.', ['ml-wypisany', 'ml-odbity', 'ml-spam']);

        ksort($sources);
        foreach ($sources as $tag => $name) {
            $add(substr($tag, 0, 190), 'źródło zapisu „'.$name.'”', 'Aktywni, którzy zapisali się przez: '.$name.'.', [$tag], $blocked);
        }

        return $out;
    }

    /**
     * Filtry segmentu Mautica. Brakujące tagi z „all” i „any” wyłączają segment (null), brakujące z „none” są pomijane.
     *
     * @param array{all: list<string>, any: list<string>, none: list<string>} $def
     * @param array<string, int>                                             $tagIds tag => id
     *
     * @return list<array<string, mixed>>|null
     */
    public static function filters(array $def, array $tagIds): ?array
    {
        $filters = [];
        $filter  = static fn (string $op, array $ids): array => [
            'glue' => 'and', 'field' => 'tags', 'object' => 'lead', 'type' => 'tags', 'operator' => $op,
            'properties' => ['filter' => array_map('strval', $ids)],
        ];

        foreach ($def['all'] as $tag) {
            if (!isset($tagIds[$tag])) {
                return null;
            }
            $filters[] = $filter('in', [$tagIds[$tag]]);
        }
        $any = array_values(array_filter(array_map(static fn ($t) => $tagIds[$t] ?? null, $def['any'])));
        if ([] !== $def['any']) {
            if ([] === $any) {
                return null;
            }
            $filters[] = $filter('in', $any);
        }
        $none = array_values(array_filter(array_map(static fn ($t) => $tagIds[$t] ?? null, $def['none'])));
        if ([] !== $none) {
            $filters[] = $filter('!in', $none);
        }

        return $filters;
    }
}
