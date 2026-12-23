<?php
function smarty_function_menu($params, &$smarty)
{
    $html = '';
    foreach (array('index', 'cart') as $page) {
        $html .= '<li' . ($page === $params['active'] ? ' class="active"' : '') . ">$page</li>";
    }
    $smarty->assign('menu_count', 2);

    return "<ul>$html</ul>";
}
