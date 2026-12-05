<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // All money columns are nanodollars (1 USD = 1e9).
        Schema::create('generations', function (Blueprint $table) {
            $table->id();
            // Generations are financial records: keep them (anonymised) when a user deletes their account.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->uuid('idempotency_key')->unique();
            $table->string('pixelforge_id')->nullable()->unique();
            $table->string('status')->index();
            $table->text('prompt');
            $table->string('size');
            $table->string('quality');
            $table->json('reference_images');
            $table->bigInteger('estimated_cost');
            $table->bigInteger('max_cost');
            $table->bigInteger('held')->default(0)->comment('Credits reserved from the balance until the generation finishes');
            $table->bigInteger('provider_cost')->nullable()->comment('What Pixelforge charged us');
            $table->bigInteger('charged')->nullable()->comment('What the user paid');
            $table->json('usage')->nullable();
            $table->json('rates')->nullable();
            $table->text('image_url')->nullable();
            $table->timestamp('image_url_expires_at')->nullable();
            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('completed_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('generations');
    }
};
