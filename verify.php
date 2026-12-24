#!/usr/bin/env php
<?php
/**
 * Renders every template of a project with the real Smarty and with the converted Twig version, using generated data,
 * and compares the HTML. Your PHP code is not executed: variables, plugins, constants and static calls are mocked.
 *
 * composer install && php verify.php <smarty project> [filter] [--seeds=20] [--show=5] [--templates=DIR] [--skip=DIR] [--autoescape=off|raw|html]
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
        if (isset(self::$use['math'][$name])) { // {math} prints nothing for an empty value, see README
            return 1 + $h % 7;
        }
        if (isset(self::$use['number'][$name])) {
            return $pick < 10 ? null : $h % 7;
        }
        if (isset(self::$use['options'][$name])) { // {html_options} casts to array
            return $pick < 10 ? [] : array_combine(range(1, 1 + $h % 3), array_map(static fn ($i) => "$name $i <&>", range(1, 1 + $h % 3)));
        }
        if (isset(self::$use['append'][$name]) && $path === $name) { // Smarty casts objects to arrays, that's a mess
            return $pick < 50 ? null : ['a', 'b'];
        }
        if (isset(self::$use['date'][$name])) {
            return $pick < 20 ? null : 1500000000 + $h % 100000000;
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
        return self::mockValue("$this->path.$k");
    }

    public function count(): int
    {
        return 1 + crc32(self::$seed . $this->path) % 3;
    }

    public function getIterator(): Iterator
    {
        for ($i = 0, $n = $this->count(); $i < $n; ++$i) {
            yield $i => new self("$this->path[$i]");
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

$opt = ['seeds' => 20, 'show' => 5, 'templates' => null, 'skip' => null, 'autoescape' => null];
$args = [];
foreach (array_slice($argv, 1) as $a) {
    preg_match('~^--(\w+)=(.*)$~', $a, $m) ? $opt[$m[1]] = $m[2] : $args[] = $a;
}
if (!$args || !is_dir($args[0]) || !class_exists('Smarty')) {
    exit("Usage: composer install && php verify.php <smarty project> [filter] [--seeds=20] [--show=5] [--templates=DIR] [--skip=DIR] [--autoescape=off|raw|html]\n");
}

$p = new Project(realpath($args[0]));
$p->roots = $opt['templates'] !== null ? explode(',', $opt['templates']) : [];
$p->scan($opt['skip'] !== null ? explode(',', $opt['skip']) : [], $opt['autoescape'] !== null ? ['autoescape' => $opt['autoescape']] : []);
$p->exactEscape = true;
$p->smarty5 = false; // it's compared with Smarty 4
$p->plugins = array_map(static fn ($list) => array_map(static fn () => __FILE__, $list), $p->plugins); // they are mocked, not loaded from the plugin files
$p->convert();
$tmp = sys_get_temp_dir() . '/smarty2twig-verify-' . getmypid();
$main = getmypid();
register_shutdown_function(static function () use ($tmp, $main) {
    getmypid() === $main && exec('rm -rf ' . escapeshellarg($tmp));
});
foreach (['smarty' => $p->templates, 'twig' => $p->output] as $kind => $files) {
    foreach ($files as $f => $code) {
        is_dir(dirname("$tmp/$kind/$f")) || mkdir(dirname("$tmp/$kind/$f"), 0777, true);
        file_put_contents("$tmp/$kind/$f", $code);
    }
}
mkdir("$tmp/cache");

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
for ($i = 0; $i < 3; ++$i) {
    foreach ($m as [, $to, $from]) {
        foreach (['list', 'container', 'number'] as $kind) {
            if (isset(Mock::$use[$kind][$to]) && preg_match('~(\w+)$~', $from, $n)) {
                Mock::$use[$kind][$n[1]] = true;
            }
        }
    }
}
Mock::$use['number'] = array_diff_key(Mock::$use['number'] ?? [], Mock::$use['container'], Mock::$use['list'] ?? []);
preg_match_all('~(\w+)\s*(?:===?|!==?|\beq\b|\bne\b|\bneq\b)\s*([\'"])([^\'"$`]*)\2~', $all, $m, PREG_SET_ORDER);
foreach ($m as [, $name, , $value]) {
    Mock::$strings[$name][] = $value;
}
preg_match_all('~\$(\w+)~', $all, $m);
$vars = array_diff(array_unique($m[1]), ['smarty', 'this']);

preg_match_all('~\$smarty\.const\.(\w+)~', $all, $m);
$consts = $m[1];
preg_match_all('~(?<![\w$.>/-])([A-Z][A-Z0-9_]{2,})(?![\w(/-])~', $all, $m);
$consts = array_merge($consts, array_filter(array_unique($m[1]), $p->isConstant(...)));
preg_match_all('~(?<![\w$.\'"/>=-])([A-Z][A-Z0-9]*_[A-Z0-9_]+)(?![\w\'"/:(=-])~', $all, $m);
foreach (array_unique(array_merge($consts, $m[1])) as $c) {
    defined($c) || define($c, "const $c");
}
preg_match_all('~(?<![\w\\\\])([A-Z]\w*)::(\w+)?~', $all, $m);
foreach (array_unique($m[1]) as $c) {
    class_exists($c) || eval("class $c { static function __callStatic(\$n, \$a) { return Mock::mockValue('$c.' . \$n); } }");
}
preg_match_all('~\binsert\b[^}]*?\bname=["\']?(\w+)~', $all, $m);
foreach (array_unique($m[1]) as $n) {
    function_exists("insert_$n") || eval("function insert_$n(\$a) { return '{insert $n' . \$GLOBALS['json'](\$a) . '}'; }");
}
$plugins = ['function' => [], 'block' => [], 'modifier' => []];
foreach ($plugins as $type => $_) {
    $plugins[$type] = array_unique(array_merge(array_keys($p->plugins[$type]), array_keys($p->unknown[$type] ?? [])));
}
preg_match_all('~\b([a-z]\w*)\s*\(~', $all, $m);
foreach (array_unique(array_merge(array_keys($p->unknown['PHP function'] ?? []), preg_grep('~^(array|isset|empty|list|if|while|for|foreach|switch|function|return|and|or|not|exit|die|eval|unset|print|echo|include|require|fn|catch|match|use|declare|clone|new|default|include_once|require_once|abstract|as|case|class|const|do|else|elseif|extends|final|finally|global|goto|implements|interface|namespace|private|protected|public|static|throw|trait|try|var|xor|yield|callable|instanceof|insteadof|break|continue|enddeclare|endfor|endforeach|endif|endswitch|endwhile|exit|readonly|self|parent)$~i', array_unique($m[1]), PREG_GREP_INVERT))) as $fn) {
    function_exists($fn) || eval("function $fn(...\$a) { return '$fn' . \$GLOBALS['json'](\$a); }");
}

$json = static function (array $a): string { // "`$foo`" is always a string in Smarty, the converter omits the quotes
    array_walk_recursive($a, static function (&$v) {
        $v = is_scalar($v) || $v === null || $v instanceof Mock ? (string)$v : $v;
    });

    return json_encode($a);
};
$setup = static function (Smarty|SmartyTwig $s) use ($plugins, $p, $json): void {
    foreach ($plugins['function'] as $n) {
        $s->registerPlugin('function', $n, static function ($params, $t) use ($n, $json) {
            if (isset($params['assign']) && is_string($params['assign'])) {
                $t->assign($params['assign'], Mock::mockValue($params['assign']));

                return '';
            }

            return "{{$n}" . $json($params) . '}';
        });
    }
    $compiler = array_filter(array_keys($p->plugins['compiler'] ?? []), static fn ($n) => $n !== 'continue' && !str_ends_with($n, 'close') && !isset($p->plugins['compiler'][$n . 'close']) && !in_array($n, $plugins['block'], true));
    foreach ($compiler as $n) { // the PHP code of the parameters in Smarty, the values in Twig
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
        $s->registerPlugin('modifier', $n, function_exists($n) ? $n : static fn (...$a) => is_string($a[0]) && preg_match('~^[\w./-]+\.(tpl|twig)$~', $a[0]) ? $a[0] : $n . $json($a));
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
    ($p->autoescape === 'html' || ($p->autoescape === 'raw' && $s instanceof SmartyTwig)) && $s->setEscapeHtml(true);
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
$dirs = static fn (string $kind, string $first) => array_map(static fn ($r) => rtrim("$tmp/$kind/$r", '/'), array_values(array_unique([$first, ...$p->roots])));
$stat = ['same' => 0, 'whitespace' => 0, 'different' => 0, 'skipped' => 0];
$templates = ['same' => [], 'whitespace' => [], 'different' => [], 'skipped' => []];
$rank = ['skipped' => 0, 'same' => 1, 'whitespace' => 2, 'different' => 3];
$squeeze = static fn (string $s) => preg_replace('~\s+~', '', $s);
$shown = 0;
$errors = [];
$files = array_values(array_filter(array_keys($p->templates), static fn ($f) => !isset($args[1]) || str_contains($f, $args[1])));
$cores = max(1, (int)@shell_exec('nproc'));
$running = [];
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
        for ($seed = 0; $seed < (int)$opt['seeds']; ++$seed) {
            Mock::$seed = $seed;
            $html = [];
            foreach (['smarty' => Smarty::class, 'twig' => SmartyTwig::class] as $kind => $class) {
                Mock::$rename = $kind === 'twig' ? [$p->tplExt => $p->ext] : [];
                $data = [];
                foreach ($vars as $v) {
                    $data[$v] = Mock::mockValue($v);
                }
                $data = array_filter($data, static fn ($v) => $v !== null);
                try {
                    $s = new $class();
                    $s->setTemplateDir($dirs($kind, $root))->setCompileDir("$tmp/cache/$kind-$i")->setCacheDir("$tmp/cache/$kind-$i")->setConfigDir($p->dir);
                    if ($kind === 'smarty') {
                        [$l, $r] = $p->delimiters($file);
                        $s->setLeftDelimiter($l);
                        $s->setRightDelimiter($r);
                        $s->setAutoLiteral($p->autoLiteral);
                        $s->muteUndefinedOrNullWarnings();
                    }
                    $setup($s);
                    $s->assign($data);
                    foreach ($cycles as $n) { // the state of {cycle} is static in Smarty, it survives the previous rendering
                        $reset = ['name' => $n, 'values' => [$seed, uniqid()], 'print' => false, 'advance' => false];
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
            if ($random && is_string($html['smarty']) && is_string($html['twig'])) {
                $html = preg_replace('~\d+~', '#', $html);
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
exit($templates['different'] || !($templates['same'] || $templates['whitespace']) ? 1 : 0);
