<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_batch_id')->nullable()->constrained('import_batches')->nullOnDelete();
            $table->unsignedInteger('row_number')->nullable();

            $table->string('productid')->nullable()->index();
            $table->string('sku')->nullable()->index();
            $table->string('barcode', 32)->nullable()->index();

            $table->string('name_en')->nullable();
            $table->string('name_ar')->nullable();
            $table->string('brand')->nullable();
            $table->string('line')->nullable();
            $table->string('variant')->nullable();
            $table->string('size')->nullable();

            $table->text('description_en')->nullable();
            $table->text('description_ar')->nullable();
            $table->text('short_description_en')->nullable();
            $table->text('short_description_ar')->nullable();
            $table->text('reference_image_url')->nullable();

            $table->string('status')->default('pending')->index();
            $table->decimal('confidence', 4, 3)->nullable();
            $table->boolean('duplicate_sku')->default(false);
            $table->string('needs_review_reason')->nullable();
            $table->text('match_reason')->nullable();
            $table->text('error_message')->nullable();
            $table->boolean('is_api_error')->default(false);
            $table->json('original_data')->nullable();
            $table->json('search_queries')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['import_batch_id', 'row_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
