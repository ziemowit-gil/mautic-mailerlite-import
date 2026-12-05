<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMailerLiteImportBundle\Import;

/**
 * Typ adresu po domenie e-maila: prywatny, urząd, edukacja, organizacja albo firma.
 */
final class DomainType
{
    public const PREFIX = 'ml-typ-';

    public const NAMES = [
        'prywatny'    => 'adres prywatny',
        'urzad'       => 'urząd i instytucja publiczna',
        'edukacja'    => 'szkoła i uczelnia',
        'organizacja' => 'organizacja pozarządowa',
        'firma'       => 'firma i inne',
    ];

    private const PRIVATE = [
        'gmail.com', 'googlemail.com', 'wp.pl', 'wp.eu', 'o2.pl', 'onet.pl', 'onet.eu', 'op.pl', 'poczta.onet.pl', 'poczta.onet.eu',
        'vp.pl', 'interia.pl', 'interia.eu', 'interia.com', 'poczta.fm', 'int.pl', 'tlen.pl', 'gazeta.pl', 'go2.pl', 'spoko.pl',
        'buziaczek.pl', 'autograf.pl', 'outlook.com', 'outlook.pl', 'hotmail.com', 'hotmail.pl', 'live.com', 'msn.com',
        'yahoo.com', 'yahoo.pl', 'icloud.com', 'me.com', 'mac.com', 'proton.me', 'protonmail.com', 'aol.com', 'gmx.com',
        'gmx.de', 'gmx.net', 'web.de', 'yandex.com', 'mail.com', 'zoho.com', 'pm.me', 'tutanota.com',
    ];

    public static function classify(string $email): ?string
    {
        $at = strrpos($email, '@');
        if (false === $at) {
            return null;
        }
        $d = strtolower(trim(substr($email, $at + 1)));
        if ('' === $d) {
            return null;
        }
        if (in_array($d, self::PRIVATE, true)) {
            return 'prywatny';
        }
        if (preg_match('/(^|\.)gov(\.pl)?$/', $d)) {
            return 'urzad';
        }
        if (preg_match('/(^|\.)edu(\.pl)?$|szkol|liceum|przedszkol|technikum|uczelni|uniwersytet|akademia|politechnika|(^|[.-])(zs|zsp|zso|sp|lo|zsz|ckziu|pwsz|agh|uek|uj|up|pk|ur|awf|asp)\d*[.-]/', $d)) {
            return 'edukacja';
        }
        if (preg_match('/(^|\.)gov(\.pl)?$|(^|[.-])(um|ug|umig|uw|mops|gops|mgops|pcpr|powiat|starostwo|urzad|mjo|zus|krus|nfz|pfron|sad|policja|straz)[.-]|\.krakow\.pl$|^krakow\.pl$|\.(mazowsze|malopolska|slaskie|pomorskie|lodzkie)\.pl$/', $d)) {
            return 'urzad';
        }
        if (preg_match('/(^|\.)org(\.pl)?$|\.ngo$|fundacj|stowarzysz|caritas|towarzystwo|zwiazek/', $d)) {
            return 'organizacja';
        }

        return 'firma';
    }

    public static function tag(string $type): string
    {
        return self::PREFIX.$type;
    }
}
