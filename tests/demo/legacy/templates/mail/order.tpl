Dear customer,
{foreach from=$cart.items item=i}
  * {$i.name|truncate:10} x{$i.qty}
{/foreach}
Thanks, {$shop}
