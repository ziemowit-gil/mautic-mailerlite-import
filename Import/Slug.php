<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMailerLiteImportBundle\Import;

final class Slug
{
    private const MAP = [
        'ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z',
        'Ą' => 'a', 'Ć' => 'c', 'Ę' => 'e', 'Ł' => 'l', 'Ń' => 'n', 'Ó' => 'o', 'Ś' => 's', 'Ź' => 'z', 'Ż' => 'z',
        'ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'á' => 'a', 'í' => 'i', 'ú' => 'u',
    ];

    public static function make(string $text, string $sep = '-'): string
    {
        $text = mb_strtolower(strtr($text, self::MAP));
        $text = (string) preg_replace('/[^a-z0-9]+/', $sep, $text);

        return trim($text, $sep);
    }
}
