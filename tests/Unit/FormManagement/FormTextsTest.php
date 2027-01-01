<?php

declare(strict_types=1);

namespace CeibaAse\Tests\Unit\FormManagement;

use CeibaAse\FormManagement\Infrastructure\GatewayFormRegistry;
use CeibaAse\FormManagement\Texts\FormTexts;
use CeibaAse\FormManagement\UI\GatewayFormException;
use CeibaAse\FormManagement\UI\GatewayFormManager;
use PHPUnit\Framework\TestCase;

/** FEAT-080: the gateway forms speak one language, the one of the person. */
final class FormTextsTest extends TestCase
{
    protected function setUp(): void
    {
        putenv('GATEWAY_CSRF_SECRET=form-texts');
        $_ENV['GATEWAY_CSRF_SECRET'] = 'form-texts';
    }

    protected function tearDown(): void
    {
        putenv('GATEWAY_CSRF_SECRET');
        unset($_ENV['GATEWAY_CSRF_SECRET']);
    }

    public function test_both_languages_have_the_same_texts_for_every_field_of_every_gateway(): void
    {
        $shape = function (array $texts) use (&$shape): array {
            ksort($texts);

            return array_map(fn ($text) => is_array($text) ? $shape($text) : ($text === '' ? 'empty' : 'text'), $texts);
        };
        $load = fn (string $locale, string $file) => require dirname(__DIR__, 3) . "/src/FormManagement/Lang/{$locale}/{$file}.php";
        $this->assertSame($shape($load('es', 'form')), $shape($load('en', 'form')));
        $this->assertSame($shape($load('es', 'gateways')), $shape($load('en', 'gateways')));

        foreach (GatewayFormRegistry::all() as $provider => $definition) {
            $texts = $load('es', 'gateways')[$provider];
            $this->assertSame(array_column($definition->groups(), 'id'), array_keys($texts['groups']), $provider);
            foreach ($definition->fields() as $field) {
                $this->assertArrayHasKey('label', $texts['fields'][$field->name()], "{$provider}.{$field->name()}");
                $this->assertSame($field->helpText() !== null, isset($texts['fields'][$field->name()]['help_text']), "{$provider}.{$field->name()}");
            }
        }
    }

    public function test_only_the_words_change_with_the_language(): void
    {
        $words = array_flip(['label', 'help_text', 'placeholder']);
        foreach (GatewayFormRegistry::all() as $definition) {
            $translated = (new FormTexts('es'))->localize($definition);
            foreach ($definition->fields() as $i => $field) {
                $this->assertSame(array_diff_key($field->toArray(), $words), array_diff_key($translated->fields()[$i]->toArray(), $words));
            }
            $this->assertSame([$definition->provider(), $definition->version()], [$translated->provider(), $translated->version()]);
        }
    }

    public function test_the_form_is_drawn_in_the_language_asked_for(): void
    {
        $es = GatewayFormManager::renderForm('stripe', ['secret_key' => 'sk_test_1234567890'], isEdit: true, locale: 'es');
        $en = GatewayFormManager::renderForm('alipay', locale: 'en_US');

        foreach (['Clave secreta', 'Credenciales de la API', 'Activar esta pasarela', 'Actualizar pasarela', 'Mostrar y editar'] as $text) {
            $this->assertStringContainsString($text, $es);
        }
        foreach (['Enable this gateway', 'Update Gateway', 'Your Stripe'] as $text) {
            $this->assertStringNotContainsString($text, $es);
        }
        $this->assertStringContainsString('RSA credentials', $en);
        $this->assertDoesNotMatchRegularExpression('/Credenciales|Configuraci|Clave|Habilitar/', $en);
    }

    public function test_without_a_language_the_definitions_keep_their_words_and_another_language_falls_back_to_english(): void
    {
        $this->assertStringContainsString('Credenciales RSA', GatewayFormManager::renderForm('alipay'));
        $this->assertStringContainsString('RSA credentials', GatewayFormManager::renderForm('alipay', locale: 'pt'));
    }

    public function test_the_errors_are_in_the_same_language_and_what_is_written_stays_escaped(): void
    {
        $errors = [];
        foreach (['es', 'en'] as $locale) {
            try {
                GatewayFormManager::processSubmission('stripe', ['publishable_key' => 'nope', '_token' => '1'],
                    GatewayFormManager::generateCsrfToken('7', 'gateway:stripe'), '7', [], $locale);
                $this->fail('The form should not be valid');
            } catch (GatewayFormException $e) {
                $errors[$locale] = $e->getErrors();
            }
        }
        $this->assertSame('El campo «Clave publicable» no tiene el formato correcto.', $errors['es']['publishable_key']);
        $this->assertSame('Secret key is required.', $errors['en']['secret_key']);

        $html = GatewayFormManager::renderForm('stripe', ['publishable_key' => '"><script>x</script>'], ['secret_key' => '<b>bad</b>'], locale: 'es');
        $this->assertStringNotContainsString('<script>x', $html);
        $this->assertStringNotContainsString('<b>bad', $html);
    }
}
