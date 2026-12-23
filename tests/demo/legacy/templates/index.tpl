<h1>Hello {$user->name|escape} ({$user->name|initials})</h1>
{foreach from=$products item=product key=i name=list}
    {if $smarty.foreach.list.first}<table>{/if}
    <tr class="{cycle values="odd,even"}">
        <td>{$smarty.foreach.list.iteration}/{$smarty.foreach.list.total}</td>
        <td><a href="{url page="product" id=$product.id}">{$product.name|escape|upper}</a></td>
        <td>{$product.price|price}{if $product.price gt 1000} <b>!</b>{/if}</td>
        <td>{section name=t loop=$product.tags}{$product.tags[t]}{if !$smarty.section.t.last}, {/if}{sectionelse}no tags{/section}</td>
        <td>{if $product.stock eq 0}sold out{elseif $product.stock lt 5}only {$product.stock} left{else}ok{/if}</td>
    </tr>
    {if $smarty.foreach.list.last}</table>{/if}
{foreachelse}
    <p>nothing</p>
{/foreach}
{box class="info"}
    {foreach $messages as $m}{$m@index}={$m}{if !$m@last}; {/if}{/foreach}
{/box}
{assign var="total" value=0}
{foreach from=$products item=product}{assign var="total" value=$total+$product.price*$product.stock}{/foreach}
Total: {$total|price:"$"} {$total|string_format:"%.1f"}
{capture name="extra"}captured {$products|@count}{/capture}
{$smarty.capture.extra|capitalize} {"a `$products[0].name` b"|replace:"&":"+"}
{strip}
    <ul>
        <li>one</li>
        <li>two</li>
    </ul>
{/strip}
