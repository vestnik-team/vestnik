<?php

namespace APP\plugins\generic\vestnikTags;

use APP\core\Application;
use APP\facades\Repo;
use APP\handler\Handler;
use APP\template\TemplateManager;
use PKP\db\DAORegistry;
use PKP\security\authorization\SubmissionAccessPolicy;
use PKP\security\Role;
use PKP\linkAction\LinkAction;
use PKP\linkAction\request\AjaxModal;
use PKP\controllers\grid\users\reviewer\PKPReviewerGridHandler;
use APP\plugins\generic\vestnikTags\classes\TagSuggester;
use APP\plugins\generic\vestnikTags\classes\TagStorage;
use APP\plugins\generic\vestnikTags\classes\ReviewerSuggester;

class VestnikTagsHandler extends Handler
{
    public VestnikTagsPlugin $plugin;

    public function __construct(VestnikTagsPlugin $plugin)
    {
        parent::__construct();
        $this->_isBackendPage = true;
        $this->plugin = $plugin;

        $this->addRoleAssignment(
            [
                Role::ROLE_ID_MANAGER,
                Role::ROLE_ID_SUB_EDITOR,
                Role::ROLE_ID_SITE_ADMIN,
            ],
            ['index']
        );
    }

    // Проверяет доступ к конкретной статье.
    public function authorize($request, &$args, $roleAssignments)
    {
        $this->addPolicy(
            new SubmissionAccessPolicy($request, $args, $roleAssignments)
        );

        return parent::authorize($request, $args, $roleAssignments);
    }

    public function index($args, $request)
    {
        $context = $request->getContext();
        $contextId = (int) $context->getId();
        $submissionId = (int) $request->getUserVar('submissionId');
        $submission = Repo::submission()->get($submissionId);

        if (!$submission ||
            (int) $submission->getData('contextId') !== $contextId) {
            http_response_code(404);
            return;
        }

        $publication = $submission->getCurrentPublication();
        $tags = $this->plugin->getTags($contextId);
        $allowedIds = array_column($tags, 'id');

        $keywords = [];

        foreach ($publication->getData('keywords') ?? [] as $locale => $list) {
            $keywords[$locale] = array_column($list, 'name');
        }

        $suggester = new TagSuggester($tags);
        $storage = new TagStorage();
        $reviewerSuggester = new ReviewerSuggester($tags);

        $suggestedTags = $suggester->suggestTags(
            $publication->getData('title') ?? [],
            $publication->getData('abstract') ?? [],
            $keywords
        );

        // Обработка сохранения и предварительного подбора.
        if ($request->isPost()) {
            if (!$request->checkCSRF() || !$request->getUser()) {
                http_response_code(403);
                return;
            }

            $action = $_POST['tagAction'] ?? '';

            if ($action === 'suggest') {
                $storage->saveSuggestedTags($submissionId, $suggestedTags);
                http_response_code(204);
                return;
            }

            if (!in_array($action, ['confirm', 'preview'], true)) {
                http_response_code(400);
                return;
            }

            $selectedTags = $_POST['confirmedTags'] ?? [];

            if (!is_array($selectedTags)) {
                http_response_code(400);
                return;
            }

            foreach ($selectedTags as $id) {
                if (!is_string($id) || !in_array($id, $allowedIds, true)) {
                    http_response_code(400);
                    return;
                }
            }

            if ($action === 'preview') {
                header('Content-Type: application/json; charset=utf-8');

                echo json_encode(
                    $reviewerSuggester->suggestReviewers(
                        $contextId,
                        $submissionId,
                        $selectedTags
                    ),
                    JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
                );

                return;
            }

            $storage->saveSuggestedTags($submissionId, $suggestedTags);

            $storage->saveConfirmedTags(
                $submissionId,
                $selectedTags,
                $request->getUser()->getId()
            );

            $request->redirect(null, 'vestnikTags', 'index', null, [
                'submissionId' => $submissionId,
            ]);

            return;
        }

        $suggestedIds = array_column($suggestedTags, 'id');
        $confirmedTags = $storage->getConfirmedTags($submissionId);

        $effectiveTags = array_values(array_intersect(
            $confirmedTags ?? $suggestedIds,
            $allowedIds
        ));

        $visibleIds = array_unique(array_merge(
            $suggestedIds,
            $confirmedTags ?? []
        ));

        $reviewers = $reviewerSuggester->suggestReviewers(
            $contextId,
            $submissionId,
            $effectiveTags
        );

        // Получаем текущий раунд рецензирования.
        $stageId = (int) $submission->getData('stageId');

        $reviewRound = DAORegistry::getDAO('ReviewRoundDAO')
            ->getLastReviewRoundBySubmissionId($submissionId, $stageId);

        $inviteAction = null;

        // Штатная форма назначения доступна при наличии раунда.
        if ($reviewRound) {
            $url = $request->getDispatcher()->url(
                $request,
                Application::ROUTE_COMPONENT,
                $context->getPath(),
                'grid.users.reviewer.ReviewerGridHandler',
                'showReviewerForm',
                null,
                [
                    'submissionId' => $submissionId,
                    'stageId' => $stageId,
                    'reviewRoundId' => $reviewRound->getId(),
                    'selectionType' => PKPReviewerGridHandler::REVIEWER_SELECT_ADVANCED_SEARCH,
                ]
            );

            $inviteAction = new LinkAction(
                'inviteReviewer',
                new AjaxModal($url, 'Пригласить рецензента'),
                'Пригласить рецензента'
            );
        }

        $this->setupTemplate($request);

        $templateMgr = TemplateManager::getManager($request);

        $templateMgr->addStyleSheet(
            'vestnikReviewerStyles',
            $request->getBaseUrl() . '/'
                . $this->plugin->getPluginPath()
                . '/css/reviewerSuggestions.css',
            ['contexts' => ['backend']]
        );

        // Источники совпадений для каждого предложенного тега.
        $tagSources = array_column($suggestedTags, 'sources', 'id');

        $fieldNames = [
            'title' => 'Название',
            'abstract' => 'Аннотация',
            'keywords' => 'Ключевые слова',
        ];

        $templateMgr->assign([
            'pageTitleTranslated' => 'Подбор рецензентов',
            'submissionId' => $submissionId,
            'articleTitle' => $publication->getLocalizedData('title'),
            'tags' => $tags,
            'visibleIds' => $visibleIds,
            'effectiveTags' => $effectiveTags,
            'reviewersJson' => json_encode(
                $reviewers,
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
            ),
            'needsSave' => $storage->getSuggestedTags($submissionId) !== $suggestedTags
                || $suggestedTags === [],
            'csrfToken' => $request->getSession()->token(),
            'inviteAction' => $inviteAction,
            'scriptUrl' => $request->getBaseUrl() . '/'
                . $this->plugin->getPluginPath()
                . '/js/reviewerSuggestions.js',
            'tagSources' => $tagSources,
            'fieldNames' => $fieldNames,
        ]);

        $templateMgr->display(
            $this->plugin->getTemplateResource('reviewerSuggestions.tpl')
        );
    }
}