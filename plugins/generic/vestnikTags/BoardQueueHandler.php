<?php

namespace APP\plugins\generic\vestnikTags;

use APP\facades\Repo;
use APP\handler\Handler;
use APP\template\TemplateManager;
use APP\plugins\generic\vestnikTags\classes\BoardPool;
use Illuminate\Support\Facades\DB;
use PKP\security\authorization\ContextAccessPolicy;
use PKP\security\Role;

class BoardQueueHandler extends Handler
{
    public function __construct(private VestnikTagsPlugin $plugin)
    {
        parent::__construct();
        $this->_isBackendPage = true;
        $this->addRoleAssignment([Role::ROLE_ID_MANAGER, Role::ROLE_ID_SITE_ADMIN], ['index']);
    }

    public function authorize($request, &$args, $roleAssignments)
    {
        $this->addPolicy(new ContextAccessPolicy($request, $roleAssignments));
        return parent::authorize($request, $args, $roleAssignments);
    }

    public function index($args, $request)
    {
        $contextId = (int) $request->getContext()->getId();
        $assigned = BoardPool::assignments($contextId)->select('submission_id');
        $rows = DB::table('submissions')->where('context_id', $contextId)
            ->where('status', 1)->where('stage_id', 1)
            ->whereNotNull('date_submitted')
            ->whereNotIn('submission_id', $assigned)
            ->orderBy('date_submitted')->get();
        $articles = [];
        foreach ($rows as $row) {
            $publication = Repo::submission()->get($row->submission_id)?->getCurrentPublication();
            if (!$publication) continue;
            $keywords = [];
            foreach ($publication->getData('keywords') ?? [] as $list) {
                $keywords = array_merge($keywords, array_column($list, 'name'));
            }
            $articles[] = [
                'id' => $row->submission_id,
                'title' => $publication->getLocalizedData('title'),
                'keywords' => implode(', ', array_unique($keywords)),
                'date' => $row->date_submitted,
            ];
        }
        $this->setupTemplate($request);
        $template = TemplateManager::getManager($request);
        $template->assign(['pageTitleTranslated' => 'Нераспределённые статьи', 'articles' => $articles]);
        $template->display($this->plugin->getTemplateResource('boardQueue.tpl'));
    }
}
