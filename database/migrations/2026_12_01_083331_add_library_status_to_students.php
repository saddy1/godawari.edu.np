<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Library-only status, separate from HR's is_active: the library makes a patron inactive after
 * library clearance (or on request). An inactive patron cannot borrow or renew; returns still work.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->boolean('library_inactive')->default(false)->after('has_library_card');
            $table->string('library_inactive_reason', 40)->nullable()->after('library_inactive');
            $table->string('library_inactive_remarks', 500)->nullable()->after('library_inactive_reason');
            $table->timestamp('library_inactive_at')->nullable()->after('library_inactive_remarks');
            $table->unsignedBigInteger('library_inactive_by')->nullable()->after('library_inactive_at');
        });
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->dropColumn(['library_inactive', 'library_inactive_reason', 'library_inactive_remarks', 'library_inactive_at', 'library_inactive_by']);
        });
    }
};
