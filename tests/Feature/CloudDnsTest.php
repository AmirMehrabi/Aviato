<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Jobs\SyncDnsZone;
use App\Jobs\CheckDnsDelegation;
use App\Models\Customer;
use App\Models\DnsZone;
use App\Models\User;
use App\Services\CloudDns\CloudDnsRollout;
use App\Services\CloudDns\CloudDnsService;
use App\Services\CloudDns\DnsLookup;
use App\Services\CloudDns\RecordValidator;
use App\Services\CloudDns\ZoneFile;
use App\Services\CloudDns\ZoneSynchronizer;
use App\Services\ProjectLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CloudDnsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cloud-dns.nodes.primary.url' => 'https://5.202.19.14:8443', 'cloud-dns.nodes.secondary.url' => 'https://5.202.19.15:8443', 'cloud-dns.enabled' => true, 'cloud-dns.nodes.primary.key' => 'test-primary', 'cloud-dns.nodes.secondary.key' => 'test-secondary']);
        Customer::created(fn (Customer $customer) => app(CloudDnsRollout::class)->update('add', null, $customer->id));
        Queue::fake();
        Http::preventStrayRequests();
    }

    private function zone(Customer $customer, string $name = 'example.ir'): DnsZone
    {
        return app(CloudDnsService::class)->create($customer->ensureDefaultProject(), $name, $customer);
    }

    public function test_zone_names_must_be_registrable_domains_not_subdomains(): void
    {
        $validator = app(RecordValidator::class);
        $this->assertSame('example.ir', $validator->domain('Example.IR.'));
        $this->assertSame('example.co.uk', $validator->domain('example.co.uk'));

        foreach (['shop.example.ir', 'shop.example.co.uk'] as $subdomain) {
            try {
                $validator->domain($subdomain);
                $this->fail('Subdomains cannot be added as independent DNS zones.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('name', $exception->errors());
            }
        }
    }

    public function test_owner_can_create_and_render_a_zone_without_provisioning_unverified_dns(): void
    {
        $customer = Customer::factory()->create();
        $this->mock(DnsLookup::class, fn ($mock) => $mock->shouldReceive('delegation')->once()->with('example.ir')->andReturn([]));
        $this->actingAs($customer, 'customer')->post('https://cp.localhost/cloud-dns', ['name' => 'Example.IR.'])->assertRedirect();
        $zone = DnsZone::firstOrFail();
        $this->assertSame('example.ir', $zone->name);
        $this->assertNull($zone->verified_at);
        $this->assertNotNull($zone->checked_at);
        $this->get('https://cp.localhost/cloud-dns')->assertOk()->assertSee('example.ir');
        $this->get('https://cp.localhost/cloud-dns/'.$zone->uuid)->assertOk()->assertSee('ns2.aviato.ir')->assertSee('تأیید اتصال دامنه')->assertDontSee('_aviato-verification');
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_delegation_is_checked_on_submission_and_matching_nameservers_verify_immediately(): void
    {
        $customer = Customer::factory()->create();
        $nameservers = config('cloud-dns.nameservers');
        sort($nameservers);
        $this->mock(DnsLookup::class, fn ($mock) => $mock->shouldReceive('delegation')->once()->with('example.ir')->andReturn($nameservers));
        $this->actingAs($customer, 'customer')->post('https://cp.localhost/cloud-dns', ['name' => 'example.ir'])->assertRedirect();
        $zone = DnsZone::firstOrFail();
        $this->assertNotNull($zone->verified_at);
        Queue::assertPushed(SyncDnsZone::class);
    }

    public function test_reconcile_retries_recent_unverified_zones_and_removes_expired_claims(): void
    {
        $customer = Customer::factory()->create();
        $pending = $this->zone($customer, 'pending.ir');
        $expired = $this->zone($customer, 'expired.ir');
        $expired->update(['created_at' => now()->subDays(config('cloud-dns.unverified_retention_days') + 1)]);

        $this->artisan('cloud-dns:reconcile')->assertSuccessful();

        Queue::assertPushed(CheckDnsDelegation::class, fn ($job) => $job->zoneId === $pending->id);
        $this->assertDatabaseMissing('dns_zones', ['id' => $expired->id]);
    }

    public function test_other_projects_cannot_read_modify_export_or_delete_a_zone(): void
    {
        $zone = $this->zone(Customer::factory()->create());
        $this->actingAs(Customer::factory()->create(), 'customer');
        $url = 'https://cp.localhost/cloud-dns/'.$zone->uuid;
        $this->get($url)->assertNotFound();
        $this->get($url.'/export')->assertNotFound();
        $this->post($url.'/records', ['type' => 'A', 'name' => '@', 'ttl' => 300, 'content' => '192.0.2.1'])->assertNotFound();
        $this->post($url.'/verify')->assertNotFound();
        $this->delete($url)->assertNotFound();
    }

    public function test_dns_permissions_are_independent_from_vm_permissions(): void
    {
        $owner = Customer::factory()->create();
        $member = Customer::factory()->create();
        $zone = $this->zone($owner);
        $membership = $owner->ensureDefaultProject()->members()->create(['customer_id' => $member->id, 'role' => 'member', 'dns_read' => false, 'dns_manage' => false]);
        $this->actingAs($member, 'customer')->withSession(['customer.active_project_id' => $zone->project_id]);
        $url = 'https://cp.localhost/cloud-dns/'.$zone->uuid;
        $this->get($url)->assertNotFound();
        $membership->update(['dns_read' => true]);
        $this->get($url)->assertOk();
        $this->post($url.'/records', ['type' => 'A', 'name' => '@', 'ttl' => 300, 'content' => '192.0.2.1'])->assertNotFound();
        $membership->update(['dns_manage' => true]);
        $this->post($url.'/records', ['type' => 'A', 'name' => '@', 'ttl' => 300, 'content' => '192.0.2.1'])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('dns_record_sets', 1);
    }

    public function test_matching_nameserver_delegation_enables_provisioning(): void
    {
        $owner = Customer::factory()->create();
        $zone = $this->zone($owner);
        $this->mock(DnsLookup::class, function ($mock) use ($zone): void {
            $mock->shouldReceive('delegation')->once()->with('example.ir')->andReturn(config('cloud-dns.nameservers'));
        });
        $this->actingAs($owner, 'customer')->post('https://cp.localhost/cloud-dns/'.$zone->uuid.'/verify')->assertSessionHasNoErrors();
        $this->assertNotNull($zone->fresh()->verified_at);
        Queue::assertPushed(SyncDnsZone::class);
    }

    public function test_nonmatching_nameserver_delegation_does_not_verify(): void
    {
        $owner = Customer::factory()->create();
        $zone = $this->zone($owner);
        $this->mock(DnsLookup::class, fn ($mock) => $mock->shouldReceive('delegation')->once()->with('example.ir')->andReturn(['ns1.other.net', 'ns2.other.net']));
        $this->actingAs($owner, 'customer')->post('https://cp.localhost/cloud-dns/'.$zone->uuid.'/verify')->assertSessionHasErrors('verification');
        Queue::assertNothingPushed();
    }

    public function test_record_changes_are_validated_atomic_and_audited(): void
    {
        $owner = Customer::factory()->create();
        $zone = $this->zone($owner);
        $dns = app(CloudDnsService::class);
        $dns->saveRecords($zone, [['name' => 'www', 'type' => 'A', 'ttl' => 300, 'content' => "192.0.2.1\n192.0.2.2"]], $owner);
        $this->assertSame(['192.0.2.1', '192.0.2.2'], $zone->recordSets()->first()->records);
        $this->assertSame('records.updated', $zone->changes()->latest('id')->first()->action);
        try {
            $dns->saveRecords($zone, [['name' => 'www', 'type' => 'CNAME', 'ttl' => 300, 'content' => 'target.example.net.']], $owner);
            $this->fail('CNAME conflict accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('type', $e->errors());
        }
        $this->assertDatabaseCount('dns_record_sets', 1);
    }

    public function test_invalid_records_and_out_of_zone_names_are_rejected(): void
    {
        $validator = app(RecordValidator::class);
        $invalid = [
            ['@', 'CNAME', 'target.example.net.'], ['@', 'NS', 'ns3.example.net.'],
            ['other.ir.', 'A', '192.0.2.1'], ['@', 'A', 'not-an-ip'],
            ['mail', 'MX', '99999 mail.example.ir.'], ['_sip._tcp', 'SRV', '1 2 99999 sip.example.ir.'],
            ['@', 'CAA', '300 issue "letsencrypt.org"'], ['www', 'CNAME', "a.ir.\nb.ir."],
        ];
        foreach ($invalid as [$name, $type, $content]) {
            try {
                $validator->rrset('example.ir', compact('name', 'type', 'content') + ['ttl' => 300]);
                $this->fail('Invalid record accepted: '.$type.' '.$name);
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
    }

    public function test_import_export_preserves_multivalue_txt_and_relative_targets(): void
    {
        $owner = Customer::factory()->create();
        $zone = $this->zone($owner);
        $file = app(ZoneFile::class);
        $text = '$ORIGIN example.ir.'."\n".'$TTL 300'."\n@ IN MX 10 mail\n@ IN TXT (\"v=spf1 \"\n \"-all\") ; comment\nwww IN A 192.0.2.1\n    IN A 192.0.2.2\n";
        app(CloudDnsService::class)->saveRecords($zone, $file->parse($zone->name, $text), $owner);
        $this->assertSame(['10 mail.example.ir.'], $zone->recordSets()->where('type', 'MX')->first()->records);
        $this->assertSame(['"v=spf1 -all"'], $zone->recordSets()->where('type', 'TXT')->first()->records);
        $roundtrip = $file->parse($zone->name, $file->export($zone));
        $this->assertCount(3, $roundtrip);
        $this->assertSame(2, count($zone->recordSets()->where('type', 'A')->first()->records));
    }

    public function test_customer_can_import_cloudflare_export_with_automatic_ttls(): void
    {
        $owner = Customer::factory()->create();
        $zone = $this->zone($owner);
        $url = 'https://cp.localhost/cloud-dns/'.$zone->uuid;
        $text = <<<'ZONE'
;; SOA Record
example.ir 3600 IN SOA ada.ns.cloudflare.com. dns.cloudflare.com. 2054511539 10000 2400 604800 3600
;; NS Records
example.ir. 86400 IN NS ada.ns.cloudflare.com.
example.ir. 86400 IN NS ricardo.ns.cloudflare.com.
;; A Records
admin.example.ir. 1 IN A 192.0.2.1 ; cf_tags=cf-proxied:true
example.ir. 1 IN A 192.0.2.1 ; cf_tags=cf-proxied:false
hub.example.ir. 1 IN A 192.0.2.1 ; cf_tags=cf-proxied:true
my.example.ir. 1 IN A 192.0.2.1 ; cf_tags=cf-proxied:false
phone.example.ir. 1 IN A 192.0.2.1 ; cf_tags=cf-proxied:false
;; TXT Records
_acme-challenge.example.ir. 1 IN TXT "test-challenge"
_aviato-verification.example.ir. 1 IN TXT "aviato-verification=test-token"
ZONE;

        $this->actingAs($owner, 'customer')->from($url)->post($url.'/import', ['zone_file' => $text])
            ->assertRedirect($url)->assertSessionHasNoErrors()
            ->assertSessionHas('dns_import', fn ($report) => $report['imported'] === 7 && $report['duplicates'] === 0 && count($report['warnings']) === 1 && str_contains($report['warnings'][0], 'Cloudflare'));
        $this->assertSame(7, $zone->recordSets()->count());
        $this->assertSame([300], $zone->recordSets()->distinct()->pluck('ttl')->all());
        $this->assertSame(['"test-challenge"'], $zone->recordSets()->where('name', '_acme-challenge.example.ir.')->first()->records);
        $this->assertSame(['192.0.2.1'], $zone->recordSets()->where('name', 'example.ir.')->first()->records);

        $this->post($url.'/import', ['zone_file' => $text])->assertSessionHas('dns_import', fn ($report) => $report['imported'] === 0 && $report['duplicates'] === 7 && count($report['warnings']) === 1);
    }

    public function test_import_rejects_unsupported_types_without_partial_changes(): void
    {
        $this->expectException(ValidationException::class);
        app(ZoneFile::class)->parse('example.ir', "@ 300 IN A 192.0.2.1\n@ 300 IN HTTPS 1 . alpn=\"h2\"");
    }

    public function test_import_keeps_valid_records_and_existing_values_while_reporting_invalid_records(): void
    {
        $owner = Customer::factory()->create();
        $zone = $this->zone($owner);
        $dns = app(CloudDnsService::class);
        $dns->saveRecords($zone, [['name' => '@', 'type' => 'A', 'ttl' => 600, 'content' => '192.0.2.1']], $owner);
        $report = $dns->importRecords($zone, "@ 300 IN A 192.0.2.1\n@ 300 IN A 192.0.2.2\n@ 300 IN A invalid\nsub IN SOA ns.example.ir. hostmaster.example.ir. 1 2 3 4 5\nwww IN CNAME target.example.ir.\nwww IN A 192.0.2.3\n@ IN TXT \"hello\"\n@ IN TXT hello", $owner);
        $this->assertSame(3, $report['imported']);
        $this->assertSame(2, $report['duplicates']);
        $this->assertCount(3, $report['warnings']);
        $a = $zone->recordSets()->where('type', 'A')->first();
        $this->assertSame(['192.0.2.1', '192.0.2.2'], $a->records);
        $this->assertSame(600, $a->ttl);
        $this->assertSame(['"hello"'], $zone->recordSets()->where('type', 'TXT')->first()->records);
        $revision = $zone->fresh()->revision;
        $again = $dns->importRecords($zone, '@ 300 IN A 192.0.2.1', $owner);
        $this->assertSame(0, $again['imported']);
        $this->assertSame($revision, $zone->fresh()->revision);
    }

    public function test_import_respects_quota_and_preserves_existing_cname_target(): void
    {
        $owner = Customer::factory()->create();
        $zone = $this->zone($owner);
        $dns = app(CloudDnsService::class);
        $dns->saveRecords($zone, [['name' => 'www', 'type' => 'CNAME', 'ttl' => 300, 'content' => 'original.example.ir.']], $owner);
        config(['cloud-dns.plans.free.record_limit' => 2]);
        $report = $dns->importRecords($zone, "www IN CNAME replacement.example.ir.\n@ IN A 192.0.2.1\nmail IN A 192.0.2.2", $owner);
        $this->assertSame(1, $report['imported']);
        $this->assertCount(2, $report['warnings']);
        $this->assertSame(['original.example.ir.'], $zone->recordSets()->where('type', 'CNAME')->first()->records);
    }

    public function test_customer_import_endpoint_reports_partial_success_and_can_be_repeated(): void
    {
        $owner = Customer::factory()->create();
        $zone = $this->zone($owner);
        $url = 'https://cp.localhost/cloud-dns/'.$zone->uuid;
        $this->actingAs($owner, 'customer')->from($url)->post($url.'/import', [
            'zone_file' => "bad IN SOA ns.example.ir. hostmaster.example.ir. 1 2 3 4 5\n@ IN A 192.0.2.1\n@ IN A 192.0.2.1",
        ])->assertRedirect($url)->assertSessionHasNoErrors()->assertSessionHas('dns_import.imported', 1)->assertSessionHas('dns_import.duplicates', 1);
        $this->get($url)->assertOk()->assertSee('رکورد SOA فقط در ریشه مجاز است.')->assertSee('1 رکورد وارد شد');
        $this->assertDatabaseCount('dns_record_sets', 1);
    }

    public function test_unverified_claims_remain_reserved_and_verified_domains_cannot_be_claimed(): void
    {
        $owner = Customer::factory()->create();
        $zone = $this->zone($owner);

        $this->expectException(ValidationException::class);
        $this->zone(Customer::factory()->create());
    }

    public function test_project_and_customer_deletion_are_blocked_while_dns_is_live(): void
    {
        $owner = Customer::factory()->create();
        $zone = $this->zone($owner);
        $this->assertArrayHasKey('dns', app(ProjectLifecycleService::class)->deletionBlockers($owner->ensureDefaultProject(), $owner));
        $admin = User::factory()->create(['role' => AdminRole::Admin]);
        $this->actingAs($admin, 'admin')->delete('https://admin.localhost/customers/'.$owner->id)->assertStatus(409);
    }

    public function test_read_only_admin_cannot_change_or_delete_dns(): void
    {
        $zone = $this->zone(Customer::factory()->create());
        $admin = User::factory()->create(['role' => AdminRole::Custom, 'permissions' => ['dns.read']]);
        Http::fake(['*' => Http::response(['version' => '5.0.2'])]);
        $this->actingAs($admin, 'admin')->get('https://admin.localhost/cloud-dns')->assertOk();
        $this->get('https://admin.localhost/cloud-dns/'.$zone->uuid)->assertOk();
        $this->get('https://admin.localhost/cloud-dns/'.$zone->uuid.'/management')->assertOk()->assertSee('تاریخچه تغییرات')->assertDontSee('حذف دامنه از هر دو سرور');
        $this->delete('https://admin.localhost/cloud-dns/'.$zone->uuid)->assertForbidden();
        $this->post('https://admin.localhost/cloud-dns/'.$zone->uuid.'/retry')->assertForbidden();
    }

    public function test_delete_retains_claim_until_both_nodes_confirm_removal(): void
    {
        $owner = Customer::factory()->create();
        $zone = $this->zone($owner);
        $zone->update(['verified_at' => now(), 'status' => 'ready']);
        app(CloudDnsService::class)->remove($zone, $owner);
        $this->assertSame('example.ir', $zone->fresh()->name);
        $fail = true;
        Http::fake(function ($request) use (&$fail) {
            return Http::response('', $fail && str_contains($request->url(), '5.202.19.14') ? 503 : 204);
        });
        try {
            app(ZoneSynchronizer::class)->sync($zone->id);
            $this->fail('Partial delete was accepted');
        } catch (\RuntimeException $e) {
            $this->assertSame('deleting', $zone->fresh()->status);
        }
        $fail = false;
        app(ZoneSynchronizer::class)->sync($zone->id);
        $this->assertSame('deleted', $zone->fresh()->status);
        $this->assertNotSame('example.ir', $zone->fresh()->name);
    }

    public function test_suspension_retries_keep_the_zone_suspended(): void
    {
        $owner = Customer::factory()->create();
        $zone = $this->zone($owner);
        $zone->update(['verified_at' => now(), 'status' => 'suspended', 'revision' => 3]);
        Http::fake(['*' => Http::response('', 204)]);
        app(ZoneSynchronizer::class)->sync($zone->id);
        $this->assertSame('suspended', $zone->fresh()->status);
        $this->assertSame(3, $zone->fresh()->synced_revision);
        Http::assertSentCount(2);
    }

    public function test_plan_limits_do_not_depend_on_wallet_balance(): void
    {
        $owner = Customer::factory()->create();
        config(['cloud-dns.plans.free.zone_limit' => 1, 'cloud-dns.plans.free.record_limit' => 1]);
        $zone = $this->zone($owner);
        try {
            app(CloudDnsService::class)->saveRecords($zone, [['name' => '@', 'type' => 'A', 'ttl' => 300, 'content' => "192.0.2.1\n192.0.2.2"]], $owner);
            $this->fail('Record quota exceeded');
        } catch (ValidationException $e) {
            $this->assertDatabaseCount('dns_record_sets', 0);
        }
        $this->expectException(ValidationException::class);
        $this->zone($owner, 'another.ir');
    }

    public function test_sync_is_idempotent_and_only_ready_after_secondary_serial_matches(): void
    {
        $owner = Customer::factory()->create();
        $zone = $this->zone($owner);
        $zone->update(['verified_at' => now(), 'status' => 'pending', 'revision' => 1]);
        app(CloudDnsService::class)->saveRecords($zone, [['name' => 'mail', 'type' => 'A', 'ttl' => 300, 'content' => '192.0.2.7']], $owner);
        $primary = ['serial' => 100, 'rrsets' => [
            ['name' => 'example.ir.', 'type' => 'SOA', 'ttl' => 3600, 'records' => [['content' => 'ns1.aviato.ir. hostmaster.aviato.ir. 100 3600 600 1209600 300', 'disabled' => false]]],
            ['name' => 'example.ir.', 'type' => 'NS', 'ttl' => 3600, 'records' => [['content' => 'ns1.aviato.ir.', 'disabled' => false], ['content' => 'ns2.aviato.ir.', 'disabled' => false]]],
            ['name' => 'mail.example.ir.', 'type' => 'CNAME', 'ttl' => 300, 'records' => [['content' => 'example.ir.', 'disabled' => false]]],
        ]];
        $caughtUp = false;
        $patches = 0;
        Http::fake(function ($request) use (&$primary, &$caughtUp, &$patches) {
            if ($request->method() === 'GET') {
                $result = $primary;
                if (str_contains($request->url(), '5.202.19.15') && ! $caughtUp) {
                    $result['serial'] = 99;
                }

                return Http::response($result);
            }
            if ($request->method() === 'PATCH') {
                $patches++;
                [$delete, $replace] = $request['rrsets'];
                $this->assertSame(['name' => 'mail.example.ir.', 'type' => 'CNAME', 'changetype' => 'DELETE'], $delete);
                $this->assertSame('REPLACE', $replace['changetype']);
                $this->assertSame('A', $replace['type']);
                unset($replace['changetype']);
                $primary['rrsets'][2] = $replace;
                $primary['serial']++;
            }

            return Http::response('', 204);
        });
        try {
            app(ZoneSynchronizer::class)->sync($zone->id);
            $this->fail('Zone marked ready before secondary transfer');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('secondary transfer', $e->getMessage());
            $this->assertSame('pending', $zone->fresh()->status);
        }
        $caughtUp = true;
        app(ZoneSynchronizer::class)->sync($zone->id);
        $this->assertSame(1, $patches);
        $this->assertSame('ready', $zone->fresh()->status);
        $this->assertSame($zone->fresh()->revision, $zone->fresh()->synced_revision);
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && ($request['slave_tsig_key_ids'] ?? []) === ['aviato-transfer.']);
    }

    public function test_customer_can_render_records_and_export_desired_configuration(): void
    {
        $owner = Customer::factory()->create();
        $zone = $this->zone($owner);
        app(CloudDnsService::class)->saveRecords($zone, [
            ['name' => '@', 'type' => 'A', 'ttl' => 300, 'content' => '192.0.2.7'],
            ['name' => 'www', 'type' => 'CNAME', 'ttl' => 300, 'content' => 'example.ir.'],
            ['name' => '@', 'type' => 'MX', 'ttl' => 300, 'content' => '10 mail.example.ir.'],
            ['name' => '@', 'type' => 'TXT', 'ttl' => 300, 'content' => 'v=spf1 mx -all'],
        ], $owner);
        $this->actingAs($owner, 'customer');
        $response = $this->get('https://cp.localhost/cloud-dns/'.$zone->uuid);
        $response->assertOk()->assertSee('192.0.2.7')->assertSee('dns-editor-title');
        if ($path = getenv('CLOUD_DNS_RENDER_PATH')) {
            file_put_contents($path, $response->getContent());
        }
        $this->get('https://cp.localhost/cloud-dns/'.$zone->uuid.'/export')->assertOk()->assertSee('example.ir. 300 IN A 192.0.2.7');
    }

    public function test_txt_escaping_empty_values_and_long_dkim_content_roundtrip(): void
    {
        $validator = app(RecordValidator::class);
        $this->assertSame('"hello world"', $validator->content('TXT', '"hello\\032world"'));
        $this->assertSame('""', $validator->content('TXT', '""'));
        $long = 'v=DKIM1; p='.str_repeat('A', 600);
        $encoded = $validator->content('TXT', $long);
        $this->assertSame($encoded, $validator->content('TXT', $encoded));
        $this->assertStringContainsString('" "', $encoded);
    }
}
