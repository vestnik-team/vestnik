{extends file="layouts/backend.tpl"}
{block name="page"}
<div class="pkp_page_content">
    <h1>Нераспределённые статьи</h1>
    {if !$articles}<p>Нет статей без назначенного члена редколлегии.</p>{/if}
    {foreach from=$articles item=article}
        <section style="padding: 16px; border-bottom: 1px solid #ddd">
            <h2>{$article.title|escape}</h2>
            <p>Дата подачи: {$article.date|escape}</p>
            <p>Ключевые слова: {$article.keywords|escape}</p>
            <a class="pkpButton" href="{url page="vestnikTags" op="index" submissionId=$article.id}">Подтвердить теги и подобрать члена редколлегии</a>
        </section>
    {/foreach}
</div>
{/block}
