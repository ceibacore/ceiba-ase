<?php

declare(strict_types=1);

namespace CeibaAse\Tests\Unit\SharedAccount;

use CeibaAse\Shared\Infrastructure\AseConfig;
use CeibaAse\Tests\Support\SignsStripeNotices;
use CeibaAse\Tests\Support\WithPaidSubscription;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Two applications share one Stripe account: each one handles only the notices of its own sales (FEAT-069). */
final class SharedAccountNoticesTest extends TestCase
{
    use SignsStripeNotices;
    use WithPaidSubscription { setUp as private database; tearDown as private closeDatabase; }

    protected function setUp(): void
    {
        $this->database();
        $this->subscription();
        AseConfig::set(['ASE_APP' => 'core']);
    }

    protected function tearDown(): void
    {
        AseConfig::reset();
        $this->closeDatabase();
    }

    #[DataProvider('unknownNotices')]
    public function test_a_notice_of_the_other_application_is_accepted_and_leaves_nothing(string $type, array $object): void
    {
        $before = $this->stored();

        $this->assertTrue($this->deliver($type, self::tagged($object, 'campus')));
        $this->assertSame($before, $this->stored());
    }

    #[DataProvider('unknownNotices')]
    public function test_an_untagged_unknown_notice_is_accepted_and_kept_once_for_review(string $type, array $object): void
    {
        $before = $this->stored();

        $this->assertTrue($this->deliver($type, $object));
        $this->assertTrue($this->deliver($type, $object), 'Stripe may repeat a notice');

        $this->assertCount(1, $this->unmatched());
        $row = $this->unmatched()[0];
        $payload = json_decode($row['payload'], true);
        $this->assertSame(['stripe', null, 'evt_1'], [$payload['provider'], $payload['account_ref'], $payload['external_id']]);
        $this->assertStringNotContainsStringIgnoringCase('person', $row['payload'], 'No customer data');
        $this->assertSame(36, strlen($row['aggregate_id']), 'The column holds 36 characters');
        $after = $this->stored();
        unset($before['outbox_events'], $after['outbox_events']);
        $this->assertSame($before, $after, 'No transaction, invoice or change');
    }

    #[DataProvider('unknownNotices')]
    public function test_our_own_payments_that_cannot_be_applied_are_retried(string $type, array $object): void
    {
        $retried = in_array($type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded', 'invoice.payment_succeeded'], true);
        $log = $this->stored()['transactions_log'];
        try {
            $this->assertTrue($this->deliver($type, self::tagged($object, 'core')));
            $failed = false;
        } catch (\Exception $e) {
            $this->assertStringContainsString('not found', $e->getMessage());
            $failed = true;
        }

        $this->assertSame($retried, $failed);
        $this->assertCount($retried ? 0 : 1, $this->unmatched());
        $this->assertSame($log, $this->stored()['transactions_log']);
    }

    /** @return array<string, array{?string}> */
    public static function tags(): array
    {
        return ['without a tag' => [null], 'tagged as ours' => ['core'], 'tagged as the other one' => ['campus']];
    }

    #[DataProvider('tags')]
    public function test_a_sale_we_have_is_always_ours(?string $app): void
    {
        $invoice = ['id' => 'in_9', 'object' => 'invoice', 'subscription' => 'sub_1', 'billing_reason' => 'subscription_cycle', 'currency' => 'usd', 'amount_paid' => 10000,
            'lines' => ['data' => [['period' => ['start' => 1900000000, 'end' => 1902592000]]]]];
        $invoice = $app === null ? $invoice : self::tagged($invoice, $app);
        $invoices = count($this->stored()['invoices']);

        $this->assertTrue($this->deliver('invoice.payment_succeeded', $invoice));
        $this->assertTrue($this->deliver('invoice.payment_succeeded', $invoice));

        $this->assertSame(1902592000, (new \DateTimeImmutable($this->row()['current_period_end']))->getTimestamp());
        $this->assertCount($invoices + 1, $this->stored()['invoices'], 'Applied once');
        $this->assertSame([], $this->unmatched());
    }

    public function test_the_tag_is_read_from_every_shape_of_an_invoice(): void
    {
        [$type, $invoice] = self::unknownNotices()['renewal'];
        $metadata = ['metadata' => ['ase_app' => 'campus']];
        $before = $this->stored();
        foreach ([
            ['subscription_details' => $metadata],
            ['parent' => ['subscription_details' => $metadata + ['subscription' => 'sub_other']]],
            ['lines' => ['data' => [['metadata' => []], $metadata]]],
        ] as $i => $shape) {
            $this->assertTrue($this->deliver($type, $shape + $invoice, "evt_{$i}"));
        }
        $this->assertSame($before, $this->stored());
    }

    public function test_without_a_configured_application_no_notice_is_dropped_for_its_tag(): void
    {
        AseConfig::set(['ASE_APP' => null]);
        [$type, $object] = self::unknownNotices()['failed charge'];

        $this->assertTrue($this->deliver($type, self::tagged($object, 'campus')));
        $this->assertCount(1, $this->unmatched());
    }

    public function test_the_first_invoice_is_ignored_without_a_trace(): void
    {
        [$type, $invoice] = self::unknownNotices()['renewal'];
        $before = $this->stored();

        $this->assertTrue($this->deliver($type, ['billing_reason' => 'subscription_create'] + $invoice));
        $this->assertSame($before, $this->stored());
    }
}
