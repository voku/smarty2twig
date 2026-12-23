{assign var=sum value=0}
{foreach from=$cart.items item=item}
{math equation="q * p" q=$item.qty p=$item.price assign=line}
{assign var=sum value=$sum+$line}
{$item.qty} x {$item.name}: {$line|price}
{/foreach}
Sum: {$sum|price} {if $sum > 20 && $sum < 100}free shipping{/if}
<select name="country">{html_options options=$countries selected="at"}</select>
{include file="parts/line.tpl" text="A {$page} line"}{$text|default:"text is gone"}
