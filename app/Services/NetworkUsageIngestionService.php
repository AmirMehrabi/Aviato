<?php

namespace App\Services;

use App\Models\MeteringInventoryAssignment;
use App\Models\NetworkIngestionCheckpoint;
use App\Models\NetworkIntegrationRun;
use App\Models\NetworkMeterAssignment;
use App\Models\NetworkUsageBucket;
use App\Models\VirtualMachine;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class NetworkUsageIngestionService
{
    public function __construct(private readonly IpdrClient $client, private readonly NetworkUsageRatingService $rating) {}

    /** @return array{pages:int,received:int,changed:int,rated:int} */
    public function sync(?string $from = null, ?string $to = null, int $maxPages = 100, ?string $backfillCursor = null): array
    {
        return Cache::lock('network-usage:'.config('services.ipdr.source', 'ipdr'), 600)->block(3,
            fn () => $this->syncUnlocked($from, $to, $maxPages, $backfillCursor));
    }

    private function syncUnlocked(?string $from, ?string $to, int $maxPages, ?string $backfillCursor): array
    {
        $source = (string) config('services.ipdr.source', 'ipdr');
        $checkpoint = NetworkIngestionCheckpoint::query()->firstOrCreate(['source' => $source]);
        $cursor = $from || $to ? $backfillCursor : $checkpoint->cursor;
        $stats = ['pages' => 0, 'received' => 0, 'changed' => 0, 'rated' => 0];
        $checkpoint->forceFill(['last_attempted_at' => now(), 'last_error' => null])->save();

        try {
            do {
                try {
                    $page = $this->client->buckets($cursor, 500, $cursor ? null : $from, $cursor ? null : $to);
                } catch (RequestException $e) {
                    if ($from || $to || $e->response->json('error.code') !== 'INVALID_CURSOR') {
                        throw $e;
                    }
                    $cursor = null;
                    $stats['recovered_cursor'] = true;
                    $page = $this->client->buckets(null, 500);
                }
                foreach ($page['items'] as $payload) {
                    $stats['received']++;
                    try {
                        $bucket = $this->ingest($source, $payload);
                    } catch (ValidationException|RuntimeException $e) {
                        if ($e instanceof QueryException) {
                            throw $e;
                        }
                        $items = [$payload];
                        $batchId = hash('sha256', json_encode($items, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
                        NetworkIntegrationRun::firstOrCreate(['batch_id' => $batchId], [
                            'kind' => 'delivery', 'status' => 'completed', 'payload' => ['items' => $items], 'rejected_count' => 1,
                            'stats' => ['received' => 1, 'changed' => 0, 'rated' => 0],
                            'errors' => [['index' => 0, 'bucket_id' => is_string($payload['bucket_id'] ?? null) ? mb_substr($payload['bucket_id'], 0, 128) : null, 'message' => $e->getMessage()]], 'finished_at' => now(),
                        ]);

                        continue;
                    }
                    if ($bucket) {
                        $stats['changed']++;
                        if ($bucket->vm_uuid && $this->rating->rate($bucket)) {
                            $stats['rated']++;
                        }
                    }
                }
                $stats['pages']++;
                $cursor = $page['next_cursor'] ?? null;
                if (! $from && ! $to) {
                    $checkpoint->forceFill(['cursor' => $cursor, 'last_succeeded_at' => now()])->save();
                }
            } while (($page['has_more'] ?? false) && $cursor && $stats['pages'] < $maxPages);
        } catch (\Throwable $e) {
            $checkpoint->forceFill(['last_error' => $e->getMessage()])->save();
            throw $e;
        }

        return $stats + ['has_more' => (bool) ($page['has_more'] ?? false), 'next_cursor' => $cursor];
    }

    public function receive(array $items): array
    {
        return Cache::lock('network-usage:'.config('services.ipdr.source', 'ipdr'), 600)->block(3, function () use ($items): array {
            $stats = ['received' => count($items), 'changed' => 0, 'rated' => 0];
            $errors = [];
            foreach ($items as $index => $payload) {
                try {
                    $bucket = $this->ingest(config('services.ipdr.source', 'ipdr'), $payload);
                    if ($bucket) {
                        $stats['changed']++;
                    }
                } catch (ValidationException|RuntimeException $e) {
                    if ($e instanceof QueryException) {
                        throw $e;
                    }
                    $errors[] = ['index' => $index, 'bucket_id' => is_string($payload['bucket_id'] ?? null) ? mb_substr($payload['bucket_id'], 0, 128) : null, 'message' => $e->getMessage()];

                    continue;
                }
                // Rating runs independently through the existing retry scheduler.
            }
            $checkpoint = NetworkIngestionCheckpoint::firstOrCreate(['source' => config('services.ipdr.source', 'ipdr')]);
            $checkpoint->update(['last_attempted_at' => now(), 'last_succeeded_at' => now(), 'last_error' => null]);

            return compact('stats', 'errors');
        });
    }

    public function ingest(string $source, array $payload): ?NetworkUsageBucket
    {
        $data = Validator::make($payload, [
            'bucket_id' => ['required', 'string', 'max:128'],
            'revision' => ['required', 'integer', 'min:1'],
            'status' => ['required', Rule::in(['provisional', 'final', 'void'])],
            'vm_uuid' => ['required_without:colocation_service_uuid', 'prohibits:colocation_service_uuid', 'nullable', 'uuid'],
            'colocation_service_uuid' => ['required_without:vm_uuid', 'prohibits:vm_uuid', 'nullable', 'uuid'],
            'assignment_id' => ['required', 'string', 'max:128'],
            'interval_start' => ['required', 'date'],
            'interval_end' => ['required', 'date', 'after:interval_start'],
            'ingress_bytes' => ['required', 'integer', 'min:0'],
            'egress_bytes' => ['required', 'integer', 'min:0'],
            'completeness' => ['required', Rule::in(['complete', 'partial', 'missing'])],
            'calculation_version' => ['nullable', 'string', 'max:80'],
            'finalized_at' => ['nullable', 'date'],
            'updated_at' => ['required', 'date'],
        ])->validate();

        $start = CarbonImmutable::parse($data['interval_start'])->utc();
        $end = CarbonImmutable::parse($data['interval_end'])->utc();
        if ($start->diffInHours($end) > 24) {
            throw new RuntimeException('IPDR bucket interval cannot exceed 24 hours.');
        }

        $canonicalPayload = $payload;
        ksort($canonicalPayload);
        $canonical = json_encode($canonicalPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $hash = hash('sha256', $canonical);

        return DB::transaction(function () use ($source, $data, $payload, $hash, $start, $end): ?NetworkUsageBucket {
            $vmUuid = $data['vm_uuid'] ?? null;
            $serviceUuid = $data['colocation_service_uuid'] ?? null;
            $vm = $vmUuid ? VirtualMachine::query()->where('uuid', $vmUuid)->first() : null;
            if ($serviceUuid) {
                $inventory = MeteringInventoryAssignment::where('assignment_id', $data['assignment_id'])
                    ->whereHas('colocationService', fn ($query) => $query->where('uuid', $serviceUuid))->first();
                if (! $inventory || $start->lt($inventory->valid_from)
                    || ($data['status'] !== 'void' && $inventory->valid_until && $end->gt($inventory->valid_until))) {
                    throw new RuntimeException('IPDR colocation bucket does not match the assignment validity window.');
                }
            }
            $assignment = NetworkMeterAssignment::query()
                ->where('source', $source)->where('assignment_id', $data['assignment_id'])->lockForUpdate()->first();
            if ($assignment && ($assignment->vm_uuid !== $vmUuid || $assignment->colocation_service_uuid !== $serviceUuid)) {
                throw new RuntimeException('IPDR assignment_id was reused for a different metering subject.');
            }
            if (! $assignment) {
                $assignment = NetworkMeterAssignment::query()->create([
                    'source' => $source, 'assignment_id' => $data['assignment_id'],
                    'virtual_machine_id' => $vm?->id, 'vm_uuid' => $vmUuid, ...($serviceUuid ? ['colocation_service_uuid' => $serviceUuid] : []),
                    'first_observed_at' => $start, 'last_observed_at' => $end,
                ]);
            } else {
                $assignment->forceFill([
                    'virtual_machine_id' => $assignment->virtual_machine_id ?? $vm?->id,
                    'first_observed_at' => min($assignment->first_observed_at, $start),
                    'last_observed_at' => max($assignment->last_observed_at, $end),
                ])->save();
            }
            $bucket = NetworkUsageBucket::query()->where('source', $source)->where('bucket_id', $data['bucket_id'])->lockForUpdate()->first();

            if ($bucket && (int) $data['revision'] < $bucket->revision) {
                return null;
            }
            if ($bucket && (int) $data['revision'] === $bucket->revision) {
                if (! hash_equals($bucket->payload_hash, $hash) && $bucket->payload != $payload) {
                    throw new RuntimeException('IPDR sent conflicting content for the same bucket revision.');
                }

                return null;
            }

            if ($bucket && ($serviceUuid || $bucket->colocation_service_uuid)
                && ($bucket->colocation_service_uuid !== $serviceUuid || $bucket->assignment_id !== $data['assignment_id']
                    || ! $bucket->interval_start->equalTo($start) || ! $bucket->interval_end->equalTo($end))) {
                throw new RuntimeException('A colocation bucket revision cannot change its assignment or interval.');
            }

            if ($bucket && ($bucket->vm_uuid !== $vmUuid
                || ! $bucket->interval_start->equalTo($start) || ! $bucket->interval_end->equalTo($end))) {
                $originalPeriod = $bucket->ratings()->latest('revision')->first()?->period;
                if ($originalPeriod && ($bucket->vm_uuid !== $vmUuid
                    || $start->lt($originalPeriod->period_start) || $end->gt($originalPeriod->period_end))) {
                    throw new RuntimeException('A rated bucket revision cannot move to another VM or billing period.');
                }
            }

            $bucket ??= new NetworkUsageBucket(['source' => $source, 'bucket_id' => $data['bucket_id']]);
            $bucket->fill([
                'revision' => $data['revision'], 'status' => $data['status'], 'virtual_machine_id' => $vm?->id,
                'vm_uuid' => $vmUuid, ...($serviceUuid ? ['colocation_service_uuid' => $serviceUuid] : []), 'assignment_id' => $data['assignment_id'],
                'interval_start' => $start, 'interval_end' => $end,
                'ingress_bytes' => $data['ingress_bytes'], 'egress_bytes' => $data['egress_bytes'],
                'completeness' => $data['completeness'], 'calculation_version' => $data['calculation_version'] ?? null,
                'finalized_at' => $data['finalized_at'] ?? null, 'source_updated_at' => $data['updated_at'],
                'payload_hash' => $hash, 'payload' => $payload,
                'processing_status' => $serviceUuid ? 'colocation' : ($vm ? 'pending' : 'quarantined'),
                'processing_error' => $vm || $serviceUuid ? null : 'Unknown vm_uuid.', 'rated_at' => null,
            ])->save();
            $bucket->revisions()->create(['revision' => $data['revision'], 'payload_hash' => $hash, 'payload' => $payload]);

            return $bucket->refresh();
        });
    }

    /** @return array{examined:int,rated:int} */
    public function retryUnrated(int $limit = 500): array
    {
        return Cache::lock('network-usage:'.config('services.ipdr.source', 'ipdr'), 600)->block(3,
            fn () => $this->retryUnlocked($limit));
    }

    private function retryUnlocked(int $limit): array
    {
        $stats = ['examined' => 0, 'rated' => 0];
        NetworkUsageBucket::query()->whereIn('processing_status', ['pending', 'quarantined'])->orderBy('id')->limit($limit)->get()->each(function (NetworkUsageBucket $bucket) use (&$stats): void {
            $stats['examined']++;
            if (! $bucket->virtual_machine_id) {
                $vm = VirtualMachine::query()->where('uuid', $bucket->vm_uuid)->first();
                if ($vm) {
                    $bucket->forceFill(['virtual_machine_id' => $vm->id, 'processing_status' => 'pending', 'processing_error' => null])->save();
                }
            }
            if ($this->rating->rate($bucket->fresh())) {
                $stats['rated']++;
            }
        });

        return $stats;
    }
}
