<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_plan', function (Blueprint $table) {
            $table->string('product_type', 24)->default('subscription');
            $table->unsignedInteger('traffic_validity_days')->nullable();
        });

        Schema::table('v2_order', function (Blueprint $table) {
            $table->json('addon')->nullable();
        });

        // Existing plan_id, group_id, expired_at and counters continue to belong to the subscription.
        Schema::table('v2_user', function (Blueprint $table) {
            $table->integer('access_plan_id')->nullable()->index();
            $table->integer('access_group_id')->nullable();
            $table->bigInteger('access_expires_at')->nullable();
            $table->bigInteger('billing_sync_at')->nullable()->index();
            $table->json('billing_conversion')->nullable();
        });

        Schema::create('v2_traffic_pack', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->integer('user_id');
            $table->integer('order_id')->nullable()->unique();
            $table->string('name');
            $table->bigInteger('bytes');
            $table->bigInteger('u')->default(0);
            $table->bigInteger('d')->default(0);
            $table->bigInteger('expires_at')->nullable();
            $table->integer('created_at');
            $table->integer('updated_at');
            $table->index(['user_id', 'expires_at']);
        });
    }

    public function down(): void
    {
        if (DB::table('v2_plan')->where('product_type', '!=', 'subscription')->exists()
            || DB::table('v2_traffic_pack')->exists()
            || DB::table('v2_user')->whereNotNull('access_group_id')->orWhereNotNull('billing_conversion')->exists()
            || DB::table('v2_order')->whereNotNull('addon')->exists()) {
            throw new RuntimeException('Independent billing data exists. Restore a pre-upgrade backup to roll back safely.');
        }

        Schema::dropIfExists('v2_traffic_pack');
        Schema::table('v2_user', function (Blueprint $table) {
            $table->dropIndex(['access_plan_id']);
            $table->dropIndex(['billing_sync_at']);
            $table->dropColumn(['access_plan_id', 'access_group_id', 'access_expires_at', 'billing_sync_at', 'billing_conversion']);
        });
        Schema::table('v2_order', fn (Blueprint $table) => $table->dropColumn('addon'));
        Schema::table('v2_plan', fn (Blueprint $table) => $table->dropColumn(['product_type', 'traffic_validity_days']));
    }
};
