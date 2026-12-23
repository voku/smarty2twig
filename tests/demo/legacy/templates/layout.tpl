{* the main layout *}
<!DOCTYPE html>
<html>
<head>
    <title>{#title#|default:$shop|escape} - {$shop|escape:'html'}</title>
    <style type="text/css">
        body { color: {#color#|default:'black'}; }
        {literal}.a { margin: 0 } .b{margin:0}{/literal}
    </style>
    <script>var page = '{$page|escape:"quotes"}'; function f() { return { a: 1 }; }</script>
</head>
<body class="{$page}{if $user && $user->admin} admin{/if}">
{menu active=$page} {$menu_count}
{include file=$content_template}
@@MARKER@@
{include file="parts/footer.tpl" year=$smarty.now|date_format:"%Y"}
</body>
</html>
