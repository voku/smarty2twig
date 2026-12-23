<{extends file="base.tpl"}>
<{block name="title" prepend}>Home | <{/block}>
<{block name="footer"}><{$smarty.block.parent}><small>more</small><{/block}>

<{block name="content"}>
    <{function name="tree" nodes=[] level=0}>
        <ul class="level-<{$level}>">
        <{foreach $nodes as $node}>
            <li><{$node.name}><{if $node.children}><{tree nodes=$node.children level=$level+1}><{/if}></li>
        <{/foreach}>
        </ul>
    <{/function}>
    <h1>Hi <{$user->getName()}> <{$user->getName()|excerpt:3}> <{if $user->can('edit') and !$user->can('delete')}>(editor)<{/if}></h1>
    <{foreach $items as $key => $item}>
        <{include file="partials/item.tpl" item=$item key=$key last=$item@last}>
    <{foreachelse}>
        <p>empty</p>
    <{/foreach}>
    <{tree nodes=$tree}>
    <{$x = ['a' => 1, 'b' => [2, 3]]}><{$x.b[1]}> <{$x['a'] + 1}> <{"<`$x.a`>"}> <{$user->roles|@implode:", "}>
    <{for $i = 1 to 3}><{$i}><{if $i < 3}>-<{/if}><{/for}>
    <{$status = Status::OPEN}><{Status::label($status)}> <{$items.a.title|default:'none'}> <{($empty) ? 'full' : 'nothing'}>
    <{ldelim}>raw<{rdelim}> { "json": true }
<{/block}>
