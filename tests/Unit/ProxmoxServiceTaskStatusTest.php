<?php

namespace Tests\Unit;

use App\Models\ProxmoxServer;
use App\Services\ProxmoxService;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class ProxmoxServiceTaskStatusTest extends TestCase
{
    public function test_task_warnings_are_treated_as_success(): void
    {
        Http::fake([
            '*' => Http::response([
                'data' => ['status' => 'stopped', 'exitstatus' => " \nWARNINGS: 1\r\n"],
            ]),
        ]);

        $result = app(ProxmoxService::class)->waitForTask($this->server(), 'pve1', 'UPID:warning');

        $this->assertSame(" \nWARNINGS: 1\r\n", $result['exitstatus']);
    }

    public function test_real_task_errors_still_fail(): void
    {
        Http::fake([
            '*' => Http::response([
                'data' => ['status' => 'stopped', 'exitstatus' => 'storage does not exist'],
            ]),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Proxmox task failed: storage does not exist');

        app(ProxmoxService::class)->waitForTask($this->server(), 'pve1', 'UPID:error');
    }

    public function test_stop_console_worker_uses_the_node_from_the_worker_id_and_waits_for_exit(): void
    {
        $upid = 'UPID:worker-node:00000001:00000002:00000003:vncproxy:101:root@pam:';
        $url = 'https://pve.local:8006/api2/json/nodes/worker-node/tasks/'.rawurlencode($upid);
        Http::preventStrayRequests();
        Http::fake([
            $url.'/status' => Http::sequence()
                ->push(['data' => ['status' => 'running']])
                ->push(['data' => ['status' => 'running']])
                ->push(['data' => ['status' => 'stopped']]),
            $url => Http::response(['data' => null]),
        ]);

        app(ProxmoxService::class)->stopQemuConsoleSession($this->server(), 101, $upid);

        Http::assertSentInOrder([
            fn ($request) => $request->method() === 'GET' && $request->url() === $url.'/status',
            fn ($request) => $request->method() === 'DELETE' && $request->url() === $url,
            fn ($request) => $request->method() === 'GET' && $request->url() === $url.'/status',
            fn ($request) => $request->method() === 'GET' && $request->url() === $url.'/status',
        ]);
    }

    private function server(): ProxmoxServer
    {
        return new ProxmoxServer([
            'name' => 'THR Proxmox',
            'host' => 'pve.local',
            'port' => 8006,
            'realm' => 'pam',
            'username' => 'root',
            'api_token_id' => 'panel',
            'api_token_secret' => 'secret',
            'verify_tls' => false,
        ]);
    }
}
