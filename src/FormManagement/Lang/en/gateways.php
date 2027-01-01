<?php

// Words of each gateway form. Same keys in every language.
return [
    'stripe' => [
        'groups' => ['credentials' => 'API credentials', 'settings' => 'Settings'],
        'fields' => [
            'publishable_key' => ['label' => 'Publishable key', 'help_text' => 'Your Stripe publishable key. It is safe for buyers to see it.'],
            'secret_key' => ['label' => 'Secret key', 'help_text' => 'Your Stripe secret key. Never share it.'],
            'webhook_secret' => ['label' => 'Webhook signing secret', 'help_text' => 'In the Stripe Dashboard → Webhooks → your endpoint → Signing secret.'],
            'test_mode' => ['label' => 'Test mode', 'help_text' => 'Turn it on to use the Stripe test keys. Charges will not be real.'],
        ],
    ],
    'paypal' => [
        'groups' => ['credentials' => 'API credentials', 'settings' => 'Settings'],
        'fields' => [
            'client_id' => ['label' => 'Client ID', 'help_text' => 'Client ID of your PayPal app. It is in Developer Dashboard → Apps.'],
            'client_secret' => ['label' => 'Client secret', 'help_text' => 'Client Secret of your PayPal app. Never share it.'],
            'webhook_id' => ['label' => 'Webhook ID', 'help_text' => 'In the PayPal Developer Dashboard → Webhooks → your webhook → ID.'],
            'sandbox' => ['label' => 'Test mode', 'help_text' => 'Turn it on to use the PayPal sandbox.'],
        ],
    ],
    'mock' => [
        'label' => 'Mock gateway (simulation)',
        'groups' => ['settings' => 'Simulation settings'],
        'fields' => [
            'auto_approve' => ['label' => 'Approve payments automatically', 'help_text' => 'In the simulated checkout, go straight to the page of a successful payment.'],
        ],
    ],
    'mercadopago' => [
        'groups' => ['credentials' => 'API credentials', 'settings' => 'Settings'],
        'fields' => [
            'access_token' => ['label' => 'Access Token', 'help_text' => 'Access token of your application. Mercado Pago panel → Your integrations → Production credentials.'],
            'public_key' => ['label' => 'Public Key', 'help_text' => 'Public key. Mercado Pago panel → Your integrations.'],
            'webhook_secret' => ['label' => 'Webhook secret key', 'help_text' => 'It proves that the notices come from Mercado Pago. Panel → Your integrations → Webhooks.'],
            'sandbox' => ['label' => 'Test mode', 'help_text' => 'Turn it on to use Mercado Pago test credentials. Charges will not be real.'],
        ],
    ],
    'alipay' => [
        'groups' => ['credentials' => 'RSA credentials', 'merchant' => 'Merchant details', 'settings' => 'Settings'],
        'fields' => [
            'client_id' => ['label' => 'Client ID', 'help_text' => 'Client ID of your application in the Antom Developer Portal.'],
            'private_key' => ['label' => 'Private key (RSA)', 'help_text' => 'Your RSA private key in PEM format. It signs every request sent to Alipay.'],
            'alipay_public_key' => ['label' => 'Alipay public key (RSA)', 'help_text' => 'Given by the Antom portal. It checks the signature of the webhooks.'],
            'merchant_id' => ['label' => 'Merchant ID', 'help_text' => 'Merchant ID registered in Alipay Global / Antom.'],
            'sandbox' => ['label' => 'Test mode', 'help_text' => 'Turn it on to use the Antom sandbox.'],
        ],
    ],
    'paystack' => [
        'groups' => ['credentials' => 'API credentials'],
        'fields' => [
            'secret_key' => ['label' => 'Secret key', 'help_text' => 'Paystack Dashboard → Settings → API Keys & Webhooks. It also signs the webhooks. Use sk_test_ for tests.'],
            'public_key' => ['label' => 'Public key', 'help_text' => 'Public key of the same account (pk_live_ or pk_test_).'],
        ],
    ],
    'razorpay' => [
        'groups' => ['credentials' => 'API credentials'],
        'fields' => [
            'key_id' => ['label' => 'Key ID', 'help_text' => 'Razorpay Dashboard → Account & Settings → API Keys. Use rzp_test_ for tests.'],
            'key_secret' => ['label' => 'Key Secret', 'help_text' => 'Shown only once, when the key is generated.'],
            'webhook_secret' => [
                'label' => 'Webhook secret',
                'help_text' => 'Dashboard → Webhooks: the secret you set when creating the webhook (events payment_link.paid and refund.processed). It is not the Key Secret.',
            ],
        ],
    ],
    'authorizenet' => [
        'groups' => ['credentials' => 'API credentials', 'account' => 'Account'],
        'fields' => [
            'api_login_id' => ['label' => 'API Login ID', 'help_text' => 'Merchant Interface → Account → Settings → Security Settings → API Credentials & Keys.'],
            'transaction_key' => ['label' => 'Transaction Key', 'help_text' => 'Same screen. When you generate a new one, the previous one stops working.'],
            'signature_key' => ['label' => 'Signature Key', 'help_text' => 'It signs the webhooks (128 characters). When you generate a new one, the previous one stops working.'],
            'sandbox' => ['label' => 'Sandbox (test account)', 'help_text' => 'Turn it on only with credentials of https://sandbox.authorize.net.'],
            'currency' => [
                'label' => 'Account currency',
                'help_text' => 'The credential test fills it in. An Authorize.net account charges in one currency: products in another one do not offer this gateway. No 3-D Secure; chargebacks are handled by your bank or processor.',
            ],
        ],
    ],
    'manual' => [
        'label' => 'Bank transfer (manual confirmation)',
        'groups' => ['settings' => 'Details for the payer'],
        'fields' => [
            'instructions' => [
                'label' => 'Payment instructions',
                'help_text' => 'Shown to whoever chooses to pay by bank transfer. A person confirms each payment.',
                'placeholder' => 'Bank, account holder, account type and number, tax ID…',
            ],
        ],
    ],
];
