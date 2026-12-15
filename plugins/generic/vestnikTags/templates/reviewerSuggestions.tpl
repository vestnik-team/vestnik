{extends file="layouts/backend.tpl"}

{block name="page"}
<style>
    .vestnik-reviewers {
        background: white;
        padding: 24px;
        border: 1px solid #ddd;
        border-radius: 4px;
    }

    .vestnik-reviewers h1 {
        font-size: 24px;
        margin: 16px 0;
    } 

    .vestnik-reviewers h2 {
        margin: 20px 0;
    }

    .vestnik-reviewers button {
        background: white;
        border: 1px solid #ccc;
        border-radius: 4px;
        padding: 8px 14px;
        color: #006798;
        font-weight: 600;
        cursor: pointer;
    }

    #confirm-tags {
        background: #006798;
        color: white;
    }

    #extra-tag {
        max-width: 100%;
        padding: 8px;
        border: 1px solid #ccc;
    }

    #reviewer-results {
        overflow-x: auto;
    }

    #reviewer-results th {
        background: #e9edef;
        text-align: left;
    }

    .tag-score {
        display: inline-block;
        margin-left: 8px;
        padding: 2px 8px;
        border-radius: 4px;
        background: #e5f1f7;
        color: #006798;
        font-size: 13px;
        font-weight: 600;
    }
</style>

<div class="pkp_page_content vestnik-reviewers">
    <a class="pkpButton"
        href="{url page="workflow" op="access" path=$submissionId}">
        ← Вернуться к статье
    </a>

    <h1>{$pageTitleTranslated|escape}</h1>

    <h2>{$articleTitle|escape}</h2>

    {if $waitingForTags}
        <p>Секретарь ещё не подтвердил теги статьи. Подбор станет доступен после подтверждения.</p>
    {else}
    <h3>Теги статьи</h3>
    {if !$boardMode}<p>Используются подтверждённые теги статьи. При необходимости их можно уточнить.</p>{/if}
    
    <p class="tag-score-description">
        Оценка релевантности рассчитана на основе эвристик,
        не является вероятностью и требует ручной проверки.
    </p>

    <form method="post" id="tag-form">

        <input type="hidden" name="csrfToken" value="{$csrfToken|escape}">
        <input type="hidden" name="submissionId" value="{$submissionId}">
        <input type="hidden" name="tagAction" value="confirm">

        <div id="selected-tags">

            {if !$visibleIds}
                <p>Подходящие теги автоматически не найдены.</p>
            {/if}

            {foreach from=$tags item=tag}
                {if in_array($tag.id, $visibleIds)}

                    <div class="tag-item">

                        <label>
                            <input type="checkbox"
                                name="confirmedTags[]"
                                value="{$tag.id|escape}"
                                {if in_array($tag.id, $effectiveTags)}checked{/if}>

                            <span class="tag-name">{$tag.name.ru|escape}</span>

                            {if isset($tagScores[$tag.id])}
                                <span class="tag-score">
                                    {$tagPercents[$tag.id]}%
                                </span>

                                {if $tagScores[$tag.id] >= 8}
                                    <span class="tag-relevance relevance-high">
                                        Высокая релевантность
                                    </span>
                                {elseif $tagScores[$tag.id] >= 4}
                                    <span class="tag-relevance relevance-medium">
                                        Средняя релевантность
                                    </span>
                                {else}
                                    <span class="tag-relevance relevance-low">
                                        Низкая релевантность
                                    </span>
                                {/if}
                            {/if}

                        </label>

                        {if isset($tagSources[$tag.id])}

                            <div class="tag-sources">
                                {foreach from=$fieldNames key=field item=fieldName}
                                    <div>{$fieldName|escape}: <strong>{$tagRatings[$tag.id][$field]}/5</strong></div>
                                {/foreach}
                            </div>
                            <details class="tag-sources">
                                <summary>Совпадения</summary>
                                {foreach from=$tagSources[$tag.id] item=source}

                                    <div>
                                        {$fieldNames[$source.field]|escape}:

                                        {if $source.field === 'fullText'}
                                            {$source.count|escape} упоминаний
                                        {else}
                                            «{$source.matchedText|escape}»
                                            ({$source.locale|escape})
                                        {/if}
                                    </div>

                                {/foreach}
                            </details>

                        {else}

                            <div class="tag-sources">
                                Добавлен вручную
                            </div>

                        {/if}

                    </div>

                {/if}
            {/foreach}
        </div>

        <p>
            <select id="extra-tag">
                <option value="">Выберите другой тег</option>

                {foreach from=$tags item=tag}
                    {if !in_array($tag.id, $visibleIds)}
                        <option value="{$tag.id|escape}">
                            {$tag.name.ru|escape}
                        </option>
                    {/if}
                {/foreach}

            </select>

            <button type="button" id="add-tag" class="pkpButton">
                Добавить
            </button>
        </p>

        <button type="submit" id="confirm-tags" class="pkpButton">
            Подтвердить теги
        </button>

        <p id="save-status" role="status"></p>

    </form>

    <h2>{if $boardMode}Подходящие члены редколлегии{else}Подходящие рецензенты{/if}</h2>

    <div id="reviewer-results"
         aria-live="polite"
         data-board-mode="{if $boardMode}1{else}0{/if}"
         data-reviewers="{$reviewersJson|escape}"
         data-needs-save="{if $needsSave}1{else}0{/if}">
    </div>

    {if $inviteAction}
        <div id="native-invite" hidden>
            {include file="linkAction/linkAction.tpl"
                action=$inviteAction
                contextId="vestnikReviewers"}
        </div>

        <p id="invite-status" role="status"></p>
        {if $boardMode}
            <p>Окончательное назначение выполняется в штатном окне OJS.</p>
        {/if}
    {elseif $boardMode}
        <p>Сначала подтвердите теги статьи.</p>
    {else}
        <p>Приглашение доступно на этапе рецензирования.</p>
    {/if}

    <script src="{$scriptUrl|escape}" defer></script>
    {/if}

</div>

{/block}