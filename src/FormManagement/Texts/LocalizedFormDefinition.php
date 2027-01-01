<?php

declare(strict_types=1);

namespace CeibaAse\FormManagement\Texts;

use CeibaAse\FormManagement\Domain\FieldDefinition;
use CeibaAse\FormManagement\Domain\GatewayFormDefinitionInterface;

/** A gateway form with its words replaced. Names, types and rules are those of the original. */
final class LocalizedFormDefinition implements GatewayFormDefinitionInterface
{
    /** @param array{label?: string, groups?: array<string, string>, fields?: array<string, array<string, string>>} $texts */
    public function __construct(private readonly GatewayFormDefinitionInterface $original, private readonly array $texts)
    {
    }

    public function provider(): string
    {
        return $this->original->provider();
    }

    public function label(): string
    {
        return $this->texts['label'] ?? $this->original->label();
    }

    public function version(): string
    {
        return $this->original->version();
    }

    public function groups(): array
    {
        return array_map(fn (array $group) => ['title' => $this->texts['groups'][$group['id']] ?? $group['title']] + $group, $this->original->groups());
    }

    public function fields(): array
    {
        return array_map(fn (FieldDefinition $field) => FieldDefinition::fromArray(($this->texts['fields'][$field->name()] ?? []) + $field->toArray()), $this->original->fields());
    }
}
