<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('test_families', function (Blueprint $table) {
            $table->unsignedInteger('library_order')->nullable()->after('is_published')->index();
            $table->boolean('is_featured')->default(false)->after('library_order');
            $table->string('library_category', 80)->nullable()->after('is_featured');
        });

        Schema::table('tests', function (Blueprint $table) {
            $table->unsignedInteger('library_order')->nullable()->after('is_public')->index();
            $table->boolean('is_featured')->default(false)->after('library_order');
            $table->string('library_category', 80)->nullable()->after('is_featured');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tests', function (Blueprint $table) {
            $table->dropIndex(['library_order']);
            $table->dropColumn(['library_order', 'is_featured', 'library_category']);
        });

        Schema::table('test_families', function (Blueprint $table) {
            $table->dropIndex(['library_order']);
            $table->dropColumn(['library_order', 'is_featured', 'library_category']);
        });
    }
};
