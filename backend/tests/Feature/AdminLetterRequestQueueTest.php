<?php

namespace Tests\Feature;

use App\Http\Middleware\ApiTokenAuth;
use App\Models\User;
use Tests\TestCase;

class AdminLetterRequestQueueTest extends TestCase
{
    public function test_queue_requires_a_bearer_token(): void
    {
        $this->getJson('/api/admin/letter-requests')->assertUnauthorized();
    }

    public function test_employee_role_cannot_read_queue(): void
    {
        $this->withoutMiddleware(ApiTokenAuth::class);
        $this->actingAs(new User(['role' => 'employee']));
        $this->getJson('/api/admin/letter-requests')->assertForbidden();
    }

    public function test_invalid_filters_are_rejected_before_querying_mongodb(): void
    {
        $this->withoutMiddleware(ApiTokenAuth::class);
        $this->actingAs(new User(['role' => 'admin']));
        $this->getJson('/api/admin/letter-requests?status=invalid&per_page=51&page=0&from_date=2026-10-09&to_date=2026-10-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status', 'per_page', 'page', 'to_date']);
    }
}
