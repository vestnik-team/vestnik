<?php

namespace APP\plugins\generic\vestnikConverter;

use APP\core\Application;
use APP\plugins\generic\vestnikConverter\classes\ConversionAccess;
use APP\plugins\generic\vestnikConverter\classes\ConversionController;
use APP\plugins\generic\vestnikConverter\classes\ConversionJournalHandler;
use APP\plugins\generic\vestnikConverter\classes\ConversionJobs;
use APP\submission\maps\Schema;
use APP\submission\Submission;
use APP\template\TemplateManager;
use PKP\core\APIRouter;
use PKP\core\PKPBaseController;
use PKP\core\PKPPageRouter;
use PKP\plugins\GenericPlugin;
use PKP\plugins\Hook;

class VestnikConverterPlugin extends GenericPlugin
{
    public function register($category, $path, $mainContextId = null)
    {
        if (!parent::register($category, $path, $mainContextId)) {
            return false;
        }

        if (!Application::isInstalled() || Application::isUpgrading() || !$this->getEnabled($mainContextId)) {
            return true;
        }

        Hook::add('LoadHandler', function (string $name, array $args) {
            if ($args[0] !== 'vestnikConversionJournal') {
                return Hook::CONTINUE;
            }
            $args[3] = new ConversionJournalHandler($this);
            return Hook::ABORT;
        });

        app('maps')->extend(Schema::class, $this->addSourceFiles(...));

        Hook::add('APIHandler::endpoints::plugin', static function (string $name, APIRouter $router) {
            $router->registerPluginApiControllers([new ConversionController()]);
            return Hook::CONTINUE;
        });

        $request = Application::get()->getRequest();
        if (!$request->getRouter() instanceof PKPPageRouter) {
            return true;
        }

        $page = $request->getRequestedPage();
        if ($page === 'workflow' || ($page === 'dashboard' && $request->getRequestedOp() === 'editorial')) {
            $template = TemplateManager::getManager($request);
            $template->setConstants([
                'VESTNIK_CONVERTER' => [
                    'tabLabel' => __('plugins.generic.vestnikConverter.tabLabel'),
                    'history' => __('plugins.generic.vestnikConverter.history'),
                    'downloadLog' => __('plugins.generic.vestnikConverter.downloadLog'),
                    'emptyHistory' => __('plugins.generic.vestnikConverter.emptyHistory'),
                    'previous' => __('plugins.generic.vestnikConverter.previous'),
                    'next' => __('plugins.generic.vestnikConverter.next'),
                    'journal' => __('plugins.generic.vestnikConverter.journal'),
                    'publicationVersion' => __('plugins.generic.vestnikConverter.publicationVersion'),
                    'finishedAt' => __('plugins.generic.vestnikConverter.finishedAt'),
                    'createdAt' => __('plugins.generic.vestnikConverter.createdAt'),
                    'journalUrl' => $request->url(null, 'vestnikConversionJournal'),
                    'mode' => __('plugins.generic.vestnikConverter.mode'),
                    'draftMode' => __('plugins.generic.vestnikConverter.draftMode'),
                    'issueMode' => __('plugins.generic.vestnikConverter.issueMode'),
                    'issueHelp' => __('plugins.generic.vestnikConverter.issueHelp'),
                    'issueSummary' => __('plugins.generic.vestnikConverter.issueSummary'),
                    'issueDoiLabel' => __('plugins.generic.vestnikConverter.issueDoiLabel'),
                    'sourceLabel' => __('plugins.generic.vestnikConverter.sourceLabel'),
                    'sourcePlaceholder' => __('plugins.generic.vestnikConverter.sourcePlaceholder'),
                    'noSources' => __('plugins.generic.vestnikConverter.noSources'),
                    'convert' => __('plugins.generic.vestnikConverter.convert'),
                    'running' => __('plugins.generic.vestnikConverter.running'),
                    'done' => __('plugins.generic.vestnikConverter.done'),
                    'failed' => __('plugins.generic.vestnikConverter.failed'),
                    'requestError' => __('plugins.generic.vestnikConverter.requestError'),
                    'productionOnly' => __('plugins.generic.vestnikConverter.error.productionOnly'),
                    'csrfToken' => $request->getSession()->token(),
                    'apiUrl' => $request->getDispatcher()->url(
                        $request, Application::ROUTE_API, $request->getContext()->getPath(), 'vestnikConverter'
                    ),
                ],
            ]);
            $script = $this->getPluginPath() . '/js/publicationTab.js';
            $template->addJavaScript(
                'vestnikConverterPublicationTab',
                $request->getBaseUrl() . '/' . $script . '?v=' . filemtime($script),
                ['contexts' => ['backend'], 'priority' => TemplateManager::STYLE_SEQUENCE_LAST],
            );
        }

        return true;
    }

    private function addSourceFiles(array $output, Submission $submission, Schema $map): array
    {
        $routeName = PKPBaseController::getRequestedRoute()?->getName() ?? '';
        if (!str_ends_with($routeName, 'submission.getSubmission')) {
            return $output;
        }

        $user = Application::get()->getRequest()->getUser();
        if (!$user || !ConversionAccess::canUse($submission, $user, $map->userRoles)) {
            return $output;
        }

        $output['vestnikConverterSources'] = ConversionJobs::sources($submission);
        return $output;
    }

    public function getDisplayName(): string
    {
        return __('plugins.generic.vestnikConverter.displayName');
    }

    public function getDescription(): string
    {
        return __('plugins.generic.vestnikConverter.description');
    }
}
