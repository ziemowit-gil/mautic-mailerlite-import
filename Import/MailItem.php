<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMailerLiteImportBundle\Import;

/**
 * Mail z MailerLite (kampania albo krok automatyzacji) do zapisania jako mail Mautica.
 */
final class MailItem
{
    /**
     * @param list<string> $groupIds   grupy MailerLite, do których poszedł mail (kampania) albo które uruchamiają automatyzację
     * @param list<string> $segmentIds segmenty MailerLite, do których poszedł mail
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $mlId,
        public readonly string $name,
        public readonly string $subject,
        public readonly string $fromEmail,
        public readonly string $fromName,
        public readonly string $previewUrl,
        public readonly string $plainText,
        public readonly ?\DateTimeImmutable $sentAt,
        public readonly array $groupIds,
        public readonly array $segmentIds,
        public readonly string $description,
    ) {
    }

    public function mauticName(): string
    {
        $name = 'campaign' === $this->kind
            ? 'MailerLite: '.$this->name.(null !== $this->sentAt ? ' ('.$this->sentAt->format('Y-m-d').')' : '')
            : 'MailerLite automatyzacja: '.$this->name;

        return mb_substr($name, 0, 190);
    }

    public function fallbackHtml(): string
    {
        $body = nl2br(htmlspecialchars($this->plainText, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return '<!DOCTYPE html><html lang="pl"><head><meta charset="utf-8"><title>'.htmlspecialchars($this->subject, ENT_QUOTES, 'UTF-8').'</title></head><body><div style="max-width:600px;margin:0 auto;font-family:Arial,sans-serif;line-height:1.5">'.$body.'</div></body></html>';
    }
}
