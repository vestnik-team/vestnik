<?php

namespace APP\plugins\generic\vestnikTags\classes;

use Illuminate\Support\Facades\DB;
use PKP\security\Role;

class BoardPool
{
    // Штатная группа редактора раздела, переименованная в «Член редколлегии».
    public static function groupIds(int $contextId): array
    {
        return DB::table('user_groups as g')
            ->join('user_group_settings as gs', 'gs.user_group_id', '=', 'g.user_group_id')
            ->where('g.context_id', $contextId)
            ->where('g.role_id', Role::ROLE_ID_SUB_EDITOR)
            ->where('gs.setting_name', 'nameLocaleKey')
            ->where('gs.setting_value', 'default.groups.name.sectionEditor')
            ->pluck('g.user_group_id')->all();
    }

    public static function memberIds(int $contextId): array
    {
        return DB::table('user_user_groups')
            ->whereIn('user_group_id', self::groupIds($contextId))
            ->where(fn($q) => $q->whereNull('date_start')->orWhere('date_start', '<=', date('Y-m-d H:i:s')))
            ->where(fn($q) => $q->whereNull('date_end')->orWhere('date_end', '>', date('Y-m-d H:i:s')))
            ->pluck('user_id')->map(fn($id) => (int) $id)->unique()->values()->all();
    }

    public static function assignments(int $contextId)
    {
        return DB::table('stage_assignments')
            ->whereIn('stage_assignments.user_group_id', self::groupIds($contextId));
    }
}
