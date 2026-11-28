<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMailerLiteImportBundle\Import;

/**
 * Stan istniejącego kontaktu w Mauticu potrzebny do zaplanowania zmian.
 */
final class ContactSnapshot
{
    /**
     * @param array<string, mixed> $fields alias => wartość
     * @param list<string>         $tags
     */
    public function __construct(
        public readonly int $id,
        public readonly array $fields,
        public readonly array $tags,
        public readonly int $dncReason,
        public readonly bool $inSegment,
        public readonly ?\DateTimeImmutable $dateAdded,
    ) {
    }
}
