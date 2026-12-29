<?php

declare(strict_types=1);

namespace CeibaAse\Infrastructure\Payments\Stripe;

use CeibaAse\Domain\Entities\Order;
use CeibaAse\Infrastructure\Payments\StripeAdapter;
use CeibaAse\Shared\Infrastructure\AppTag;

/** Stripe Checkout sessions. Each sale carries the tag of the application that made it (AppTag). */
final class StripeCheckout
{
    public function __construct(private readonly string $secretKey) {}

    /**
     * Create a Stripe checkout session.
     *
     * Uses the Stripe secret key injected via constructor. If the plan has trial days
     * configured, pass trial_period_days to Stripe API. Stripe will automatically set
     * subscription.trial_end timestamp on the webhook event.
     *
     * @param Order $order The order to create checkout for
     * @return array ['checkout_url' => string, 'external_id' => string]
     */
    public function plan(Order $order, string $successUrl, string $cancelUrl): array
    {
        \Stripe\Stripe::setApiKey($this->secretKey);

        $stripeCustomerId = self::customerId($order->externalClientId());

        // Determine mode and recurring options from PlanPrice
        $productName = 'Subscription';
        $mode = 'payment';
        $trialDays = 0;
        $priceData = [
            'currency' => strtolower($order->amount()->currency()->toString()),
            'product_data' => [
                'name' => $productName,
            ],
            'unit_amount' => \CeibaAse\Domain\ValueObjects\MinorUnits::toMinor($order->amount()->amount(), $order->amount()->currency()->toString()),
        ];

        try {
            $planPriceRepo = new \CeibaAse\Infrastructure\Persistence\CeibaPlanPriceRepository();
            $planRepo      = new \CeibaAse\Infrastructure\Persistence\CeibaPlanRepository();
            $planPrice     = $planPriceRepo->findById($order->planPriceId());
            if ($planPrice) {
                $plan = $planRepo->findById($planPrice->planId());
                if ($plan) {
                    $productName = $plan->name();
                    $priceData['product_data']['name'] = $productName;
                }
                if ($planPrice->type() === 'recurring') {
                    $mode = 'subscription';
                    $trialDays = $planPrice->trialDays();
                    $priceData['recurring'] = [
                        'interval'       => $planPrice->interval() ?? 'month',
                        'interval_count' => $planPrice->intervalCount() ?? 1,
                    ];
                }
            }
        } catch (\Throwable $e) {
            error_log("StripeAdapter: Plan price resolution fallback: " . $e->getMessage());
        }

        $sessionParams = [
            'payment_method_types' => ['card'],
            'line_items' => [[
                'price_data' => $priceData,
                'quantity' => 1,
            ]],
            'mode' => $mode,
            'client_reference_id' => $order->externalClientId(),
            'metadata' => ['order_id' => $order->id()->uuid()] + AppTag::metadata(),
            'success_url' => self::withSessionId($successUrl),
            'cancel_url' => $cancelUrl,
        ];
        if (AppTag::metadata() !== []) {
            // Stripe copies this to each invoice of the subscription, or to the charge and its refunds.
            $sessionParams[$mode === 'subscription' ? 'subscription_data' : 'payment_intent_data'] = ['metadata' => AppTag::metadata()];
        }

        if ($trialDays > 0) {
            $sessionParams['subscription_data']['trial_period_days'] = $trialDays; // the first charge comes after the trial
        }

        if ($stripeCustomerId) {
            $sessionParams['customer'] = $stripeCustomerId;
        }

        $session = \Stripe\Checkout\Session::create($sessionParams);

        return [
            'checkout_url' => $session->url,
            'external_id' => $session->id
        ];
    }

    /**
     * One-time payment (ceiba-ase payments): Checkout in payment mode for the given amount.
     *
     * The stored customer mapping is not used: it belongs to the platform account, and
     * payments may run on an academy's own account. The email comes from CustomerContacts.
     * The payment id travels in the session and payment intent metadata (order_id), so
     * checkout and refund events can be matched to it.
     */
    public function payment(\CeibaAse\Domain\Gateways\Chargeable $payment, string $successUrl, string $cancelUrl): array
    {
        \Stripe\Stripe::setApiKey($this->secretKey);

        $currency = $payment->amount()->currency()->toString();
        $metadata = ['order_id' => $payment->id()->uuid(), 'ase_context' => $payment->context()] + AppTag::metadata();

        $params = [
            'mode' => 'payment',
            'line_items' => [[
                'price_data' => [
                    'currency' => strtolower($currency),
                    'product_data' => ['name' => mb_substr($payment->description(), 0, 250)],
                    'unit_amount' => \CeibaAse\Domain\ValueObjects\MinorUnits::toMinor($payment->amount()->amount(), $currency),
                ],
                'quantity' => 1,
            ]],
            'client_reference_id' => $payment->externalClientId(),
            'metadata' => $metadata,
            'payment_intent_data' => ['metadata' => $metadata],
            'success_url' => self::withSessionId($successUrl),
            'cancel_url' => $cancelUrl,
        ];
        $contact = \CeibaAse\Infrastructure\Customers\CustomerContacts::find($payment->externalClientId());
        if ($contact !== null) {
            $params['customer_email'] = $contact['email'];
        }

        $session = \Stripe\Checkout\Session::create($params, ['idempotency_key' => 'ase-payment-' . $payment->id()->uuid()]);

        return ['checkout_url' => (string) $session->url, 'external_id' => (string) $session->id];
    }

    /** The buyer's stored Stripe customer; created for hosts with an App\Models\User. */
    private static function customerId(string $userId): ?string
    {
        $stripeCustomerId = null;
        try {
            $stripeCustomerId = \CeibaAse\AseManager::getGatewayCustomerId($userId, 'stripe');
        } catch (\Throwable $e) {
            error_log('StripeAdapter: stored customer lookup failed: ' . $e->getMessage());
        }

        if (!$stripeCustomerId && class_exists('App\Models\User')) {
            try {
                $user = \App\Models\User::find($userId);
                if ($user) {
                    $stripeCustomerId = StripeAdapter::findOrCreateCustomer(
                        (string) $user->email,
                        trim(($user->name ?? '') . ' ' . ($user->last_name ?? '')),
                        (string) $userId,
                    );
                    try {
                        \CeibaAse\AseManager::saveGatewayCustomerId($userId, 'stripe', $stripeCustomerId);
                    } catch (\Throwable $e) {
                        // Not fatal for checkout, but a missing mapping causes duplicate customers: log it.
                        error_log('StripeAdapter: could not store Stripe customer mapping: ' . $e->getMessage());
                    }
                }
            } catch (\Exception $e) {
                error_log("Stripe customer creation/lookup failed: " . $e->getMessage());
            }
        }

        return $stripeCustomerId ?: null;
    }

    /** The buyer comes back with the session id, also when the host did not ask for it. */
    private static function withSessionId(string $url): string
    {
        return str_contains($url, '{CHECKOUT_SESSION_ID}') ? $url
            : $url . (str_contains($url, '?') ? '&' : '?') . 'session_id={CHECKOUT_SESSION_ID}';
    }
}
