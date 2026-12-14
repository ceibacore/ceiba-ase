<?php

declare(strict_types=1);

namespace CeibaAse\FormManagement\Infrastructure\Definitions;

use CeibaAse\FormManagement\Domain\FieldDefinition;
use CeibaAse\FormManagement\Domain\FieldType;
use CeibaAse\FormManagement\Domain\GatewayFormDefinitionInterface;

final class AuthorizeNetFormDefinition implements GatewayFormDefinitionInterface
{
    private const WHERE = 'Merchant Interface → Account → Settings → Security Settings → API Credentials & Keys.';

    public function provider(): string { return 'authorizenet'; }
    public function label(): string    { return 'Authorize.net'; }
    public function version(): string  { return '1.0.0'; }

    public function groups(): array
    {
        return [
            ['id' => 'credentials', 'title' => 'Credenciales API', 'order' => 0],
            ['id' => 'account', 'title' => 'Cuenta', 'order' => 1],
        ];
    }

    public function fields(): array
    {
        return [
            new FieldDefinition(name: 'api_login_id', type: FieldType::TEXT, label: 'API Login ID', sensitive: false,
                required: true, helpText: self::WHERE, validation: ['maxLength' => 20], group: 'credentials'),
            new FieldDefinition(name: 'transaction_key', type: FieldType::PASSWORD, label: 'Transaction Key', sensitive: true,
                required: true, helpText: 'Misma pantalla. Al generar una nueva, la anterior deja de funcionar.',
                validation: ['maxLength' => 16, 'minLength' => 16], group: 'credentials'),
            new FieldDefinition(name: 'signature_key', type: FieldType::PASSWORD, label: 'Signature Key', sensitive: true,
                required: true, helpText: 'Firma los webhooks (128 caracteres). Al generar una nueva, la anterior deja de funcionar.',
                validation: ['maxLength' => 128, 'minLength' => 128], group: 'credentials'),
            new FieldDefinition(name: 'sandbox', type: FieldType::CHECKBOX, label: 'Sandbox (cuenta de pruebas)', sensitive: false,
                required: false, helpText: 'Márcalo solo con credenciales de https://sandbox.authorize.net.', group: 'account'),
            new FieldDefinition(name: 'currency', type: FieldType::TEXT, label: 'Moneda de la cuenta', sensitive: false,
                required: false, helpText: 'La rellena la prueba de credenciales. Una cuenta de Authorize.net cobra en una sola moneda: '
                    . 'los productos en otra moneda no ofrecen esta pasarela. Sin 3-D Secure; los contracargos se revisan en tu banco o procesador.',
                validation: ['maxLength' => 3], group: 'account'),
        ];
    }
}
