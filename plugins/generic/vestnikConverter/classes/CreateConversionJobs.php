<?php

namespace APP\plugins\generic\vestnikConverter\classes;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateConversionJobs extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable(ConversionJobs::TABLE)) {
            return;
        }

        Schema::create(ConversionJobs::TABLE, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('submission_id');
            $table->unsignedBigInteger('context_id');
            $table->unsignedBigInteger('source_id');
            $table->unsignedBigInteger('source_file_id');
            $table->unsignedBigInteger('user_id');
            $table->string('remote_id', 36)->nullable();
            $table->string('status', 20);
            $table->unsignedTinyInteger('active')->nullable();
            $table->unsignedTinyInteger('attempt')->default(0);
            $table->unsignedBigInteger('next_poll_at');
            $table->unsignedBigInteger('deadline_at');
            $table->string('error_code', 32)->nullable();
            $table->text('error_detail')->nullable();
            $table->text('result_ids')->nullable();
            $table->unique(['submission_id', 'active']);
            $table->index(['active', 'next_poll_at']);
        });
    }
}
