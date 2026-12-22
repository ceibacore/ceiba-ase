<?php

declare(strict_types=1);

namespace CeibaAse\Tests\Unit\Shared;

use CeibaAse\Ase;
use CeibaAse\Infrastructure\Payments\GatewayAdapterRegistry;
use CeibaAse\Infrastructure\Payments\MockAdapter;
use CeibaAse\Infrastructure\Persistence\CeibaGatewayRepository;
use CeibaAse\Infrastructure\Security\CredentialEncryptor;
use CeibaAse\Shared\Infrastructure\AseConfig;
use PHPUnit\Framework\TestCase;

/**
 * Security: ASE reads what the host passes to Ase::boot() before the process environment, so a host that caches its
 * configuration (Laravel stops loading .env into getenv) keeps its real environment and encryption key.
 */
final class AseConfigTest extends TestCase
{
    private const KEYS = ['ASE_ENV', 'APP_ENV', 'GATEWAY_ENCRYPTION_KEY', 'ASE_ALLOW_MOCK_GATEWAY'];

    private array $previous = [];

    protected function setUp(): void
    {
        foreach (self::KEYS as $key) {
            $this->previous[$key] = [getenv($key), $_ENV[$key] ?? null];
            putenv($key);
            unset($_ENV[$key]);
        }
        AseConfig::reset();
    }

    protected function tearDown(): void
    {
        AseConfig::reset();
        foreach ($this->previous as $key => [$env, $server]) {
            $env === false ? putenv($key) : putenv("{$key}={$env}");
            if ($server === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $server;
            }
        }
    }

    /** What a cached Laravel config looks like to ASE: nothing in getenv/$_ENV, only what boot() received. */
    private function bootThenForgetEnvironment(array $config): void
    {
        Ase::boot($config);
        foreach (array_keys($config) as $key) {
            putenv($key);
            unset($_ENV[$key]);
        }
    }

    public function testHostValuesWinOverTheEnvironment(): void
    {
        putenv('APP_ENV=production');
        AseConfig::set(['APP_ENV' => 'local']);

        $this->assertSame('local', AseConfig::get('APP_ENV'));
        $this->assertTrue(AseConfig::isLocalEnvironment());
    }

    public function testWithoutAnyValueTheEnvironmentIsProduction(): void
    {
        $this->assertSame('production', AseConfig::environment());
        $this->assertFalse(AseConfig::isLocalEnvironment());
        $this->assertNull(AseConfig::get('APP_ENV'));
        $this->assertSame('x', AseConfig::get('APP_ENV', 'x'));
    }

    public function testAseEnvTakesPrecedenceOverAppEnv(): void
    {
        AseConfig::set(['APP_ENV' => 'local', 'ASE_ENV' => 'production']);
        $this->assertSame('production', AseConfig::environment());
    }

    public function testALocalHostWithACachedConfigDoesNotRequireTheKey(): void
    {
        $this->bootThenForgetEnvironment(['APP_ENV' => 'local']);

        $this->assertInstanceOf(CeibaGatewayRepository::class, new CeibaGatewayRepository());
    }

    public function testProductionStillRequiresTheKey(): void
    {
        $this->bootThenForgetEnvironment(['APP_ENV' => 'production']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('GATEWAY_ENCRYPTION_KEY is required');
        new CeibaGatewayRepository();
    }

    public function testTheKeyPassedAtBootEncryptsWithoutTheEnvironment(): void
    {
        $this->bootThenForgetEnvironment(['APP_ENV' => 'production', 'GATEWAY_ENCRYPTION_KEY' => base64_encode(str_repeat('k', 32))]);

        new CeibaGatewayRepository();
        $encryptor = new CredentialEncryptor();
        $this->assertSame(['api_key' => 'secret'], $encryptor->decrypt($encryptor->encrypt(['api_key' => 'secret'])));
    }

    public function testTheMockGatewayFollowsTheHostEnvironment(): void
    {
        $this->bootThenForgetEnvironment(['APP_ENV' => 'local']);
        $this->assertInstanceOf(MockAdapter::class, GatewayAdapterRegistry::make('mock', []));

        $this->bootThenForgetEnvironment(['APP_ENV' => 'production']);
        $this->expectException(\RuntimeException::class);
        GatewayAdapterRegistry::make('mock', []);
    }
}
