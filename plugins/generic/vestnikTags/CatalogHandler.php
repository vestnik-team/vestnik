<?php

namespace APP\plugins\generic\vestnikTags;

use APP\handler\Handler;
use APP\template\TemplateManager;
use PKP\security\authorization\ContextAccessPolicy;
use PKP\security\Role;

class CatalogHandler extends Handler
{
    public VestnikTagsPlugin $plugin;

    public function __construct(VestnikTagsPlugin $plugin)
    {
        parent::__construct();
        $this->_isBackendPage = true;
        $this->plugin = $plugin;

        $this->addRoleAssignment(
            [Role::ROLE_ID_MANAGER, Role::ROLE_ID_SITE_ADMIN],
            ['index', 'save', 'delete']
        );
    }

    public function authorize($request, &$args, $roleAssignments)
    {
        $this->addPolicy(new ContextAccessPolicy($request, $roleAssignments));

        return parent::authorize($request, $args, $roleAssignments);
    }

    public function index($args, $request)
    {
        return $this->show($request);
    }

    // Добавление или редактирование тега.
    public function save($args, $request)
    {
        if (!$request->isPost() || !$request->checkCSRF()) {
            return $this->show($request, 'Неверный запрос, обновите страницу.');
        }

        $contextId = (int) $request->getContext()->getId();
        $tags = $this->plugin->getTags($contextId);

        $id = trim((string) $request->getUserVar('id'));
        $ru = trim((string) $request->getUserVar('nameRu'));
        $en = trim((string) $request->getUserVar('nameEn'));

        $synonyms = array_values(array_unique(array_filter(
            array_map('trim', preg_split(
                '/[,\n]+/u',
                (string) $request->getUserVar('synonyms')
            ))
        )));

        if ($ru === '' || $en === '') {
            return $this->show($request, 'Заполните оба названия.');
        }

        if ($id === '') {
            $id = trim(
                preg_replace('/[^a-z0-9]+/', '_', strtolower($en)),
                '_'
            );

            if ($id === '' || in_array($id, array_column($tags, 'id'), true)) {
                return $this->show(
                    $request,
                    'Не удалось создать тег: такой id уже есть или в английском названии нет латиницы.'
                );
            }

            $tags[] = [
                'id' => $id,
                'name' => ['ru' => $ru, 'en' => $en],
                'synonyms' => $synonyms,
            ];
        } else {
            $tags = array_map(
                fn($tag) => $tag['id'] === $id
                    ? array_merge($tag, [
                        'name' => ['ru' => $ru, 'en' => $en],
                        'synonyms' => $synonyms,
                    ])
                    : $tag,
                $tags
            );
        }

        $this->plugin->saveTags($contextId, $tags);
        $request->redirect(null, 'vestnikTagsCatalog');
    }

    // Удаление тега.
    public function delete($args, $request)
    {
        if ($request->isPost() && $request->checkCSRF()) {
            $contextId = (int) $request->getContext()->getId();
            $id = (string) $request->getUserVar('id');

            $tags = array_filter(
                $this->plugin->getTags($contextId),
                fn($tag) => $tag['id'] !== $id
            );

            $this->plugin->saveTags($contextId, $tags);
        }

        $request->redirect(null, 'vestnikTagsCatalog');
    }

    // Отображение справочника.
    private function show($request, ?string $error = null)
    {
        $this->setupTemplate($request);

        $templateMgr = TemplateManager::getManager($request);

        $tags = $this->plugin->getTags(
            (int) $request->getContext()->getId()
        );

        foreach ($tags as &$tag) {
            $tag['synonymsText'] = implode(', ', $tag['synonyms'] ?? []);
        }
        unset($tag);

        $templateMgr->addStyleSheet(
            'vestnikCatalogStyles',
            $request->getBaseUrl() . '/'
                . $this->plugin->getPluginPath()
                . '/css/catalog.css',
            ['contexts' => ['backend']]
        );

        $templateMgr->assign([
            'pageTitleTranslated' => 'Справочник тегов',
            'tags' => $tags,
            'tagCount' => count($tags),
            'error' => $error,
            'csrfToken' => $request->getSession()->token(),
        ]);

        $templateMgr->display(
            $this->plugin->getTemplateResource('catalog.tpl')
        );
    }
}
