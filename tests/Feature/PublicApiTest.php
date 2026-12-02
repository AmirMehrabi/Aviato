<?php

namespace Tests\Feature;

use App\Jobs\ProcessVmOperation;
use App\Models\AppSetting;
use App\Models\Customer;
use App\Models\ProjectMember;
use App\Models\ProxmoxServer;
use App\Models\VirtualMachine;
use App\Services\NetworkBillingPolicyService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\FundsCustomerWallet;
use Tests\TestCase;

class PublicApiTest extends TestCase
{
    use FundsCustomerWallet, RefreshDatabase;

    public function test_customer_can_create_and_revoke_an_api_key(): void
    {
        $customer = Customer::factory()->create();

        $this->actingAs($customer, 'customer');
        $response = $this->post('https://cp.localhost/profile/api-tokens', ['name' => 'Monitoring']);

        $response->assertRedirect();
        $response->assertSessionHas('api_token');
        $this->assertDatabaseHas('personal_access_tokens', ['tokenable_id' => $customer->id, 'name' => 'Monitoring']);

        $token = $customer->tokens()->firstOrFail();
        $this->delete('https://cp.localhost/profile/api-tokens/'.$token->id)->assertRedirect();
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->id]);
    }

    public function test_api_can_read_project_wallet_and_transactions(): void
    {
        $customer = Customer::factory()->create();
        $customer->wallet()->update(['balance' => 0]);
        $project = $customer->ensureDefaultProject();
        $token = $customer->createToken('Test client', ['wallet:read'])->plainTextToken;

        app(WalletService::class)->credit($customer, 250000, 'Test credit', metadata: ['project_id' => $project->id]);

        $response = $this->withToken($token)->getJson('/api/v1/projects/'.$project->uuid.'/wallet');
        $response->assertOk()->assertJsonPath('data.balance', 250000)->assertHeader('X-Request-Id');

        $response = $this->withToken($token)->getJson('/api/v1/projects/'.$project->uuid.'/wallet/transactions');
        $response->assertOk()->assertJsonPath('data.0.description', 'Test credit');
        $this->withToken($token)->getJson('/api/v1/projects/'.$project->uuid.'/wallet/transactions/'.$response->json('data.0.id'))
            ->assertOk()
            ->assertJsonPath('data.description', 'Test credit')
            ->assertJsonPath('data.id', $response->json('data.0.id'));
        $this->assertDatabaseHas('api_request_logs', ['customer_id' => $customer->id, 'status_code' => 200]);
    }

    public function test_api_transaction_detail_respects_project_and_owner_wallet_visibility(): void
    {
        $customer = Customer::factory()->create();
        $project = $customer->ensureDefaultProject();
        $otherProject = $customer->ownedProjects()->create(['name' => 'Other Project']);
        $otherProject->members()->create(['customer_id' => $customer->id, 'role' => ProjectMember::ROLE_OWNER]);
        $otherCustomer = Customer::factory()->create();
        $token = $customer->createToken('Test client', ['wallet:read'])->plainTextToken;
        $wallets = app(WalletService::class);

        $ownerTransaction = $wallets->credit($customer, 100000, 'Owner-level credit');
        $projectTransaction = $wallets->charge($customer, 10000, 'Project charge', metadata: ['project_id' => $project->id]);
        $otherProjectTransaction = $wallets->charge($customer, 5000, 'Other project charge', metadata: ['project_id' => $otherProject->id]);
        $otherCustomerTransaction = $wallets->credit($otherCustomer, 1000, 'Another customer');

        $this->withToken($token)->getJson('/api/v1/projects/'.$project->uuid.'/wallet/transactions/'.$ownerTransaction->id)
            ->assertOk()
            ->assertJsonPath('data.description', 'Owner-level credit');
        $this->withToken($token)->getJson('/api/v1/projects/'.$project->uuid.'/wallet/transactions/'.$projectTransaction->id)
            ->assertOk()
            ->assertJsonPath('data.description', 'Project charge');
        $this->withToken($token)->getJson('/api/v1/projects/'.$project->uuid.'/wallet/transactions/'.$otherProjectTransaction->id)
            ->assertNotFound()
            ->assertJsonPath('error.code', 'transaction_not_found');
        $this->withToken($token)->getJson('/api/v1/projects/'.$project->uuid.'/wallet/transactions/'.$otherCustomerTransaction->id)
            ->assertNotFound()
            ->assertJsonPath('error.code', 'transaction_not_found');
        $this->withToken($token)->getJson('/api/v1/projects/'.$project->uuid.'/wallet/transactions/999999')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'transaction_not_found');
        $this->withToken($token)->getJson('/api/v1/projects/'.$project->uuid.'/wallet/transactions/not-a-number')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'transaction_not_found');
    }

    public function test_api_rejects_another_project_and_invalid_query(): void
    {
        $customer = Customer::factory()->create();
        $other = Customer::factory()->create();
        $token = $customer->createToken('Test client', ['wallet:read'])->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/projects/'.$other->ensureDefaultProject()->uuid.'/wallet')
            ->assertForbidden()->assertJsonPath('error.code', 'project_forbidden');

        $this->withToken($token)->getJson('/api/v1/projects/'.$customer->ensureDefaultProject()->uuid.'/wallet/transactions?per_page=101')
            ->assertUnprocessable()->assertJsonPath('error.code', 'validation_error');
    }

    public function test_api_requires_a_bearer_token_and_logs_the_failure(): void
    {
        $project = Customer::factory()->create()->ensureDefaultProject();

        $this->getJson('/api/v1/projects/'.$project->uuid.'/wallet')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'unauthenticated');

        $this->assertDatabaseHas('api_request_logs', ['status_code' => 401, 'failure_type' => 'authentication']);
    }

    public function test_vm_api_uses_separate_abilities_and_project_scope(): void
    {
        $customer = Customer::factory()->create();
        $project = $customer->ensureDefaultProject();
        $readToken = $customer->createToken('VM reader', ['vm:read'])->plainTextToken;

        $this->withToken($readToken)->getJson('/api/v1/projects/'.$project->uuid.'/virtual-machines/options')
            ->assertOk()
            ->assertJsonStructure(['data' => ['locations', 'images', 'bundles', 'wallet', 'quota', 'can_create'], 'meta' => ['request_id']]);
        $this->withToken($readToken)->getJson('/api/v1/projects/'.$project->uuid.'/virtual-machines')
            ->assertOk()
            ->assertJsonStructure(['data', 'links', 'meta']);
        Sanctum::actingAs($customer, ['vm:create']);
        $this->getJson('/api/v1/projects/'.$project->uuid.'/virtual-machines')
            ->assertForbidden();
    }

    public function test_vm_options_exposes_stable_owner_quota_blocking_code(): void
    {
        AppSetting::setValue(AppSetting::CUSTOMER_UNVERIFIED_VM_LIMIT, 0, 'integer', 'customer');

        $customer = Customer::factory()->create();
        $project = $customer->ensureDefaultProject();
        $token = $customer->createToken('VM reader', ['vm:read'])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/projects/'.$project->uuid.'/virtual-machines/options')
            ->assertOk()
            ->assertJsonPath('data.can_create', false)
            ->assertJsonPath('data.blocking_code', 'owner_verification_required')
            ->assertJsonPath('data.quota.blocking_code', 'owner_verification_required')
            ->assertJsonPath('data.blocking_reason', 'تأیید کد ملی مالک فضای کاری برای ساخت ماشین مجازی بیشتر لازم است.');
    }

    public function test_vm_list_and_detail_never_expose_passwords_or_cross_project_records(): void
    {
        $customer = Customer::factory()->create();
        $project = $customer->ensureDefaultProject();
        $otherProject = Customer::factory()->create()->ensureDefaultProject();
        $vm = VirtualMachine::create([
            'customer_id' => $customer->id, 'project_id' => $project->id, 'name' => 'VM-1', 'display_name' => 'Public VM',
            'provider' => VirtualMachine::PROVIDER_HETZNER, 'cpu_cores' => 1, 'ram_gb' => 1, 'disk_gb' => 10,
            'status' => VirtualMachine::STATUS_STOPPED, 'provisioning_status' => VirtualMachine::PROVISION_READY,
            'login_username' => 'root', 'login_password' => 'do-not-return',
        ]);
        $otherVm = VirtualMachine::create([
            'customer_id' => $otherProject->owner_customer_id, 'project_id' => $otherProject->id, 'name' => 'VM-2',
            'provider' => VirtualMachine::PROVIDER_HETZNER, 'cpu_cores' => 1, 'ram_gb' => 1, 'disk_gb' => 10,
            'status' => VirtualMachine::STATUS_STOPPED, 'provisioning_status' => VirtualMachine::PROVISION_READY,
        ]);
        $token = $customer->createToken('VM reader', ['vm:read'])->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/projects/'.$project->uuid.'/virtual-machines')
            ->assertOk()->assertJsonPath('data.0.uuid', $vm->uuid)->assertJsonMissing(['login_password' => 'do-not-return']);
        $this->withToken($token)->getJson('/api/v1/projects/'.$project->uuid.'/virtual-machines/'.$vm->uuid)
            ->assertOk()->assertJsonMissing(['login_password' => 'do-not-return']);
        $this->withToken($token)->getJson('/api/v1/projects/'.$project->uuid.'/virtual-machines/'.$otherVm->uuid)
            ->assertNotFound();
    }

    public function test_project_discovery_and_traffic_use_project_membership_and_current_quota(): void
    {
        $this->travelTo(now('Asia/Tehran')->setDate(2026, 12, 2)->setTime(12, 0));
        config(['network-billing.jalali_from' => '2026-12-01']);
        $customer = Customer::factory()->create();
        $project = $customer->ensureDefaultProject();
        $otherProject = Customer::factory()->create()->ensureDefaultProject();
        $vm = VirtualMachine::create([
            'customer_id' => $customer->id, 'project_id' => $project->id, 'name' => 'Metered VM',
            'cpu_cores' => 1, 'ram_gb' => 1, 'disk_gb' => 10,
            'network_accounting_enabled_override' => true, 'network_included_bytes_monthly_override' => 322122547200,
        ]);
        $path = '/api/v1/projects/'.$project->uuid.'/virtual-machines/'.$vm->uuid.'/network-usage';

        Sanctum::actingAs($customer, ['vm:read']);
        $this->getJson('/api/v1/projects')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.uuid', $project->uuid)->assertJsonPath('data.0.can_manage_vms', true);
        $this->getJson($path)->assertOk()
            ->assertJsonPath('data.period_recorded', false)
            ->assertJsonPath('data.current_period.calendar', 'transition')
            ->assertJsonPath('data.current_period.ends_at', '2026-12-21T20:30:00+00:00')
            ->assertJsonPath('data.current_period.remaining_bytes', 322122547200);
        $this->assertDatabaseCount('vm_network_billing_periods', 0);

        $period = app(NetworkBillingPolicyService::class)->periodFor($vm, now());
        $period->update(['rated_bytes' => 322122547201, 'billable_bytes' => 1]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.period_recorded', true)
            ->assertJsonPath('data.current_period.remaining_bytes', 0);
        $this->getJson($path.'/periods')->assertOk()->assertJsonPath('data.0.billable_bytes', 1);
        $this->getJson(str_replace($project->uuid, $otherProject->uuid, $path))
            ->assertNotFound()->assertJsonPath('error.code', 'not_found');
    }

    public function test_power_requests_are_scoped_and_can_be_replayed_without_requeueing(): void
    {
        Queue::fake();
        $customer = Customer::factory()->create();
        $project = $customer->ensureDefaultProject();
        app(WalletService::class)->credit($customer, 250000, 'Test credit');
        $host = ProxmoxServer::create(['name' => 'PVE', 'host' => 'pve.local', 'port' => 8006, 'username' => 'root', 'realm' => 'pam', 'is_active' => true]);
        $vm = VirtualMachine::create([
            'customer_id' => $customer->id, 'project_id' => $project->id, 'name' => 'Running VM',
            'cpu_cores' => 1, 'ram_gb' => 1, 'disk_gb' => 10,
            'provider' => VirtualMachine::PROVIDER_PROXMOX, 'proxmox_server_id' => $host->id, 'node' => 'pve', 'vmid' => 303,
            'status' => VirtualMachine::STATUS_RUNNING, 'provisioning_status' => VirtualMachine::PROVISION_READY,
        ]);
        $path = '/api/v1/projects/'.$project->uuid.'/virtual-machines/'.$vm->uuid.'/operations';
        $body = ['action' => 'restart', 'power_generation' => 0];
        $headers = ['Idempotency-Key' => 'test-restart'];

        Sanctum::actingAs($customer, ['vm:read']);
        $this->postJson($path, $body, $headers)->assertForbidden()->assertJsonPath('error.code', 'forbidden');

        Sanctum::actingAs($customer, ['vm:read', 'vm:operate']);
        $this->postJson($path, $body)->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
        $response = $this->postJson($path, $body, $headers)->assertAccepted()->assertJsonPath('data.status', 'queued');
        $id = $response->json('data.id');
        $response->assertHeader('Location', url($path.'/'.$id));
        $this->postJson($path, $body, $headers)->assertAccepted()->assertJsonPath('data.id', $id);
        $this->postJson($path, array_replace($body, ['power_generation' => 1]), $headers)
            ->assertConflict()->assertJsonPath('error.code', 'conflict');
        $this->getJson($path.'/'.$id)->assertOk()->assertJsonPath('data.id', $id);

        Queue::assertPushed(ProcessVmOperation::class, 1);
    }

    public function test_public_api_documentation_is_available_to_guests(): void
    {
        $this->get('/api-docs')
            ->assertOk()
            ->assertSee('AVIATO API')
            ->assertSee('/projects/{project_uuid}/wallet')
            ->assertSee('/projects/{project_uuid}/wallet/transactions')
            ->assertSee('/projects/{project_uuid}/wallet/transactions/{transaction}')
            ->assertDontSee('s3-overview')
            ->assertDontSee('YOUR_ACCESS_KEY_ID')
            ->assertSee('/network-usage/periods')
            ->assertSee('Idempotency-Key')
            ->assertSee('YOUR_PROJECT_UUID')
            ->assertSee('Get remaining balance')
            ->assertSee('List transactions')
            ->assertSee('Get one transaction')
            ->assertSee('JavaScript')
            ->assertSee('Copied ✓')
            ->assertSee('api-docs-code')
            ->assertDontSee('+  -H');
    }
}
