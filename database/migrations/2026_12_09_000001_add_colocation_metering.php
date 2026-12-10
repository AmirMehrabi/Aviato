<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('colocation_plans', function (Blueprint $table): void {
            $table->boolean('jalali_billing')->default(false);
            $table->unsignedSmallInteger('payment_term_days')->default(7);
        });
        Schema::table('colocation_services', function (Blueprint $table): void {
            $table->timestamp('jalali_billing_from')->nullable();
            $table->timestamp('jalali_next_invoice_at')->nullable()->index();
            $table->unsignedBigInteger('jalali_monthly_rent')->nullable();
            $table->unsignedSmallInteger('payment_term_days')->default(7);
        });
        Schema::table('metering_inventory_assignments', function (Blueprint $table): void {
            $table->uuid('vm_uuid')->nullable()->change();
            $table->foreignId('colocation_service_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('ip_address_id')->nullable()->constrained()->nullOnDelete();
            $table->index(['colocation_service_id', 'active']);
        });
        foreach (['network_meter_assignments', 'network_usage_buckets'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->uuid('vm_uuid')->nullable()->change();
                $table->uuid('colocation_service_uuid')->nullable();
            });
        }
        Schema::table('network_usage_buckets', fn (Blueprint $table) => $table->index(
            ['source', 'assignment_id', 'interval_start'], 'network_usage_assignment_interval_index'
        ));
        Schema::create('colocation_traffic_months', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('colocation_service_id')->constrained()->restrictOnDelete();
            $table->timestamp('period_start');
            $table->timestamp('period_end');
            $table->unsignedBigInteger('egress_bytes')->nullable();
            $table->unsignedBigInteger('rated_amount')->nullable();
            $table->bigInteger('invoiced_amount')->default(0);
            $table->timestamp('first_invoiced_at')->nullable();
            $table->json('pending_addresses')->nullable();
            $table->json('rating')->nullable();
            $table->timestamps();
            $table->unique(['colocation_service_id', 'period_start'], 'colocation_traffic_service_month_unique');
        });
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
            $table->dropIndex(['colocation_service_id', 'active']);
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
