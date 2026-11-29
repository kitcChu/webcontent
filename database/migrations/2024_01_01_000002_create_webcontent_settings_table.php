<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner-editable agent settings (key => JSON), edited from the review page
 * so they can be changed without touching .env. Currently used for
 * "discovery_topics" — the subjects the agent researches to propose new pages.
 * A missing key falls back to config('webcontent.agent.discovery_topics').
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webcontent_settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->json('value');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webcontent_settings');
    }
};
