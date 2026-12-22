<?php

namespace CeibaAse\Shared\Infrastructure;

/**
 * Configuration ASE reads: values the host passes to Ase::boot() first, then the process environment.
 *
 * Framework-agnostic on purpose. A host such as Laravel must pass its configuration explicitly (APP_ENV,
 * GATEWAY_ENCRYPTION_KEY, secrets): with a cached configuration Laravel no longer loads .env into the
 * environment, so getenv() alone sees nothing and ASE would assume production.
 */
final class AseConfig
{
    /** @var array<string, string> */
    private static array $values = [];

    /** @param array<string, scalar|null> $values */
    public static function set(array $values): void
    {
        foreach ($values as $key => $value) {
            if ($value === null) {
                unset(self::$values[$key]);
                continue;
            }
            self::$values[(string) $key] = (string) $value;
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        if (array_key_exists($key, self::$values)) {
            return self::$values[$key];
        }
        if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
            return (string) $_ENV[$key];
        }
        $value = getenv($key);

        return $value === false || $value === '' ? $default : $value;
    }

    public static function has(string $key): bool
    {
        return self::get($key) !== null;
    }

    /** Environment name: ASE_ENV, else APP_ENV, else production (the strict default). */
    public static function environment(): string
    {
        return strtolower((string) (self::get('ASE_ENV') ?? self::get('APP_ENV') ?? 'production'));
    }

    public static function isLocalEnvironment(): bool
    {
        return in_array(self::environment(), ['local', 'testing', 'dev', 'development'], true);
    }

    /** For tests and long-running workers that boot ASE again. */
    public static function reset(): void
    {
        self::$values = [];
    }
}
