<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('provider')->nullable();
            $table->text('source_url')->nullable();
            $table->text('source_page_url')->nullable();
            $table->string('title')->nullable();

            $table->string('original_path')->nullable();
            $table->string('processed_path')->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->string('phash', 32)->nullable()->index();

            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('is_main')->default(false);
            $table->string('status')->default('candidate')->index();
            $table->string('rejection_reason')->nullable();
            $table->decimal('match_confidence', 4, 3)->nullable();
            $table->text('match_reason')->nullable();
            $table->boolean('needs_review')->default(false);
            $table->string('review_note')->nullable();
            $table->boolean('is_manual')->default(false);
            $table->timestamps();

            $table->index(['product_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_images');
    }
};
