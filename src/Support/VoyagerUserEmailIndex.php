<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * The destination's normalised email addresses, loaded once per import so that
 * collision checks do not scan the users table once per source user.
 */
final class VoyagerUserEmailIndex
{
    /** @var array<string, list<int|string>> */
    private array $owners;

    /** @param array<string, list<int|string>> $owners */
    private function __construct(array $owners)
    {
        $this->owners = $owners;
    }

    /** @param class-string<Model> $userClass */
    public static function load(string $userClass): self
    {
        $owners = [];
        foreach ($userClass::query()->withoutGlobalScopes()->select([(new $userClass)->getKeyName(), 'email'])->cursor() as $user) {
            $email = $user->getAttribute('email');
            $key = $user->getKey();
            if (is_string($email) && (is_int($key) || is_string($key))) {
                $owners[self::normalise($email)][] = $key;
            }
        }

        return new self($owners);
    }

    public function add(string $email, mixed $key): void
    {
        if (is_int($key) || is_string($key)) {
            $this->owners[self::normalise($email)][] = $key;
        }
    }

    /** Whether a user other than $exceptKey already holds the address, ignoring case. */
    public function isTaken(string $email, int|string|null $exceptKey = null): bool
    {
        foreach ($this->owners[self::normalise($email)] ?? [] as $owner) {
            if ($exceptKey === null || (string) $owner !== (string) $exceptKey) {
                return true;
            }
        }

        return false;
    }

    private static function normalise(string $email): string
    {
        return mb_strtolower($email);
    }
}
