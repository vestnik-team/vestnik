<?php

namespace APP\plugins\generic\vestnikDeadlines;

use APP\core\Application;
use APP\plugins\generic\vestnikDeadlines\classes\tasks\ReviewDeadlineChainTask;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Migrations\Migration;
use PKP\plugins\GenericPlugin;
use PKP\plugins\interfaces\HasTaskScheduler;
use PKP\scheduledTask\PKPScheduler;

class VestnikDeadlinesPlugin extends GenericPlugin implements HasTaskScheduler
{
    public function register($category, $path, $mainContextId = null)
    {
        if (!parent::register($category, $path, $mainContextId)) {
            return false;
        }

        if (Application::isInstalled() && !Application::isUpgrading() && $this->getEnabled($mainContextId)) {
            // Здесь позже подключим хуки и страницу для секретаря.
        }

        return true;
    }

    public function registerSchedules(PKPScheduler $scheduler): void
    {
        $scheduler
            ->addSchedule(new ReviewDeadlineChainTask($this))
            ->name(ReviewDeadlineChainTask::class)
            ->hourly()
            ->withoutOverlapping();
    }

    public function getInstallMigration(): Migration
    {
        return new class extends Migration {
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
        };
    }

    public function getDisplayName(): string
    {
        return __('plugins.generic.vestnikDeadlines.displayName');
    }

    public function getDescription(): string
    {
        return __('plugins.generic.vestnikDeadlines.description');
    }
}
