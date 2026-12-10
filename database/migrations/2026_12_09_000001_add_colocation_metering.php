<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A failed MySQL migration can leave earlier DDL statements committed.
        $this->addColumn('colocation_plans', 'jalali_billing', fn (Blueprint $table) => $table->boolean('jalali_billing')->default(false));
        $this->addColumn('colocation_plans', 'payment_term_days', fn (Blueprint $table) => $table->unsignedSmallInteger('payment_term_days')->default(7));

        $this->addColumn('colocation_services', 'jalali_billing_from', fn (Blueprint $table) => $table->timestamp('jalali_billing_from')->nullable());
        $this->addColumn('colocation_services', 'jalali_next_invoice_at', fn (Blueprint $table) => $table->timestamp('jalali_next_invoice_at')->nullable());
        $this->addColumn('colocation_services', 'jalali_monthly_rent', fn (Blueprint $table) => $table->unsignedBigInteger('jalali_monthly_rent')->nullable());
        $this->addColumn('colocation_services', 'payment_term_days', fn (Blueprint $table) => $table->unsignedSmallInteger('payment_term_days')->default(7));
        $this->addIndex('colocation_services', ['jalali_next_invoice_at'], 'colocation_services_jalali_next_invoice_at_index');

        foreach (['metering_inventory_assignments', 'network_meter_assignments', 'network_usage_buckets'] as $name) {
            $column = collect(Schema::getColumns($name))->firstWhere('name', 'vm_uuid');
            if (! $column['nullable']) {
                Schema::table($name, fn (Blueprint $table) => $table->uuid('vm_uuid')->nullable()->change());
            }
        }

        $inventory = 'metering_inventory_assignments';
        $this->addColumn($inventory, 'colocation_service_id', fn (Blueprint $table) => $table->foreignId('colocation_service_id')->nullable());
        $this->addColumn($inventory, 'ip_address_id', fn (Blueprint $table) => $table->foreignId('ip_address_id')->nullable());
        $foreignColumns = array_column(Schema::getForeignKeys($inventory), 'columns');
        if (! in_array(['colocation_service_id'], $foreignColumns, true)) {
            Schema::table($inventory, fn (Blueprint $table) => $table->foreign('colocation_service_id')->references('id')->on('colocation_services')->restrictOnDelete());
        }
        if (! in_array(['ip_address_id'], $foreignColumns, true)) {
            Schema::table($inventory, fn (Blueprint $table) => $table->foreign('ip_address_id')->references('id')->on('ip_addresses')->nullOnDelete());
        }
        $this->addIndex($inventory, ['colocation_service_id', 'active'], 'metering_inventory_colocation_active_index');

        foreach (['network_meter_assignments', 'network_usage_buckets'] as $name) {
            $this->addColumn($name, 'colocation_service_uuid', fn (Blueprint $table) => $table->uuid('colocation_service_uuid')->nullable());
        }
        $this->addIndex('network_usage_buckets', ['source', 'assignment_id', 'interval_start'], 'network_usage_assignment_interval_index');

        $traffic = 'colocation_traffic_months';
        if (! Schema::hasTable($traffic)) {
            Schema::create($traffic, function (Blueprint $table): void {
                $table->id();
                $table->foreignId('colocation_service_id');
                $table->timestamp('period_start');
                $table->timestamp('period_end');
                $table->unsignedBigInteger('egress_bytes')->nullable();
                $table->unsignedBigInteger('rated_amount')->nullable();
                $table->bigInteger('invoiced_amount')->default(0);
                $table->timestamp('first_invoiced_at')->nullable();
                $table->json('pending_addresses')->nullable();
                $table->json('rating')->nullable();
                $table->timestamps();
            });
        }
        if (! in_array(['colocation_service_id'], array_column(Schema::getForeignKeys($traffic), 'columns'), true)) {
            Schema::table($traffic, fn (Blueprint $table) => $table->foreign('colocation_service_id')->references('id')->on('colocation_services')->restrictOnDelete());
        }
        if (! Schema::hasIndex($traffic, 'colocation_traffic_service_month_unique')) {
            Schema::table($traffic, fn (Blueprint $table) => $table->unique(['colocation_service_id', 'period_start'], 'colocation_traffic_service_month_unique'));
        }
    }

    private function addColumn(string $table, string $column, Closure $definition): void
    {
        if (! Schema::hasColumn($table, $column)) {
            Schema::table($table, $definition);
        }
    }

    private function addIndex(string $table, array $columns, string $name): void
    {
        if (! Schema::hasIndex($table, $name)) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, $name));
        }
    }

    public function down(): void
    {
        if (DB::table('colocation_services')->whereNotNull('jalali_monthly_rent')->exists()
            || DB::table('metering_inventory_assignments')->whereNotNull('colocation_service_id')->exists()) {
            throw new RuntimeException('Archive colocation metering and billing history before rolling back.');
        }

        Schema::dropIfExists('colocation_traffic_months');
        Schema::table('network_usage_buckets', fn (Blueprint $table) => $table->dropIndex('network_usage_assignment_interval_index'));
        foreach (['network_meter_assignments', 'network_usage_buckets'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->uuid('vm_uuid')->nullable(false)->change();
                $table->dropColumn('colocation_service_uuid');
            });
        }
        Schema::table('metering_inventory_assignments', function (Blueprint $table): void {
            $table->dropIndex('metering_inventory_colocation_active_index');
            $table->dropConstrainedForeignId('colocation_service_id');
            $table->dropConstrainedForeignId('ip_address_id');
            $table->uuid('vm_uuid')->nullable(false)->change();
        });
        Schema::table('colocation_services', function (Blueprint $table): void {
            $table->dropIndex(['jalali_next_invoice_at']);
            $table->dropColumn(['jalali_billing_from', 'jalali_next_invoice_at', 'jalali_monthly_rent', 'payment_term_days']);
        });
        Schema::table('colocation_plans', fn (Blueprint $table) => $table->dropColumn(['jalali_billing', 'payment_term_days']));
    }
};
