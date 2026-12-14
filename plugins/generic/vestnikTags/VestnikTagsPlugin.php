<?php

namespace APP\plugins\generic\vestnikTags;

use APP\core\Application;
use PKP\core\Core;
use PKP\plugins\GenericPlugin;
use PKP\plugins\Hook;
use PKP\security\Role;

class VestnikTagsPlugin extends GenericPlugin
{
    public function register($category, $path, $mainContextId = null)
    {
        if (!parent::register($category, $path, $mainContextId)) {
            return false;
        }

        if (
            Application::isInstalled() &&
            !Application::isUpgrading() &&
            $this->getEnabled($mainContextId)
        ) {
            Hook::add('LoadHandler', $this->setPageHandler(...));
            Hook::add('TemplateManager::display', $this->addWorkflowScript(...));
            Hook::add('TemplateManager::display', $this->addCatalogScript(...));
        }

        return true;
    }

    public function setPageHandler(string $hookName, array $args): bool
    {
        $handler = &$args[3];

        if ($args[0] === 'vestnikTags') {
            $handler = new VestnikTagsHandler($this);

            return Hook::ABORT;
        }

        if ($args[0] === 'vestnikTagsBoardQueue') {
            $handler = new BoardQueueHandler($this);
            return Hook::ABORT;
        }

        if ($args[0] === 'vestnikTagsCatalog') {
            $handler = new CatalogHandler($this);

            return Hook::ABORT;
        }

        return Hook::CONTINUE;
    }

    // Миграция для создания таблицы тегов статей.
    public function getInstallMigration()
    {
        return new VestnikTagsSchemaMigration();
    }

    // Получает справочник тегов из настроек плагина.
    public function getTags(int $contextId): array
    {
        $tags = json_decode(
            (string) $this->getSetting($contextId, 'tags'),
            true
        );

        if ($tags === null) {
            $file = Core::getBaseDir() . '/'
                . $this->getPluginPath() . '/data/tags.json';

            $tags = json_decode(file_get_contents($file), true) ?? [];
            $this->saveTags($contextId, $tags);
        }

        return $tags;
    }

    // Сохраняет справочник тегов.
    public function saveTags(int $contextId, array $tags): void
    {
        $this->updateSetting(
            $contextId,
            'tags',
            json_encode(array_values($tags), JSON_UNESCAPED_UNICODE)
        );
    }

    public function getDisplayName(): string
    {
        return __('plugins.generic.vestnikTags.displayName');
    }

    public function getDescription(): string
    {
        return __('plugins.generic.vestnikTags.description');
    }

    // Подключает кнопку подбора рецензентов.
    public function addWorkflowScript(string $hookName, array $args): bool
    {
        $templateMgr = $args[0];
        $request = Application::get()->getRequest();
        $router = $request->getRouter();

        if ($router->getRequestedPage($request) !== 'dashboard') {
            return Hook::CONTINUE;
        }

        $context = $request->getContext();
        $user = $request->getUser();
        if (!$context || !$user) return Hook::CONTINUE;
        $boardMode = $user->hasRole([Role::ROLE_ID_MANAGER], $context->getId())
            || $user->hasRole([Role::ROLE_ID_SITE_ADMIN], 0);
        if (!$boardMode && !$user->hasRole([Role::ROLE_ID_SUB_EDITOR], $context->getId())) return Hook::CONTINUE;

        $templateMgr->addJavaScript(
            'vestnikReviewerButton',
            $request->getBaseUrl() . '/'
                . $this->getPluginPath()
                . '/js/workflow.js?board=' . (int) $boardMode,
            ['contexts' => ['backend']]
        );

        return Hook::CONTINUE;
    }

    // Добавляет переход к справочнику тегов.
    public function addCatalogScript(string $hookName, array $args): bool
    {
        $templateMgr = $args[0];
        $request = Application::get()->getRequest();

        $context = $request->getContext();
        $user = $request->getUser();

        if (!$context || !$user) {
            return Hook::CONTINUE;
        }

        if (
            !$user->hasRole([Role::ROLE_ID_MANAGER], $context->getId()) &&
            !$user->hasRole([Role::ROLE_ID_SITE_ADMIN], 0)
        ) {
            return Hook::CONTINUE;
        }

        $catalogUrl = $request->getDispatcher()->url(
            $request,
            Application::ROUTE_PAGE,
            $context->getPath(),
            'vestnikTagsCatalog',
            'index'
        );

        $queueUrl = $request->getDispatcher()->url($request, Application::ROUTE_PAGE,
            $context->getPath(), 'vestnikTagsBoardQueue', 'index');

        $templateMgr->addJavaScript(
            'vestnikCatalogMenu',
            $request->getBaseUrl() . '/'
                . $this->getPluginPath()
                . '/js/catalogMenu.js?catalogUrl='
                . rawurlencode($catalogUrl) . '&queueUrl=' . rawurlencode($queueUrl),
            ['contexts' => ['backend']]
        );

        return Hook::CONTINUE;
    }
}