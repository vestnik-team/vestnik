<?php

namespace APP\plugins\generic\vestnikDeadlines\classes;

use APP\plugins\generic\vestnikDeadlines\VestnikDeadlinesPlugin;

class DeadlineSettings
{
    public const SETTING_FIRST_REMINDER_DAYS = 'vestnikFirstReminderDays';
    public const SETTING_SECOND_REMINDER_DAYS = 'vestnikSecondReminderDays';
    public const SETTING_WITHDRAW_DAYS = 'vestnikWithdrawDays';

    public const DEFAULT_FIRST_DAYS = 7;
    public const DEFAULT_SECOND_DAYS = 14;
    public const DEFAULT_WITHDRAW_DAYS = 21;

    public function __construct(private readonly VestnikDeadlinesPlugin $plugin)
    {
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    public function getThresholds(int $contextId): array
    {
        $d1 = max(1, (int) ($this->plugin->getSetting($contextId, self::SETTING_FIRST_REMINDER_DAYS) ?: self::DEFAULT_FIRST_DAYS));
        $d2 = max($d1 + 1, (int) ($this->plugin->getSetting($contextId, self::SETTING_SECOND_REMINDER_DAYS) ?: self::DEFAULT_SECOND_DAYS));
        $d3 = max($d2 + 1, (int) ($this->plugin->getSetting($contextId, self::SETTING_WITHDRAW_DAYS) ?: self::DEFAULT_WITHDRAW_DAYS));

        return [$d1, $d2, $d3];
    }
}
