<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reseller_customers', function (Blueprint $table): void {
            $table->decimal('commission_pct_override', 5, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('reseller_customers', function (Blueprint $table): void {
            $table->dropColumn('commission_pct_override');
        });
    }
};
