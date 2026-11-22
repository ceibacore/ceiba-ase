<?php

declare(strict_types=1);

namespace CeibaAse\FormManagement\Infrastructure\Definitions;

use CeibaAse\FormManagement\Domain\FieldDefinition;
use CeibaAse\FormManagement\Domain\FieldType;
use CeibaAse\FormManagement\Domain\GatewayFormDefinitionInterface;

/** Bank transfer: no credentials, only what the payer needs to know to pay. */
final class ManualFormDefinition implements GatewayFormDefinitionInterface
{
    public function provider(): string { return 'manual'; }
    public function label(): string    { return 'Transferencia bancaria (confirmación manual)'; }
    public function version(): string  { return '1.0.0'; }

    public function groups(): array
    {
        return [
            ['id' => 'settings', 'title' => 'Datos para el pagador', 'order' => 0],
        ];
    }

    public function fields(): array
    {
        return [
            new FieldDefinition(
                name:        'instructions',
                type:        FieldType::TEXTAREA,
                label:       'Instrucciones de pago',
                sensitive:   false,
                required:    true,
                placeholder: "Banco, titular, tipo y número de cuenta, NIT…",
                helpText:    'Se muestran a quien elige pagar por transferencia. Cada pago lo confirma una persona.',
                validation:  ['max' => 2000],
                group:       'settings',
            ),
        ];
    }
}
