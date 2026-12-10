<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PDOException;
use Tests\TestCase;

class MalformedUuidNotFoundTest extends TestCase
{
    use RefreshDatabase;

    public function test_web_route_renders_404_for_malformed_uuid(): void
    {
        Route::middleware('web')->get('/__test/malformed-uuid', fn () => throw $this->uuidQueryException());

        $this->get('/__test/malformed-uuid')->assertNotFound();
    }

    public function test_api_route_returns_not_found_envelope_for_malformed_uuid(): void
    {
        Route::prefix('api/v1')->get('/__test/malformed-uuid', fn () => throw $this->uuidQueryException());

        $this->getJson('/api/v1/__test/malformed-uuid')
            ->assertNotFound()
            ->assertExactJson([
                'message' => 'The requested resource was not found.',
                'error' => 'not_found',
            ]);
    }

    public function test_api_route_keeps_500_for_other_invalid_text_representation(): void
    {
        Route::prefix('api/v1')->get('/__test/malformed-integer', fn () => throw $this->queryException(
            'ERROR:  invalid input syntax for type integer: "abc"',
        ));

        $this->getJson('/api/v1/__test/malformed-integer')
            ->assertStatus(500)
            ->assertJsonPath('error', 'server_error');
    }

    private function uuidQueryException(): QueryException
    {
        return $this->queryException('ERROR:  invalid input syntax for type uuid: "none"');
    }

    private function queryException(string $detail): QueryException
    {
        $pdo = new PDOException("SQLSTATE[22P02]: Invalid text representation: 7 {$detail}");
        $pdo->errorInfo = ['22P02', 7, $detail];

        return new QueryException('pgsql', 'select * from agents where id = ?', ['none'], $pdo);
    }
}
