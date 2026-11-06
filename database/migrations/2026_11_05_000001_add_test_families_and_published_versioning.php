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
        Schema::create('test_families', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('draft_test_id')->nullable()->index();
            $table->unsignedBigInteger('current_published_test_id')->nullable()->index();
            $table->unsignedInteger('version_counter')->default(0);
            $table->boolean('is_published')->default(false);
            $table->timestamps();
        });

        Schema::table('tests', function (Blueprint $table) {
            $table->unsignedBigInteger('test_family_id')->nullable()->after('id')->index();
            $table->unsignedInteger('version_number')->nullable()->after('test_family_id');
            $table->timestamp('published_at')->nullable()->after('version_number');
            $table->timestamp('superseded_at')->nullable()->after('published_at');
            $table->boolean('has_unpublished_changes')->default(false)->after('superseded_at');
            $table->string('deletion_batch_id', 36)->nullable()->after('deleted_at')->index();

            $table->unique(['test_family_id', 'version_number']);
            $table->foreign('test_family_id')->references('id')->on('test_families')->onDelete('cascade');
        });

        Schema::table('questions', function (Blueprint $table) {
            $table->boolean('is_snapshot')->default(false)->after('created_by')->index();
            $table->unsignedBigInteger('canonical_question_id')->nullable()->after('is_snapshot')->index();
            $table->string('deletion_batch_id', 36)->nullable()->after('deleted_at')->index();

            $table->foreign('canonical_question_id')->references('id')->on('questions')->onDelete('set null');
        });

        Schema::table('sections', function (Blueprint $table) {
            $table->string('deletion_batch_id', 36)->nullable()->after('deleted_at')->index();
        });

        Schema::table('modules', function (Blueprint $table) {
            $table->string('deletion_batch_id', 36)->nullable()->after('deleted_at')->index();
        });

        Schema::table('score_conversion_sets', function (Blueprint $table) {
            $table->unsignedBigInteger('inherited_from_set_id')->nullable()->after('form_checksum')->index();
            $table->string('scoring_fingerprint', 64)->nullable()->after('inherited_from_set_id')->index();

            $table->foreign('inherited_from_set_id')->references('id')->on('score_conversion_sets')->onDelete('set null');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('score_conversion_sets', function (Blueprint $table) {
            $table->dropForeign(['inherited_from_set_id']);
            $table->dropColumn(['inherited_from_set_id', 'scoring_fingerprint']);
        });

        Schema::table('modules', function (Blueprint $table) {
            $table->dropColumn(['deletion_batch_id']);
        });

        Schema::table('sections', function (Blueprint $table) {
            $table->dropColumn(['deletion_batch_id']);
        });

        Schema::table('questions', function (Blueprint $table) {
            $table->dropForeign(['canonical_question_id']);
            $table->dropColumn(['is_snapshot', 'canonical_question_id', 'deletion_batch_id']);
        });

        Schema::table('tests', function (Blueprint $table) {
            $table->dropForeign(['test_family_id']);
            $table->dropUnique(['test_family_id', 'version_number']);
            $table->dropColumn([
                'test_family_id',
                'version_number',
                'published_at',
                'superseded_at',
                'has_unpublished_changes',
                'deletion_batch_id',
            ]);
        });

        Schema::dropIfExists('test_families');
    }
};
