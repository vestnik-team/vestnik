<?php

define('INDEX_FILE_LOCATION', '/var/www/html/index.php');
require '/var/www/html/lib/pkp/includes/bootstrap.php';

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\vestnikDeadlines\classes\Clock;
use APP\plugins\generic\vestnikDeadlines\classes\DeadlineSettings;
use APP\plugins\generic\vestnikDeadlines\classes\ReviewerChainService;
use APP\plugins\generic\vestnikDeadlines\VestnikDeadlinesPlugin;
use Illuminate\Support\Facades\DB;
use PKP\facades\Locale;
use PKP\context\Context;
use PKP\core\PKPPageRouter;
use PKP\core\PKPRequest;

$reviewId = (int) (getenv('REVIEW_ID') ?: 1);
$scenario = getenv('SCENARIO') ?: 'chain';
$pause = (bool) getenv('PAUSE');

$conditions = [
    'confirmed' => ['date_confirmed' => null],
    'declined' => ['declined' => 1],
    'cancelled' => ['cancelled' => 1],
    'completed' => ['date_completed' => null],
];
if ($scenario !== 'chain' && !array_key_exists($scenario, $conditions)) {
    fwrite(STDERR, "SCENARIO: chain|confirmed|declined|cancelled|completed\n");
    exit(1);
}

$app = new Application();
$context = Application::getContextDAO()->getById(1);

$router = new class($context) extends PKPPageRouter {
    public function __construct(private readonly ?Context $ctx)
    {
    }

    public function getContext(PKPRequest $request, bool $forceReload = false): ?Context
    {
        return $this->ctx;
    }
};
$router->setApplication($app);
$app->getRequest()->setRouter($router);
Locale::setLocale($context?->getPrimaryLocale() ?: 'ru');

$settings = new DeadlineSettings(new VestnikDeadlinesPlugin());

$orig = DB::table('review_assignments')->where('review_id', $reviewId)->first();
if (!$orig) {
    fwrite(STDERR, "review_id={$reviewId} not found\n");
    exit(1);
}
$submissionId = (int) $orig->submission_id;
$submission = Repo::submission()->get($submissionId);
$email = DB::table('users')->where('user_id', $orig->reviewer_id)->value('email');
$anchor = new DateTimeImmutable($orig->date_notified ?: $orig->date_assigned);

$conditions['confirmed']['date_confirmed'] = $anchor->modify('+9 days')->format('Y-m-d H:i:s');
$conditions['completed']['date_completed'] = $anchor->modify('+9 days')->format('Y-m-d H:i:s');

$baseEvent = (int) DB::table('event_log')->max('log_id');
$baseMail = (int) DB::table('email_log')->max('log_id');

$cleanup = function () use ($orig, $reviewId, $baseEvent, $baseMail) {
    DB::table('vestnik_deadline_states')->where('review_id', $reviewId)->delete();
    DB::table('event_log')->where('log_id', '>', $baseEvent)->delete();
    DB::table('email_log_users')->where('email_log_id', '>', $baseMail)->delete();
    DB::table('email_log')->where('log_id', '>', $baseMail)->delete();
    $row = (array) $orig;
    if (DB::table('review_assignments')->where('review_id', $reviewId)->exists()) {
        DB::table('review_assignments')->where('review_id', $reviewId)->update($row);
    } else {
        DB::table('review_assignments')->insert($row);
    }
};

$run = function (int $day, string $label) use ($settings, $anchor, $context, $submission, $reviewId, $submissionId, $pause) {
    $service = new ReviewerChainService($settings, new Clock($anchor->modify("+{$day} days")));
    $assignment = Repo::reviewAssignment()->get($reviewId, $submissionId);
    if ($assignment) {
        $service->processAssignment($context, $submission, $assignment);
    }
    $state = DB::table('vestnik_deadline_states')->where('review_id', $reviewId)->first();
    echo sprintf(
        "%s -> stage=%s, stopped=%s, назначение=%s\n",
        $label,
        $state->last_sent_stage ?? 'нет',
        $state->stopped_reason ?? 'null',
        DB::table('review_assignments')->where('review_id', $reviewId)->exists() ? 'есть' : 'снято'
    );
    if ($pause) {
        echo "   [Enter - дальше] ";
        fgets(STDIN);
    }
};

$cleanup();

try {
    echo "Рецензент: {$email}, сценарий: {$scenario}\n";
    if ($scenario === 'chain') {
        $run(7, 'День +7  (1-е напоминание)');
        $run(10, 'День +10 (писем быть не должно)');
        $run(14, 'День +14 (2-е напоминание)');
        $run(21, 'День +21 (снятие и уведомление редактору)');
    } else {
        $run(7, 'День +7  (1-е напоминание)');
        echo "--- На +9 день: {$scenario} ---\n";
        DB::table('review_assignments')->where('review_id', $reviewId)->update($conditions[$scenario]);
        $run(14, 'День +14 (писем быть не должно)');
        $run(21, 'День +21 (писем быть не должно)');
    }
} finally {
    $cleanup();
    echo "Cleanup done.\n";
}
