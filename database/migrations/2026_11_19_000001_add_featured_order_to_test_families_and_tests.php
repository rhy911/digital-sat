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
            $table->unsignedInteger('featured_order')->nullable()->after('library_order')->index();
        });

        Schema::table('tests', function (Blueprint $table) {
            $table->unsignedInteger('featured_order')->nullable()->after('library_order')->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tests', function (Blueprint $table) {
            $table->dropIndex(['featured_order']);
            $table->dropColumn('featured_order');
        });

        Schema::table('test_families', function (Blueprint $table) {
            $table->dropIndex(['featured_order']);
            $table->dropColumn('featured_order');
        });
    }
};
