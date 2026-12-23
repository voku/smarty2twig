<?php
define('ROOT', dirname(__DIR__) . '/');
define('SHOP_NAME', 'Demo <Shop>');
require_once(ROOT . 'libs/smarty/Smarty.class.php');

function format_price($value, $currency = '€')
{
    return number_format((float)$value, 2, ',', '.') . ' ' . $currency;
}

class ShopSmarty extends Smarty
{
    public function __construct()
    {
        parent::__construct();
        $this->template_dir = ROOT . 'templates';
        $this->compile_dir = ROOT . 'templates_c';
        $this->config_dir = ROOT . 'configs';
        $this->addPluginsDir(ROOT . 'inc/plugins');
        $this->registerPlugin('modifier', 'price', 'format_price');
        $this->registerPlugin('function', 'url', array($this, 'url'));
        $this->registerPlugin('block', 'box', 'smarty_box');
        $this->registerFilter('output', 'remove_marker');
        $this->assign('shop', SHOP_NAME);
    }

    public function url($params, $template)
    {
        $page = $params['page'];
        unset($params['page']);

        return htmlspecialchars("/$page.php" . ($params ? '?' . http_build_query($params) : ''));
    }

    public function page($name)
    {
        $this->assign('content_template', "$name.tpl");
        $this->display('layout.tpl');
    }
}

function smarty_box($params, $content, $smarty, &$repeat)
{
    if ($repeat) {
        return;
    }

    return '<div class="box ' . (isset($params['class']) ? $params['class'] : '') . '">' . trim($content) . '</div>';
}

function remove_marker($html, $smarty)
{
    return str_replace('@@MARKER@@', '', $html);
}

$smarty = new ShopSmarty();
