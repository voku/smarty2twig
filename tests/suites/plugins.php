<?php
/** The custom plugins, functions & classes the templates in tests/suites need. The converter scans this file, too, like the PHP code of a real project. */

const MY_SUITE_CONST = 'constant value';

class SuiteClass
{
    const CONSTVAL = 'okay';
    public static $static_var = 5;
    public static $foo = 'foo is static';

    public static function sayHi($to)
    {
        return "hi $to";
    }

    public static function square($i)
    {
        return $i * $i;
    }
}

class SuiteObject extends SuiteClass
{
    public $hello = 'hello_world';
    public $obData = ['ob1' => 'test1', 'ob2' => ['value' => 'test2']];
    public $isNull;
    public $isSet = 1;
    public $arr = ['isNull' => null, 'isSet' => 1];
    public $list = [1, 2, 3];
    public $child;

    public function myhello(...$args)
    {
        return 'hello world' . implode(',', array_filter($args, 'is_scalar'));
    }

    public function me()
    {
        return $this;
    }

    public function pass($x)
    {
        return $x;
    }

    public function myblock($params, $content, $template, &$repeat)
    {
        return $content === null ? null : str_replace('hello world', 'block test', $content);
    }
}

/** no __toString() */
class SuiteNoString
{
    protected $string = 'x';
}

class SuiteString extends SuiteNoString
{
    public function __toString()
    {
        return "object <$this->string>";
    }
}

function strayFunc($v1, $v2)
{
    return "$v1,$v2";
}

function pass($x)
{
    return $x;
}

function strayNoArgs()
{
    return 'bar';
}

function strayReturnTrue()
{
    return true;
}

function strayReturnFalse()
{
    return false;
}

function insert_testInsert($params, $smarty)
{
    $s = '';
    foreach ($params as $k => $v) {
        $s .= "[$k: $v] ";
    }
    $smarty->assign('insertResult', $s);

    return $s;
}

function suite_plugins($smarty): void
{
    $smarty->registerPlugin('function', 'getparams', static fn ($params, $template) => json_encode($params));
    $smarty->registerPlugin('function', 'testfunction', static fn ($params, $template) => "hello world $params[value]");
    $smarty->registerPlugin('function', 'pluginassign', static function ($params, $template) {
        $template->assign($params['var'], $params['value']);
    });
    $smarty->registerPlugin('function', 'sayHello', static fn ($params, $template) => 'Hello ' . ($params['to'] ?? ''));
    $smarty->registerPlugin('function', 'isEmptyStr', static fn ($params, $template) => $params['s'] === '');
    $smarty->registerPlugin('modifier', 'reverse', 'strrev');
    $smarty->registerPlugin('modifier', 'dm', static fn ($x) => "<$x>");
    $smarty->registerPlugin('modifier', 'testmodifier', static fn ($x) => "mymodifier $x");
    $smarty->registerPlugin('block', 'noop', static fn ($params, $content, $template, &$repeat) => $content);
    $smarty->registerPlugin('block', 'nooutput', static fn ($params, $content, $template, &$repeat) => null);
    $smarty->registerPlugin('function', 'api', static function ($params, $template) { // {api on=smarty do=fetch with="foo.tpl"}
        $on = $params['on'] === 'smarty' ? $template->smarty : $template;
        try {
            $result = $on->{$params['do']}($params['with'] ?? null);
        } catch (Throwable) {
            return 'exception';
        }

        return $params['do'] === 'clearConfig' ? '' : $result;
    });
    $smarty->registerPlugin('function', 'apiload', static function ($params, $template) {
        ($params['on'] === 'smarty' ? $template->smarty : $template)->configLoad($params['file']);

        return '';
    });
    $smarty->registerPlugin('block', 'testparameter', static fn ($params, $content, $template, &$repeat) => $content === null ? null : $params['value']);
    $smarty->registerPlugin('block', 'replaceStr', static fn ($params, $content, $template, &$repeat) => str_replace($params['from'], $params['to'], (string)$content));
    $smarty->registerPlugin('block', 'testblock', static function ($params, $content, $template, &$repeat) { // prints 1 to 5
        static $loop = 0;
        $loop = $content === null ? 0 : $loop + 1;
        $repeat = $loop < 5;

        return $content === null ? null : $loop;
    });
    $smarty->registerPlugin('block', 'testRepeat', static function ($params, $content, $template, &$repeat) {
        static $i = 0;
        if ($content === null) {
            $repeat = !($params['hide'] ?? false);

            return '';
        }
        $repeat = ++$i % 3 !== 0;

        return "[$content]";
    });
    $smarty->registerClass('registeredclass', 'SuiteClass');
    $smarty->registerObject('objecttest', new SuiteObject(), [], true, ['myblock']);
    $object = new SuiteObject();
    $object->child = new SuiteObject();
    $object->child->hello = 'child';
    $smarty->assign('object', $object);
    $smarty->assign('noString', new SuiteNoString());
    $smarty->assign('withString', new SuiteString());
    $smarty->assign('iterator', new ArrayIterator(['a' => 1, 'b' => 2, 'c' => 3]));
}
