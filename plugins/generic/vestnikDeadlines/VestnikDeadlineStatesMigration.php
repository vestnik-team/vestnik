<?php

namespace APP\plugins\generic\vestnikDeadlines;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class VestnikDeadlineStatesMigration extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('vestnik_deadline_states')) {
            return;
        }

        Schema::create('vestnik_deadline_states', function (Blueprint $table) {
            $table->bigIncrements('state_id');
            $table->bigInteger('review_id')->nullable(false);
            $table->bigInteger('submission_id')->nullable(false);
            $table->bigInteger('context_id')->nullable(false);
            $table->smallInteger('last_sent_stage')->default(0)->nullable(false);
            $table->string('stopped_reason', 64)->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique('review_id', 'vestnik_deadline_states_review_id_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vestnik_deadline_states');
    }
}
