<?php

namespace Tests\Feature\Api\Zaakiy;

use App\Models\Branch;
use App\Models\ZaakiyActionProposal;
use App\Models\ZaakiyMessage;
use App\Models\ZaakiyThread;
use App\Services\Zaakiy\Agent\ZaakiyToolRegistry;
use App\Services\Zaakiy\ZaakiyThreadAccess;
use App\Support\Branch\BranchContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ApiScenario;
use Tests\TestCase;

class ZaakiyAccessRegressionTest extends TestCase
{
    use ApiScenario, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedApiScenario();
        $this->actingAs($this->apiUser, 'web');
    }

    private function revoke(string $permission): void
    {
        $permissionId = DB::table('permissions')->where('key', $permission)->value('id');
        DB::table('role_permissions')->where('permission_id', $permissionId)->delete();
    }

    public function test_customer_lookup_counts_and_profiles_respect_customer_access(): void
    {
        $this->assignCustomerRole($this->branchA, $this->customerA, 'tenant');
        $this->revoke('customers.manage');
        $branch = new BranchContext;
        $branch->set(Branch::query()->findOrFail($this->branchA));
        $registry = app(ZaakiyToolRegistry::class);

        $lookup = $registry->execute('lookup_entities', ['query' => 'A-001', 'entity_type' => 'tenant'], $this->apiUser, $branch);
        $this->assertSame([], $lookup->modelPayload['matches']);
        foreach ([
            'get_customer_counts' => [],
            'get_tenant_360' => ['tenant_id' => $this->customerA],
            'get_owner_360' => ['owner_id' => $this->customerA],
        ] as $tool => $args) {
            $this->assertSame('FORBIDDEN', $registry->execute($tool, $args, $this->apiUser, $branch)->errorCode);
        }
    }

    public function test_revoked_permissions_block_history_and_continuation(): void
    {
        $access = app(ZaakiyThreadAccess::class);
        $thread = new ZaakiyThread;
        $thread->forceFill([
            'uuid' => (string) Str::uuid(),
            'branch_id' => $this->branchA,
            'user_id' => $this->apiUser->id,
            'title' => 'Financial summary',
            'access_permissions' => $access->permissions($this->apiUser, $this->branchA),
        ])->save();
        (new ZaakiyMessage)->forceFill([
            'branch_id' => $this->branchA,
            'thread_id' => $thread->id,
            'role' => 'model',
            'content' => 'Financial summary',
        ])->save();

        $this->revoke('accounts.view');
        $this->branchRequest()->getJson('/api/v1/ai/zaakiy/threads')->assertOk()->assertJsonCount(0, 'data');
        $this->branchRequest()->getJson('/api/v1/ai/zaakiy/threads/'.$thread->uuid)->assertForbidden();
        $this->branchRequest()->postJson('/api/v1/ai/zaakiy/chat', [
            'message' => 'Continue',
            'thread_id' => $thread->uuid,
        ])->assertForbidden();
        $this->branchRequest()->deleteJson('/api/v1/ai/zaakiy/threads/'.$thread->uuid)->assertNoContent();
    }

    public function test_legacy_history_requires_all_current_permissions(): void
    {
        $thread = new ZaakiyThread;
        $thread->forceFill([
            'uuid' => (string) Str::uuid(),
            'branch_id' => $this->branchA,
            'user_id' => $this->apiUser->id,
            'title' => 'Legacy',
        ])->save();

        $this->branchRequest()->getJson('/api/v1/ai/zaakiy/threads/'.$thread->uuid)->assertOk();
        $this->revoke('accounts.view');
        $this->branchRequest()->getJson('/api/v1/ai/zaakiy/threads/'.$thread->uuid)->assertForbidden();
    }

    public function test_history_restores_current_proposal_status(): void
    {
        $thread = (new ZaakiyThread)->forceFill([
            'uuid' => (string) Str::uuid(),
            'branch_id' => $this->branchA,
            'user_id' => $this->apiUser->id,
            'title' => 'Proposal',
            'access_permissions' => app(ZaakiyThreadAccess::class)->permissions($this->apiUser, $this->branchA),
        ]);
        $thread->save();
        $uuid = (string) Str::uuid();
        $message = (new ZaakiyMessage)->forceFill([
            'branch_id' => $this->branchA,
            'thread_id' => $thread->id,
            'role' => 'model',
            'content' => 'Review proposal',
            'blocks_json' => [['event' => 'action_proposal', 'data' => ['proposal_id' => $uuid, 'status' => 'pending']]],
        ]);
        $message->save();
        (new ZaakiyActionProposal)->forceFill([
            'uuid' => $uuid,
            'branch_id' => $this->branchA,
            'user_id' => $this->apiUser->id,
            'thread_id' => $thread->id,
            'message_id' => $message->id,
            'action_type' => 'create_work_order',
            'summary_text' => 'Work order',
            'payload_json' => [],
            'required_permission' => 'maintenance.manage',
            'idempotency_key' => 'test-'.$uuid,
            'status' => 'executed',
            'expires_at' => now()->addMinutes(15),
        ])->save();

        $this->branchRequest()->getJson('/api/v1/ai/zaakiy/threads/'.$thread->uuid)
            ->assertOk()
            ->assertJsonPath('data.messages.0.blocks.0.data.status', 'executed');
    }
}
