<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Data;

use Capell\MigrationAssistant\Exceptions\ImportRefusedException;

final readonly class VoyagerTranslationGroup
{
    /** The translated Voyager fields that have a place in Capell. */
    public const array COLUMNS = ['title', 'body', 'slug'];

    public function __construct(
        public string $table,
        public string $foreignKey,
        public string $locale,
        public ?string $title = null,
        public ?string $body = null,
        public bool $hasTitle = false,
        public bool $hasBody = false,
        public ?string $sourceId = null,
        public ?string $slug = null,
        public bool $hasSlug = false,
    ) {}

    public function add(string $column, string $value): self
    {
        if (($column === 'title' && $this->hasTitle) || ($column === 'body' && $this->hasBody) || ($column === 'slug' && $this->hasSlug) || ! in_array($column, self::COLUMNS, true)) {
            throw new ImportRefusedException('A Voyager translation contains an unsupported or duplicate field.');
        }
        if ($column === 'slug' && preg_match('~\A[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*\z~D', $value) !== 1) {
            throw new ImportRefusedException('A Voyager translation has an invalid slug.');
        }

        return new self(
            $this->table,
            $this->foreignKey,
            $this->locale,
            $column === 'title' ? $value : $this->title,
            $column === 'body' ? $value : $this->body,
            $this->hasTitle || $column === 'title',
            $this->hasBody || $column === 'body',
            $this->sourceId,
            $column === 'slug' ? $value : $this->slug,
            $this->hasSlug || $column === 'slug',
        );
    }

    public function count(): int
    {
        return (int) $this->hasTitle + (int) $this->hasBody + (int) $this->hasSlug;
    }
}
