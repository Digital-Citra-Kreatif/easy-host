<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deployments', function (Blueprint $table) {
            $table->text('description')->nullable();
            $table->text('visual_style')->nullable();
            $table->text('changelog')->nullable();
            $table->json('changes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('deployments', function (Blueprint $table) {
            $table->dropColumn(['description', 'visual_style', 'changelog', 'changes']);
        });
    }
};
