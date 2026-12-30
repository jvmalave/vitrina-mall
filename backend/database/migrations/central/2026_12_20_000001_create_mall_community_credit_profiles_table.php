<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE SCHEMA IF NOT EXISTS mall');

        if (! Schema::hasTable('mall.community_credit_profiles')) {
            Schema::create('mall.community_credit_profiles', function (Blueprint $table) {
                $table->id();
                $table->string('community_slug', 100)->default('general');
                $table->string('id_number_normalized', 30);
                $table->unsignedInteger('completed_credits_count')->default(0);
                $table->unsignedInteger('on_time_payments_count')->default(0);
                $table->unsignedInteger('late_payments_count')->default(0);
                $table->unsignedInteger('active_overdue_count')->default(0);
                $table->unsignedInteger('max_days_overdue')->default(0);
                $table->string('risk_level', 20)->default('neutral'); // trusted | neutral | caution | high_risk
                $table->timestampTz('last_event_at')->nullable();
                $table->timestampsTz();

                $table->unique(
                    ['community_slug', 'id_number_normalized'],
                    'uq_mall_credit_profile_community_id_number'
                );
                $table->index(['community_slug', 'risk_level'], 'idx_mall_credit_profile_risk');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mall.community_credit_profiles');
    }
};
