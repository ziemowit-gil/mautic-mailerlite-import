<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMailerLiteImportBundle\Import;

/**
 * Podział tematyczny: grupy MailerLite → tematy (po słowach kluczowych w nazwie grupy) i kody projektów.
 */
final class Themes
{
    public const PREFIX = 'ml-temat-';

    /** Domyślne tematy: slug => [nazwa, słowa kluczowe (małe litery, początek słowa)]. */
    public const DEFAULT_RULES = [
        'niepelnosprawnosc' => ['Niepełnosprawność i dostępność', ['niepełnospraw', 'niepelnospraw', 'dostępn', 'dostepn', 'wcag', 'etr', 'łatwy tekst', 'głuch', 'niewidom', 'niesłysz', 'integracj']],
        'adhd'              => ['ADHD i neuroróżnorodność', ['adhd', 'autyz', 'spektrum', 'neuroróżnorod', 'asperger']],
        'webinary'          => ['Webinary', ['webinar']],
        'szkolenia'         => ['Szkolenia i kursy', ['szkoleni', 'kurs', 'warsztat']],
        'wydarzenia'        => ['Wydarzenia i konferencje', ['wydarzeni', 'konferencj', 'forum', 'spotkani', 'gala']],
        'wolontariat'       => ['Wolontariat', ['wolontari']],
        'organizacje'       => ['Organizacje pozarządowe', ['ngo', 'pozarząd', 'stowarzysz']],
        'szkoly'            => ['Szkoły i edukacja', ['szkoły', 'szkoła', 'szkół', 'nauczyciel', 'uczni', 'edukac', 'przedszkol']],
        'wspolpraca'        => ['Partnerzy i współpraca', ['współprac', 'wspolprac', 'partner']],
        'krakow'            => ['Kraków', ['krakow', 'kraków', 'mjo']],
    ];

    private const PROJECT_REGEX = '/\b(\d{2}[A-Z]-[A-Z]{2,4}-[A-Z]{2,4})\d*\b/u';

    /**
     * @param array<string, array{string, list<string>}> $rules slug => [nazwa, słowa kluczowe]
     */
    public function __construct(private array $rules = self::DEFAULT_RULES)
    {
    }

    /**
     * Plik JSON: {"slug": {"name": "Nazwa", "keywords": ["słowo", …]}, …}. Dopisuje do domyślnych albo je zastępuje (ten sam slug).
     */
    public static function fromFile(?string $path): self
    {
        $rules = self::DEFAULT_RULES;
        if (null === $path || '' === $path) {
            return new self($rules);
        }
        if (!is_readable($path)) {
            throw new \RuntimeException('Nie mogę odczytać pliku tematów: '.$path);
        }
        $json = json_decode((string) file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
        foreach ((array) $json as $slug => $def) {
            $slug = Slug::make((string) $slug);
            if ('' === $slug || !is_array($def)) {
                continue;
            }
            if (false === ($def['enabled'] ?? true)) {
                unset($rules[$slug]);
                continue;
            }
            $rules[$slug] = [(string) ($def['name'] ?? $slug), array_values(array_map(static fn ($k) => mb_strtolower((string) $k), (array) ($def['keywords'] ?? [])))];
        }

        return new self($rules);
    }

    /**
     * @return array<string, string> tag => nazwa tematu
     */
    public function forGroup(string $group): array
    {
        $out  = [];
        $text = ' '.mb_strtolower($group).' ';
        foreach ($this->rules as $slug => [$name, $keywords]) {
            foreach ($keywords as $kw) {
                if ('' !== $kw && preg_match('/(?<![\p{L}\p{N}])'.preg_quote($kw, '/').'/u', $text)) {
                    $out[self::PREFIX.$slug] = $name;
                    break;
                }
            }
        }
        if (preg_match(self::PROJECT_REGEX, $group, $m)) {
            $code = $m[1];
            $slug = 'projekt-'.Slug::make($code);
            $out[self::PREFIX.$slug] = 'Projekt '.$code;
            if (preg_match('/rezerw/iu', $group)) {
                $out[self::PREFIX.$slug.'-rezerwa'] = 'Projekt '.$code.': lista rezerwowa';
            } else {
                $out[self::PREFIX.$slug.'-uczestnicy'] = 'Projekt '.$code.': uczestnicy i zapisani';
            }
        }

        return $out;
    }

    /**
     * @param list<string> $groups
     *
     * @return array<string, string> tag => nazwa tematu
     */
    public function forGroups(array $groups): array
    {
        $out = [];
        foreach ($groups as $g) {
            $out += $this->forGroup($g);
        }
        ksort($out);

        return $out;
    }
}
