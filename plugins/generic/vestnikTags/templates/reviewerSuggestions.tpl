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
</style>

<div class="pkp_page_content vestnik-reviewers">
    <a class="pkpButton"
        href="{url page="workflow" op="access" path=$submissionId}">
        ← Вернуться к статье
    </a>

    <h1>Подбор рецензентов</h1>

    <h2>{$articleTitle|escape}</h2>

    <h3>Теги статьи</h3>

    <form method="post" id="tag-form">

        <input type="hidden" name="csrfToken" value="{$csrfToken|escape}">
        <input type="hidden" name="submissionId" value="{$submissionId}">
        <input type="hidden" name="tagAction" value="confirm">

        <div id="selected-tags">
            {foreach from=$tags item=tag}
                {if in_array($tag.id, $visibleIds)}

                    <div class="tag-item">

                        <label>
                            <input type="checkbox"
                                name="confirmedTags[]"
                                value="{$tag.id|escape}"
                                {if in_array($tag.id, $effectiveTags)}checked{/if}>

                            {$tag.name.ru|escape}
                        </label>

                        {if isset($tagSources[$tag.id])}

                            <div class="tag-sources">
                                {foreach from=$tagSources[$tag.id] item=source}

                                    <div>
                                        {$fieldNames[$source.field]|escape}:
                                        «{$source.matchedText|escape}»
                                        ({$source.locale|escape})
                                    </div>

                                {/foreach}
                            </div>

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

    <h2>Подходящие рецензенты</h2>

    <div id="reviewer-results"
         aria-live="polite"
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
    {else}
        <p>Приглашение доступно на этапе рецензирования.</p>
    {/if}

    <script src="{$scriptUrl|escape}" defer></script>

</div>

{/block}