<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->boolean('recommended')->default(false);
            // How many projects used the site as a reference: its site_references rows, kept here for sorting.
            $table->unsignedInteger('usage_count')->default(0)->index();
        });

        Schema::create('site_references', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            // The reference's build at that moment. No foreign key: old builds are pruned.
            $table->unsignedBigInteger('deployment_id')->nullable();
            // One row per reference and project ("site:12", or "user:3:<hash>" for a project hosted elsewhere).
            $table->string('project_key', 80);
            $table->foreignId('project_site_id')->nullable()->constrained('sites')->nullOnDelete();
            $table->string('project_name', 120);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('used_at');
            $table->unique(['site_id', 'project_key']);
            $table->index(['site_id', 'used_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_references');
        Schema::table('sites', function (Blueprint $table) {
            $table->dropIndex(['usage_count']);
            $table->dropColumn(['recommended', 'usage_count']);
        });
    }
};
