#!/usr/bin/env php
<?php
/**
 * Renders every template of a project with the real Smarty and with the converted Twig version, using generated data,
 * and compares the HTML. Your PHP code is not executed: variables, plugins, constants and static calls are mocked.
 *
 * composer install && php verify.php <smarty project> [filter] [--seeds=20] [--show=5] [--templates=DIR] [--skip=DIR] [--autoescape=off|raw|html] [--tpl-ext=.tpl]
 */
declare(strict_types=1);
error_reporting(0);
date_default_timezone_set('UTC');
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/src/SmartyParser.php';
require __DIR__ . '/src/TemplateConverter.php';
require __DIR__ . '/src/Project.php';
require __DIR__ . '/runtime/SmartyTwig.php';

/** Can be used as array, object, list and string; the content only depends on the path & the seed. */
final class Mock implements ArrayAccess, IteratorAggregate, Countable, JsonSerializable
{
    public static int $seed = 0;
    /** what the templates do with a name: list | container | number, and the strings it is compared with */
    public static array $use = [];
    public static array $strings = [];
    /** the PHP code passes the new template names after the conversion */
    public static array $rename = [];
    /** @var array<string, array<string, string>> the keys which are used of an array */
    public static array $members = [];
    /** @var array<string, string> {foreach $list as $item}: list => item, if the items need the members, too */
    public static array $items = [];
    /** possible values for {include file="themes/$name/foo.tpl"} */
    public static array $paths = [];
    /** all templates, without the template directory */
    public static array $templates = [];

    public function __construct(private string $path)
    {
    }

    public static function mockValue(string $path): mixed
    {
        $name = preg_match('~(\w+)\W*$~', $path, $m) ? $m[1] : $path;
        $h = crc32(self::$seed . '|' . $path);
        $pick = $h % 100;
        $deep = preg_match_all('~[.\[]~', $path) > 7;
        if ($name === 'count') {
            return $h % 7;
        }
        if (isset(self::$paths[$name])) {
            return self::$paths[$name][$h % count(self::$paths[$name])];
        }
        if (isset(self::$use['math'][$name])) { // {math} prints nothing for an empty value, see README
            return 1 + $h % 7;
        }
        if (isset(self::$use['number'][$name])) {
            return $pick < 10 ? null : $h % 7;
        }
        if (isset(self::$use['options'][$name])) { // {html_options} casts to array
            return $pick < 10 ? [] : array_combine(range($first = isset(self::$use['array'][$name]) ? 0 : 1, $first + $h % 3), array_map(static fn ($i) => "$name $i <&>", range(1, 1 + $h % 3)));
        }
        if (isset(self::$use['append'][$name]) && $path === $name) { // Smarty casts objects to arrays, that's a mess
            return $pick < 50 ? null : ['a', 'b'];
        }
        if (isset(self::$use['date'][$name]) && !isset(self::$use['list'][$name])) {
            return $pick < 20 ? null : 1500000000 + $h % 100000000;
        }
        if (isset(self::$use['matrix'][$name])) {
            return $pick < 12 ? null : array_map(static fn ($i) => [new self("$path[$i][0]"), new self("$path[$i][1]")], range(0, $h % 3));
        }
        if (isset(self::$use['object'][$name]) && !isset(self::$use['date'][$name])) { // a call to a method of null is an error, the first rendering should work
            return self::$seed && $pick < 12 ? null : new self($path);
        }
        if (isset(self::$members[$name]) && !$deep) { // array_key_exists('foo', $x) needs a real array
            return self::members($path, $name);
        }
        if (isset(self::$use['array'][$name])) {
            return $deep || $pick < 12 ? null : array_map(static fn ($i) => new self("$path[$i]"), $pick < 24 ? [] : range(0, $h % 3));
        }
        if (isset(self::$use['list'][$name]) || isset(self::$use['container'][$name])) {
            return $deep || $pick < 12 ? null : ($pick < 24 && !isset(self::$use['container'][$name]) ? [] : new self($path));
        }
        if (isset(self::$strings[$name]) && $pick < 70) {
            return strtr(self::$strings[$name][$h % count(self::$strings[$name])], self::$rename);
        }
        if (preg_match('~date|time(?!s)~i', $name)) {
            return $pick < 20 ? null : gmdate('Y-m-d H:i:s', 1500000000 + $h % 100000000);
        }

        return match (true) {
            $pick < 12 => null,
            $pick < 18 => '',
            $pick < 26 => false,
            $pick < 34 => true,
            $pick < 38 => '0',
            $pick < 50 => $h % 5,
            default => "$path <b>\"ü\"</b> & 'x'",
        };
    }

    private static function members(string $path, string $name): array
    {
        return array_filter(array_map(static fn ($k) => self::mockValue("$path.$k"), self::$members[$name]), static fn ($v) => $v !== null);
    }

    public function offsetExists(mixed $k): bool
    {
        return self::mockValue("$this->path.$k") !== null;
    }

    public function offsetGet(mixed $k): mixed
    {
        return self::mockValue("$this->path.$k");
    }

    public function offsetSet(mixed $k, mixed $v): void
    {
    }

    public function offsetUnset(mixed $k): void
    {
    }

    public function __isset(string $k): bool
    {
        return $this->offsetExists($k);
    }

    public function __get(string $k): mixed
    {
        return self::mockValue("$this->path.$k");
    }

    public function __call(string $k, array $args): mixed
    {
        return self::call("$this->path.$k", $args);
    }

    public static function call(string $path, array $args): mixed
    {
        if (is_string($args[0] ?? null) && preg_match('~^[\w./-]*\w\.\w[\w.]*$~', $args[0])) { // getTemplatePath('foo.tpl')
            $name = strtr($args[0], array_flip(self::$rename));
            foreach (self::$templates as $file) {
                if (str_ends_with("/$file", "/$name")) {
                    return strtr($file, self::$rename);
                }
            }
        }
        $v = self::mockValue($path);

        return $args && is_string($v) && str_contains($v, '<b>') ? $v . $GLOBALS['json']($args) : $v;
    }

    public function count(): int
    {
        return 1 + crc32(self::$seed . $this->path) % 3;
    }

    public function getIterator(): Iterator
    {
        for ($i = 0, $n = $this->count(); $i < $n; ++$i) {
            $item = self::$items[preg_match('~(\w+)\W*$~', $this->path, $m) ? $m[1] : ''] ?? null;
            yield $i => $item === null ? new self("$this->path[$i]") : self::members("$this->path[$i]", $item);
        }
    }

    public function jsonSerialize(): mixed
    {
        return $this->path;
    }

    public function __toString(): string
    {
        return "{{$this->path}}";
    }
}

$opt = ['seeds' => 20, 'show' => 5, 'templates' => null, 'skip' => null, 'autoescape' => null, 'tpl-ext' => '.tpl'];
$args = [];
foreach (array_slice($argv, 1) as $a) {
    preg_match('~^--([\w-]+)=(.*)$~', $a, $m) ? $opt[$m[1]] = $m[2] : $args[] = $a;
}
if (!$args || !is_dir($args[0]) || !class_exists('Smarty')) {
    exit("Usage: composer install && php verify.php <smarty project> [filter] [--seeds=20] [--show=5] [--templates=DIR] [--skip=DIR] [--autoescape=off|raw|html] [--tpl-ext=.tpl]\n");
}

$p = new Project(realpath($args[0]));
$p->tplExt = '.' . ltrim($opt['tpl-ext'], '.');
$p->roots = $opt['templates'] !== null ? explode(',', $opt['templates']) : [];
$p->scan($opt['skip'] !== null ? explode(',', $opt['skip']) : [], $opt['autoescape'] !== null ? ['autoescape' => $opt['autoescape']] : []);
$p->exactEscape = true;
$p->smarty5 = false; // it's compared with Smarty 4
$p->plugins = array_map(static fn ($list) => array_map(static fn () => __FILE__, $list), $p->plugins); // they are mocked, not loaded from the plugin files
$p->convert();
[SmartyTwig::$twigExt, SmartyTwig::$tplExt] = [$p->ext, $p->tplExt];
$tmp = sys_get_temp_dir() . '/smarty2twig-verify-' . getmypid();
$main = getmypid();
register_shutdown_function(static function () use ($tmp, $main) {
    getmypid() === $main && exec('rm -rf ' . escapeshellarg($tmp));
});
foreach (['smarty' => $p->templates, 'twig' => $p->output] as $kind => $files) {
    foreach ($files as $f => $code) {
        if ($kind === 'smarty') { // unknown in Smarty 4, a comment after the conversion
            $code = preg_replace(array_map(static fn ($re) => sprintf($re, ...array_map(static fn ($d) => preg_quote($d, '~'), $p->delimiters($f))), ['~%1$s\s*php\s*%2$s.*?%1$s/php\s*%2$s~s', '~%1$s\s*include_php\b.*?%2$s~s']), '', $code);
        }
        is_dir(dirname("$tmp/$kind/$f")) || mkdir(dirname("$tmp/$kind/$f"), 0777, true);
        file_put_contents("$tmp/$kind/$f", $code);
    }
}
mkdir("$tmp/cache");
$configDirs = array_values(array_unique(array_map(dirname(...), preg_split('~\n~', (string)shell_exec('find ' . escapeshellarg($p->dir) . ' -name "*.conf" -type f'), -1, PREG_SPLIT_NO_EMPTY)))) ?: [$p->dir];

// ---- look at the templates to generate useful data

$all = $p->allTemplates;
$last = static function (string $re, string $kind) use ($all): void {
    preg_match_all($re, $all, $m);
    foreach ($m[1] as $path) {
        Mock::$use[$kind][preg_match('~(\w+)\W*$~', $path, $n) ? $n[1] : ''] = true;
    }
};
$path = '\$((?:\w|\.|->|\[[^\]]*\])+)';
$last("~(?:from=|foreach\s+)[\"']?$path~", 'list');
$last("~$path(?=\s*\|@?count\b)~", 'list');
$last("~\bcount\(\s*$path~", 'list');
$last('~(?:from=|foreach\s+)["\']?\\\\?(?:[\w\\\\]+::)?(\w+)\s*\(~', 'list'); // {foreach Foo::bar() as $x}
$last('~(\w+)(?:\([^()]*\))?(?=->\w+\()~', 'object');
$last('~\b(?:in_array|implode|join|array_key_exists)\((?:[^(){}]|\([^()]*\))*?,\s*(?:[\w\\\\]+::)?\$?(?:\w+(?:\.|->))*(\w+)(?!\w|::|->|\.)~', 'haystack');
$last("~\b(?:implode|join)(?::[\"'][^\"']*[\"'])?:$path~", 'haystack');
$last('~\barray_key_exists\((?:[^(){}]|\([^()]*\))*?,\s*\$?(?:\w+(?:\.|->))*(\w+)(?!\w|::|->|\.)~', 'keys');
$isPrinted = static fn ($n) => preg_match("~\{\\$[\w.\$>\[\]-]*\b$n(?:\}|\|(?!@|count\b|implode\b|join\b))~", $all) === 1;
$last("~\bsection\b[^}]*?\bloop=[\"']?\\$(?:\w+(?:\.|->))*(\w+)\[~", 'matrix'); // {section loop=$x[i]}
$last("~$path(?=\.[\w\$]|->|\[)~", 'container');
preg_match_all('~(?:\$|\.|->)(\w+)(?=\.[\w\$]|->\w|\[)~', $all, $m);
Mock::$use['container'] = array_fill_keys($m[1], true) + (Mock::$use['container'] ?? []);
$last("~$path\s*(?:[-+*/%]|(?:<|>|<=|>=|lt|gt|gte|lte)\s)\s*[\d\$(]~", 'number');
$last("~[\d)\w]\s*[-+*/%]\s*$path~", 'number');
$last("~(?:[<>]=?|\b[lg]te?)\s+$path~", 'number');
preg_match_all('~\bmath\b[^}]*~', $all, $m);
preg_match_all('~=\s*["\']?\$[\w.>\[-]*?(\w+)(?=[\s"\'\]]|$)~', implode("\n", $m[0]), $m);
Mock::$use['math'] = array_fill_keys($m[1], true);
$last("~\bsection\b[^}]*?\bloop=[\"']?$path~", 'array'); // {section} doesn't know objects
$last('~\b(?:append\s+(?:[^}]*?\bvar=)?|append=)["\']?\$?(\w+)~', 'append');
$last('~\{\s*\$(\w+)(?:\[[^\]=]*\]|\.\w+)+\s*=(?!=)~', 'append'); // {$x[] = 1}
$last("~$path\s*\|@?date_format~", 'date');
$last("~(?:options|output|values)=\s*[\"']?$path~", 'options');
preg_match_all("~(\w+)\s*=\s*[\"']?$path~", $all, $m, PREG_SET_ORDER); // {include file="x" items=$foo.bar}: "bar" is used like "items"
Mock::$use['array'] = (Mock::$use['array'] ?? []) + array_filter(Mock::$use['haystack'] ?? [], static fn ($n) => !isset(Mock::$use['keys'][$n]) && !$isPrinted($n), ARRAY_FILTER_USE_KEY);
for ($i = 0; $i < 3; ++$i) {
    foreach ($m as [, $to, $from]) {
        foreach (['list', 'container', 'number', 'object', 'array', 'options', 'date'] as $kind) {
            if (isset(Mock::$use[$kind][$to]) && preg_match('~(\w+)$~', $from, $n)) {
                Mock::$use[$kind][$n[1]] = true;
            }
        }
    }
}
foreach (array_keys(array_diff_key(array_intersect_key(Mock::$use['keys'] ?? [], Mock::$use['container'] ?? []), Mock::$use['object'] ?? [], Mock::$use['array'] ?? [])) as $n) {
    if (preg_match("~\b$n->~", $all)) {
        continue;
    }
    preg_match_all("~\b$n(?:\.|\[['\"])([a-z_]\w*)~i", $all, $m);
    Mock::$members[$n] = array_combine($m[1], $m[1]);
    preg_match_all("~\bforeach\b(?=[^}]*\bitem=[\"']?$n\b)[^}]*?\bfrom=[\"']?\\$[\w.\$>-]*?(\w+)(?=[\s\"'}])|\bforeach\s+\\$[\w.\$>-]*?(\w+)\s+as\s+(?:\\$\w+\s*=>\s*)?\\$$n\b~", $all, $m, PREG_SET_ORDER);
    foreach ($m as $x) {
        Mock::$items[end($x)] = $n;
    }
}
Mock::$use['number'] = array_diff_key(Mock::$use['number'] ?? [], Mock::$use['container'], Mock::$use['list'] ?? []);
preg_match_all('~(\w+)\s*(?:===?|!==?|\beq\b|\bne\b|\bneq\b)\s*([\'"])([^\'"$`]*)\2~', $all, $m, PREG_SET_ORDER);
foreach ($m as [, $name, , $value]) {
    Mock::$strings[$name][] = $value;
}
preg_match_all('~\$(\w+)~', $all, $m);
preg_match_all('~\bsection\b[^}]*?\bname=["\']?(\w+)~', $all, $n);
$vars = array_diff(array_unique($m[1]), ['smarty', 'this'], $n[1]);

preg_match_all('~\$smarty\.const\.(\w+)~', $all, $m);
$consts = $m[1];
preg_match_all('~(?<![\w$.>/-])([A-Z][A-Z0-9_]{2,})(?![\w(/-])~', $all, $m);
$consts = array_merge($consts, array_filter(array_unique($m[1]), $p->isConstant(...)));
preg_match_all('~(?<![\w$.\'"/>=-])([A-Z][A-Z0-9]*_[A-Z0-9_]+)(?![\w\'"/:(=-])~', $all, $m);
preg_match_all('~\bfunction\s+(?:name=["\']?)?(\w+)~', $all, $n);
foreach (array_diff(array_unique(array_merge($consts, $m[1])), $n[1]) as $c) {
    defined($c) || define($c, "const $c");
}
/** defines a function or class, also in a namespace */
$define = static function (string $name, string $code): void {
    $ns = str_contains($name, '\\') ? substr($name, 0, strrpos($name, '\\')) : '';
    try {
        eval("namespace $ns { $code }");
    } catch (ParseError) { // reserved words etc.
    }
};
preg_match_all('~(?<![\w\\\\$>.])\\\\?((?:\w+\\\\)*[A-Z]\w*)::(\$?\w+)?(\s*\()?~', $all, $m, PREG_SET_ORDER);
$classes = [];
foreach ($m as $x) {
    [, $c, $member, $call] = $x + ['', '', '', ''];
    if ($member !== '' && $member !== 'class' && $call === '') {
        $classes[$c][$member] = $member[0] === '$' ? "static $member = '$c $member';" : "const $member = '$c $member';";
    }
    $classes[$c] ??= [];
}
foreach ($classes as $c => $members) {
    class_exists($c) || $define($c, 'class ' . basename(strtr($c, '\\', '/')) . ' { ' . implode(' ', $members)
        . " static function __callStatic(\$n, \$a) { return \\Mock::call('" . strtr($c, '\\', '.') . ".' . \$n, \$a); } }");
}
preg_match_all('~\binsert\b[^}]*?\bname=["\']?(\w+)~', $all, $m);
foreach (array_unique($m[1]) as $n) {
    function_exists("insert_$n") || eval("function insert_$n(\$a) { return '{insert $n' . \$GLOBALS['json'](\$a) . '}'; }");
}
$plugins = ['function' => [], 'block' => [], 'modifier' => []];
foreach ($plugins as $type => $_) {
    $plugins[$type] = array_unique(array_merge(array_keys($p->plugins[$type]), array_keys($p->unknown[$type] ?? [])));
}
preg_match_all('~(?<![\w\\\\])((?:\\\\?\w+\\\\)*[a-z_]\w*)\s*\(~', $all, $m);
preg_match_all('~\|\s*@?\s*([a-z]\w*)~i', $all, $x);
$functions = array_merge(array_keys($p->unknown['PHP function'] ?? []), preg_grep('~^(array|isset|empty|list|unset|__\w+)$~i', $m[1], PREG_GREP_INVERT), array_filter($x[1], $p->hasFunction(...)));
foreach (array_unique($functions) as $fn) {
    $fn = ltrim($fn, '\\');
    $n = basename(strtr($fn, '\\', '/'));
    function_exists($fn) || $define($fn, "function $n(...\$a) { return '$n' . \$GLOBALS['json'](\$a); }");
}

$json = static function (array $a): string { // "`$foo`" is always a string in Smarty, the converter omits the quotes
    foreach ($a as $k => $v) {
        if (is_array($v) && preg_match('~ \d <&>$~D', is_string($first = reset($v)) ? $first : '')) { // $name is an array in Mock::mockValue(), "`$name`" is "Array"
            $a[$k] = 'Array';
        }
    }
    array_walk_recursive($a, static function (&$v) {
        $v = is_scalar($v) || $v === null || $v instanceof Mock ? (string)$v : $v;
    });

    return json_encode($a);
};
// {lang 'foo'}: only a compiler plugin can have unnamed parameters
$shorthand = array_filter(array_keys($p->unknown['function'] ?? []), static fn ($n) => preg_match('~\{' . $n . '\s+(?:["\'$]|\w+\b(?!\s*=))~', $all) === 1);
$setup = static function (Smarty|SmartyTwig $s) use ($plugins, $p, $json, $shorthand): void {
    foreach (array_diff($plugins['function'], $shorthand) as $n) {
        $s->registerPlugin('function', $n, static function ($params, $t) use ($n, $json) {
            if (isset($params['assign']) && is_string($params['assign'])) {
                $t->assign($params['assign'], Mock::mockValue($params['assign']));

                return '';
            }

            return "{{$n}" . $json($params) . '}';
        });
    }
    $compiler = array_filter(array_keys($p->plugins['compiler'] ?? []), static fn ($n) => $n !== 'continue' && !str_ends_with($n, 'close') && !isset($p->plugins['compiler'][$n . 'close']) && !in_array($n, $plugins['block'], true));
    foreach (array_unique(array_merge($compiler, $shorthand)) as $n) { // the PHP code of the parameters in Smarty, the values in Twig
        $call = static function (array $params) use ($n, $json) {
            $out = [];
            foreach ($params as $k => $v) {
                is_int($k) && is_string($v) && preg_match('~^[a-z]\w*$~i', $v) ? $out[$v] = true : $out[$k] = $v;
            }

            return "{{$n}" . $json($out) . '}';
        };
        $GLOBALS['compiler'][$n] = $call;
        if ($s instanceof SmartyTwig) {
            $s->registerPlugin('function', $n, $call);
        } else {
            $s->registerPlugin('compiler', $n, static fn ($params) => "<?php echo \$GLOBALS['compiler']['$n']([" . implode(', ', array_map(static fn ($k, $v) => var_export($k, true) . " => $v", array_keys($params), $params)) . ']); ?>');
        }
    }
    foreach ($plugins['modifier'] as $n) {
        $s->registerPlugin('modifier', $n, function_exists($n) ? $n : static fn (...$a) => is_string($a[0]) && preg_match('~^[\w./-]+(\.twig|' . preg_quote($p->tplExt, '~') . ')$~', $a[0]) ? $a[0] : $n . $json($a));
    }
    foreach ($plugins['block'] as $n) {
        $s->registerPlugin('block', $n, static fn ($params, $content, $t, &$repeat) => $content === null ? '' : "{{$n}" . $json($params) . "}$content{/$n}");
    }
    foreach ($s instanceof SmartyTwig ? ['js' => 'javascript', 'htmlall' => 'htmlall'] : [] as $n => $type) {
        $s->registerPlugin('modifier', "smarty_escape_$n", static function ($v) use ($type) {
            require_once __DIR__ . '/vendor/smarty/smarty/libs/plugins/modifier.escape.php';

            return smarty_modifier_escape($v, $type);
        });
    }
    $escape = $p->autoescape === 'html' || ($p->autoescape === 'raw' && ($p->escapedBy || $s instanceof SmartyTwig));
    if ($p->smartyModifiers && !$s instanceof SmartyTwig) { // they are part of the Twig templates
        $s->setDefaultModifiers($p->smartyModifiers);
        $escape = $escape && !preg_grep(Project::ESCAPES_HTML, $p->smartyModifiers);
    }
    $escape && $s->setEscapeHtml(true);
};

// ---- run

require_once __DIR__ . '/vendor/smarty/smarty/libs/plugins/function.cycle.php';
preg_match_all('~\bcycle\b[^}]*?\bname=["\']?([\w-]+)~', $all, $m);
$cycles = array_unique(['default', ...$m[1]]);

/** the directory of the template first, themes tend to have the same file names */
$rootOf = static function (string $file) use ($p): string {
    $roots = array_filter($p->roots, static fn ($r) => $r === '' || str_starts_with($file, "$r/"));
    usort($roots, static fn ($a, $b) => strlen($b) <=> strlen($a));

    return $roots[0] ?? '';
};
Mock::$templates = array_map(static fn ($f) => ltrim(substr($f, strlen($rootOf($f))), '/'), array_keys($p->templates));
usort(Mock::$templates, static fn ($a, $b) => [strlen($a), $a] <=> [strlen($b), $b]);
preg_match_all('~\bfile=(["\'])(?:\[(\w+)\])?([^"\'{$`]*)[{`]?\$(?:\w+(?:\.|->))*(\w+)[}`]?([^"\'{$`]*)\1~', $all, $m, PREG_SET_ORDER);
foreach ($m as [, , , $before, $name, $after]) {
    foreach (strlen($before . $after) > 5 ? array_keys($p->templates) : [] as $file) {
        if (preg_match('~(?:^|/)' . preg_quote($before, '~') . '([\w-]+)' . preg_quote($after, '~') . '$~', $file, $x) && !in_array($x[1], Mock::$paths[$name] ?? [], true)) {
            Mock::$paths[$name][] = $x[1];
        }
    }
}
preg_match_all('~\bfile=["\'](?:\w+:)?\[([a-z]\w*)\]~i', $all, $m);
$named = array_unique($m[1]); // {extends "[themes]default/foo.tpl"}, the PHP code has setTemplateDir(['themes' => ..])
$dirs = static function (string $kind, string $first) use ($p, $tmp, $named): array {
    $dirs = array_map(static fn ($r) => rtrim("$tmp/$kind/$r", '/'), array_values(array_unique([$first, ...$p->roots, dirname($first)])));
    foreach ($named as $n) {
        $found = array_values(array_filter(array_map(static fn ($d) => "$d/$n", $dirs), is_dir(...)));
        $dirs += $found ? [$n => $found[0]] : [];
    }

    return $dirs;
};
$stat = ['same' => 0, 'whitespace' => 0, 'different' => 0, 'skipped' => 0];
$templates = ['same' => [], 'whitespace' => [], 'different' => [], 'skipped' => []];
$rank = ['skipped' => 0, 'same' => 1, 'whitespace' => 2, 'different' => 3];
$squeeze = static fn (string $s) => preg_replace('~\s+|\\\\+n~', '', $s); // also in the JSON of the plugins
$shown = 0;
$errors = [];
$files = array_values(array_filter(array_keys($p->templates), static fn ($f) => !isset($args[1]) || str_contains($f, $args[1])));
$cores = max(1, (int)@shell_exec('nproc'));
$running = [];
/** {foreach} over a string runs once in Smarty and never in Twig (see README), the generated data has a string for every unknown function */
$foreach = new class extends Smarty_Internal_Runtime_Foreach {
    public function init(Smarty_Internal_Template $tpl, $from, $item, $needTotal = false, $key = null, $name = null, $properties = [])
    {
        return parent::init($tpl, is_scalar($from) ? null : $from, $item, $needTotal, $key, $name, $properties);
    }
};
$random = (bool)preg_match('~\b(?:mt_)?rand\b|uniqid~', $all);
foreach ($files as $i => $file) {
    while (count($running) >= $cores) {
        unset($running[pcntl_wait($status)]);
    }
    $root = $rootOf($file);
    $name = ltrim(substr($file, strlen($root)), '/');
    $result = "$tmp/result-$i.json";
    $pid = pcntl_fork();
    if ($pid === 0) {
        pcntl_alarm(60);
        ini_set('memory_limit', '512M');
        $out = [];
        $retries = 0;
        for ($seed = 0; $seed < (int)$opt['seeds']; ++$seed) {
            Mock::$seed = $seed;
            $html = [];
            foreach (['smarty' => Smarty::class, 'twig' => SmartyTwig::class] as $kind => $class) {
                Mock::$rename = $kind === 'twig' ? [$p->tplExt => $p->ext] : [];
                $data = [];
                $start = $kind === 'smarty' ? time() : $start;
                foreach ($vars as $v) {
                    $data[$v] = Mock::mockValue($v);
                }
                $data = array_filter($data, static fn ($v) => $v !== null);
                try {
                    $s = new $class();
                    $s->setTemplateDir($dirs($kind, $root))->setCompileDir("$tmp/cache/$kind-$i")->setCacheDir("$tmp/cache/$kind-$i")->setConfigDir($configDirs);
                    if ($kind === 'smarty') {
                        [$l, $r] = $p->delimiters($file);
                        $s->setLeftDelimiter($l);
                        $s->setRightDelimiter($r);
                        $s->setAutoLiteral($p->autoLiteral);
                        $s->muteUndefinedOrNullWarnings();
                        $s->ext->_foreach = $foreach;
                    }
                    $setup($s);
                    $s->assign($data);
                    foreach ($cycles as $n) { // the state of {cycle} is static in Smarty, it survives the previous rendering
                        $reset = ['name' => $n, 'values' => ["reset $seed", 'x'], 'print' => false, 'advance' => false];
                        $kind === 'smarty' ? smarty_function_cycle($reset, $s) : SmartyTwigExtension::cycle($data, $reset);
                    }
                    $level = ob_get_level();
                    // the number of empty lines at the start of a file depends on the plugins which Smarty has to load
                    $html[$kind] = ltrim($s->fetch($name), "\r\n");
                } catch (Throwable $e) {
                    while (ob_get_level() > $level) {
                        ob_end_clean();
                    }
                    if (preg_match('~^Undefined constant "(\w+)"$~', $e->getMessage(), $m) && define($m[1], "const $m[1]")) {
                        --$seed;
                        continue 2;
                    }
                    $html[$kind] = ['error' => get_class($e) . ': ' . $e->getMessage()];
                }
            }
            if (is_string($html['twig'])) { // template names in the parameters of plugins
                $html['twig'] = str_replace($p->ext, $p->tplExt, $html['twig']);
            }
            if ($p->autoescape === 'html') { // $escape_html + |escape = escaped twice in Smarty 3 & 4
                foreach ($html as $k => $v) {
                    for ($n = 0; is_string($v) && $n < 3; ++$n) {
                        $v = preg_replace('~&amp;(amp|lt|gt|quot|#039|uuml);~', '&$1;', $v);
                    }
                    $html[$k] = is_string($v) ? str_replace('&lt;br /&gt;', '<br />', $v) : $v;
                }
            }
            $html = array_map(static fn ($v) => is_string($v) ? str_replace('&uuml;', 'ü', $v) : $v, $html); // htmlentities()
            if ($random && is_string($html['smarty']) && is_string($html['twig'])) {
                $html = preg_replace(['~(?<![0-9a-f])[0-9a-f]{13}(\.\d+)?~', '~\d+~'], '#', $html);
            }
            if ($html['smarty'] !== $html['twig'] && time() !== $start && ++$retries < 4) { // {$smarty.now}
                --$seed;
                continue;
            }
            $out[$seed] = is_array($html['smarty']) ? $html['smarty'] : ($html['smarty'] === $html['twig'] ? strlen($html['twig']) : [$html['smarty'], $html['twig']]);
            file_put_contents($result, json_encode($out, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        }
        posix_kill(getmypid(), SIGKILL); // no shutdown functions
    }
    $running[$pid] = true;
}
while (pcntl_wait($status) > 0);

foreach ($files as $i => $file) {
    $out = json_decode((string)@file_get_contents("$tmp/result-$i.json"), true) ?? [];
    $best = 'skipped';
    foreach ($out as $seed => $r) {
        $s = is_int($r) ? 'same' : (isset($r['error']) ? 'skipped' : (is_string($r[1]) && $squeeze($r[0]) === $squeeze($r[1]) ? 'whitespace' : 'different'));
        ++$stat[$s];
        $best = $rank[$s] > $rank[$best] ? $s : $best;
        if ($s === 'skipped') {
            $errors[$file] ??= $r['error'];
        } elseif (($s === 'different' || ($s === 'whitespace' && isset($args[1]))) && $shown < $opt['show'] && empty($seen[$file])) {
            $seen[$file] = true;
            ++$shown;
            echo "\n--- $file (seed $seed)\n";
            [$a, $b] = $r;
            if (is_array($b)) {
                echo "  twig:   $b[error]\n";
                continue;
            }
            if ($s === 'different') { // don't stop at the first blank line
                [$a, $b] = preg_replace('~\s+~', ' ', preg_replace('~\s*\n\s*~', '', [$a, $b]));
            }
            for ($i = 0; $i < min(strlen($a), strlen($b)) && $a[$i] === $b[$i]; ++$i);
            echo '  smarty: ', json_encode(mb_strcut($a, max(0, $i - 60), 200), 320 | JSON_INVALID_UTF8_SUBSTITUTE), "\n  twig:   ", json_encode(mb_strcut($b, max(0, $i - 60), 200), 320 | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
        }
    }
    $templates[$best][] = $file;
}
$reasons = [];
foreach ($templates['skipped'] as $file) {
    $reasons[mb_strcut(str_replace("$tmp/smarty/", '', $errors[$file] ?? 'timeout'), 0, 250)][] = $file;
}
foreach ($reasons as $reason => $files) {
    echo "\nskipped: ", implode(', ', array_slice($files, 0, 5)), count($files) > 5 ? ', ... (' . count($files) . ')' : '', "\n  $reason";
}
echo "\n\nTemplates: ", count($templates['same']), ' same output, ', count($templates['whitespace']), ' only different whitespace, ', count($templates['different']), ' different, ', count($templates['skipped']), " skipped (Smarty can't render them with generated data)\n",
    "Renderings: $stat[same] same, $stat[whitespace] whitespace, $stat[different] different, $stat[skipped] skipped\n";
foreach ($templates['different'] as $file) {
    echo "  different: $file\n";
}
if ($p->autoescape === 'html') {
    echo 'Autoescaping: assumed to be on for both sides', $p->escapedBy ? ' (' . implode(':', $p->escapedBy) . ')' : '', ". The PHP code of the project isn't executed here, so check the escaping with real pages.\n";
}
exit($templates['different'] || !($templates['same'] || $templates['whitespace']) ? 1 : 0);
