<?php

declare(strict_types=1);

namespace CeibaAse\Shared\Infrastructure;

/**
 * Name of the application that sells (ASE_APP: "core", "campus"...), written on each Stripe sale. Applications that share
 * a Stripe account receive each other's notices and tell them apart by it. It authenticates nothing: read it only from a
 * notice whose signature was verified.
 */
final class AppTag
{
    public const KEY = 'ase_app';

    /** Name of this application, or null when the host gives none: nothing is tagged or dropped then. */
    public static function current(): ?string
    {
        return self::normalize(AseConfig::get('ASE_APP'));
    }

    /** @return array<string, string> what to add to the metadata of a sale */
    public static function metadata(): array
    {
        $app = self::current();

        return $app === null ? [] : [self::KEY => $app];
    }

    public static function normalize(mixed $app): ?string
    {
        $app = is_string($app) ? strtolower(trim($app)) : '';

        return $app === '' ? null : $app;
    }
}
