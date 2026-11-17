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
        Schema::create('server_health_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->timestamp('checked_at');
            $table->string('status', 16);
            $table->json('metrics')->nullable();
            $table->json('findings')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['server_id', 'checked_at']);
        });

        Schema::create('waf_daily_stats', function (Blueprint $table) {
            $table->id();
            $table->string('account', 64);
            $table->string('scope', 16);
            $table->string('region', 32);
            $table->string('web_acl');
            $table->date('date');
            $table->unsignedBigInteger('allowed')->default(0);
            $table->unsignedBigInteger('blocked')->default(0);
            $table->unsignedBigInteger('counted')->default(0);
            $table->json('rules')->nullable();
            $table->json('top')->nullable();
            $table->json('findings')->nullable();
            $table->string('status', 16);
            $table->timestamps();

            $table->unique(['account', 'web_acl', 'date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('waf_daily_stats');
        Schema::dropIfExists('server_health_checks');
    }
};
