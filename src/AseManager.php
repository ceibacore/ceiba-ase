<?php

namespace CeibaAse;

use CeibaAse\Application\UseCases\CreateOrder;
use CeibaAse\Application\UseCases\ExpireStaleOrders;
use CeibaAse\Application\UseCases\PriceCalculator;
use CeibaAse\Application\UseCases\CreatePlan;
use CeibaAse\Application\UseCases\UpdatePlan;
use CeibaAse\Application\UseCases\CreatePlanPrice;
use CeibaAse\Application\UseCases\CreateGateway;
use CeibaAse\Application\UseCases\UpsertGateway;
use CeibaAse\Domain\Services\SecurityService;
use CeibaAse\Shared\Infrastructure\EnvironmentGuard;
use CeibaAse\Infrastructure\Persistence\CeibaOrderRepository;
use CeibaAse\Infrastructure\Persistence\CeibaPlanPriceRepository;
use CeibaAse\Infrastructure\Persistence\CeibaCustomPriceRepository;
use CeibaAse\Infrastructure\Persistence\CeibaSubscriptionRepository;
use CeibaAse\Infrastructure\Persistence\CeibaInvoiceRepository;
use CeibaAse\Infrastructure\Persistence\CeibaTransactionLogRepository;
use CeibaAse\Infrastructure\Persistence\CeibaPlanRepository;
use CeibaAse\Infrastructure\Persistence\CeibaGatewayRepository;
use CeibaAse\Infrastructure\Payments\GatewayAdapterRegistry;
use CeibaAse\Infrastructure\Events\AseEventDispatcher;
use CeibaAse\Domain\Gateways\PaymentGatewayInterface;
use CeibaAse\Domain\ValueObjects\EntityId;

/**
 * Agnostic Subscription Engine — main facade.
 *
 * All public methods are static. Use AseManager::getInstance() for
 * the underlying singleton, or call methods directly on the class.
 *
 * @method static string      createCheckoutSession(string $clientId, string $planPriceId, string $gatewayId, string $successUrl, string $cancelUrl)
 * @method static int         expireStaleOrders()
 * @method static bool        handleWebhook(string $gatewayProvider, array $payload, array $headers)
 * @method static bool        processValidatedEvent(string $action, array $normalizedData)
 * @method static array|null  getClientActiveSubscription(string $clientId)
 * @method static array       getClientInvoices(string $clientId, int $limit = 10)
 * @method static bool        hasActiveAccess(string $clientId, string $planSlug)
 * @method static void        assignCustomPrice(string $clientId, string $planPriceId, float $amount, ?string $validUntil)
 * @method static array       cancelSubscription(string $clientId, string $subscriptionId, bool $atPeriodEnd = true)
 * @method static array       resumeSubscription(string $clientId, string $subscriptionId)
 * @method static array       getEnabledGateways()
 * @method static array       getAllGateways()
 * @method static array|null  getGatewayById(string $gatewayId)
 * @method static array|null  getGatewayByProvider(string $provider)
 * @method static array       getActivePlans()
 * @method static void        registerGatewayAdapter(string $provider, \Closure $factory)
 * @method static void        listen(string $event, callable $listener)
 */
final class AseManager
{
    private static ?self $instance = null;

    // Repositories
    public CeibaOrderRepository $orderRepo;
    public CeibaPlanPriceRepository $planPriceRepo;
    public CeibaCustomPriceRepository $customPriceRepo;
    public CeibaSubscriptionRepository $subscriptionRepo;
    public CeibaInvoiceRepository $invoiceRepo;
    public CeibaTransactionLogRepository $logRepo;
    public CeibaPlanRepository $planRepo;
    public CeibaGatewayRepository $gatewayRepo;
    public \CeibaAse\Infrastructure\Persistence\CeibaPaymentRepository $paymentRepo;

    // Services
    public SecurityService $securityService;
    public PriceCalculator $priceCalculator;

    private function __construct()
    {
        EnvironmentGuard::check();
        $this->orderRepo = new CeibaOrderRepository();
        $this->planPriceRepo = new CeibaPlanPriceRepository();
        $this->customPriceRepo = new CeibaCustomPriceRepository();
        $this->subscriptionRepo = new CeibaSubscriptionRepository();
        $this->invoiceRepo = new CeibaInvoiceRepository();
        $this->logRepo = new CeibaTransactionLogRepository();
        $this->planRepo = new CeibaPlanRepository();
        $this->gatewayRepo = new CeibaGatewayRepository();
        $this->paymentRepo = new \CeibaAse\Infrastructure\Persistence\CeibaPaymentRepository();

        $this->securityService = new SecurityService();
        $this->priceCalculator = new PriceCalculator($this->customPriceRepo);
    }

    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Reset the singleton instance.
     */
    public static function reset(): void
    {
        self::$instance = null;
    }

    /**
     * Initialize a checkout session.
     */
    public static function createCheckoutSession(string $clientId, string $planPriceId, string $gatewayId, string $successUrl, string $cancelUrl): string
    {
        $manager = self::getInstance();

        // An academy's plan is charged through that academy's own gateway only.
        $planAccount = $manager->planAccountOf(EntityId::fromString($planPriceId));
        if ($planAccount !== null && !\Ramsey\Uuid\Uuid::isValid($gatewayId)) {
            $gateway = $manager->gatewayRepo->findByProviderForAccount($gatewayId, $planAccount, true)
                ?? throw new \RuntimeException("Payment gateway '{$gatewayId}' is not enabled for this account.");
            $gatewayId = $gateway->id()->uuid();
        }

        // Resolve gateway UUID if provider slug (e.g. 'stripe') was passed instead of UUID
        if (!\Ramsey\Uuid\Uuid::isValid($gatewayId)) {
            $gwData = self::getGatewayByProvider($gatewayId);
            if (!$gwData) {
                $allGws = self::getAllGateways();
                $gwData = collect($allGws)->firstWhere('provider', $gatewayId);
            }
            if ($gwData && !empty($gwData['id']) && \Ramsey\Uuid\Uuid::isValid($gwData['id'])) {
                $gatewayId = $gwData['id'];
            } else {
                throw new \RuntimeException("Payment gateway provider '{$gatewayId}' is not configured in database.");
            }
        }

        $useCase = new CreateOrder(
            $manager->orderRepo,
            $manager->planPriceRepo,
            $manager->priceCalculator,
            $manager->securityService
        );

        $order = $useCase->execute($clientId, $planPriceId, $gatewayId);

        // Fetch the corresponding gateway adapter with credentials from DB
        $adapter = $manager->getGatewayAdapter($gatewayId, $planAccount);

        $session = $adapter->createCheckoutSession($order, $successUrl, $cancelUrl);

        // Save external order ID generated by the gateway
        $orderReflection = new \ReflectionClass($order);
        $property = $orderReflection->getProperty('externalOrderId');
        $property->setAccessible(true);
        $property->setValue($order, $session['external_id']);

        $manager->orderRepo->save($order);

        return $session['checkout_url'];
    }

    /**
     * Expire stale orders. Intended for a cron job.
     */
    public static function expireStaleOrders(): int
    {
        $manager = self::getInstance();
        $useCase = new ExpireStaleOrders($manager->orderRepo);
        return $useCase->execute();
    }

    /** Owner of the plan behind a plan price (null = platform). */
    private function planAccountOf(EntityId $planPriceId): ?string
    {
        $price = $this->planPriceRepo->findById($planPriceId);
        $plan = $price ? $this->planRepo->findById($price->planId()) : null;

        return $plan?->accountRef();
    }

    /**
     * Get the active subscription for a client.
     */
    public static function getClientActiveSubscription(string $clientId): ?array
    {
        $manager = self::getInstance();
        $subs = array_merge(
            $manager->subscriptionRepo->findByClientAndStatus($clientId, 'active'),
            $manager->subscriptionRepo->findByClientAndStatus($clientId, 'trialing')
        );

        if (empty($subs)) {
            return null;
        }

        // Return the first active/trialing one as array
        $sub = $subs[0];
        
        // Resolve plan name and amount
        $planPrice = $manager->planPriceRepo->findById($sub->planPriceId());
        $plan = $planPrice ? $manager->planRepo->findById($planPrice->planId()) : null;

        return [
            'id' => $sub->id()->uuid(),
            'order_id' => $sub->orderId()->uuid(),
            'external_client_id' => $sub->externalClientId(),
            'plan_price_id' => $sub->planPriceId()->uuid(),
            'plan_name' => $plan ? $plan->name() : 'Plan Personalizado',
            'amount' => $planPrice ? $planPrice->price()->amount() : 0,
            'currency' => $planPrice ? $planPrice->price()->currency()->toString() : 'USD',
            'gateway_id' => $sub->gatewayId()->uuid(),
            'provider' => $manager->gatewayRepo->findById($sub->gatewayId())?->provider() ?? 'unknown',
            'status' => $sub->status(),
            'current_period_start' => $sub->currentPeriodStart()?->format('Y-m-d H:i:s'),
            'current_period_end' => $sub->currentPeriodEnd()?->format('Y-m-d H:i:s'),
            'canceled_at' => $sub->canceledAt()?->format('Y-m-d H:i:s'),
            'external_subscription_id' => $sub->externalSubscriptionId()
        ];
    }

    /**
     * Get client invoices.
     */
    public static function getClientInvoices(string $clientId, int $limit = 10): array
    {
        $manager = self::getInstance();
        $invoices = $manager->invoiceRepo->findByClient($clientId);

        $result = [];
        foreach (array_slice($invoices, 0, $limit) as $inv) {
            $planName = 'Plan Personalizado';
            $provider = 'unknown';
            $description = 'Pago de Suscripción';
            $snapshot = $inv->planSnapshot();

            if (!empty($snapshot)) {
                $planName = $snapshot['plan']['name'] ?? $planName;
                $provider = $snapshot['gateway']['provider'] ?? $provider;
                $description = $snapshot['plan']['description'] ?? $description;
            } else {
                // Fallback en caliente para facturas históricas sin snapshot
                try {
                    $order = $manager->orderRepo->findById($inv->orderId());
                    if ($order) {
                        $planPrice = $manager->planPriceRepo->findById($order->planPriceId());
                        if ($planPrice) {
                            $plan = $manager->planRepo->findById($planPrice->planId());
                            if ($plan) {
                                $planName = $plan->name();
                                $description = $plan->description() ?? $description;
                            }
                        }
                        $gateway = $manager->gatewayRepo->findById($order->gatewayId());
                        if ($gateway) {
                            $provider = $gateway->provider();
                        }
                    }
                } catch (\Throwable $e) {
                    // Ignorar errores de fallback y usar predeterminados
                }
            }

            $result[] = [
                'id' => $inv->id()->uuid(),
                'order_id' => $inv->orderId()->uuid(),
                'subscription_id' => $inv->subscriptionId()?->uuid(),
                'external_client_id' => $inv->externalClientId(),
                'invoice_number' => $inv->invoiceNumber(),
                'subtotal' => $inv->subtotal(),
                'tax_amount' => $inv->taxAmount(),
                'total' => $inv->total()->amount(),
                'amount' => $inv->total()->amount(), // Alias for easier UI binding
                'currency' => $inv->total()->currency()->toString(),
                'period_start' => $inv->periodStart()?->format('Y-m-d H:i:s'),
                'period_end' => $inv->periodEnd()?->format('Y-m-d H:i:s'),
                'status' => $inv->status(),
                'issued_at' => $inv->issuedAt()?->format('Y-m-d H:i:s'),
                'due_at' => $inv->dueAt()?->format('Y-m-d H:i:s'),
                'paid_at' => $inv->paidAt()?->format('Y-m-d H:i:s'),
                'plan_name' => $planName,
                'provider' => $provider,
                'description' => $description,
                'plan_snapshot' => $snapshot
            ];
        }

        return $result;
    }

    /**
     * Helper to verify if the client has active access considering the grace period.
     * Clients in 'trialing' status also have access (trial period support).
     */
    public static function hasActiveAccess(string $clientId, string $planSlug): bool
    {
        $manager = self::getInstance();

        // Find active, trialing, or past_due subscriptions
        $subs = array_merge(
            $manager->subscriptionRepo->findByClientAndStatus($clientId, 'active'),
            $manager->subscriptionRepo->findByClientAndStatus($clientId, 'trialing'),
            $manager->subscriptionRepo->findByClientAndStatus($clientId, 'past_due')
        );

        if (empty($subs)) {
            return false;
        }

        foreach ($subs as $sub) {
            // Check if the plan matches (requires JOIN in a real scenario, but simplified here)
            // Assuming we check the end date + grace period
            $endDate = $sub->currentPeriodEnd();

            // Trialing subscriptions always have access (trial is running)
            if ($sub->status() === 'trialing') {
                if ($endDate && $endDate > new \DateTimeImmutable()) {
                    return true;
                }
                continue;
            }

            if (!$endDate) {
                if ($sub->status() === 'active') {
                    return true;
                }
                continue;
            }

            // Assuming 3 days grace period for past_due
            if ($sub->status() === 'past_due') {
                $endDate = $endDate->modify('+3 days');
            }

            if ($endDate > new \DateTimeImmutable()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Admin method to assign a custom price to a client.
     */
    public static function assignCustomPrice(string $clientId, string $planPriceId, float $amount, ?string $validUntil): void
    {
        $manager = self::getInstance();

        $data = [
            'id' => EntityId::generate()->uuid(),
            'short_id' => EntityId::generate()->short(),
            'plan_price_id' => $planPriceId,
            'external_client_id' => $clientId,
            'custom_amount' => $amount,
            'valid_until' => $validUntil
        ];

        // In a real scenario, this would use the CustomPriceRepository to save it.
        // As CeibaCustomPriceRepository only has findByClientAndPlanPrice right now, 
        // we use the query builder directly for this demo.
        \CeibaAse\Shared\Infrastructure\CeibaInstance::get()
            ->query(\CeibaAse\Infrastructure\Persistence\TableNames::CUSTOM_PRICES)
            ->insert($data);
    }

    /**
     * Cancels a subscription now, or at the end of its period (canceled_at is set and the status is kept until then).
     *
     * @return array{status: string, error?: string} 'failed' when the gateway refuses; nothing changes then
     */
    public static function cancelSubscription(string $clientId, string $subscriptionId, bool $atPeriodEnd = true): array
    {
        [$sub, $price, $useCase] = self::cancellationOf($clientId, $subscriptionId);

        return $useCase->cancel($sub, $price, $atPeriodEnd);
    }

    /**
     * Undoes a cancellation scheduled for the end of the period, while the period lasts.
     *
     * @return array{status: string, error?: string}
     */
    public static function resumeSubscription(string $clientId, string $subscriptionId): array
    {
        [$sub, $price, $useCase] = self::cancellationOf($clientId, $subscriptionId);

        return $useCase->resume($sub, $price);
    }

    /** @return array{0: \CeibaAse\Domain\Entities\Subscription, 1: ?\CeibaAse\Domain\Entities\PlanPrice, 2: Application\UseCases\CancelSubscription} */
    private static function cancellationOf(string $clientId, string $subscriptionId): array
    {
        $manager = self::getInstance();
        $sub = $manager->subscriptionRepo->findById(EntityId::fromString($subscriptionId));
        if (!$sub || $sub->externalClientId() !== $clientId) {
            throw new \InvalidArgumentException("Subscription not found or does not belong to client.");
        }
        // A gateway that was switched off still charges the subscriptions it already has.
        $adapterFor = fn ($s) => $manager->getGatewayAdapter($s->gatewayId()->uuid(), $manager->planAccountOf($s->planPriceId()), false);

        return [$sub, $manager->planPriceRepo->findById($sub->planPriceId()), new Application\UseCases\CancelSubscription($adapterFor)];
    }

    /**
     * Pause a subscription.
     */
    public static function pauseSubscription(string $clientId, string $subscriptionId): array
    {
        $manager = self::getInstance();
        $sub = $manager->subscriptionRepo->findById(EntityId::fromString($subscriptionId));

        if (!$sub || $sub->externalClientId() !== $clientId) {
            throw new \InvalidArgumentException("Subscription not found or does not belong to client.");
        }

        $adapter = $manager->getGatewayAdapter($sub->gatewayId()->uuid(), $manager->planAccountOf($sub->planPriceId()));
        $result = $adapter->pauseSubscription($sub->externalSubscriptionId());

        if (($result['status'] ?? 'failed') === 'success') {
            \CeibaAse\Shared\Infrastructure\CeibaInstance::get()
                ->query(\CeibaAse\Infrastructure\Persistence\TableNames::SUBSCRIPTIONS)
                ->where(['id' => $subscriptionId])
                ->update(['status' => 'paused']);
        }

        return $result;
    }

    /**
     * Create a new subscription plan.
     */
    /**
     * Create a new subscription plan.
     */
    public static function createPlan(
        string $slug,
        string $name,
        ?string $description = null,
        bool $isActive = true,
        ?array $metadata = null,
        ?string $accountRef = null
    ): array {
        $manager = self::getInstance();
        $useCase = new CreatePlan($manager->planRepo);
        $plan = $useCase->execute($slug, $name, $description, $isActive, $metadata, $accountRef);

        return [
            'id' => $plan->id()->uuid(),
            'slug' => $plan->slug(),
            'name' => $plan->name(),
            'description' => $plan->description(),
            'is_active' => $plan->isActive(),
            'metadata' => $plan->metadata(),
            'account_ref' => $plan->accountRef(),
        ];
    }

    /**
     * Plans of an account (an academy's memberships) with their active prices.
     *
     * @return list<array{id: string, slug: string, name: string, is_active: bool, prices: list<array>}>
     */
    public static function getAccountPlans(string $accountRef): array
    {
        $manager = self::getInstance();
        $accountRef = (string) \CeibaAse\Domain\ValueObjects\AccountRef::normalize($accountRef);

        return array_map(fn ($plan) => [
            'id' => $plan->id()->uuid(),
            'slug' => $plan->slug(),
            'name' => $plan->name(),
            'is_active' => $plan->isActive(),
            'metadata' => $plan->metadata(),
            'prices' => array_map(fn ($price) => [
                'id' => $price->id()->uuid(), 'type' => $price->type(), 'amount' => $price->price()->amount(),
                'currency' => $price->price()->currency()->toString(), 'interval' => $price->interval(),
                'interval_count' => $price->intervalCount(), 'trial_days' => $price->trialDays(),
            ], $manager->planPriceRepo->findAllActiveByPlanId($plan->id())),
        ], $manager->planRepo->findForAccount($accountRef));
    }

    /**
     * Update an existing plan.
     */
    public static function updatePlan(
        string $planId,
        ?string $name = null,
        ?string $description = null,
        ?bool $isActive = null
    ): array {
        $manager = self::getInstance();
        $useCase = new UpdatePlan($manager->planRepo);
        $plan = $useCase->execute($planId, $name, $description, $isActive);

        return [
            'id' => $plan->id()->uuid(),
            'slug' => $plan->slug(),
            'name' => $plan->name(),
            'description' => $plan->description(),
            'is_active' => $plan->isActive(),
        ];
    }

    /**
     * Add a price to an existing plan.
     */
    public static function createPlanPrice(
        string $planId,
        string $type,
        float $amount,
        string $currency,
        ?string $interval = null,
        int $intervalCount = 1,
        int $trialDays = 0
    ): array {
        $manager = self::getInstance();
        $useCase = new CreatePlanPrice($manager->planRepo, $manager->planPriceRepo);
        $price = $useCase->execute($planId, $type, $amount, $currency, $interval, $intervalCount, $trialDays);

        return [
            'id' => $price->id()->uuid(),
            'plan_id' => $price->planId()->uuid(),
            'type' => $price->type(),
            'amount' => $price->price()->amount(),
            'currency' => $price->price()->currency()->toString(),
            'interval' => $price->interval(),
            'interval_count' => $price->intervalCount(),
            'trial_days' => $price->trialDays(),
            'is_active' => $price->isActive(),
        ];
    }

    /** Stops offering a plan price (new checkouts); existing subscriptions keep their price. */
    public static function deactivatePlanPrice(string $planPriceId): void
    {
        \CeibaAse\Shared\Infrastructure\CeibaInstance::get()
            ->query(\CeibaAse\Infrastructure\Persistence\TableNames::PLAN_PRICES)
            ->where(['id' => $planPriceId])
            ->update(['is_active' => 0]);
    }

    /**
     * Register a payment gateway with its credentials.
     */
    public static function registerGateway(
        string $provider,
        array $credentials,
        bool $isActive = true
    ): array {
        $manager = self::getInstance();
        $useCase = new CreateGateway($manager->gatewayRepo);
        $gateway = $useCase->execute($provider, $credentials, $isActive);

        return [
            'id' => $gateway->id()->uuid(),
            'provider' => $gateway->provider(),
            'is_active' => $gateway->isActive(),
            // credentials intentionally omitted from return value
        ];
    }


    /**
     * Create-or-update a gateway by provider slug.
     *
     * Unlike registerGateway() (which always inserts a new row),
     * this finds an existing gateway for the provider and updates it,
     * or creates a new one if none exists.
     *
     * This is the recommended method for admin forms.
     *
     * @param  string  $provider     Gateway slug (stripe, paypal, or any registered provider)
     * @param  array   $credentials  Credential map from GatewayFormManager::processSubmission()
     * @param  bool    $isActive     Whether the gateway should be active
     * @return array{id:string, provider:string, is_active:bool}
     */
    public static function upsertGateway(
        string $provider,
        array $credentials,
        bool $isActive = true,
        ?string $accountRef = null
    ): array {
        $manager = self::getInstance();
        $useCase = new UpsertGateway($manager->gatewayRepo);
        $gateway = $useCase->execute($provider, $credentials, $isActive, $accountRef);

        return [
            'id' => $gateway->id()->uuid(),
            'provider' => $gateway->provider(),
            'is_active' => $gateway->isActive(),
            // credentials intentionally omitted from return value
        ];
    }

    /**
     * List all plans.
     */
    public static function listPlans(bool $onlyActive = false): array
    {
        $manager = self::getInstance();
        $plans = $manager->planRepo->findAll($onlyActive);

        return array_map(fn($p) => [
            'id' => $p->id()->uuid(),
            'slug' => $p->slug(),
            'name' => $p->name(),
            'description' => $p->description(),
            'is_active' => $p->isActive(),
        ], $plans);
    }

    /**
     * Get a single plan by UUID.
     */
    public static function getPlan(string $planId): ?array
    {
        $manager = self::getInstance();
        $plan = $manager->planRepo->findById(EntityId::fromString($planId));

        if (!$plan)
            return null;

        return [
            'id' => $plan->id()->uuid(),
            'slug' => $plan->slug(),
            'name' => $plan->name(),
            'description' => $plan->description(),
            'is_active' => $plan->isActive(),
        ];
    }

    /**
     * Get all active plans including their active prices.
     */
    public static function getActivePlans(): array
    {
        $manager = self::getInstance();
        $plans = $manager->planRepo->findAll(onlyActive: true);
        $result = [];

        foreach ($plans as $plan) {
            $prices = $manager->planPriceRepo->findAllActiveByPlanId($plan->id());

            $result[] = [
                'id' => $plan->id()->uuid(),
                'slug' => $plan->slug(),
                'name' => $plan->name(),
                'description' => $plan->description(),
                'is_active' => $plan->isActive(),
                'metadata' => $plan->metadata(),
                'prices' => array_map(fn($p) => [
                    'id' => $p->id()->uuid(),
                    'type' => $p->type(),
                    'amount' => $p->price()->amount(),
                    'currency' => $p->price()->currency()->toString(),
                    'interval' => $p->interval(),
                    'interval_count' => $p->intervalCount(),
                    'trial_days' => $p->trialDays(),
                ], $prices)
            ];
        }

        return $result;
    }

    /**
     * Get all ENABLED payment gateways (providers like Stripe & PayPal that are active).
     * 
     * Developers use this to show available payment options.
     * 
     * @return array List of enabled gateways
     *         Example: [
     *             ['id' => 'uuid1', 'provider' => 'stripe'],
     *             ['id' => 'uuid2', 'provider' => 'paypal']
     *         ]
     */
    public static function getEnabledGateways(): array
    {
        $manager = self::getInstance();
        $gateways = $manager->gatewayRepo->findAllEnabled();

        return array_map(fn($g) => [
            'id'          => $g->id()->uuid(),
            'provider'    => $g->provider(),
            'is_active'   => $g->isActive(),
            'credentials' => $g->credentials(),
        ], $gateways);
    }

    /**
     * Get ALL gateways (enabled or disabled).
     * 
     * Useful for admin panels to manage gateway status.
     * 
     * @return array List of all gateways with status
     *         Example: [
     *             ['id' => 'uuid1', 'provider' => 'stripe', 'is_active' => true],
     *             ['id' => 'uuid2', 'provider' => 'paypal', 'is_active' => false]
     *         ]
     */
    public static function getAllGateways(): array
    {
        $manager = self::getInstance();
        $gateways = $manager->gatewayRepo->findAll();

        $existingProviders = [];
        $result = [];

        foreach ($gateways as $g) {
            $existingProviders[$g->provider()] = true;
            $result[] = [
                'id'          => $g->id()->uuid(),
                'provider'    => $g->provider(),
                'is_active'   => $g->isActive(),
                'credentials' => $g->credentials(),
            ];
        }

        // Auto-register missing providers from GatewayFormRegistry so all registered providers appear in UI
        $knownDefinitions = \CeibaAse\FormManagement\Infrastructure\GatewayFormRegistry::all();
        foreach ($knownDefinitions as $provider => $def) {
            if (!isset($existingProviders[$provider])) {
                $newGw = self::upsertGateway($provider, [], false);
                $result[] = [
                    'id'          => $newGw['id'],
                    'provider'    => $provider,
                    'is_active'   => false,
                    'credentials' => [],
                ];
            }
        }

        return $result;
    }

    /**
     * Get a single gateway by ID.
     * 
     * @param string $gatewayId UUID of the gateway
     * @return array|null Gateway data or null if not found
     *         Example: ['id' => 'uuid1', 'provider' => 'stripe', 'is_active' => true]
     */
    public static function getGatewayById(string $gatewayId): ?array
    {
        $manager = self::getInstance();
        $gateway = $manager->gatewayRepo->findById(EntityId::fromString($gatewayId));

        if (!$gateway) {
            return null;
        }

        return [
            'id' => $gateway->id()->uuid(),
            'provider' => $gateway->provider(),
            'is_active' => $gateway->isActive(),
            'credentials' => $gateway->credentials(),
        ];
    }

    /**
     * Get the first ENABLED gateway for a given provider.
     * 
     * Convenience method for developers who only care about provider type.
     * Example: Get "the" Stripe gateway, or "the" PayPal gateway.
     * 
     * @param string $provider 'stripe' or 'paypal'
     * @return array|null Gateway data or null if no enabled gateway exists
     *         Example: ['id' => 'uuid1', 'provider' => 'stripe']
     */
    public static function getGatewayByProvider(string $provider): ?array
    {
        $manager = self::getInstance();
        $gateways = $manager->gatewayRepo->findAllEnabled();

        foreach ($gateways as $gateway) {
            if ($gateway->provider() === $provider) {
                return [
                    'id' => $gateway->id()->uuid(),
                    'provider' => $gateway->provider(),
                    'is_active' => $gateway->isActive(),
                    'credentials' => $gateway->credentials(),
                ];
            }
        }

        return null;
    }

    /**
     * Get raw credentials for a provider. 
     * WARNING: Use only for admin configuration forms.
     */
    public static function getGatewayCredentialsByProvider(string $provider, ?string $accountRef = null): array
    {
        $manager = self::getInstance();
        $accountRef = \CeibaAse\Domain\ValueObjects\AccountRef::normalize($accountRef);
        $gateway = $manager->gatewayRepo->findByProviderForAccount($provider, $accountRef, false);
        if ($gateway === null) {
            return [];
        }
        $creds = $gateway->credentials();
        $creds['is_active'] = $gateway->isActive();
        $creds['gateway_id'] = $gateway->id()->uuid();

        return $creds;
    }

    /**
     * Retrieve the most recent pending order for a client.
     */
    public static function getClientLatestPendingOrder(string $clientId): ?array
    {
        $db = \CeibaAse\Shared\Infrastructure\CeibaInstance::get();
        $row = $db->query(\CeibaAse\Infrastructure\Persistence\TableNames::ORDERS)
            ->where(['external_client_id' => $clientId, 'status' => 'pending'])
            ->orderBy('created_at', 'DESC')
            ->first();

        return $row ?: null;
    }

    /**
     * MULTI-GATEWAY USAGE EXAMPLE
     * 
     * 1. Developer lists enabled gateways:
     *    $gateways = AseManager::getEnabledGateways();
     *    // Returns: [['id' => 'gw1', 'provider' => 'stripe'], ['id' => 'gw2', 'provider' => 'paypal']]
     * 
     * 2. Developer passes to frontend (e.g., as JSON options):
     *    return response()->json($gateways);
     * 
     * 3. Frontend shows radio buttons: "Pay with Stripe" vs "Pay with PayPal"
     * 
     * 4. User selects gateway and frontend sends back gatewayId
     * 
     * 5. Developer creates checkout with selected gateway:
     *    $checkoutUrl = AseManager::createCheckoutSession($clientId, $planPriceId, $selectedGatewayId, 'https://...', 'https://...');
     * 
     * 6. Developer redirects user to $checkoutUrl
     */

    /**
     * Allows host applications to register custom gateway adapters.
     * The closure must accept an array of credentials and return an instance of PaymentGatewayInterface.
     */
    public static function registerGatewayAdapter(string $provider, \Closure $factory): void
    {
        GatewayAdapterRegistry::register($provider, $factory);
    }

    /**
     * Register an event listener for domain events.
     */
    public static function listen(string $event, callable $listener): void
    {
        AseEventDispatcher::listen($event, $listener);
    }

    private function getGatewayAdapter(string $gatewayId, ?string $planAccount = null, bool $mustBeActive = true): PaymentGatewayInterface
    {
        $gateway = $this->gatewayRepo->findById(EntityId::fromString($gatewayId));

        if (!$gateway) {
            throw new \RuntimeException("Gateway '{$gatewayId}' not found in database.");
        }

        // A plan is charged with the gateways of its own account: platform plans with the
        // platform's gateways, an academy's plans with that academy's gateways.
        if ($gateway->accountRef() !== $planAccount) {
            throw new \RuntimeException("Gateway '{$gatewayId}' belongs to another account and cannot charge this plan.");
        }

        if ($mustBeActive && !$gateway->isActive()) {
            throw new \RuntimeException("Gateway '{$gatewayId}' is not active.");
        }

        return GatewayAdapterRegistry::make($gateway->provider(), $gateway->credentials());
    }

    /**
     * Entry point to process any incoming webhook from a payment provider.
     * 
     * @param string $provider 'stripe', 'paypal', etc.
     * @param string $payload  The raw body of the request (JSON)
     * @param array  $headers  The request headers (required for signature verification)
     */
    public static function handleWebhook(string $provider, string $payload, array $headers = [], ?string $accountRef = null): bool
    {
        return \CeibaAse\WebhookManagement\UI\WebhookManager::handle($payload, $headers, $provider, $accountRef);
    }

    // ── One-time payments (contexts other than plan subscriptions) ───────────

    /**
     * Starts a one-time payment through the account's gateway (platform when accountRef
     * is null). The payment is stored as pending before the provider is called.
     *
     * @return array{payment_id: string, checkout_url: string, external_id: string}
     */
    public static function createPayment(\CeibaAse\Domain\ValueObjects\PaymentRequest $request): array
    {
        $manager = self::getInstance();
        $accountRef = \CeibaAse\Domain\ValueObjects\AccountRef::normalize($request->accountRef);
        $gateway = $manager->gatewayRepo->findByProviderForAccount($request->provider, $accountRef, true)
            ?? throw new \RuntimeException("Gateway '{$request->provider}' is not active for this account.");
        if ($accountRef !== null && $gateway->provider() === 'mock') {
            throw new \RuntimeException('The mock gateway cannot charge account payments.');
        }
        $adapter = GatewayAdapterRegistry::make($gateway->provider(), $gateway->credentials());
        if (!$adapter instanceof \CeibaAse\Domain\Gateways\OneTimePaymentGatewayInterface) {
            throw new \RuntimeException("Gateway '{$request->provider}' does not support one-time payments.");
        }

        $currency = strtoupper($request->currency);
        $payment = new \CeibaAse\Domain\Entities\Payment(
            EntityId::generate(), $request->context, $request->reference, $accountRef, $request->externalClientId,
            $gateway->id(), $gateway->provider(),
            \CeibaAse\Domain\ValueObjects\Money::create($request->amount, \CeibaAse\Domain\ValueObjects\Currency::fromString($currency)),
            mb_substr($request->description, 0, 255), metadata: $request->metadata,
        );
        $manager->paymentRepo->save($payment);

        try {
            $session = $adapter->createPaymentSession($payment, $request->successUrl, $request->cancelUrl);
        } catch (\Throwable $e) {
            $payment->markFailed();
            $manager->paymentRepo->save($payment);
            throw $e;
        }
        if (empty($session['checkout_url']) || empty($session['external_id'])) {
            $payment->markFailed();
            $manager->paymentRepo->save($payment);
            throw new \RuntimeException("Gateway '{$request->provider}' returned no checkout session.");
        }
        $payment->attachSession((string) $session['external_id']);
        $manager->paymentRepo->save($payment);

        return [
            'payment_id' => $payment->id()->uuid(),
            'checkout_url' => (string) $session['checkout_url'],
            'external_id' => (string) $session['external_id'],
        ];
    }

    public static function getPayment(string $paymentId): ?array
    {
        return self::getInstance()->paymentRepo->findById(EntityId::fromString($paymentId))?->toArray();
    }

    /** @return array<int, array> newest first */
    public static function getPaymentsByReference(string $context, string $reference): array
    {
        return array_map(fn ($p) => $p->toArray(), self::getInstance()->paymentRepo->findByReference($context, $reference));
    }

    /**
     * Refunds a settled payment (the remaining amount when $amount is null). The refund
     * is applied when the provider accepts it; its later webhook is recognised by the
     * refund id and not applied twice.
     *
     * @return array{status: 'success'|'failed', refund_id?: string, error?: string, payment?: array}
     */
    public static function refundPayment(string $paymentId, ?float $amount, string $reason): array
    {
        $manager = self::getInstance();
        $payment = $manager->paymentRepo->findById(EntityId::fromString($paymentId))
            ?? throw new \RuntimeException("Payment {$paymentId} not found.");
        if (!in_array($payment->status(), ['paid', 'partially_refunded'], true)) {
            return ['status' => 'failed', 'error' => "Payment is {$payment->status()}; nothing to refund."];
        }
        $currency = $payment->currency();
        $remainingMinor = $payment->amountMinor() - $payment->refundedMinor();
        $refundMinor = $amount === null ? $remainingMinor : \CeibaAse\Domain\ValueObjects\MinorUnits::toMinor($amount, $currency);
        if ($refundMinor <= 0 || $refundMinor > $remainingMinor) {
            return ['status' => 'failed', 'error' => 'Refund amount must be greater than zero and not exceed the remaining amount.'];
        }

        $gateway = $manager->gatewayRepo->findById($payment->gatewayId())
            ?? throw new \RuntimeException("Gateway of payment {$paymentId} not found.");
        $refundAmount = \CeibaAse\Domain\ValueObjects\MinorUnits::fromMinor($refundMinor, $currency);
        $result = GatewayAdapterRegistry::make($gateway->provider(), $gateway->credentials())
            ->refund((string) ($payment->externalPaymentId() ?: $payment->externalId()), $refundAmount, $reason);
        if (($result['status'] ?? '') !== 'success') {
            return ['status' => 'failed', 'error' => (string) ($result['error'] ?? 'The provider rejected the refund.')];
        }

        $refundId = (string) ($result['external_refund_id'] ?? '');
        $refundId = $refundId !== '' ? $refundId : 'api-' . EntityId::generate()->uuid();
        (new \CeibaAse\Application\UseCases\ProcessPaymentEvent($manager->paymentRepo, $manager->logRepo))
            ->applyRefund($payment, $refundId, $refundAmount);

        return ['status' => 'success', 'refund_id' => $refundId, 'payment' => self::getPayment($paymentId)];
    }

    /**
     * Asks the provider for the payment status and applies it (for a webhook that has not
     * arrived). Returns the payment after the check.
     */
    public static function verifyPayment(string $paymentId): ?array
    {
        $manager = self::getInstance();
        $payment = $manager->paymentRepo->findById(EntityId::fromString($paymentId));
        if (!$payment || $payment->status() !== 'pending' || !$payment->externalId()) {
            return $payment?->toArray();
        }
        $gateway = $manager->gatewayRepo->findById($payment->gatewayId());
        if (!$gateway) {
            return $payment->toArray();
        }
        $adapter = GatewayAdapterRegistry::make($gateway->provider(), $gateway->credentials());
        $data = $adapter->verifyTransaction($payment->externalId());
        if (($data['action'] ?? '') !== 'INITIAL_PAYMENT') {
            return $payment->toArray();
        }
        // Only the Mock adapter (development) inherits the payment amount.
        if ($adapter instanceof \CeibaAse\Infrastructure\Payments\MockAdapter) {
            $data['amount'] = $payment->amount()->amount();
            $data['currency'] = $payment->currency();
        }
        $event = new \CeibaAse\WebhookManagement\Domain\WebhookEvent('INITIAL_PAYMENT', $data,
            'verify:' . $payment->provider() . ':' . $payment->externalId(), $payment->provider(), $data);
        (new \CeibaAse\Application\UseCases\ProcessPaymentEvent($manager->paymentRepo, $manager->logRepo))
            ->execute($payment, $event, $payment->accountRef());

        return self::getPayment($paymentId);
    }

    /**
     * Expires one-time payments still pending after $olderThanSeconds (checkout abandoned).
     * Each one is first verified with its provider, so a payment whose webhook never
     * arrived is settled instead of expired. Emits payment.expired for the rest.
     *
     * @return array{verified_paid: int, expired: int}
     */
    public static function expireStalePayments(int $olderThanSeconds = 86400, int $limit = 100): array
    {
        $manager = self::getInstance();
        $before = (new \DateTimeImmutable())->modify('-' . max(60, $olderThanSeconds) . ' seconds');
        $useCase = new \CeibaAse\Application\UseCases\ProcessPaymentEvent($manager->paymentRepo, $manager->logRepo);
        $result = ['verified_paid' => 0, 'expired' => 0];

        foreach ($manager->paymentRepo->findStalePending($before, $limit) as $payment) {
            try {
                // The development mock always reports "paid" when asked: never verify it here.
                $checked = $payment->provider() === 'mock' ? $payment->toArray() : self::verifyPayment($payment->id()->uuid());
                if (($checked['status'] ?? 'pending') !== 'pending') {
                    $result['verified_paid'] += ($checked['status'] ?? '') === 'paid' ? 1 : 0;
                    continue;
                }
            } catch (\Throwable $e) {
                error_log("ASE: could not verify stale payment {$payment->id()->uuid()} before expiring it: {$e->getMessage()}");
            }
            $fresh = $manager->paymentRepo->findById($payment->id());
            if ($fresh !== null && $useCase->expire($fresh)) {
                $result['expired']++;
            }
        }

        return $result;
    }

    /**
     * Checks credentials with a harmless call to the provider before they are enabled.
     * Credentials that cannot even build an adapter (missing fields) fail here too.
     *
     * @return array{ok: bool, livemode: ?bool, message: string}
     */
    public static function testGatewayCredentials(string $provider, array $credentials): array
    {
        try {
            $adapter = GatewayAdapterRegistry::make($provider, $credentials);
        } catch (\Throwable $e) {
            return ['ok' => false, 'livemode' => null, 'message' => $e->getMessage()];
        }
        if (!$adapter instanceof \CeibaAse\Domain\Gateways\CredentialProbeInterface) {
            return ['ok' => false, 'livemode' => null, 'message' => "Gateway '{$provider}' cannot test its credentials."];
        }

        return $adapter->probeCredentials();
    }

    /**
     * Gateways of an account (an academy's own credentials). Credentials are returned for
     * the host's configuration form only.
     *
     * @return array<int, array{id: string, provider: string, is_active: bool, credentials: array}>
     */
    public static function getAccountGateways(string $accountRef): array
    {
        $accountRef = (string) \CeibaAse\Domain\ValueObjects\AccountRef::normalize($accountRef);

        return array_map(fn ($g) => [
            'id' => $g->id()->uuid(),
            'provider' => $g->provider(),
            'is_active' => $g->isActive(),
            'credentials' => $g->credentials(),
        ], self::getInstance()->gatewayRepo->findForAccount($accountRef));
    }

    /**
     * Manually synchronize an order's status with the payment gateway.
     * Useful as a fallback when webhooks are missing or delayed.
     */
    public static function verifyOrder(string $orderId): bool
    {
        $manager = self::getInstance();
        $order = $manager->orderRepo->findById(EntityId::fromString($orderId));
        
        if (!$order) {
            throw new \RuntimeException("Order not found: {$orderId}");
        }

        // If already paid, nothing to do
        if ($order->status() === 'paid') {
            return true;
        }

        if (empty($order->externalOrderId())) {
            return false;
        }

        $adapter = $manager->getGatewayAdapter($order->gatewayId()->uuid(), $manager->planAccountOf($order->planPriceId()));
        $eventData = $adapter->verifyTransaction($order->externalOrderId());

        if (($eventData['action'] ?? '') === 'INITIAL_PAYMENT') {
            $eventData['gateway_id'] = $order->gatewayId()->uuid();
            if (empty($eventData['internal_order_id'])) {
                $eventData['internal_order_id'] = $order->id()->uuid();
            }
            if (empty($eventData['external_client_id'])) {
                $eventData['external_client_id'] = $order->externalClientId();
            }
            // Real providers must report what was charged so it can be checked against the
            // order; only the Mock adapter (development) inherits the order amount.
            if ($adapter instanceof \CeibaAse\Infrastructure\Payments\MockAdapter) {
                $eventData['amount'] = $order->amount()->amount();
                $eventData['currency'] = $order->amount()->currency()->toString();
            }
            $provider = match (true) {
                $adapter instanceof \CeibaAse\Infrastructure\Payments\StripeAdapter => 'stripe',
                $adapter instanceof \CeibaAse\Infrastructure\Payments\MockAdapter => 'mock',
                $adapter instanceof \CeibaAse\Infrastructure\Payments\MercadoPagoAdapter => 'mercadopago',
                $adapter instanceof \CeibaAse\Infrastructure\Payments\AlipayAdapter => 'alipay',
                $adapter instanceof \CeibaAse\Infrastructure\Payments\PaystackAdapter => 'paystack',
                $adapter instanceof \CeibaAse\Infrastructure\Payments\RazorpayAdapter => 'razorpay',
                default => 'paypal',
            };
            return self::processEvent(
                $provider,
                'INITIAL_PAYMENT',
                $eventData,
                $eventData['external_id'] ?? $order->externalOrderId()
            );
        }

        return false;
    }

    // ── Manual payments (bank transfers confirmed by a person) ──────────────

    /**
     * Confirms a transfer for a pending order of the manual gateway: the subscription starts
     * exactly as with any provider. The recorded amount must cover the order.
     */
    public static function confirmManualOrder(string $orderId, string $reference, float $amount): bool
    {
        $manager = self::getInstance();
        $order = $manager->orderRepo->findById(EntityId::fromString($orderId))
            ?? throw new \RuntimeException("Order not found: {$orderId}");
        $manager->assertManualGateway($order->gatewayId());

        return self::processEvent(\CeibaAse\Infrastructure\Payments\ManualAdapter::PROVIDER, 'INITIAL_PAYMENT', [
            'internal_order_id'        => $order->id()->uuid(),
            'external_client_id'       => $order->externalClientId(),
            'gateway_id'               => $order->gatewayId()->uuid(),
            'external_subscription_id' => 'manual_sub_' . $order->id()->uuid(),
            'external_transaction_id'  => $reference,
            'amount'                   => $amount,
            'currency'                 => $order->amount()->currency()->toString(),
            'status'                   => 'paid',
        ], 'manual_' . $order->id()->uuid());
    }

    /**
     * Records a transfer for the next period of a manual subscription. The new period starts
     * when the current one ends (or today, if it already ended), so paying early loses nothing.
     * The idempotency key (the host's record of the transfer) makes a repeated call harmless.
     */
    public static function renewManualSubscription(string $subscriptionId, string $reference, float $amount, ?string $idempotencyKey = null): bool
    {
        $manager = self::getInstance();
        $subscription = $manager->subscriptionRepo->findById(EntityId::fromString($subscriptionId))
            ?? throw new \RuntimeException("Subscription not found: {$subscriptionId}");
        $manager->assertManualGateway($subscription->gatewayId());
        if ($subscription->status() === 'canceled' || !$subscription->externalSubscriptionId()) {
            throw new \CeibaAse\WebhookManagement\Domain\PaymentVerificationException('A canceled subscription cannot be renewed.');
        }

        $price = $manager->planPriceRepo->findById($subscription->planPriceId())
            ?? throw new \RuntimeException('PlanPrice not found.');
        $currency = $price->price()->currency()->toString();
        $minor = fn (float $v): int => \CeibaAse\Domain\ValueObjects\MinorUnits::toMinor($v, $currency);
        if ($minor($amount) < $minor($price->price()->amount())) {
            throw new \CeibaAse\WebhookManagement\Domain\PaymentVerificationException(
                sprintf('Paid amount %s %s is lower than the plan price.', $amount, $currency));
        }

        $now = new \DateTimeImmutable();
        $end = $subscription->currentPeriodEnd();

        return self::processEvent(\CeibaAse\Infrastructure\Payments\ManualAdapter::PROVIDER, 'RENEWAL_PAYMENT', [
            'external_subscription_id' => $subscription->externalSubscriptionId(),
            'external_client_id'       => $subscription->externalClientId(),
            'gateway_id'               => $subscription->gatewayId()->uuid(),
            'external_transaction_id'  => $reference,
            'amount'                   => $amount,
            'currency'                 => $currency,
            'period_start'             => ($end !== null && $end > $now ? $end : $now)->format(DATE_ATOM),
            'status'                   => 'paid',
        ], 'manual_renewal_' . ($idempotencyKey ?? $subscriptionId . '_' . $reference));
    }

    private function assertManualGateway(EntityId $gatewayId): void
    {
        $gateway = $this->gatewayRepo->findById($gatewayId);
        if (!$gateway || $gateway->provider() !== \CeibaAse\Infrastructure\Payments\ManualAdapter::PROVIDER) {
            throw new \CeibaAse\WebhookManagement\Domain\PaymentVerificationException('Only manual-gateway orders can be confirmed by hand.');
        }
    }

    /**
     * Process a normalized event (already validated).
     */
    public static function processEvent(string $provider, string $action, array $data, string $externalId): bool
    {
        $event = new \CeibaAse\WebhookManagement\Domain\WebhookEvent(
            action: $action,
            data: $data,
            externalId: $externalId,
            provider: $provider,
            rawPayload: $data
        );

        $manager = self::getInstance();
        $useCase = new \CeibaAse\WebhookManagement\Application\ProcessWebhookUseCase(
            $manager->orderRepo,
            $manager->subscriptionRepo,
            $manager->invoiceRepo,
            $manager->logRepo,
            $manager->planPriceRepo,
            $manager->planRepo,
            $manager->gatewayRepo
        );

        return $useCase->execute($event);
    }

    /**
     * Get the mapped gateway customer ID for a client.
     */
    public static function getGatewayCustomerId(string $clientId, string $provider): ?string
    {
        $row = \CeibaAse\Shared\Infrastructure\CeibaInstance::get()
            ->query(\CeibaAse\Infrastructure\Persistence\TableNames::CUSTOMERS)
            ->where(['client_id' => $clientId, 'gateway_provider' => $provider])
            ->first();

        return $row ? $row['gateway_customer_id'] : null;
    }

    /**
     * Save the mapped gateway customer ID for a client.
     */
    public static function saveGatewayCustomerId(string $clientId, string $provider, string $gatewayCustomerId): void
    {
        $db = \CeibaAse\Shared\Infrastructure\CeibaInstance::get();
        $existing = self::getGatewayCustomerId($clientId, $provider);

        $data = [
            'client_id' => $clientId,
            'gateway_provider' => $provider,
            'gateway_customer_id' => $gatewayCustomerId,
            'updated_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ];

        if ($existing !== null) {
            $db->query(\CeibaAse\Infrastructure\Persistence\TableNames::CUSTOMERS)
                ->where(['client_id' => $clientId, 'gateway_provider' => $provider])
                ->update($data);
        } else {
            $data['created_at'] = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
            $db->query(\CeibaAse\Infrastructure\Persistence\TableNames::CUSTOMERS)->insert($data);
        }
    }
}
