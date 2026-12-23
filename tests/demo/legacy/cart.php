<?php
require dirname(__FILE__) . '/inc/setup.php';

$cart = array('items' => array(array('name' => 'Mug', 'qty' => 2, 'price' => 5.0), array('name' => 'Lamp', 'qty' => 1, 'price' => 19.99)));
$smarty->assign('page', 'cart');
$smarty->assign('cart', $cart);
$smarty->assign('countries', array('de' => 'Germany', 'at' => 'Austria'));
if (!$smarty->templateExists('cart.tpl') || $smarty->templateExists('nope.tpl')) {
    die('templateExists() is broken');
}
$smarty->page('cart');

foreach (array('order', 'invoice') as $mail) {
    echo "\n--- $mail ---\n", $smarty->fetch('mail/' . $mail . '.tpl');
}
$tpl = $smarty->createTemplate('parts/footer.tpl');
$tpl->assign('shop', 'other');
echo $tpl->fetch();
echo $smarty->getTemplateVars('page'), "\n";
