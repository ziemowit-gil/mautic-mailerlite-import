<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMailerLiteImportBundle\Import;

final class Plan
{
    public bool $create = false;
    public ?int $contactId = null;
    /** @var array<string, string> alias => nowa wartość */
    public array $fields = [];
    /** @var list<string> pola z inną wartością w Mauticu, zostawione (bez --overwrite) */
    public array $keptFields = [];
    /** @var list<string> klucze MailerLite bez pola w Mauticu */
    public array $unmappedFields = [];
    /** @var list<string> */
    public array $addTags = [];
    /** @var list<string> */
    public array $removeTags = [];
    public bool $addToSegment = false;
    public ?int $dncReason = null;
    public string $dncComment = '';
    /** aktywny w MailerLite, ale zablokowany (DNC) w Mauticu — zostaje zablokowany */
    public bool $blockedInMautic = false;
    public ?\DateTimeImmutable $dateAdded = null;

    public function __construct(public readonly string $email, public readonly string $status)
    {
    }

    public function hasChanges(): bool
    {
        return $this->create || [] !== $this->fields || [] !== $this->addTags || [] !== $this->removeTags
            || $this->addToSegment || null !== $this->dncReason || null !== $this->dateAdded;
    }

    public function action(): string
    {
        return $this->create ? 'nowy' : ($this->hasChanges() ? 'zmiana' : 'bez zmian');
    }
}
