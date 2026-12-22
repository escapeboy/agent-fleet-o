<?php

namespace Tests\Feature\Mcp;

use App\Domain\Shared\Models\Team;
use App\Mcp\Tools\Admin\AdminBillingRefundTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Mcp\Request;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\HttpClient\CurlClient;
use Tests\TestCase;

class AdminBillingRefundToolTest extends TestCase
{
    use RefreshDatabase;

    /** Stripe's HTTP client replaced by one that records the request and answers like a created refund. */
    private object $stripe;

    protected function setUp(): void
    {
        // stripe-php comes with Cashier, which only the Cloud edition installs. Skip before the base test case has
        // opened its database transaction.
        if (! class_exists(ApiRequestor::class)) {
            $this->markTestSkipped('stripe/stripe-php is not installed in this edition.');
        }

        parent::setUp();

        config(['cashier.secret' => 'sk_test_fake']);

        $this->stripe = new class implements ClientInterface
        {
            /** @var array<string, mixed> */
            public array $params = [];

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                $this->params = (array) $params;

                return [json_encode(['id' => 're_1', 'object' => 'refund', 'amount' => 800, 'status' => 'succeeded', 'reason' => 'requested_by_customer']), 200, []];
            }
        };
        ApiRequestor::setHttpClient($this->stripe);
    }

    protected function tearDown(): void
    {
        if (class_exists(ApiRequestor::class)) {
            ApiRequestor::setHttpClient(CurlClient::instance());
        }

        parent::tearDown();
    }

    public function test_the_refund_names_the_administrator_who_issued_it(): void
    {
        $admin = User::factory()->create();
        // The Cloud edition lets only super admins refund; the column does not exist in the Community edition.
        if (Schema::hasColumn('users', 'is_super_admin')) {
            User::where('id', $admin->id)->update(['is_super_admin' => true]);
            $admin = $admin->fresh();
        }
        $team = Team::create(['name' => 'Refund Team', 'slug' => 'refund-team', 'owner_id' => $admin->id, 'settings' => []]);
        $team->forceFill(['stripe_id' => 'cus_refund'])->save();
        $this->actingAs($admin);

        $response = app(AdminBillingRefundTool::class)->handle(new Request([
            'team_id' => $team->id,
            'payment_intent_id' => 'pi_refund',
            'amount_cents' => 800,
        ]));

        $this->assertStringContainsString('re_1', (string) $response->content());
        $this->assertSame('pi_refund', $this->stripe->params['payment_intent']);
        $this->assertSame(800, $this->stripe->params['amount']);
        $this->assertSame(['admin_user_id' => (string) $admin->id], $this->stripe->params['metadata']);
    }
}
