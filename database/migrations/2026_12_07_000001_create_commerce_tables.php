<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->unsignedBigInteger('token_balance')->default(0);
        });
        Schema::create('commerce_offers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('test_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('test_family_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->boolean('listed')->default(false);
            $table->boolean('is_free')->default(false);
            $table->unsignedInteger('lifetime_tokens')->default(49);
            $table->unsignedInteger('first_attempt_tokens')->default(20);
            $table->unsignedInteger('retake_tokens')->default(10);
            $table->unsignedTinyInteger('upgrade_discount_percent')->default(30);
            $table->timestamps();
        });
        Schema::create('commerce_plans', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->unsignedTinyInteger('months');
            $table->unsignedTinyInteger('tests_per_release')->default(2);
            $table->unsignedInteger('price_tokens');
            $table->boolean('listed')->default(false);
            $table->timestamps();
        });
        Schema::create('commerce_orders', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('offer_id')->nullable()->constrained('commerce_offers')->restrictOnDelete();
            $table->foreignId('plan_id')->nullable()->constrained('commerce_plans')->restrictOnDelete();
            $table->string('kind', 20);
            $table->string('method', 12);
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('tokens');
            $table->unsignedBigInteger('amount_vnd');
            $table->uuid('idempotency_key');
            $table->json('snapshot');
            $table->text('checkout_url')->nullable();
            $table->string('provider_reference')->nullable()->unique();
            $table->timestamp('fulfilled_at')->nullable();
            $table->text('review_reason')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'idempotency_key']);
            $table->index(['status', 'method', 'created_at']);
        });
        Schema::create('commerce_token_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->nullable()->unique()->constrained('commerce_orders')->restrictOnDelete();
            $table->bigInteger('tokens');
            $table->unsignedBigInteger('balance_after');
            $table->string('reason');
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
        Schema::create('commerce_accesses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('offer_id')->constrained('commerce_offers')->restrictOnDelete();
            $table->foreignId('order_id')->constrained('commerce_orders')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'offer_id']);
        });
        Schema::create('commerce_passes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('offer_id')->constrained('commerce_offers')->restrictOnDelete();
            $table->foreignId('order_id')->unique()->constrained('commerce_orders')->restrictOnDelete();
            $table->foreignId('user_test_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'offer_id', 'consumed_at']);
        });
        Schema::create('commerce_releases', function (Blueprint $table): void {
            $table->id();
            $table->string('month', 7)->unique();
            $table->json('offer_ids');
            $table->json('replacement_offer_ids');
            $table->boolean('published')->default(false);
            $table->timestamps();
        });
        Schema::create('commerce_enrollments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('plan_id')->constrained('commerce_plans')->restrictOnDelete();
            $table->foreignId('order_id')->unique()->constrained('commerce_orders')->restrictOnDelete();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->timestamps();
            $table->index(['user_id', 'ends_at']);
        });
        Schema::create('commerce_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('enrollment_id')->constrained('commerce_enrollments')->restrictOnDelete();
            $table->unsignedTinyInteger('period');
            $table->timestamp('due_at')->index();
            $table->unsignedTinyInteger('quantity');
            $table->json('offer_ids')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
            $table->unique(['enrollment_id', 'period']);
        });
        Schema::create('commerce_tutor_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('contact', 200);
            $table->text('message');
            $table->string('status', 20)->default('new');
            $table->timestamps();
        });
        DB::table('commerce_plans')->insert([
            ['name' => 'Three-month practice plan', 'months' => 3, 'tests_per_release' => 2, 'price_tokens' => 249, 'listed' => false, 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'Six-month practice plan', 'months' => 6, 'tests_per_release' => 2, 'price_tokens' => 449, 'listed' => false, 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    public function down(): void
    {
        foreach (['commerce_tutor_requests', 'commerce_deliveries', 'commerce_enrollments', 'commerce_releases', 'commerce_passes', 'commerce_accesses', 'commerce_token_entries', 'commerce_orders', 'commerce_plans', 'commerce_offers'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('token_balance'));
    }
};
