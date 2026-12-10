<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('virtual_machines', function (Blueprint $table): void {
            $table->timestamp('initial_provisioning_notified_at')->nullable();
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->foreignId('initiated_by_customer_id')->nullable()->constrained('customers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('initiated_by_customer_id');
        });

        Schema::table('virtual_machines', function (Blueprint $table): void {
            $table->dropColumn('initial_provisioning_notified_at');
        });
    }
};
