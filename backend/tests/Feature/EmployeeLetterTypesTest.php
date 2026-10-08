<?php

namespace Tests\Feature;

use App\Http\Middleware\ApiTokenAuth;
use App\Models\User;
use Tests\TestCase;

class EmployeeLetterTypesTest extends TestCase
{
    public function test_token_is_required(): void
    {
        $this->getJson('/api/employee/letter-types')->assertUnauthorized();
    }

    public function test_admin_role_is_forbidden(): void
    {
        $this->withoutMiddleware(ApiTokenAuth::class);
        $this->actingAs(new User(['role' => 'admin']));
        $this->getJson('/api/employee/letter-types')->assertForbidden();
    }

    public function test_missing_employee_category_exposes_no_templates(): void
    {
        $this->withoutMiddleware(ApiTokenAuth::class);
        $user = new User(['role' => 'employee']);
        $user->setRelation('employee', null);
        $this->actingAs($user);
        $this->getJson('/api/employee/letter-types')->assertOk()->assertExactJson(['data' => []]);
    }
}
