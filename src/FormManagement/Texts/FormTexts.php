<?php

declare(strict_types=1);

namespace CeibaAse\FormManagement\Texts;

use CeibaAse\FormManagement\Domain\GatewayFormDefinitionInterface;

/**
 * The words of the gateway forms in the language of the person (src/FormManagement/Lang/<locale>).
 *
 * Without a locale the definitions keep their own words and the rest of the form is in English. A gateway that an application
 * registers by itself has no texts here: it also keeps its own.
 */
final class FormTexts
{
    public const LOCALES = ['es', 'en'];

    private readonly ?string $locale;

    /** @var array<string, string> */
    private readonly array $form;

    public function __construct(?string $locale = null)
    {
        $language = strtolower(substr((string) $locale, 0, 2));
        $this->locale = $locale === null ? null : (in_array($language, self::LOCALES, true) ? $language : 'en');
        $this->form = self::load($this->locale ?? 'en', 'form');
    }

    /** @param array<string, int|string> $values */
    public function form(string $key, array $values = []): string
    {
        $pairs = [];
        foreach ($values as $name => $value) {
            $pairs[":{$name}"] = (string) $value;
        }

        return strtr($this->form[$key], $pairs);
    }

    public function localize(GatewayFormDefinitionInterface $definition): GatewayFormDefinitionInterface
    {
        $texts = $this->locale === null ? null : (self::load($this->locale, 'gateways')[$definition->provider()] ?? null);

        return $texts === null ? $definition : new LocalizedFormDefinition($definition, $texts);
    }

    /** @return array<string, mixed> */
    private static function load(string $locale, string $file): array
    {
        return require dirname(__DIR__) . "/Lang/{$locale}/{$file}.php";
    }
}
