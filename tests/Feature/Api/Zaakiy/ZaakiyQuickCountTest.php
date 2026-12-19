<?php

namespace Tests\Feature\Api\Zaakiy;

use App\Services\Zaakiy\Agent\CustomerCountQuickAnswer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\ApiScenario;
use Tests\TestCase;

class ZaakiyQuickCountTest extends TestCase
{
    use ApiScenario, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedApiScenario();
        $this->actingAs($this->apiUser, 'web');
        Config::set('services.zaakiy.agentic_enabled', true);
        Http::preventStrayRequests();
        Http::fake();
    }

    public function test_simple_count_uses_verified_branch_data_without_ai(): void
    {
        $this->customer($this->branchA, 'COUNT-A');
        $this->customer($this->branchB, 'COUNT-B');
        $expected = DB::table('customers')->where('branch_id', $this->branchA)->whereNull('deleted_at')->count();

        $stream = $this->branchRequest()->postJson('/api/v1/ai/zaakiy/chat', [
            'message' => 'How many customers are there?',
        ])->assertOk()->streamedContent();

        $this->assertStringContainsString($expected.' customers in the active branch.', $stream);
        $this->assertDatabaseHas('zaakiy_tool_runs', ['tool_name' => 'get_customer_counts', 'status' => 'ok']);
        $this->assertDatabaseHas('zaakiy_messages', ['role' => 'model', 'content' => $expected.' customers in the active branch.', 'model' => 'local']);
        Http::assertNothingSent();
    }

    public function test_count_still_requires_customer_permission(): void
    {
        $permission = DB::table('permissions')->where('key', 'customers.manage')->value('id');
        DB::table('role_permissions')->where('permission_id', $permission)->delete();

        $stream = $this->branchRequest()->postJson('/api/v1/ai/zaakiy/chat', [
            'message' => 'How many owners?',
        ])->assertOk()->streamedContent();

        $this->assertStringContainsString('You do not have permission to view customer counts.', $stream);
        $this->assertDatabaseHas('zaakiy_tool_runs', ['tool_name' => 'get_customer_counts', 'error_code' => 'FORBIDDEN']);
        Http::assertNothingSent();
    }

    public function test_only_complete_unfiltered_count_requests_match(): void
    {
        $this->assertSame('active_tenants', CustomerCountQuickAnswer::metric('Show active tenant count'));
        $this->assertSame('total_customers', CustomerCountQuickAnswer::metric('How many customers do we have?'));
        $this->assertSame('vendors', CustomerCountQuickAnswer::metric('Count of vendors') ?? CustomerCountQuickAnswer::metric('Show count of vendors'));
        foreach ([
            'How many customers last month?',
            'How many owners and tenants?',
            'How many active customers in Dubai?',
            'How many customers and what is their balance?',
            'How many customers did we add?',
        ] as $message) {
            $this->assertNull(CustomerCountQuickAnswer::metric($message));
        }
        $this->assertNull(CustomerCountQuickAnswer::format('owners', []));
    }
}
