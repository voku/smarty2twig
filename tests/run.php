<?php
/** php tests/run.php [filter] [-v]   -  compares the output of real Smarty with the output of the converted templates */
declare(strict_types=1);
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED & ~E_WARNING & ~E_NOTICE);
ini_set('display_errors', 'stderr');
date_default_timezone_set('UTC');
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../src/SmartyParser.php';
require __DIR__ . '/../src/TemplateConverter.php';
require __DIR__ . '/../src/Project.php';
require __DIR__ . '/../runtime/SmartyTwig.php';

class Demo
{
    const NAME = 'DEMO';
    public static $static = 'static';
    public $name = 'obj';
    public $list = [1, 2, 3];
    public $child;

    public static function hi($x)
    {
        return "hi$x";
    }

    public function hello(...$a)
    {
        return 'hello' . json_encode($a[0] ?? null);
    }
}

$tmp = sys_get_temp_dir() . '/smarty2twig-test-' . getmypid();
register_shutdown_function(static function () use ($tmp) {
    exec('rm -rf ' . escapeshellarg($tmp));
});
$verbose = in_array('-v', $argv, true);
$filter = array_values(array_diff(array_slice($argv, 1), ['-v']))[0] ?? null;

$aux = [
    'inc.tpl' => "<inc>{\$p|default:'-'}{\$q}{if \$r}R{/if}{\$a}\n{\$x = 99}</inc>\n",
    'sub/foo.tpl' => 'sub-foo', 'sub/v.tpl' => 'sub-v',
    'scope.tpl' => '{assign var=v value=2}{assign var=local value=3 scope=parent}{include file="scope2.tpl"}{$glob = 5 scope=parent}',
    'scope2.tpl' => '{$glob = 4 scope=global}',
    'rel/a.tpl' => '{include file="./b.tpl"}{include file="../sub/foo.tpl"}', 'rel/b.tpl' => 'rel-b',
    'layout.tpl' => "<title>{block name=title}T{/block}</title>\n{block name=\"body-x\"}body{\$v}{/block}\n{block name=wrap}[{\$smarty.block.child}]{/block}{block name=list}L{/block}{block pre}P{/block}{block name=untouched}U{\$a}{/block}\n",
    'child.tpl' => "{extends file='layout.tpl'}\n{* c *}\n{assign var=v value='V'}\nignored {\$a}\n{block name=title}{\$smarty.block.parent}+child{/block}\n{block name='body-x'}{\$v}{if \$a}!{/if}{/block}\n{block name=wrap}wrapped{/block}{block name=list append}+app{/block}{block name=pre prepend}pre+{/block}",
    'grandchild.tpl' => "{extends 'child.tpl'}{block name=title}{\$smarty.block.parent}+grand{/block}",
    'hide.tpl' => '{block name=h hide}h{/block}|{block name=h2 hide}<h1>{$smarty.block.child}</h1>{/block}|{block name=h3 hide}<h1>{$smarty.block.child}</h1>{/block}',
    'mid.tpl' => '{extends file="layout.tpl"}{block name=title}({block name=h2 hide}<h1>{$smarty.block.child}</h1>{/block}{block name=h3}<h2>{$smarty.block.child}</h2>{/block}{block name=h4 hide}<h1>{$smarty.block.child}</h1>{/block}){/block}',
    'base2.tpl' => "<{include file='part.tpl' p=5}\n{include file='part2.tpl'}{block name=c}{include 'part.tpl' p=6}{/block}|{\$p}>",
    'part.tpl' => "\npart{\$p}{block name=inpart}\nI{\$p}{/block}{\$p=7}\n", 'part2.tpl' => "{include file='part.tpl' p=8}",
    'case.php' => '<?php $s->registerPlugin("function", "fn"); $s->registerPlugin("function", "setvars"); $s->registerPlugin("modifier", "w", $x); $s->registerPlugin("modifier", "w2", $x);'
        . '$s->registerPlugin("modifier", "slice", $x); $s->registerPlugin("block", "bl", $x); $s->registerPlugin(Smarty::PLUGIN_BLOCK, "rep", $x);',
];
$conf = "title = \"The Title\"\nnum = 5\nflag = true\n# comment\nmulti = \"\"\"<a>\n b\"\"\"\n[Sec]\ninsec = 'in section'\n[Other]\ntitle = nope\n";

$setup = static function ($s) use ($tmp, $filter): void {
    $child = new Demo();
    $child->name = 'child';
    $o = new Demo();
    $o->child = $child;
    $s->assign([
        'a' => 1, 'b' => 2, 'f' => false, 'e' => '', 'z' => 0, 'zs' => '0', 'n' => null, 'k' => 'k', 'arr' => [1, 2, 3], 'none' => [], 'm' => ['k' => 'v', 'n' => ['q' => 'Q']], 'str' => 'foo bar', 'o' => $o, 'prop' => 'name',
        'dyn_k' => 'dynamic', 'ptr' => 'str', 'in' => 'IN', 'is' => 'IS', 'not' => 'NOT', 'loop' => 'LOOP', 'null' => 'NULLVAR', 'html' => "<b class=\"x\">ü & 'q'</b>/a.b@c", 'pi' => 3.14159, 'date' => '2021-03-04 05:06:07', 'ts' => 1600000000, 'fmt' => '%Y/%m',
        'text' => "line one\nline  two\n\n three", 'long' => 'The quick brown fox jumps over the lazy dog. Does it really jump? Yes, it does! And then it goes on and on and on.', 'rows' => [['t' => 'A', 'c' => ['x', 'y']], ['t' => 'B', 'c' => ['z']]],
        't' => true, 'empty' => [], 's' => 'str', // tests/dogfood.txt
        'i' => 'I', 'name' => 'foo', 'file' => 'inc.tpl', 'sum' => 0, 'tree' => [['t' => 'one', 'sub' => [['t' => 'one.one', 'sub' => []]]], ['t' => 'two', 'sub' => null]],
        'opts' => [1 => 'one', 2 => 'two <&>'], 'names' => ['n1', 'n2', 'n3'], 'groups' => ['G1' => ['a1' => 'A1'], 'G2' => ['b1' => 'B1', 'b2' => 'B2'], 'x' => 'X'],
    ]);
    $s->registerPlugin('modifier', 'w', static fn ($x, ...$a) => '<' . (is_bool($x) ? var_export($x, true) : $x) . ($a ? ':' . implode(',', $a) : '') . '>');
    $s->registerPlugin('modifier', 'w2', static fn ($x) => json_encode($x));
    $s->registerPlugin('modifier', 'slice', static fn ($x, $n) => "slice$x$n");
    $s->registerPlugin('function', 'fn', static function ($p, $t) {
        if (isset($p['assign'])) {
            $t->assign($p['assign'], 'ASSIGNED');

            return '';
        }

        return 'fn' . json_encode($p);
    });
    $s->registerPlugin('function', 'setvars', static function ($p, $t) {
        $t->assign('fromplugin', 'P' . ($p['n'] ?? '') . $t->getTemplateVars('a'));
        $t->assign(['fromplugin2' => 'p2']);
    });
    $s->registerPlugin('block', 'bl', static fn ($p, $c, $t, &$r) => $c === null ? '(' : json_encode($p) . $c . ')');
    $s->registerPlugin('block', 'rep', static function ($p, $c, $t, &$repeat) {
        static $i = 0;
        $i = $c === null ? 1 : $i + 1;
        $repeat = $i <= $p['n'];
        $repeat && $t->assign('i', $i);

        return $c;
    });
    $s->registerObject('obj', new Demo());
};

$_GET['foo'] = 'GET';
$fail = 0;
$cases = array_map(static fn ($case) => [$case, $aux, 'off'], require __DIR__ . '/cases.php');
// found by converting real projects: separated by "---", ">>> name.tpl" starts another file, every case runs without $escape_html, with it and with "|raw" instead
foreach (preg_split('~^---\n~m', file_get_contents(__DIR__ . '/dogfood.txt')) as $i => $case) {
    $parts = preg_split('~\n>>> (\S+)\n~', rtrim($case, "\n"), -1, PREG_SPLIT_DELIM_CAPTURE);
    $files = ['case.php' => $aux['case.php']];
    for ($j = 1; isset($parts[$j]); $j += 2) {
        $files[$parts[$j]] = $parts[$j + 1];
    }
    foreach (['off', 'html', 'raw'] as $mode) {
        $cases["d$i-$mode"] = [$parts[0], $files, $mode];
    }
}
foreach ($cases as $i => [$case, $files, $mode]) {
    if ($filter !== null && !str_contains($case, $filter) && $filter !== "#$i") {
        continue;
    }
    $dir = "$tmp/$i";
    foreach ($files + ['case.tpl' => $case] as $f => $c) {
        is_dir(dirname("$dir/t/$f")) || mkdir(dirname("$dir/t/$f"), 0777, true);
        file_put_contents("$dir/t/$f", $c);
    }
    file_put_contents("$dir/app.conf", $conf);
    mkdir("$dir/c");
    mkdir("$dir/twig");
    $twigCode = '';
    try {
        $s = new Smarty();
        $s->setTemplateDir("$dir/t")->setCompileDir("$dir/c")->setConfigDir($dir);
        $s->setEscapeHtml($mode === 'html');
        $setup($s);
        $expected = $s->fetch('case.tpl');
    } catch (Throwable $e) {
        $expected = 'SMARTY: ' . $e->getMessage();
    }
    try {
        $p = new Project("$dir/t");
        $p->scan([], ['autoescape' => $mode]);
        $p->convert();
        foreach ($p->output as $f => $c) {
            is_dir(dirname("$dir/twig/$f")) || mkdir(dirname("$dir/twig/$f"), 0777, true);
            file_put_contents("$dir/twig/$f", $c);
        }
        $twigCode = $p->output['case.twig'];
        $s = new SmartyTwig();
        $s->setTemplateDir("$dir/twig")->setCompileDir("$dir/c")->setConfigDir($dir);
        $s->escape_html = $mode !== 'off';
        $setup($s);
        $actual = $s->fetch('case.tpl');
    } catch (Throwable $e) {
        $actual = 'TWIG: ' . get_class($e) . ' ' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine();
    }
    $messages = array_filter($p->messages, static fn ($m) => $m['level'] === 'error');
    $ok = $expected === $actual && !$messages && !str_starts_with($expected, 'SMARTY: ');
    $fail += $ok ? 0 : 1;
    if (!$ok || $verbose) {
        echo $ok ? 'ok   ' : 'FAIL ', "#$i  $case\n  twig:     $twigCode\n  expected: ", json_encode($expected, 320), "\n  actual:   ", json_encode($actual, 320), "\n";
        foreach ($p->messages as $m) {
            echo "  $m[level]: $m[file]:$m[line] $m[message]\n";
        }
        echo "\n";
    }
}
echo count($cases) - $fail, ' of ', count($cases), " cases have the same output\n";
exit($fail ? 1 : 0);
