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
        Schema::create('tracked_issues', function (Blueprint $table) {
            $table->id();
            // Redmine issue id; no foreign key, so an issue can be tracked before the hourly sync has mirrored it.
            $table->unsignedBigInteger('issue_id')->unique();
            $table->date('target_date')->nullable();
            $table->timestamp('stopped_at')->nullable()->index();
            $table->sourceColumns();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tracked_issues');
    }
};
