<article id="<{$key}>" data-json='<{$item|json_encode}>'>
    <h2><{$item.title}></h2><{$item.html nofilter}> <{$item.html}> <{$item.title|escape:'url'}> <{$item.title|upper|truncate:9}>
    <{if $item.status === Status::OPEN}>open<{else}>closed<{/if}><{if !$last}><hr><{/if}>
</article>
