<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Data;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/** Data only: extensions cannot supply a write callback. References are resolved by the built-in writer. */
final readonly class VoyagerPlannedRecord
{
    private const array PROTECTED_FIELDS = ['id', '_lft', '_rgt', 'created_at', 'updated_at', 'deleted_by', 'password', 'remember_token'];

    /**
     * @param  int|string|list<int|string>  $sourceId
     * @param  class-string<Model>  $targetClass
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>|null  $adoptBefore
     * @param  array<string, array{entity: string, key: int|string|list<int|string>, scope: string, class: class-string<Model>}>  $references
     */
    public function __construct(public string $entity, public int|string|array $sourceId, public string $targetClass, public array $attributes, public ?int $siteId = null, public array $references = [], public bool $pivot = false, public ?string $mediaPath = null, public int|string|null $existingId = null, public ?array $adoptBefore = null)
    {
        if ($entity === '' || ! is_subclass_of($targetClass, Model::class) || array_intersect(self::PROTECTED_FIELDS, array_keys($attributes)) !== []) {
            throw new InvalidArgumentException('A declarative import record has invalid or protected fields.');
        }

        self::literal($attributes);
        self::literal($adoptBefore);
        self::identity($sourceId);
        foreach ($references as $field => $reference) {
            if (is_string($field) && in_array(explode('.', $field, 2)[0], self::PROTECTED_FIELDS, true)) {
                throw new InvalidArgumentException('A declarative import reference targets a protected field.');
            }

            if (array_key_exists($field, $attributes) || ! is_string($field) || ! isset($reference['entity'], $reference['key'], $reference['scope'], $reference['class'])) {
                throw new InvalidArgumentException('A declarative import reference is ambiguous.');
            }

            self::identity($reference['key']);
        }
    }

    /** @param int|string|list<int|string> $identity */
    public static function identity(int|string|array $identity): string
    {
        if (is_array($identity)) {
            if ($identity === [] || ! array_is_list($identity)) {
                throw new InvalidArgumentException('A composite source identity must be a non-empty list.');
            }

            foreach ($identity as $part) {
                if ((! is_int($part) && ! is_string($part)) || $part === '') {
                    throw new InvalidArgumentException('A composite source identity requires scalar parts.');
                }
            }

            return json_encode($identity, JSON_THROW_ON_ERROR);
        }

        if ($identity === '') {
            throw new InvalidArgumentException('A source identity cannot be empty.');
        }

        return (string) $identity;
    }

    private static function literal(mixed $value): void
    {
        if (is_array($value)) {
            foreach ($value as $child) {
                self::literal($child);
            }
        } elseif ($value !== null && ! is_scalar($value)) {
            throw new InvalidArgumentException('Declarative import values must be literal data, never callbacks or objects.');
        }
    }
}
