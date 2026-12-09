<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_billing_settings', function (Blueprint $table): void {
            $table->decimal('top_up_bonus_percentage', 5, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('customer_billing_settings', function (Blueprint $table): void {
            $table->dropColumn('top_up_bonus_percentage');
        });
    }
};
