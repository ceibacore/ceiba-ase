<?php

declare(strict_types=1);

namespace CeibaAse\Tests\Integration\Payments;

use CeibaAse\AseManager;
use CeibaAse\Tests\Support\WithPaidSubscription;
use PHPUnit\Framework\TestCase;

/** What each provider notice does to a scheduled cancellation. */
final class CancellationNoticesTest extends TestCase
{
    use WithPaidSubscription;

    public function test_the_end_of_a_scheduled_cancellation_is_not_immediate_and_is_applied_once(): void
    {
        AseManager::cancelSubscription('42', $this->subscription());
        $scheduledAt = $this->row()['canceled_at'];
        $this->notice('SUBSCRIPTION_CANCELED');
        $this->notice('SUBSCRIPTION_CANCELED');

        $this->assertCount(1, $this->ended, 'A repeated notice is ignored.');
        $this->assertFalse($this->ended[0]['immediate']);
        $this->assertSame(['canceled', $scheduledAt], [$this->row()['status'], $this->row()['canceled_at']]);
    }

    public function test_a_cancellation_made_at_the_provider_is_immediate(): void
    {
        $this->subscription();
        $this->notice('SUBSCRIPTION_CANCELED');
        $this->assertTrue($this->ended[0]['immediate']);
    }

    public function test_a_failed_charge_or_a_late_renewal_notice_keeps_the_cancellation(): void
    {
        AseManager::cancelSubscription('42', $this->subscription());
        $this->notice('PAYMENT_FAILED', [], 'evt_1');
        $this->assertSame('past_due', $this->row()['status']);
        $this->assertNotNull($this->row()['canceled_at']);
        $this->notice('RENEWAL_PAYMENT', ['amount' => 100.0], 'evt_2');
        $this->assertNotNull($this->row()['canceled_at']);

        $this->notice('SUBSCRIPTION_CANCELED', [], 'evt_3');
        $this->assertFalse($this->ended[0]['immediate']);
    }

    public function test_a_transfer_for_the_next_period_undoes_the_cancellation(): void
    {
        $id = $this->subscription('manual');
        AseManager::cancelSubscription('42', $id);
        AseManager::renewManualSubscription($id, 'TRX-2', 100.00, 'k');
        $this->assertNull($this->row()['canceled_at']);
    }

    public function test_changes_made_in_stripe_are_recorded(): void
    {
        $this->subscription();
        $this->notice('SUBSCRIPTION_UPDATED', ['new_status' => 'active', 'cancel_scheduled' => true], 'evt_1');
        $this->assertNotNull($this->row()['canceled_at']);
        $this->notice('SUBSCRIPTION_UPDATED', ['new_status' => 'active', 'cancel_scheduled' => null], 'evt_2');
        $this->assertNotNull($this->row()['canceled_at'], 'An update about something else keeps it.');
        $this->notice('SUBSCRIPTION_UPDATED', ['new_status' => 'active', 'cancel_scheduled' => false], 'evt_3');
        $this->assertNull($this->row()['canceled_at']);
    }
}
