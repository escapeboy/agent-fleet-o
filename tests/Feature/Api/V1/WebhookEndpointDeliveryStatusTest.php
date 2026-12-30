<?php

namespace Tests\Feature\Api\V1;

use App\Domain\Webhook\Models\WebhookEndpoint;

class WebhookEndpointDeliveryStatusTest extends ApiTestCase
{
    private function endpoint(string $name): WebhookEndpoint
    {
        return WebhookEndpoint::create([
            'team_id' => $this->team->id,
            'name' => $name,
            'url' => 'https://partner.test/webhook',
            'events' => ['*'],
            'is_active' => true,
        ]);
    }

    private function failedEndpoint(): WebhookEndpoint
    {
        $endpoint = $this->endpoint('A failing');
        $endpoint->forceFill([
            'failure_count' => 2,
            'last_delivery_status' => 'failed',
            'last_delivery_error' => 'HTTP 500 Internal Server Error',
            'last_delivery_at' => '2026-01-02 03:04:05',
        ])->save();

        return $endpoint;
    }

    public function test_show_returns_the_delivery_result(): void
    {
        $endpoint = $this->failedEndpoint();

        $this->actingAsApiUser()->getJson('/api/v1/webhooks/'.$endpoint->id)
            ->assertOk()
            ->assertJsonPath('data.last_delivery_status', 'failed')
            ->assertJsonPath('data.last_delivery_error', 'HTTP 500 Internal Server Error')
            ->assertJsonPath('data.last_delivery_at', '2026-01-02T03:04:05.000000Z')
            ->assertJsonPath('data.failure_count', 2);
    }

    public function test_list_returns_the_delivery_result_with_nulls_when_there_is_none(): void
    {
        $this->failedEndpoint();
        $new = $this->endpoint('B new');

        $response = $this->actingAsApiUser()->getJson('/api/v1/webhooks')->assertOk();
        $rows = collect($response->json('data'))->keyBy('name');

        $this->assertSame('failed', $rows['A failing']['last_delivery_status']);
        $this->assertSame('HTTP 500 Internal Server Error', $rows['A failing']['last_delivery_error']);
        $this->assertSame('2026-01-02T03:04:05.000000Z', $rows['A failing']['last_delivery_at']);
        $this->assertSame(2, $rows['A failing']['failure_count']);

        $this->actingAsApiUser()->getJson('/api/v1/webhooks/'.$new->id)
            ->assertOk()
            ->assertJsonPath('data.failure_count', 0);

        foreach (['last_delivery_status', 'last_delivery_error', 'last_delivery_at'] as $field) {
            $this->assertArrayHasKey($field, $rows['B new']);
            $this->assertNull($rows['B new'][$field]);
        }
    }
}
