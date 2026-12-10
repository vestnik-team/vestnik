<?php

namespace APP\plugins\generic\vestnikDeadlines\classes\tasks;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\vestnikDeadlines\classes\Clock;
use APP\plugins\generic\vestnikDeadlines\classes\DeadlineSettings;
use APP\plugins\generic\vestnikDeadlines\classes\ReviewerChainService;
use APP\plugins\generic\vestnikDeadlines\VestnikDeadlinesPlugin;
use PKP\scheduledTask\ScheduledTask;
use PKP\scheduledTask\ScheduledTaskHelper;

class ReviewDeadlineChainTask extends ScheduledTask
{
    public function __construct(
        private readonly VestnikDeadlinesPlugin $plugin,
        array $args = []
    ) {
        parent::__construct($args);
    }

    public function getName(): string
    {
        return __('plugins.generic.vestnikDeadlines.taskName');
    }

    protected function executeActions(): bool
    {
        $settings = new DeadlineSettings($this->plugin);
        $service = new ReviewerChainService($settings, Clock::fromEnv());

        $contextDao = Application::getContextDAO();
        $contexts = $contextDao->getAll(true);
        $processedCount = 0;

        while ($context = $contexts->next()) {
            $contextId = (int) $context->getId();
            if (!$this->plugin->getEnabled($contextId)) {
                continue;
            }

            $assignments = Repo::reviewAssignment()->getCollector()
                ->filterByContextIds([$contextId])
                ->filterByIsIncomplete(true)
                ->getMany();

            foreach ($assignments as $assignment) {
                $submission = Repo::submission()->get((int) $assignment->getSubmissionId());
                if (!$submission) {
                    continue;
                }

                $service->processAssignment($context, $submission, $assignment);
                $processedCount++;
            }
        }

        $this->addExecutionLogEntry(
            sprintf('Review deadline chain finished. Checked assignments: %d', $processedCount),
            ScheduledTaskHelper::SCHEDULED_TASK_MESSAGE_TYPE_NOTICE
        );

        return true;
    }
}
