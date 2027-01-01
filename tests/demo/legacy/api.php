<?php
// what applications do with the Smarty object, and templates which read the request on their own
$_GET = array('foo' => '<b>"x"</b>', 'a' => array('b' => array('c' => 'deep')), 'foo-bar' => 'dash', 'key' => 'foo', 'page' => '0');
$_POST = array('foo' => 'post');
$_COOKIE = array('theme' => 'dark');
$_REQUEST = $_POST + $_GET;
$_SESSION = array('user' => array('name' => 'Ada', 'role' => 'admin'), 'cart' => array(3 => 2, 1 => 5));
$_ENV['SHOP_ENV'] = 'staging';
require dirname(__FILE__) . '/inc/setup.php';

$show = static function ($what, $value) {
    echo $what, ': ', str_replace(array(ROOT, '\/'), array('ROOT/', '/'), is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES)), "\n";
};
$smarty->setCacheDir(ROOT . 'cache'); // not ./cache: clearAllCache() below deletes what's in there
$smarty->muteUndefinedOrNullWarnings();
$show('muting', $smarty->isMutingUndefinedOrNullWarnings());
echo $smarty->fetch('globals.tpl');

// filters have a name: registered twice they only run once
function add_one($html, $smarty)
{
    return trim($html) . '+1';
}
$smarty->assign('shop', 'api');
$tpl = 'parts/footer.tpl';
$smarty->registerFilter(Smarty::FILTER_OUTPUT, 'add_one')->registerFilter('output', 'add_one');
$show('filter', substr($smarty->fetch($tpl), -6));
$smarty->unregisterFilter('output', 'add_one');
$show('no filter', substr(trim($smarty->fetch($tpl)), -6));
$smarty->registerFilter('output', array('ApiFilter', 'run'))->registerFilter('output', array(new ApiFilter(), 'two'));
$smarty->unregisterFilter('output', array('ApiFilter', 'run'));
$show('only the second one', substr($smarty->fetch($tpl), -6));
$smarty->unregisterFilter('output', 'ApiFilter_two');

class ApiFilter
{
    public static function run($html)
    {
        return trim($html) . '+run';
    }

    public function two($html)
    {
        return trim($html) . '+two';
    }
}

foreach (array('getCompileDir', 'getCacheDir', 'getConfigDir', 'getTemplateDir') as $method) {
    $show($method, $smarty->$method());
}
$show('getConfigDir(0)', $smarty->getConfigDir(0));
$smarty->assignGlobal('g', array('x' => 1));
$smarty->assignGlobal('empty', null);
$show('getGlobal', array($smarty->getGlobal('g'), $smarty->getGlobal('nope'), $smarty->getGlobal('empty')));
$smarty->configLoad('shop.conf');
$show('getConfigVariable', array(@$smarty->getConfigVariable('nope'), @$smarty->getConfigVariable(), $smarty->getConfigVariable(key($smarty->getConfigVars()))));
$smarty->registerObject('o', new ApiFilter());
$smarty->unregisterObject('o');
try {
    $smarty->getRegisteredObject('o');
} catch (SmartyException $e) {
    $show('getRegisteredObject', 'exception');
}
$show('clearAllCache', $smarty->clearAllCache());
$show('scopes', array(Smarty::SCOPE_LOCAL, Smarty::SCOPE_PARENT, Smarty::SCOPE_TPL_ROOT, Smarty::SCOPE_ROOT, Smarty::SCOPE_SMARTY, Smarty::SCOPE_GLOBAL));
