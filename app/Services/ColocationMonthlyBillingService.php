<?php

namespace App\Services;

use App\Models\ColocationService;
use App\Models\ColocationTrafficMonth;
use App\Models\Invoice;
use App\Models\NetworkUsageBucket;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Morilog\Jalali\Jalalian;

class ColocationMonthlyBillingService
{
    private const GB = 1_000_000_000;

    public function __construct(private readonly ColocationBillingService $billing) {}

    public static function monthStart(CarbonImmutable $instant, int $offset = 0): CarbonImmutable
    {
        $local = $instant->setTimezone('Asia/Tehran');
        $month = Jalalian::fromCarbon($local->toMutable())->getFirstDayOfMonth();
        if ($offset !== 0) {
            $month = $offset < 0 ? $month->subMonths(-$offset) : $month->addMonths($offset);
        }

        return CarbonImmutable::parse($month->toCarbon()->toDateString(), 'Asia/Tehran');
    }

    public function enroll(ColocationService $service, CarbonImmutable $start, int $rent, int $days, int $adminId): void
    {
        DB::transaction(function () use ($service, $start, $rent, $days, $adminId): void {
            $service = ColocationService::lockForUpdate()->findOrFail($service->id);
            if (! config('colocation.jalali_enrollment_enabled') || $service->status !== 'active'
                || $service->jalali_monthly_rent !== null || ! $service->billing_starts_at
                || $start->lte(now()) || ! $start->eq(self::monthStart($start))
                || $start->lt($service->billing_starts_at) || ($service->ends_at && $start->gte($service->ends_at))) {
                throw ValidationException::withMessages(['cutover' => 'یک روز اول ماه شمسی آینده در دوره فعال سرویس انتخاب کنید.']);
            }

            $overlap = $service->invoices()->where('period_end', '>', $start->setTimezone(config('app.timezone')))
                ->where(fn ($query) => $query
                    ->where(fn ($rent) => $rent->where('colocation_key', 'like', $service->uuid.':renewal:%')->where('status', 'issued'))
                    ->orWhere(fn ($traffic) => $traffic->where('colocation_key', 'like', $service->uuid.':traffic:%')->whereIn('status', ['issued', 'paid'])))
                ->pluck('number');
            if ($overlap->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'cutover' => 'پیش از تغییر چرخه، صورتحساب‌های هم‌پوشان را بررسی کنید: '.$overlap->implode('، '),
                ]);
            }

            $start = $start->setTimezone(config('app.timezone'));
            $service->update([
                'jalali_billing_from' => $start, 'jalali_next_invoice_at' => $start,
                'jalali_monthly_rent' => $rent, 'payment_term_days' => $days,
            ]);
            $this->billing->event($service, 'jalali_enrolled', 'چرخه صورتحساب ماهانه شمسی تنظیم شد.', $adminId, [
                'starts_at' => $start->toIso8601String(), 'monthly_rent' => $rent, 'payment_term_days' => $days,
            ]);
        }, 3);
    }

    public function closeDueMonths(): int
    {
        if (! Schema::hasColumn('colocation_services', 'jalali_next_invoice_at')) {
            return 0;
        }

        $count = 0;
        $failed = 0;
        $asOf = now('Asia/Tehran')->toImmutable();
        $currentMonth = self::monthStart($asOf);
        $dueThrough = $asOf->lt($currentMonth->setHour(9)) ? self::monthStart($currentMonth, -1) : $currentMonth;
        ColocationService::where('jalali_next_invoice_at', '<=', $dueThrough->setTimezone(config('app.timezone')))
            ->eachById(function (ColocationService $service) use (&$count, &$failed, $dueThrough): void {
                try {
                    $count += DB::transaction(function () use ($service, $dueThrough): int {
                        $service = ColocationService::lockForUpdate()->findOrFail($service->id);
                        $issued = 0;
                        $month = $service->jalali_next_invoice_at->setTimezone('Asia/Tehran');
                        while ($month->lte($dueThrough)) {
                            $issued += $this->closeMonth($service, $month) ? 1 : 0;
                            $month = self::monthStart($month, 1);
                        }
                        $service->update(['jalali_next_invoice_at' => $month->setTimezone(config('app.timezone'))]);

                        return $issued;
                    }, 3);
                } catch (\Throwable $error) {
                    report($error);
                    $failed++;
                }
            });

        if ($failed > 0) {
            throw new \RuntimeException("Jalali billing failed for {$failed} colocation service(s). See the application log.");
        }

        return $count;
    }

    public function settleEndedCredit(ColocationService $service, int $trafficId, int $amount, string $reference, int $adminId): void
    {
        DB::transaction(function () use ($service, $trafficId, $amount, $reference, $adminId): void {
            $service = ColocationService::lockForUpdate()->findOrFail($service->id);
            abort_unless($service->ends_at?->lte(now()) && $service->jalali_billing_from, 409);
            $event = 'credit_settled:'.hash('sha256', $reference);
            if ($service->events()->where('kind', $event)->exists()) {
                return;
            }

            $row = $service->trafficMonths()->findOrFail($trafficId);
            $months = $this->rateClosedMonths($service, self::monthStart(now()->toImmutable()));
            $traffic = $months[$row->period_start->toDateTimeString()] ?? null;
            if (! $traffic || $traffic->pending_addresses !== [] || $amount > $traffic->invoiced_amount - $traffic->rated_amount) {
                throw ValidationException::withMessages(['credit_amount' => 'مانده بستانکاری تغییر کرده است. مبلغ و وضعیت ترافیک را بررسی کنید.']);
            }

            $traffic->invoiced_amount -= $amount;
            $traffic->save();
            $this->billing->event($service, $event, 'تسویه بستانکاری پایان سرویس ثبت شد.', $adminId, [
                'traffic_month_id' => $trafficId, 'amount' => $amount, 'reference' => $reference,
            ]);
        }, 3);
    }

    public function preview(ColocationService $service, CarbonImmutable $month): array
    {
        $statement = $this->statement($service, $month);
        $rate = app(BillingTax::class)->rate($service->customer, (float) $service->agreement['tax_rate']);
        $total = app(BillingTax::class)->total($statement['subtotal'], $rate);

        return $statement + ['tax' => $total - $statement['subtotal'], 'total' => $total, 'currency' => $service->agreement['currency']];
    }

    private function closeMonth(ColocationService $service, CarbonImmutable $month): ?Invoice
    {
        $statement = $this->statement($service, $month);
        foreach ($statement['months'] as $traffic) {
            $traffic->save();
        }
        if ($statement['lines'] === []) {
            return null;
        }

        $rent = $statement['rent'];
        $invoice = $this->billing->invoice($service, 'jalali:'.Jalalian::fromCarbon($month->toMutable())->format('Y-m'), $statement['lines'],
            $rent === [] ? null : CarbonImmutable::parse($rent[0]['from'])->setTimezone(config('app.timezone')),
            $rent === [] ? null : CarbonImmutable::parse($rent[array_key_last($rent)]['to'])->setTimezone(config('app.timezone')),
            now('Asia/Tehran')->addDays($service->payment_term_days)->toImmutable()->setTimezone(config('app.timezone')),
            ['jalali_month' => $month->toDateString(), 'rent_coverage' => $rent, 'traffic_pending' => $statement['pending']]);

        foreach ($statement['postings'] as $monthKey => $amount) {
            $traffic = $statement['months'][$monthKey];
            $traffic->invoiced_amount += $amount;
            $traffic->first_invoiced_at ??= now();
            $traffic->save();
        }
        if ($invoice->status === 'paid' && $rent !== []) {
            $this->billing->refreshPaidThrough($service);
        }

        return $invoice;
    }

    private function statement(ColocationService $service, CarbonImmutable $month): array
    {
        abort_unless($service->jalali_billing_from && $service->billing_starts_at, 409);
        $next = self::monthStart($month, 1);
        $coverageStart = $service->billing_starts_at->max($service->jalali_billing_from)->max($month);
        $coverageEnd = $service->ends_at?->min($next) ?? $next;
        $rent = $this->unpaidRent($service, $coverageStart, $coverageEnd);
        $lines = [];
        foreach ($rent as $span) {
            $start = CarbonImmutable::parse($span['from'])->setTimezone('Asia/Tehran');
            $end = CarbonImmutable::parse($span['to'])->setTimezone('Asia/Tehran');
            $days = (int) $start->diffInDays($end);
            $monthDays = (int) $month->diffInDays($next);
            $amount = intdiv($service->jalali_monthly_rent * $days + intdiv($monthDays, 2), $monthDays);
            $lines[] = ['label' => 'اجاره رک — '.$service->agreement['name'], 'quantity' => 1, 'unit' => 'monthly',
                'unit_price' => $amount, 'meta' => ['rent' => $span]];
        }
        $available = array_sum(array_column($lines, 'unit_price'));
        $postings = [];
        $pending = [];
        $credits = [];
        $months = $this->rateClosedMonths($service, $month);
        foreach ($months as $key => $traffic) {
            if ($traffic->pending_addresses !== []) {
                $pending[$key] = $traffic->pending_addresses;

                continue;
            }

            $delta = $traffic->rated_amount - $traffic->invoiced_amount;
            if ($delta < 0) {
                $credits[$key] = -$delta;

                continue;
            }

            if ($delta > 0 || ! $traffic->first_invoiced_at) {
                $lines[] = $this->trafficLine($traffic, $delta);
                $postings[$key] = $delta;
                $available += $delta;
            }
        }

        foreach ($credits as $key => $credit) {
            $applied = min($available, $credit);
            if ($applied > 0) {
                $lines[] = $this->trafficLine($months[$key], -$applied);
                $postings[$key] = -$applied;
                $available -= $applied;
            }
        }

        return compact('lines', 'rent', 'months', 'pending', 'postings') + [
            'credit_remaining' => array_sum($credits) + array_sum(array_filter($postings, fn ($amount) => $amount < 0)),
            'subtotal' => $available,
        ];
    }

    private function unpaidRent(ColocationService $service, CarbonImmutable $start, CarbonImmutable $end): array
    {
        if ($start->gte($end)) {
            return [];
        }

        $spans = [];
        foreach ($this->billing->paidRentCoverage($service) as [$paidStart, $paidEnd]) {
            if ($paidEnd->lte($start) || $paidStart->gte($end)) {
                continue;
            }
            if ($paidStart->gt($start)) {
                $spans[] = ['from' => $start->toIso8601String(), 'to' => $paidStart->toIso8601String()];
            }
            $start = $paidEnd->max($start);
        }
        if ($start->lt($end)) {
            $spans[] = ['from' => $start->toIso8601String(), 'to' => $end->toIso8601String()];
        }

        return $spans;
    }

    private function rateClosedMonths(ColocationService $service, CarbonImmutable $through): array
    {
        if (! in_array($service->agreement['traffic_policy'], ['metered', 'included'], true)) {
            return [];
        }
        $start = $service->billing_starts_at->max($service->jalali_billing_from);
        $assignments = $service->meteringAssignments()->get();
        $stored = $service->trafficMonths()->get()->keyBy(fn ($row) => $row->period_start->toDateTimeString());
        $months = [];

        for ($month = self::monthStart($start); $month->lt($through) && (! $service->ends_at || $month->lt($service->ends_at)); $month = $end) {
            $end = self::monthStart($month, 1);
            $key = $month->utc()->toDateTimeString();
            $traffic = $stored->get($key) ?? $service->trafficMonths()->make(['period_start' => $month, 'period_end' => $end]);
            $bytes = 0;
            $pending = [];
            $hasAssignments = false;
            foreach ($assignments as $assignment) {
                $from = $month->max($start)->max($assignment->valid_from->toImmutable())->utc();
                $to = ($service->ends_at?->min($end) ?? $end)->utc();
                if ($assignment->valid_until) {
                    $to = $to->min($assignment->valid_until->toImmutable());
                }
                if ($from->gte($to)) {
                    continue;
                }

                $hasAssignments = true;
                $usage = $this->coveredEgress($assignment->assignment_id, $from, $to);
                if ($usage === null) {
                    $pending[] = $assignment->ip_address;
                } else {
                    $bytes += $usage;
                }
            }

            if (! $hasAssignments) {
                continue;
            }

            $traffic->pending_addresses = array_values(array_unique($pending));
            if ($pending === []) {
                $rating = $traffic->rating ?? [
                    'included_bytes' => $service->agreement['traffic_policy'] === 'included' ? $service->agreement['included_traffic_gb'] * self::GB : 0,
                    'price_per_gb' => $service->agreement['traffic_price_per_gb'],
                ];
                $billable = max(0, $bytes - $rating['included_bytes']);
                $rate = $rating['price_per_gb'];
                $traffic->egress_bytes = $bytes;
                $traffic->rated_amount = intdiv($billable, self::GB) * $rate + intdiv(($billable % self::GB) * $rate + intdiv(self::GB, 2), self::GB);
                $traffic->rating = $rating;
            }
            $months[$key] = $traffic;
        }

        return $months;
    }

    private function coveredEgress(string $id, CarbonImmutable $from, CarbonImmutable $to): ?int
    {
        $buckets = NetworkUsageBucket::where('source', config('services.ipdr.source', 'ipdr'))
            ->where('assignment_id', $id)->whereNotNull('colocation_service_uuid')->where('status', '!=', 'void')
            ->where('interval_start', '<', $to)->where('interval_end', '>', $from)
            ->orderBy('interval_start')->orderBy('id')->cursor();
        $position = $from;
        $bytes = 0;
        foreach ($buckets as $bucket) {
            if ($bucket->status !== 'final' || $bucket->completeness !== 'complete'
                || ! $bucket->interval_start->eq($position) || $bucket->interval_end->gt($to)) {
                return null;
            }

            $bytes += $bucket->egress_bytes;
            $position = $bucket->interval_end;
        }

        return $position->eq($to) ? $bytes : null;
    }

    private function trafficLine(ColocationTrafficMonth $traffic, int $amount): array
    {
        $initial = ! $traffic->first_invoiced_at;
        $period = Jalalian::fromCarbon($traffic->period_start->toMutable()->setTimezone('Asia/Tehran'))->format('Y/m');

        return [
            'label' => ($initial ? 'ترافیک خروجی — ' : 'اصلاح ترافیک خروجی — ').$period,
            'quantity' => $initial ? max(0, $traffic->egress_bytes - $traffic->rating['included_bytes']) / self::GB : 1,
            'unit' => $initial ? 'GB' : 'adjustment',
            'unit_price' => $initial ? $traffic->rating['price_per_gb'] : $amount,
            'amount' => $amount,
            'meta' => ['traffic' => [
                'month' => $period, 'from' => $traffic->period_start->toIso8601String(), 'to' => $traffic->period_end->toIso8601String(),
                'egress_bytes' => $traffic->egress_bytes, 'charge' => $traffic->rated_amount, 'previously_invoiced' => $traffic->invoiced_amount,
            ] + $traffic->rating],
        ];
    }
}
