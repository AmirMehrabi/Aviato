<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\VirtualMachine;
use App\Models\VmHistoryEvent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class VmHistoryController extends Controller
{
    public function __invoke(Request $request): View
    {
        $filters = $request->validate([
            'vm' => ['nullable', 'uuid'],
            'customer' => ['nullable', 'string', 'max:255'],
            'vmid' => ['nullable', 'integer', 'min:1'],
            'name' => ['nullable', 'string', 'max:255'],
            'event' => ['nullable', Rule::in(array_keys(VmHistoryEvent::LABELS))],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $query = VmHistoryEvent::query()
            ->when($filters['vm'] ?? null, fn (Builder $query, string $uuid) => $query->where('vm_uuid', $uuid))
            ->when($filters['vmid'] ?? null, fn (Builder $query, int $vmid) => $query->where(
                fn (Builder $query) => $query->where('vmid', $vmid)->orWhere('previous_vmid', $vmid)
            ))
            ->when($filters['name'] ?? null, fn (Builder $query, string $name) => $query->where(
                fn (Builder $query) => $query->whereLike('name', '%'.$name.'%')
                    ->orWhereLike('previous_name', '%'.$name.'%')
                    ->orWhereLike('display_name', '%'.$name.'%')
                    ->orWhereLike('previous_display_name', '%'.$name.'%')
            ))
            ->when($filters['customer'] ?? null, fn (Builder $query, string $customer) => $query->where(
                function (Builder $query) use ($customer): void {
                    if (ctype_digit($customer) && filter_var($customer, FILTER_VALIDATE_INT) !== false) {
                        $query->where('customer_id', (int) $customer)->orWhere('previous_customer_id', (int) $customer);
                    } else {
                        $query->whereLike('customer_name', '%'.$customer.'%')
                            ->orWhereLike('previous_customer_name', '%'.$customer.'%');
                    }
                }
            ))
            ->when($filters['event'] ?? null, fn (Builder $query, string $event) => $query->where('event', $event))
            ->when($filters['from'] ?? null, fn (Builder $query, string $from) => $query->where('occurred_at', '>=', $from.' 00:00:00'))
            ->when($filters['to'] ?? null, fn (Builder $query, string $to) => $query->where('occurred_at', '<=', $to.' 23:59:59'));

        return view('admin.virtual-machines.history', [
            'events' => $query->latest('occurred_at')->orderByDesc('id')->paginate(30)->withQueryString(),
            'labels' => VmHistoryEvent::LABELS,
            'vm' => isset($filters['vm']) ? VirtualMachine::query()->where('uuid', $filters['vm'])->first() : null,
            'filters' => $filters,
        ]);
    }
}
