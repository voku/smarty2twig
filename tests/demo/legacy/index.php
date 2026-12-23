<?php
require dirname(__FILE__) . '/inc/setup.php';

$products = array(
    array('id' => 1, 'name' => 'Chair & Table', 'price' => 1234.5, 'tags' => array('wood', 'home'), 'stock' => 3),
    array('id' => 2, 'name' => 'Lamp "Sun"', 'price' => 19.99, 'tags' => array(), 'stock' => 0),
    array('id' => 3, 'name' => 'Mug', 'price' => 5, 'tags' => array('kitchen'), 'stock' => 12),
);
$smarty->assign('products', $products);
$smarty->assign(array('user' => (object)array('name' => 'Ada Lovelace', 'admin' => true), 'page' => 'index'));
$smarty->append('messages', 'first');
$smarty->append('messages', 'second');
$smarty->configLoad('shop.conf', 'index');
$smarty->page('index');
