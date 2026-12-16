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

$plugin = new VestnikDeadlinesPlugin();
$plugin->register('generic', 'plugins/generic/vestnikDeadlines');
$settings = new DeadlineSettings($plugin);

$reviewId = (int) (getenv('REVIEW_ID') ?: 1);

$origAssignment = DB::table('review_assignments')->where('review_id', $reviewId)->first();
if (!$origAssignment) {
    fwrite(STDERR, "review_id=1 not found\n");
    exit(1);
}

$anchor = new DateTimeImmutable($origAssignment->date_notified ?: $origAssignment->date_assigned);
$submission = Repo::submission()->get(1);

$baseEvent = (int) DB::table('event_log')->max('log_id');
$baseMail = (int) DB::table('email_log')->max('log_id');

$cleanup = function () use ($origAssignment, $baseEvent, $baseMail, $reviewId) {
    DB::table('event_log')->where('log_id', '>', $baseEvent)->delete();
    DB::table('email_log_users')->where('email_log_id', '>', $baseMail)->delete();
    DB::table('email_log')->where('log_id', '>', $baseMail)->delete();
    DB::table('vestnik_deadline_states')->where('review_id', $reviewId)->delete();
    $rowArray = (array) $origAssignment;
    if (DB::table('review_assignments')->where('review_id', $reviewId)->exists()) {
        DB::table('review_assignments')->where('review_id', $reviewId)->update($rowArray);
    } else {
        DB::table('review_assignments')->insert($rowArray);
    }
};

$cleanup();

try {
    foreach ([7, 10, 14] as $day) {
        $service = new ReviewerChainService($settings, new Clock($anchor->modify("+{$day} days")));
        $service->processAssignment($context, $submission, Repo::reviewAssignment()->get($reviewId, 1));
        $state = DB::table('vestnik_deadline_states')->where('review_id', $reviewId)->first();
        echo sprintf("Day +%2d -> stage=%s, stopped=%s\n", $day, $state->last_sent_stage ?? 'null', $state->stopped_reason ?? 'null');
    }

    DB::table('review_assignments')->where('review_id', $reviewId)->update([
        'date_confirmed' => $anchor->modify('+15 days')->format('Y-m-d H:i:s'),
    ]);
    $serviceStop = new ReviewerChainService($settings, new Clock($anchor->modify('+21 days')));
    $serviceStop->processAssignment($context, $submission, Repo::reviewAssignment()->get($reviewId, 1));
    $stateStop = DB::table('vestnik_deadline_states')->where('review_id', $reviewId)->first();
    echo sprintf(
        "Stop +21d -> stage=%s, stopped=%s, exists=%s\n",
        $stateStop->last_sent_stage ?? 'null',
        $stateStop->stopped_reason ?? 'null',
        DB::table('review_assignments')->where('review_id', $reviewId)->exists() ? 'yes' : 'no'
    );

    DB::table('review_assignments')->where('review_id', $reviewId)->update(['date_confirmed' => null]);
    DB::table('vestnik_deadline_states')->where('review_id', $reviewId)->update(['last_sent_stage' => 2, 'stopped_reason' => null]);

    $serviceWithdraw = new ReviewerChainService($settings, new Clock($anchor->modify('+21 days')));
    $serviceWithdraw->processAssignment($context, $submission, Repo::reviewAssignment()->get($reviewId, 1));

    $stateWithdraw = DB::table('vestnik_deadline_states')->where('review_id', $reviewId)->first();
    $lastEvent = DB::table('event_log')->where('assoc_type', 1048585)->where('assoc_id', 1)->orderBy('log_id', 'desc')->first();
    echo sprintf(
        "Withdraw +21d -> stage=%s, exists=%s, event=%s\n",
        $stateWithdraw->last_sent_stage ?? 'null',
        DB::table('review_assignments')->where('review_id', $reviewId)->exists() ? 'yes' : 'no',
        $lastEvent->message ?? 'none'
    );
} finally {
    $cleanup();
    echo "Cleanup done.\n";
}
