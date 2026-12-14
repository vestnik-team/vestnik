<?php

namespace APP\plugins\generic\vestnikTags;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class VestnikTagsSchemaMigration extends Migration
{
    // Создаёт таблицу для хранения тегов статей.
    public function up(): void
    {
        if (Schema::hasTable('vestnik_article_tags')) {
            return;
        }

        Schema::create('vestnik_article_tags', function (Blueprint $table) {
            $table->bigInteger('submission_id')->primary();

            $table->json('suggested_tags');
            $table->json('confirmed_tags')->nullable();

            $table->dateTime('suggested_at')->nullable();
            $table->dateTime('confirmed_at')->nullable();

            $table->bigInteger('confirmed_by')->nullable();

            $table->foreign('submission_id')
                ->references('submission_id')
                ->on('submissions')
                ->onDelete('cascade');
        });
    }

    // Удаляет таблицу при откате миграции.
    public function down(): void
    {
        Schema::dropIfExists('vestnik_article_tags');
    }
}