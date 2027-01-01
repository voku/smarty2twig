{$key = $smarty.get.key}
get: {$smarty.get.foo|escape} {$smarty.get.$key|escape} {$smarty.get[$key]|escape} {$smarty.get.a.b.c} {$smarty.get['foo-bar']} {$smarty.get.nope|default:"nope"} {$smarty.get|@count}
post: {$smarty.post.foo} request: {$smarty.request.foo} {$smarty.request.key} cookies: {$smarty.cookies.theme|default:"light"}
session: {$smarty.session.user.name}{if $smarty.session.user.role == 'admin'} (admin){/if} {$smarty.session.cart|@count} {foreach $smarty.session.cart as $id => $n}{$id}x{$n}{if !$n@last}, {/if}{/foreach}

env: {$smarty.env.SHOP_ENV} const: {$smarty.const.SHOP_NAME|escape} server: {if $smarty.server.argv}cli{/if}{$smarty.server.REQUEST_METHOD|default:"-"}
logic: {if isset($smarty.get.page)}set{/if} {if empty($smarty.get.page)}empty{/if} {if $smarty.get.page === '0'}'0'{/if} {if !$smarty.get.nope && !isset($smarty.get.nope.x)}no{/if} {($smarty.get.foo) ? "`$smarty.get.key`!" : "?"}
{foreach ['get' => $smarty.get, 'post' => $smarty.post] as $name => $values}{foreach $values as $k => $v}{if is_array($v)}{continue}{/if}{$name}.{$k}={$v|escape};{/foreach}{/foreach}

{include file="parts/footer.tpl" shop="{$smarty.get.foo|upper|escape}"}
<form action="{$SCRIPT_NAME|regex_replace:"~.*/~":""}">{if isset($SCRIPT_NAME)}set{/if}</form>
