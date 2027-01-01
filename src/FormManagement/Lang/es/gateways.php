<?php

// Words of each gateway form. Same keys in every language.
return [
    'stripe' => [
        'groups' => ['credentials' => 'Credenciales de la API', 'settings' => 'Configuración'],
        'fields' => [
            'publishable_key' => ['label' => 'Clave publicable', 'help_text' => 'Clave publicable de Stripe (Publishable key). Es segura a la vista de los compradores.'],
            'secret_key' => ['label' => 'Clave secreta', 'help_text' => 'Clave secreta de Stripe (Secret key). No la compartas nunca.'],
            'webhook_secret' => ['label' => 'Secreto de firma del webhook', 'help_text' => 'En el panel de Stripe → Webhooks → tu endpoint → Signing secret.'],
            'test_mode' => ['label' => 'Modo de prueba', 'help_text' => 'Márcalo para usar las claves de prueba de Stripe. Los cobros no serán reales.'],
        ],
    ],
    'paypal' => [
        'groups' => ['credentials' => 'Credenciales de la API', 'settings' => 'Configuración'],
        'fields' => [
            'client_id' => ['label' => 'ID de cliente', 'help_text' => 'Client ID de tu aplicación de PayPal. Está en Developer Dashboard → Apps.'],
            'client_secret' => ['label' => 'Secreto de cliente', 'help_text' => 'Client Secret de tu aplicación de PayPal. No lo compartas nunca.'],
            'webhook_id' => ['label' => 'ID del webhook', 'help_text' => 'En PayPal Developer Dashboard → Webhooks → tu webhook → ID.'],
            'sandbox' => ['label' => 'Modo de prueba', 'help_text' => 'Márcalo para usar el entorno de pruebas (sandbox) de PayPal.'],
        ],
    ],
    'mock' => [
        'label' => 'Pasarela de prueba (simulación)',
        'groups' => ['settings' => 'Ajustes de la simulación'],
        'fields' => [
            'auto_approve' => ['label' => 'Aprobar los pagos sin preguntar', 'help_text' => 'En la compra simulada, pasa directamente a la página de pago correcto.'],
        ],
    ],
    'mercadopago' => [
        'groups' => ['credentials' => 'Credenciales de la API', 'settings' => 'Configuración'],
        'fields' => [
            'access_token' => ['label' => 'Access Token', 'help_text' => 'Token de acceso de tu aplicación. Panel de Mercado Pago → Tus integraciones → Credenciales de producción.'],
            'public_key' => ['label' => 'Public Key', 'help_text' => 'Clave pública. Panel de Mercado Pago → Tus integraciones.'],
            'webhook_secret' => ['label' => 'Clave secreta del webhook', 'help_text' => 'Comprueba que los avisos son de Mercado Pago. Panel → Tus integraciones → Webhooks.'],
            'sandbox' => ['label' => 'Modo de prueba', 'help_text' => 'Márcalo para usar credenciales de prueba de Mercado Pago. Los cobros no serán reales.'],
        ],
    ],
    'alipay' => [
        'groups' => ['credentials' => 'Credenciales RSA', 'merchant' => 'Datos del comercio', 'settings' => 'Configuración'],
        'fields' => [
            'client_id' => ['label' => 'ID de cliente', 'help_text' => 'Client ID de tu aplicación en Antom Developer Portal.'],
            'private_key' => ['label' => 'Clave privada (RSA)', 'help_text' => 'Tu clave privada RSA en formato PEM. Firma cada solicitud enviada a Alipay.'],
            'alipay_public_key' => ['label' => 'Clave pública de Alipay (RSA)', 'help_text' => 'La da el portal de Antom. Comprueba la firma de los webhooks.'],
            'merchant_id' => ['label' => 'ID del comercio', 'help_text' => 'Merchant ID registrado en Alipay Global / Antom.'],
            'sandbox' => ['label' => 'Modo de prueba', 'help_text' => 'Márcalo para usar el entorno de pruebas (sandbox) de Antom.'],
        ],
    ],
    'paystack' => [
        'groups' => ['credentials' => 'Credenciales de la API'],
        'fields' => [
            'secret_key' => [
                'label' => 'Clave secreta',
                'help_text' => 'Paystack Dashboard → Settings → API Keys & Webhooks. También firma los webhooks. Usa sk_test_ para pruebas.',
            ],
            'public_key' => ['label' => 'Clave pública', 'help_text' => 'Clave pública de la misma cuenta (pk_live_ o pk_test_).'],
        ],
    ],
    'razorpay' => [
        'groups' => ['credentials' => 'Credenciales de la API'],
        'fields' => [
            'key_id' => ['label' => 'Key ID', 'help_text' => 'Razorpay Dashboard → Account & Settings → API Keys. Usa rzp_test_ para pruebas.'],
            'key_secret' => ['label' => 'Key Secret', 'help_text' => 'Se muestra una sola vez al generar la clave.'],
            'webhook_secret' => [
                'label' => 'Secreto del webhook',
                'help_text' => 'Dashboard → Webhooks: el secreto que definiste al crear el webhook (eventos payment_link.paid y refund.processed). No es el Key Secret.',
            ],
        ],
    ],
    'authorizenet' => [
        'groups' => ['credentials' => 'Credenciales de la API', 'account' => 'Cuenta'],
        'fields' => [
            'api_login_id' => ['label' => 'API Login ID', 'help_text' => 'Merchant Interface → Account → Settings → Security Settings → API Credentials & Keys.'],
            'transaction_key' => ['label' => 'Transaction Key', 'help_text' => 'Misma pantalla. Al generar una nueva, la anterior deja de funcionar.'],
            'signature_key' => ['label' => 'Signature Key', 'help_text' => 'Firma los webhooks (128 caracteres). Al generar una nueva, la anterior deja de funcionar.'],
            'sandbox' => ['label' => 'Sandbox (cuenta de pruebas)', 'help_text' => 'Márcalo solo con credenciales de https://sandbox.authorize.net.'],
            'currency' => [
                'label' => 'Moneda de la cuenta',
                'help_text' => 'La rellena la prueba de credenciales. Una cuenta de Authorize.net cobra en una sola moneda: los productos en otra moneda no ofrecen esta pasarela. Sin 3-D Secure; los contracargos se revisan en tu banco o procesador.',
            ],
        ],
    ],
    'manual' => [
        'label' => 'Transferencia bancaria (confirmación manual)',
        'groups' => ['settings' => 'Datos para el pagador'],
        'fields' => [
            'instructions' => [
                'label' => 'Instrucciones de pago',
                'help_text' => 'Se muestran a quien elige pagar por transferencia. Cada pago lo confirma una persona.',
                'placeholder' => 'Banco, titular, tipo y número de cuenta, NIT…',
            ],
        ],
    ],
];
