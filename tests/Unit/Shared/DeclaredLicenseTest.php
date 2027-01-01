<?php

declare(strict_types=1);

namespace CeibaAse\Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;

/** FEAT-082: one license, the same in every file that declares one. */
final class DeclaredLicenseTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    public function testEveryFileDeclaresTheProprietaryLicense(): void
    {
        $composer = json_decode((string) file_get_contents(self::ROOT . '/composer.json'), true);

        self::assertSame('proprietary', $composer['license']);
        self::assertStringStartsWith('CEIBA PROPRIETARY LICENSE', (string) file_get_contents(self::ROOT . '/LICENSE'));
        self::assertStringContainsString('Proprietary. See [LICENSE](LICENSE).', (string) file_get_contents(self::ROOT . '/README.md'));
        self::assertDoesNotMatchRegularExpression('/\bMIT\b/', (string) file_get_contents(self::ROOT . '/README.md'));
    }
}
