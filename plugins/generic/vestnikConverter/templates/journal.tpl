{extends file="layouts/backend.tpl"}

{block name="page"}
    <div v-pre class="page space-y-4 p-4">
        <h1>{translate key="plugins.generic.vestnikConverter.journal"}</h1>
        <form method="get" action="{url page="vestnikConversionJournal" op="index"}" class="flex flex-wrap items-end gap-4">
            <label>
                <span class="block">{translate key="plugins.generic.vestnikConverter.articleId"}</span>
                <input type="number" min="1" name="submissionId" value="{$conversionFilters.submissionId|escape}" class="rounded border p-2">
            </label>
            <label>
                <span class="block">{translate key="common.status"}</span>
                <select name="status" class="rounded border p-2">
                    <option value="">{translate key="plugins.generic.vestnikConverter.allStatuses"}</option>
                    {foreach from=$conversionStatuses item=conversionStatus}
                        <option value="{$conversionStatus|escape}"{if $conversionFilters.status === $conversionStatus} selected{/if}>
                            {translate key="plugins.generic.vestnikConverter."|cat:$conversionStatus}
                        </option>
                    {/foreach}
                </select>
            </label>
            <button type="submit" class="pkpButton">{translate key="plugins.generic.vestnikConverter.filter"}</button>
        </form>

        {if $conversionJobs}
            <div class="overflow-x-auto">
                <table class="w-full text-start">
                    <thead>
                        <tr class="border-b">
                            <th class="p-2">{translate key="plugins.generic.vestnikConverter.articleId"}</th>
                            <th class="p-2">{translate key="plugins.generic.vestnikConverter.sourceLabel"}</th>
                            <th class="p-2">{translate key="plugins.generic.vestnikConverter.initiator"}</th>
                            <th class="p-2">{translate key="plugins.generic.vestnikConverter.createdAt"}</th>
                            <th class="p-2">{translate key="plugins.generic.vestnikConverter.finishedAt"}</th>
                            <th class="p-2">{translate key="common.status"}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {foreach from=$conversionJobs item=job}
                            <tr class="border-b align-top">
                                <td class="p-2">
                                    {if $job->articleUrl}<a href="{$job->articleUrl|escape}">{/if}
                                        #{$job->submission_id|escape} {$job->title|escape}
                                    {if $job->articleUrl}</a>{/if}
                                </td>
                                <td class="p-2">{$job->source_name|escape} (#{$job->source_id|escape})</td>
                                <td class="p-2">{$job->userName|escape|default:"—"}</td>
                                <td class="p-2" style="white-space: nowrap">{if $job->created_at}{$job->created_at|date_format:"d.m.Y H:i"}{else}—{/if}</td>
                                <td class="p-2" style="white-space: nowrap">{if $job->finished_at}{$job->finished_at|date_format:"d.m.Y H:i"}{else}—{/if}</td>
                                <td class="p-2">
                                    {translate key="plugins.generic.vestnikConverter."|cat:$job->status}
                                    {if $job->error_code}
                                        <div>{translate key="plugins.generic.vestnikConverter.error."|cat:$job->error_code} {$job->error_detail|escape}</div>
                                    {/if}
                                </td>
                            </tr>
                        {/foreach}
                    </tbody>
                </table>
            </div>
        {else}
            <p>{translate key="plugins.generic.vestnikConverter.emptyHistory"}</p>
        {/if}

        <nav class="flex gap-4">
            {if $conversionPrevious}<a href="{$conversionPrevious|escape}">{translate key="plugins.generic.vestnikConverter.previous"}</a>{/if}
            {if $conversionNext}<a href="{$conversionNext|escape}">{translate key="plugins.generic.vestnikConverter.next"}</a>{/if}
        </nav>
    </div>
{/block}
