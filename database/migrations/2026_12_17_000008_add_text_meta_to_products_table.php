<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->json('text_sources')->nullable()->after('search_queries');
            $table->timestamp('text_generated_at')->nullable()->after('text_sources');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['text_sources', 'text_generated_at']);
        });
    }
};
