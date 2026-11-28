<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMailerLiteImportBundle\Import;

/**
 * Subskrybent MailerLite po normalizacji (z API albo z pliku eksportu).
 */
final class Subscriber
{
    public const STATUSES = ['active', 'unsubscribed', 'unconfirmed', 'bounced', 'junk'];

    /**
     * @param array<string, string>  $fields   wartości pól MailerLite (klucz pola => wartość), łącznie z pseudo-polami _id, _source…
     * @param list<string>|null      $groups   nazwy grup; null = źródło nie podaje grup (nie ruszamy tagów grup)
     * @param list<string>|null      $segments nazwy segmentów MailerLite; null = nieznane
     */
    public function __construct(
        public readonly string $email,
        public readonly string $status,
        public readonly array $fields = [],
        public readonly ?array $groups = null,
        public readonly ?array $segments = null,
        public readonly ?\DateTimeImmutable $subscribedAt = null,
        public readonly ?\DateTimeImmutable $unsubscribedAt = null,
        public readonly ?int $sent = null,
        public readonly ?int $opens = null,
        public readonly ?int $clicks = null,
    ) {
    }

    public function withSegments(array $segments): self
    {
        $fields = $this->fields;
        if ([] !== $segments) {
            $fields['_segments'] = implode(', ', $segments);
        } else {
            unset($fields['_segments']);
        }

        return new self(
            $this->email, $this->status, $fields, $this->groups, array_values($segments),
            $this->subscribedAt, $this->unsubscribedAt, $this->sent, $this->opens, $this->clicks,
        );
    }

    public static function normalizeEmail(string $email): ?string
    {
        $email = mb_strtolower(trim($email));

        return false !== filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    public static function parseDate(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || '' === trim($value)) {
            return null;
        }
        try {
            return new \DateTimeImmutable(trim($value), new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }
}
