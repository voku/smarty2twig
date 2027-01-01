<?php
/** php tests/cli.php  -  checks the options of smarty2twig.php with small generated projects */
declare(strict_types=1);

$tmp = sys_get_temp_dir() . '/smarty2twig-cli-' . getmypid();
$fail = 0;
$check = static function (bool $ok, string $what, string $details = '') use (&$fail): void {
    echo $ok ? 'ok   ' : 'FAIL ', $what, $ok || $details === '' ? '' : "\n" . $details, "\n";
    $fail += $ok ? 0 : 1;
};
$new = static function (string $name, array $files) use ($tmp): string {
    foreach ($files as $f => $content) {
        is_dir(dirname("$tmp/$name/$f")) || mkdir(dirname("$tmp/$name/$f"), 0777, true);
        file_put_contents("$tmp/$name/$f", $content);
    }

    return "$tmp/$name";
};
$run = static function (string ...$args): array {
    exec('php ' . escapeshellarg(dirname(__DIR__) . '/smarty2twig.php') . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $out, $code);

    return [$code, implode("\n", $out)];
};
$tree = static function (string $dir) use (&$tree): array {
    $r = [];
    foreach (array_diff(scandir($dir), ['.', '..']) as $f) {
        is_dir("$dir/$f") ? $r += array_combine(array_map(static fn ($k) => "$f/$k", array_keys($t = $tree("$dir/$f"))), $t) : $r[$f] = file_get_contents("$dir/$f");
    }

    return $r;
};
$base = [
    'index.php' => "<?php\nrequire 'libs/Smarty.class.php';\n\$s = new Smarty();\n\$s->assign('a', 1);\n\$s->display('a.tpl');\n",
    'templates/a.tpl' => "{\$a} {include file='b.tpl'}",
    'templates/b.tpl' => '{if $a}yes{/if}',
];

// --dry-run
$d = $new('dry', $base);
[$code, $out] = $run($d, '--dry-run');
$check($code === 0 && $tree($d) == $base, '--dry-run changes nothing', $out);
[$code, $out] = $run($d, "$tmp/dry-out", '--dry-run');
$check($code === 0 && !file_exists("$tmp/dry-out"), '--dry-run does not create the output directory', $out);

// output directory
[$code, $out] = $run($d, "$tmp/copy");
$t = $tree("$tmp/copy");
$check($code === 0 && $tree($d) == $base, 'the source is not touched', $out);
$check(!isset($t['templates/a.tpl']) && $t['templates/a.twig'] === "{{ a }} {% include 'b.twig' %}" && $t['templates/b.twig'] === '{% if a %}yes{% endif %}', 'templates are replaced in the copy', print_r($t['templates/a.twig'] ?? null, true));
$check(str_contains($t['index.php'], "display('a.twig')") && str_contains($t['index.php'], 'smarty-twig/bootstrap.php') && isset($t['smarty-twig/bootstrap.php']), 'PHP code is rewritten', $t['index.php']);
[$code, $out] = $run($d, "$tmp/copy");
$check($code === 2 && str_contains($out, 'not empty'), 'a non-empty output directory needs --force', $out);
[$code, $out] = $run($d, "$tmp/copy", '--force');
$check($code === 0 && $tree("$tmp/copy") == $t, '--force: same result again', $out);

// in place
$d = $new('inplace', $base);
[$code, $out] = $run($d);
$t = $tree($d);
$check($code === 0 && $t['templates/a.tpl'] === $base['templates/a.tpl'] && isset($t['templates/a.twig'], $t['templates/b.twig']), 'in place: .tpl files are kept', $out);
[$code, $out] = $run($d);
$t2 = $tree($d);
$diff = array_keys(array_filter($t2, static fn ($v, $k) => ($t[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH));
$check($code === 0 && $diff === ['smarty2twig-report.md'] && count($t) === count($t2), 'in place: running it twice only changes the report', implode(', ', $diff));
file_put_contents("$d/templates/a.twig", 'edited by hand');
[$code, $out] = $run($d, '--delete');
$check($code === 1 && file_get_contents("$d/templates/a.twig") === 'edited by hand' && is_file("$d/templates/a.tpl"), 'in place --delete: a changed .twig is kept, and so is its .tpl', $out);
$check(!is_file("$d/templates/b.tpl") && is_file("$d/templates/b.twig"), 'in place --delete: other .tpl files are removed');

// --no-php, --ext, delimiters, --skip
$d = $new('ext', ['tpl/a.html' => '<{$a}> { b } <{include file="sub/b.html"}>', 'tpl/sub/b.html' => '<{$b|escape}>', 'old/x.html' => '<{$old}>'] + $base);
[$code, $out] = $run($d, "$tmp/ext-out", '--no-php', '--tpl-ext=html', '--ext=html.twig', '--left=<{', '--right=}>', '--templates=tpl', '--skip=old', '--autoescape=raw');
$t = $tree("$tmp/ext-out");
$check(($t['tpl/a.html.twig'] ?? '') === "{{ a|raw }} { b } {% include 'sub/b.html.twig' %}" && ($t['tpl/sub/b.html.twig'] ?? '') === '{{ b|escape }}', '--ext --tpl-ext --left --right --autoescape=raw', $out . "\n" . print_r($t, true));
$check($t['index.php'] === $base['index.php'] && !isset($t['smarty-twig/bootstrap.php']) && !isset($t['old/x.html.twig']), '--no-php, --skip', implode("\n", array_keys($t)));

// notes about PHP code
$d = $new('notes', ['a.php' => "<?php\n\$smarty = new Smarty();\n\$smarty->enableSecurity('My_Policy');\nclass My_Policy extends Smarty_Security {}\nclass R extends Smarty_Resource_Custom {}\n\$smarty->registerFilter('pre', 'x');\n\$smarty->caching = 1;\n\$smarty->fetch('string:{\$a}');\n"] + $base);
[$code, $out] = $run($d, "$tmp/notes-out");
$md = (string)file_get_contents("$tmp/notes-out/smarty2twig-report.md");
foreach (['security policy' => 3, 'own template resources' => 5, 'pre, post' => 6, 'output cache' => 7, 'inline Smarty template' => 8] as $text => $line) {
    $check((bool)preg_match("~`a\\.php:$line` .*$text~", $md), "report: $text", $md);
}
$check($code === 1, 'exit code 1 if there are TODOs');
$php = "$tmp/notes-out/load.php";
file_put_contents($php, '<?php require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . "; require __DIR__ . '/smarty-twig/bootstrap.php'; \$s = new Smarty(); \$s->enableSecurity('My_Policy');\nclass My_Policy extends Smarty_Security { public \$php_functions = []; }\nclass R extends Smarty_Resource_Custom { protected function fetch(\$name, &\$source, &\$mtime) {} }\n\$s->registerResource('db', new R()); echo 'loaded';");
$check(shell_exec('php ' . escapeshellarg($php) . ' 2>&1') === 'loaded', 'classes which extend Smarty_Security & Co. can be loaded', (string)shell_exec('php ' . escapeshellarg($php) . ' 2>&1'));

// the compile directory is created, like Smarty does it: without it there is no cache
$cache = "$tmp/new/compile";
file_put_contents($php, '<?php require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . "; require __DIR__ . '/smarty-twig/bootstrap.php'; \$s = new Smarty(); \$s->setTemplateDir(__DIR__ . '/templates'); \$s->setCompileDir(" . var_export($cache, true) . "); \$s->assign('a', 1); echo \$s->fetch('b.twig');");
$out = (string)shell_exec('php ' . escapeshellarg($php) . ' 2>&1');
$check($out === 'yes' && is_dir("$cache/twig"), 'the compile directory is created', $out);

// Smarty 5
$five = ['index.php' => "<?php\nrequire 'vendor/autoload.php';\n\$s = new \\Smarty\\Smarty();\n\$s->escape_html = true;\n\$s->addPluginsDir(__DIR__ . '/plugins');\n\$s->assign('a', '<a>');\n\$s->assign('t', \"Delete '%s'?\");\n\$s->display('a.tpl');\n",
    'plugins/modifiercompiler.shout.php' => "<?php\nfunction smarty_modifiercompiler_shout(\$params, \\Smarty\\Compiler\\Template \$compiler) { \$compiler->setRawOutput(true); return 'strtoupper(' . \$params[0] . ')'; }\n",
    'templates/a.tpl' => "{\$a}|{\$a|raw}|{\$a|escape}|{\$a|escape|upper}|{\$a|escape:'quotes'}|{\$t|escape:'javascript'|replace:'%s':\$a|escape:'force'}|{\$a|shout}|{'x;y'|split:';'|join:'+'}|{if \$a matches '/A/i'}m{/if}"];
$d = $new('five', $five);
[$code, $out] = $run($d, "$tmp/five-out");
$t = $tree("$tmp/five-out");
$expected = "&lt;a&gt;|<a>|&lt;a&gt;|&lt;A&gt;|<a>|Delete \\&#039;&lt;a&gt;\\&#039;?|<A>|x+y|m"; // = the output of Smarty 5.8
symlink(dirname(__DIR__) . '/vendor', "$tmp/five-out/vendor");
$html = (string)shell_exec('cd ' . escapeshellarg("$tmp/five-out") . ' && php -r ' . escapeshellarg('require "vendor/autoload.php"; require "smarty-twig/bootstrap.php"; require "index.php";') . ' 2>&1');
$check($code === 0 && $html === $expected, 'Smarty 5: |raw, |escape and modifiercompiler plugins with $escape_html', "$html\n" . $t['templates/a.twig'] . "\n$out");
[$code, $out] = $run($new('raw', ['templates/a.tpl' => '{$a|raw}']), "$tmp/raw-off");
$check(file_get_contents("$tmp/raw-off/templates/a.twig") === '{{ a }}', '|raw is not needed without autoescaping', $out);

// delimiters are detected, also if only some of the files use them
$d = $new('delims', ['index.php' => "<?php\n\$smarty->left_delimiter = '<{';\n\$smarty->right_delimiter = '}>';\n", 'templates/a.tpl' => '[{$a}] {if $a}{ x: [{$b}] }{/if}{include file="b.tpl"}', 'templates/b.tpl' => '{$b}{if $b}b{/if}{$c}', 'templates/c.tpl' => '<{$a}><{if $a}>{ color: red }<{/if}><{include file="b.tpl"}>']);
[$code, $out] = $run($d, "$tmp/delims-out");
$t = $tree("$tmp/delims-out");
$check(($t['templates/a.twig'] ?? '') === "[{{ a }}] {% if a %}{ x: [{{ b }}] }{% endif %}{% include 'b.twig' %}" && ($t['templates/c.twig'] ?? '') === "{{ a }}{% if a %}{ color: red }{% endif %}{% include 'b.twig' %}", 'delimiters are detected for each file', $out . "\n" . ($t['templates/a.twig'] ?? '') . "\n" . ($t['templates/c.twig'] ?? ''));


// ... but "{{$x}}" in one file isn't another delimiter, if PHP code uses "{{" for something else
$tpl = ['templates/a.tpl' => '{$a}{if $a}{$b}{/if}{include file="b.tpl"}', 'templates/b.tpl' => '{$b}{$c}{$d}'];
$d = $new('braces', ['index.php' => "<?php\n\$other->left_delimiter = '{{';\n\$other->right_delimiter = '}}';\n", 'templates/js.tpl' => '<script>x({{$a}});</script>{$b}{$c}'] + $tpl);
[$code, $out] = $run($d, "$tmp/braces-out");
$t = $tree("$tmp/braces-out");
$check(str_contains($t['templates/js.twig'] ?? '', '</script>{{ b }}{{ c }}') && ($t['templates/a.twig'] ?? '') === "{{ a }}{% if a %}{{ b }}{% endif %}{% include 'b.twig' %}", '{{$x}} in a file with { } is no other delimiter', $out . "\n" . ($t['templates/js.twig'] ?? ''));
$d = $new('double', ['index.php' => "<?php\n\$smarty->left_delimiter = '{{';\n\$smarty->right_delimiter = '}}';\n", 'templates/a.tpl' => '{{$a}} { x } {{if $b}}b{{/if}}{{$c}}{{include file="b.tpl"}}', 'templates/b.tpl' => '{{$a}}{{$b}}']);
[$code, $out] = $run($d, "$tmp/double-out");
$t = $tree("$tmp/double-out");
$check(($t['templates/a.twig'] ?? '') === "{{ a }} { x } {% if b %}b{% endif %}{{ c }}{% include 'b.twig' %}", '{{ }} is a delimiter, if most of the tags use it', $out . "\n" . ($t['templates/a.twig'] ?? ''));

// ... and "<" doesn't make HTML a template
$d = $new('html', ['test.php' => "<?php\n\$smarty->left_delimiter = '<';\n\$smarty->right_delimiter = '>';\n", 'templates/footer.tpl' => "<section>x</section></BODY>\n</HTML>", 'templates/b.tpl' => '<$b><if $a>x</if>'] + ['templates/a.tpl' => $tpl['templates/a.tpl']]);
[$code, $out] = $run($d, "$tmp/html-out");
$t = $tree("$tmp/html-out");
$check(($t['templates/footer.twig'] ?? '') === "<section>x</section></BODY>\n</HTML>" && ($t['templates/b.twig'] ?? '') === '{{ b }}{% if a %}x{% endif %}', '< > as delimiters: HTML tags are kept', $out . "\n" . ($t['templates/footer.twig'] ?? '') . "\n" . ($t['templates/b.twig'] ?? ''));

// broken templates: the report has the TODO, the rest still works
$d = $new('broken', ['templates/a.tpl' => 'a{elseif $b}b{foreach $c as $x}{elseif $b}{/foreach}{else}{/if}{if $d ===}x{elseif ===}y{/if}z']);
[$code, $out] = $run($d, "$tmp/broken-out");
$check($code === 1 && str_contains($out, '1 of 1 compile with Twig') && str_contains($out, 'no open {if}'), 'broken templates are reported and still valid Twig', $out . "\n" . file_get_contents("$tmp/broken-out/templates/a.twig"));

// errors
$check($run("$tmp/nope")[0] === 2 && $run($d, '--foo')[0] === 2 && $run()[0] === 2, 'wrong arguments: exit code 2');

// an exception in the middle of a template doesn't leave anything behind for the next one
$d = $new('exception', [
    'index.php' => "<?php\n\$s = new Smarty();\n\$s->setTemplateDir(__DIR__ . '/templates')->setConfigDir(__DIR__ . '/configs')->setCompileDir(__DIR__ . '/c');\n"
        . "foreach (['base' => true, 'inner' => false] as \$x => \$fail) {\n    \$s->clearConfig();\n    \$s->configLoad(\"\$x.conf\");\n    \$s->assign('fail', \$fail);\n"
        . "    try {\n        echo \$s->fetch('a.tpl');\n    } catch (Throwable) {\n        echo 'exception,';\n    }\n}\n",
    'templates/a.tpl' => "{include file='b.tpl'}after:{#x#}", 'templates/b.tpl' => '{if $fail}{config_load file="outer.conf"}{intdiv(1, 0)}{/if}',
    'configs/base.conf' => 'x = base', 'configs/inner.conf' => 'x = inner', 'configs/outer.conf' => 'x = outer',
]);
[$code, $out] = $run($d, "$tmp/exception-out");
file_put_contents("$tmp/exception-out/run.php", '<?php require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . "; require __DIR__ . '/smarty-twig/bootstrap.php'; require __DIR__ . '/index.php';");
$out = (string)shell_exec('php ' . escapeshellarg("$tmp/exception-out/run.php") . ' 2>&1');
$check($code === 0 && $out === 'exception,after:inner', 'no config variables left after an exception', $out);

// only in Smarty 5
$d = $new('prepend', ['index.php' => "<?php\n\$s = new \\Smarty\\Smarty();\n\$s->setCompileDir(__DIR__ . '/c')->setTemplateDir(['/a', 'theme' => __DIR__ . '/templates', 7 => '/b'])->prependTemplateDir('/first');\n"
    . "echo \$s->fetch('[theme]a.tpl'), str_replace(__DIR__, '', json_encode(\$s->getTemplateDir(), JSON_UNESCAPED_SLASHES));\n", 'templates/a.tpl' => 'theme']);
[$code, $out] = $run($d, "$tmp/prepend-out");
file_put_contents("$tmp/prepend-out/run.php", '<?php require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . "; require __DIR__ . '/smarty-twig/bootstrap.php'; require __DIR__ . '/index.php';");
$out = (string)shell_exec('php ' . escapeshellarg("$tmp/prepend-out/run.php") . ' 2>&1');
$check($out === 'theme{"0":"/first/","1":"/a/","theme":"/templates/","2":"/b/"}', 'prependTemplateDir() keeps the names', $out);

// Smarty 3: static calls; default modifiers
$d = $new('smarty3', [
    'index.php' => "<?php\nSmarty::muteExpectedErrors();\n\$s = new Smarty();\n\$s->setTemplateDir(__DIR__ . '/templates')->setCompileDir(__DIR__ . '/c');\n\$s->addDefaultModifiers('escape');\n\$s->assign('a', '<b>');\n\$s->display('a.tpl');\n",
    'templates/a.tpl' => '{$a}{$a nofilter}',
]);
[$code, $out] = $run($d, "$tmp/smarty3-out");
file_put_contents("$tmp/smarty3-out/run.php", '<?php require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . "; require __DIR__ . '/smarty-twig/bootstrap.php'; require __DIR__ . '/index.php';");
$out = (string)shell_exec('php ' . escapeshellarg("$tmp/smarty3-out/run.php") . ' 2>&1');
$check($code === 0 && $out === '&lt;b&gt;<b>', 'Smarty::muteExpectedErrors(), addDefaultModifiers("escape") escapes', $out);
$d = $new('smarty5', ['index.php' => "<?php\n\$smarty->setDefaultModifiers(['trim']);\nclass Foo extends \\Smarty\\Extension\\Base {}\n", 'b.php' => "<?php\nuse Smarty\\Extension\\{Foo, Base as B};\n", 'templates/a.tpl' => '{$a}']);
[$code, $out] = $run($d, "$tmp/smarty5-out");
$report = file_get_contents("$tmp/smarty5-out/smarty2twig-report.md");
$check($code === 1 && str_contains($report, '`index.php:2` default modifiers because of this line, they are added to all templates, also to the ones of other Smarty objects: trim') && str_contains($report, '`index.php:3` extensions of Smarty 5') && str_contains($report, '`b.php:2` extensions of Smarty 5'), 'default modifiers and extensions are reported', $report);
foreach ([ // PHP => [autoescape, template {$a}, default modifiers in the report]
    '$s->addDefaultModifiers(["escape", "trim"]);' => ['html', '{{ a|trim }}', 'added: trim'],
    '$s->addDefaultModifiers([])->assign("x", "escape");' => ['off', '{{ a }}', null],
    '$s->default_modifiers = array(\'escape:"html"\', "strip_tags:1");' => ['html', '{{ a|escape|strip_tags|raw }}', 'added: escape:"html", strip_tags:1'],
    '$s->default_modifiers[] = "escape";' => ['html', '{{ a }}', null],
    '$s->default_modifiers[] = "trim"; $s->default_modifiers[] = "escape";' => ['html', '{{ a|trim }}', 'added: trim'],
    '$s->default_modifiers = array();' => ['off', '{{ a }}', null],
    '$s->default_modifiers = array("escape:html");' => ['html', '{{ a }}', null],
    '$s->setDefaultModifiers(["htmlspecialchars"]);' => ['html', '{{ a }}', null],
    '$s->setDefaultModifiers("escape:\"url\"");' => ['off', '{{ a|url_encode }}', 'added: escape:"url"'],
    '$s->setDefaultModifiers([\'escape:"javascript"\']);' => ['off', "{{ a|smarty_escape('javascript') }}", 'added: escape:"javascript"'],
    '$s->setDefaultModifiers(array(0 => \'default:""\'));' => ['off', "{{ a|default('') }}", 'added: default:""'],
    'return ["tpl" => ["default_modifiers" => ["escape:\"html\""], "left_delimiter" => "{"]];' => ['html', '{{ a }}', null],
    'return ["default_modifiers" => ["trim"], "x" => "escape"];' => ['off', '{{ a|trim }}', 'added: trim'],
    '// $s->default_modifiers = ["escape"];' . "\n/* \$s->default_modifiers = ['trim']; */" => ['off', '{{ a }}', null],
    'if ($s->default_modifiers == ["escape"]) {}' => ['off', '{{ a }}', null],
    '$s->setDefaultModifiers($modifiers);' => ['off', '{{ a }}', 'warning: $modifiers'],
    '$s->setDefaultModifiers($x ? ["escape"] : []);' => ['html', '{{ a }}', null],
    '$s->setDefaultModifiers(["trim"]); $t->setDefaultModifiers(["trim"]);' => ['off', '{{ a|trim }}', 'added: trim'],
    '$s->setDefaultModifiers(["trim"]); $t->setDefaultModifiers(["upper"]);' => ['off', '{{ a }}', 'warning: trim, upper'],
    '$s->setDefaultModifiers(["escape"]); $t->setDefaultModifiers([\'escape:"url"\']);' => ['html', '{{ a }}', 'error: escape:"url"'],
    '$s->setDefaultModifiers(["foo bar"]);' => ['off', '{{ a }}', 'warning: foo bar'],
] as $php => [$autoescape, $twig, $expected]) {
    $p = $new('modifiers', ['index.php' => "<?php\n\$s = new Smarty();\n$php\n", 'templates/a.tpl' => '{$a}']);
    [$code] = $run($p, "$tmp/modifiers-out", '--force');
    $report = file_get_contents("$tmp/modifiers-out/smarty2twig-report.md");
    preg_match_all('~default modifiers .*?(added|ignored).*?: (.*)~', $report, $m);
    $found = $m[1] ? ($m[1][0] === 'added' ? 'added' : ($code ? 'error' : 'warning')) . ': ' . implode(', ', $m[2]) : null;
    $code = file_get_contents("$tmp/modifiers-out/templates/a.twig");
    $check(str_contains($report, "autoescape: `$autoescape`") && $code === $twig && $found === $expected, $php, "$code\n$found\n$report");
}

// escaping & sandbox: nothing gets lost
$bootstrap = static function (string $dir, string $php): string {
    file_put_contents("$dir/run.php", '<?php require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . "; require __DIR__ . '/smarty-twig/bootstrap.php';\n$php");

    return (string)shell_exec('php ' . escapeshellarg("$dir/run.php") . ' 2>&1');
};
$d = $new('escape', ['index.php' => "<?php\n\$s = new \\Smarty\\Smarty();\n\n\$s->setEscapeHtml(true);\n", 'templates/a.tpl' => '{$x}{$x|escape}{$x nofilter}', 'templates/b.tpl' => '{$x}', 'admin/c.tpl' => 'admin']);
[$code] = $run($d, "$tmp/escape-out", '--templates=templates,admin');
$report = file_get_contents("$tmp/escape-out/smarty2twig-report.md");
$check($code === 0 && str_contains($report, 'autoescape: `html`') && str_contains($report, '`index.php:4` autoescape `html` because of this line'), 'the report says why the output is escaped', $report);
[$code] = $run($d, "$tmp/escape-raw", '--templates=templates,admin', '--autoescape=raw', '--no-php');
$report = file_get_contents("$tmp/escape-raw/smarty2twig-report.md");
$check($code === 1 && str_contains($report, '`index.php:4` the project escapes its output'), '--autoescape=raw is wrong if the project escapes', $report);

$object = '$new = static function (?bool $escape) { $s = new Smarty(); $s->escape_html = $escape; return $s->setTemplateDir(__DIR__ . "/templates")->setCompileDir(__DIR__ . "/c")->assign("x", "<"); };' . "\n";
foreach (['true, false', 'false, true'] as $order) { // new process, same compiled templates
    $out = $bootstrap("$tmp/escape-out", $object . "foreach ([$order, $order] as \$e) { echo \$new(\$e)->fetch('b.tpl'), ' '; }");
    $check($out === strtr("$order $order ", ['true' => '&lt;', 'false' => '<', ',' => '']), "two objects with the same templates, \$escape_html = $order", $out);
}
$out = $bootstrap("$tmp/escape-out", $object . '$s = $new(false); echo $s->fetch("a.tpl"); $s->addDefaultModifiers("escape"); echo " ", $s->fetch("a.tpl"); $s->default_modifiers = []; echo " ", $s->fetch("a.tpl");
    $s->default_modifiers = ["trim", "escape:\'html\'"]; echo " ", $s->fetch("a.tpl"); echo " ", $new(null)->setDefaultModifiers(["trim"])->fetch("b.tpl");');
$check($out === '<&lt;< &lt;&lt;< <&lt;< &lt;&lt;< &lt;', 'default modifier "escape" and $escape_html = false', $out);

$out = $bootstrap("$tmp/escape-out", $object . <<<'PHP'
    use Twig\{Environment, Extension\SandboxExtension, Loader\ArrayLoader, Loader\ChainLoader, Sandbox\SecurityPolicy};

    foreach ([
        'addTemplateDir' => fn ($s) => $s->addTemplateDir(__DIR__ . '/admin'),
        'prependTemplateDir' => fn ($s) => $s->prependTemplateDir(__DIR__ . '/admin'),
        'setTemplateDir' => fn ($s) => $s->setTemplateDir([__DIR__ . '/templates', __DIR__ . '/admin']),
        'setCompileDir' => fn ($s) => $s->setCompileDir(__DIR__ . '/c2')->addTemplateDir(__DIR__ . '/admin'),
        'setEscapeHtml' => fn ($s) => $s->setEscapeHtml(true)->addTemplateDir(__DIR__ . '/admin'),
    ] as $name => $change) {
        $s = $new(false);
        $twig = $s->getTwig();
        $twig->getLoader()->addPath(__DIR__ . '/smarty-twig', 'mine');
        $twig->setLoader(new ChainLoader([$twig->getLoader(), new ArrayLoader(['db' => 'db{{ x }}', 'evil' => '{{ x|upper }}'])]));
        $twig->addExtension(new SandboxExtension(new SecurityPolicy([], ['escape']), true));
        $s->fetch('b.tpl');
        $change($s);
        $r = [$s->getTwig() === $twig ? 'same object' : 'new object', $s->fetch('c.tpl'), $s->fetch('db'), $s->templateExists('@mine/bootstrap.php') ? 'path' : 'no path'];
        try {
            $r[] = $s->fetch('evil');
        } catch (Throwable $e) {
            $r[] = basename(strtr($e::class, '\\', '/'));
        }
        $s->setTemplateDir(__DIR__ . '/admin');
        $r[] = $s->templateExists('b.tpl') ? 'old directory' : 'gone';
        echo "$name: ", implode(', ', $r), "\n";
    }
    PHP);
foreach (['addTemplateDir', 'prependTemplateDir', 'setTemplateDir', 'setCompileDir', 'setEscapeHtml'] as $name) {
    $x = $name === 'setEscapeHtml' ? '&lt;' : '<';
    $check(str_contains($out, "$name: same object, admin, db$x, path, SecurityNotAllowedFilterError, gone\n"), "$name() keeps the sandbox and the loaders of the application", $out);
}

$out = $bootstrap("$tmp/escape-out", $object . <<<'PHP'
    foreach ([false, true] as $chain) {
        foreach ([[], [__DIR__ . '/nope'], [__DIR__ . '/admin']] as $dirs) {
            $s = $new(false);
            $loaders = [$s->getTwig()->getLoader(), new Twig\Loader\ArrayLoader()];
            $chain && $s->getTwig()->setLoader(new Twig\Loader\ChainLoader([new Twig\Loader\ChainLoader($loaders)]));
            foreach ([0, 1] as $pass) {
                foreach (['b.tpl', 'c.tpl'] as $name) {
                    try {
                        echo $s->templateExists($name) ? '+' : '-', $s->fetch($name), ' ';
                    } catch (Twig\Error\LoaderError) {
                        echo 'x ';
                    }
                }
                $s->setTemplateDir($dirs);
            }
            $s->setTemplateDir(__DIR__);
            echo $chain && $s->getTwig()->getLoader()->getLoaders()[0]->getLoaders() !== $loaders ? 'other loaders ' : '', '| ';
        }
    }
    PHP);
$check($out === str_repeat('+< -x -x -x | +< -x -x -x | +< -x -x +admin | ', 2), 'templates of the old directories are gone, also with a ChainLoader', $out);

// clones and the objects of createTemplate() have their own settings: the same code with Smarty and with the converted templates
$project = $new('clone', ['index.php' => "<?php\n\$smarty = new Smarty();\n", 'templates/a.tpl' => '{$x}', 'templates/b.tpl' => '{$x}', 'templates/c.tpl' => '{$x}', 'templates/foo.tpl' => '{foo}', 'templates/foo2.tpl' => '{foo}', 'templates/conf.tpl' => '{#k#}', 'templates/conf2.tpl' => '{#k#}',
    'templates/page.tpl' => '{$x}[{nest}]{include file="b.tpl"}{$x}', 'templates/local.tpl' => '{config_load file="local.conf"}{nest}{#k#}', 'admin/a.tpl' => 'admin{$x}', 'admin/b.tpl' => 'B{$x}', 'configs/k.conf' => "k = K\n", 'configs2/k.conf' => "k = K2\n", 'configs/local.conf' => "k = L\n"]);
[$code, $out] = $run($project, "$tmp/clone-out", '--templates=templates,admin');
$check($code === 0, 'convert the project for the clones', $out);
$clones = <<<'PHP'
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
    $n = 0;
    $new = static function (bool $escape = false) use (&$n) {
        $s = new Smarty();
        $s->setTemplateDir(__DIR__ . '/templates')->setConfigDir(__DIR__ . '/configs')->setCompileDir(__DIR__ . '/c' . $n++)->assign('x', '<');
        $s->escape_html = $escape;

        return $s;
    };
    $foo = static fn ($s, string $html) => $s->registerPlugin('function', 'foo', static fn () => $html);
    $nest = static function ($s, callable $f) { // the plugin runs while page.tpl is running
        $s->registerPlugin('function', 'nest', static fn ($params, $template) => $f($template->smarty));

        return $s->fetch('page.tpl');
    };
    $admin = static function ($s, bool $escape) {
        $c = clone $s;
        $c->setTemplateDir(__DIR__ . '/admin');
        $c->escape_html = $escape;

        return $c;
    };
    $try = static function (callable $f) {
        try {
            return $f();
        } catch (Throwable) {
            return 'exception';
        }
    };
    foreach ([
        'clone with $escape_html' => function () use ($new) { $s = $new(); $c = clone $s; $c->escape_html = true; return [$c->fetch('a.tpl'), $s->fetch('b.tpl'), $c->fetch('c.tpl')]; },
        'clone after fetch()' => function () use ($new) { $s = $new(); $s->fetch('a.tpl'); $c = clone $s; $c->escape_html = true; return [$c->fetch('b.tpl'), $s->fetch('c.tpl')]; },
        'the original escapes' => function () use ($new) { $s = $new(); $c = clone $s; $s->escape_html = true; return [$c->fetch('a.tpl'), $s->fetch('b.tpl')]; },
        'clone with default modifier' => function () use ($new) { $s = $new(); $c = clone $s; $c->setDefaultModifiers(['escape']); return [$c->fetch('a.tpl'), $s->fetch('b.tpl')]; },
        'clone of a clone' => function () use ($new, $admin) { $s = $new(); $c = $admin($s, true); $e = clone $c; $e->escape_html = false; return [$e->fetch('a.tpl'), $c->fetch('b.tpl'), $s->fetch('c.tpl')]; },
        'clone with other directories' => function () use ($new, $admin) { $s = $new(); $c = $admin($s, false); return [$c->fetch('a.tpl'), $s->fetch('a.tpl'), $c->templateExists('c.tpl'), $s->templateExists('c.tpl')]; },
        'plugins' => function () use ($new, $foo) { $s = $new(); $foo($s, 'S'); $c = clone $s; $c->unregisterPlugin('function', 'foo'); $foo($c, 'C'); return [$c->fetch('foo.tpl'), $s->fetch('foo2.tpl')]; },
        'plugin of the clone' => function () use ($new, $foo, $try) { $s = $new(); $c = clone $s; $foo($c, 'C'); return [$c->fetch('foo.tpl'), $try(fn () => $s->fetch('foo2.tpl'))]; },
        'output filter of the clone' => function () use ($new) { $s = $new(); $c = clone $s; $c->registerFilter('output', static fn ($html) => "$html!"); return [$c->fetch('a.tpl'), $s->fetch('b.tpl')]; },
        'config' => function () use ($new) { $s = $new(); $s->configLoad('k.conf'); $c = clone $s; $c->clearConfig(); $c->setConfigDir(__DIR__ . '/configs2'); $r = $c->getConfigVars(); $c->configLoad('k.conf'); return [$r, $c->fetch('conf.tpl'), $s->fetch('conf2.tpl')]; },
        'clone in a plugin' => function () use ($new, $nest, $admin) { return [$nest($new(), fn ($s) => $admin($s, true)->fetch('a.tpl')), $nest($new(true), fn ($s) => $admin($s, false)->fetch('a.tpl'))]; },
        'clone in a plugin, exception' => function () use ($new, $nest, $admin, $try) { return [$nest($new(true), fn ($s) => $try(fn () => $admin($s, false)->fetch('nope.tpl')))]; },
        'clone in a plugin, templateExists()' => function () use ($new, $nest, $admin) { return [$nest($new(true), fn ($s) => json_encode($admin($s, false)->templateExists('page.tpl')))]; },
        'clone in a plugin, config' => function () use ($new) { $s = $new(); $s->configLoad('k.conf'); $s->registerPlugin('function', 'nest', static fn () => (clone $s)->fetch('conf.tpl')); return [$s->fetch('local.tpl'), $s->fetch('conf2.tpl')]; },
        'a plugin changes $escape_html' => function () use ($new, $nest) { return [$nest($new(), function ($s) { $s->escape_html = true; })]; },
        'a plugin changes the directories' => function () use ($new, $nest) { return [$nest($new(), function ($s) { $s->setTemplateDir(__DIR__ . '/admin'); })]; },
        'createTemplate()' => function () use ($new) { $s = $new(); return [$s->createTemplate('a.tpl')->fetch(), $s->createTemplate('b.tpl', ['x' => 'y'])->fetch()]; },
        'createTemplate(), $tpl->escape_html' => function () use ($new) { $s = $new(); $t = $s->createTemplate('a.tpl'); $t->escape_html = true; return [$t->fetch(), $s->fetch('b.tpl')]; },
        'createTemplate(), $tpl->smarty->escape_html' => function () use ($new) { $s = $new(); $t = $s->createTemplate('a.tpl'); $t->smarty->escape_html = true; return [$t->fetch(), $s->fetch('b.tpl')]; },
        'createTemplate(), $smarty->escape_html' => function () use ($new) { $s = $new(); $t = $s->createTemplate('a.tpl'); $s->escape_html = true; return [$t->fetch(), $s->fetch('b.tpl')]; },
        'createTemplate(), plugin' => function () use ($new, $foo, $try) { $s = $new(); $t = $s->createTemplate('foo.tpl'); $foo($t, 'T'); return [$t->fetch(), $try(fn () => $s->fetch('foo2.tpl'))]; },
        'createTemplate(), setTemplateDir()' => function () use ($new) { $s = $new(); $t = $s->createTemplate('page.tpl'); $t->registerPlugin('function', 'nest', static fn () => '')->setTemplateDir([__DIR__ . '/admin', __DIR__ . '/templates']); return [$t->fetch(), $s->fetch('a.tpl')]; },
        'createTemplate(), config' => function () use ($new) { $s = $new(); $t = $s->createTemplate('conf.tpl'); $s->configLoad('k.conf'); return [$t->fetch(), $t->getConfigVars('k')]; },
        'createTemplate() in a plugin' => function () use ($new, $nest) { return [$nest($new(), function ($s) { $t = $s->createTemplate('a.tpl'); $t->smarty->escape_html = true; return $t->fetch(); })]; },
        'createData()' => function () use ($new) { $s = $new(true); $d = $s->createData(); $d->assign('x', '&'); return [$s->fetch('a.tpl', $d), $s->createTemplate('b.tpl', $d)->fetch(), $s->fetch('c.tpl', $s->createData($s))]; },
    ] as $name => $f) {
        echo $name, ': ', json_encode($f()), "\n";
    }
    PHP;
file_put_contents("$project/run.php", '<?php require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ";\n$clones");
$smarty = (string)shell_exec('php ' . escapeshellarg("$project/run.php") . ' 2>&1');
$out = $bootstrap("$tmp/clone-out", $clones);
$check(substr_count($smarty, "\n") === 25 && str_contains($smarty, "clone with \$escape_html: [\"&lt;\",\"<\",\"&lt;\"]\n"), 'clones: the code is running with Smarty', $smarty);
foreach (explode("\n", trim($smarty)) as $line) {
    $check(str_contains($out, "$line\n"), 'like Smarty: ' . strstr($line, ': [', true), "Smarty:\n$line\nTwig:\n$out");
}
$out = $bootstrap("$tmp/clone-out", <<<'PHP'
    use Twig\{Extension\SandboxExtension, Sandbox\SecurityError, Sandbox\SecurityPolicy};

    file_put_contents(__DIR__ . '/templates/evil.twig', '{{ x|upper }}');
    foreach ([false, true] as SmartyTwig::$smarty5) {
        $s = (new Smarty())->setTemplateDir(__DIR__ . '/templates')->setCompileDir(__DIR__ . '/c')->assign('x', '<');
        $s->escape_html = true;
        $s->registerPlugin('function', 'foo', static fn () => 'F');
        $early = clone $s;
        $twig = $s->getTwig();
        $twig->addExtension(new SandboxExtension(new SecurityPolicy([], ['escape'], [], [], ['foo']), true));
        $late = clone $s;
        foreach ([$early, $late, $s->createTemplate('evil.tpl')] as $c) {
            $c->escape_html = false;
            try {
                echo $c->fetch('evil.tpl');
            } catch (SecurityError) {
                echo 'blocked ';
            }
        }
        echo $late->fetch('a.tpl'), ' ', $twig->render('a.twig', ['x' => '<']), ' '; // $twig has the settings of $s again
        $s->registerFilter('output', static fn ($html) => "$html!");
        echo $late->fetch('b.tpl'), ' ', $late->fetch('foo.tpl'), "\n";
    }
    PHP);
$check($out === "blocked blocked blocked < &lt; < F\nblocked blocked blocked < &lt; <! F!\n", 'clones keep the sandbox; the output filters are the same ones in Smarty 5 only', $out);

$out = $bootstrap("$tmp/clone-out", <<<'PHP'
    foreach ([false, true] as SmartyTwig::$smarty5) {
        $s = (new Smarty())->setTemplateDir(__DIR__ . '/templates')->setCompileDir(__DIR__ . '/c')->assign('x', '<');
        $s->escape_html = true;
        $c = (clone $s)->setTemplateDir(__DIR__ . '/admin');
        $c->escape_html = false;
        $twig = $s->getTwig();
        $owner = static fn () => SmartyTwig::last()->template_dir === $s->template_dir ? 'original' : 'clone';
        $c->fetch('a.tpl');
        echo $owner();
        try {
            $c->fetch('nope.tpl');
        } catch (Twig\Error\LoaderError) {
            echo ' ', $owner();
        }
        $c->getTwig();
        echo ' ', $owner(), ' ', $c->getTwig()->render('a.twig', ['x' => '<']), ' ';
        $s->registerPlugin('function', 'nest', static fn () => $c->getTwig() === $twig);
        echo $s->fetch('page.tpl'), "\n";
    }
    PHP);
$check($out === str_repeat("original original clone admin< &lt;[1]&lt;&lt;\n", 2), 'getTwig() of a clone: its settings and plugins, but not for a template which is running', $out);

$filters = '$f = fn ($n) => fn ($html) => $html . $n; $s = $new(false); $s->registerFilter("output", $f(1)); $s->registerFilter("output", $f(2)); echo $s->fetch("b.tpl"); $s->unregisterFilter("output", $f(1)); echo " ", $s->fetch("b.tpl");';
$out = $bootstrap("$tmp/escape-out", $object . $filters) . ' | ' . $bootstrap("$tmp/escape-out", "SmartyTwig::\$smarty5 = false;\n" . $object . $filters);
$check($out === '<12 <12 | <2 <', 'closures as output filters: all of them run in Smarty 5, only the last one in Smarty 4', $out);

// default modifiers: the whole project, compared with the output of real Smarty 5
$template = '{$x}|{$x|raw}|{$x|escape:"quotes"}|{setfilter upper}{$x}{/setfilter}|{$x nofilter}';
foreach ([
    ['htmlspecialchars', 'false', ' &lt;b&gt;| &lt;b&gt;| &lt;b&gt;| &lt;B&gt;| <b>'], // Smarty: <B>, {setfilter} replaces the default modifiers; that can't be on purpose
    ['htmlspecialchars', 'true', ' &lt;b&gt;| &lt;b&gt;| &lt;b&gt;| &lt;B&gt;| <b>'], // once instead of twice
    ["trim', 'escape", 'true', '&lt;b&gt;|<b>|<b>| &lt;B&gt;| <b>'],
    ['escape:"url"', 'false', '%20%3Cb%3E|%20%3Cb%3E|%20%3Cb%3E| <B>| <b>'],
    ['escape:"url"', 'true', '%20%3Cb%3E|%20%3Cb%3E|%20%3Cb%3E| &lt;B&gt;| <b>'],
] as [$modifiers, $escapeHtml, $expected]) {
    $p = $new('modifiers5', ['templates/a.tpl' => $template, 'index.php' => "<?php\n\$s = new \\Smarty\\Smarty();\n\$s->setTemplateDir(__DIR__ . '/templates')->setCompileDir(__DIR__ . '/c');\n"
        . "\$s->setEscapeHtml($escapeHtml);\n\$s->setDefaultModifiers(['$modifiers']);\n\$s->assign('x', ' <b>')->display('a.tpl');\n"]);
    [$code] = $run($p, "$tmp/modifiers5-out", '--force');
    $out = $bootstrap("$tmp/modifiers5-out", "require __DIR__ . '/index.php';");
    $check($code === 0 && $out === $expected, "Smarty 5: default modifiers ['$modifiers'], \$escape_html = $escapeHtml", $out . "\n" . file_get_contents("$tmp/modifiers5-out/templates/a.twig"));
}
foreach (["['trim', 'htmlspecialchars']", "['escape:\"url\"']", "['default:\"-\"', 'escape', 'replace:\"&\":\"+\"']"] as $modifiers) { // the same modifiers for both sides
    $p = $new('verify-modifiers', ['templates/a.tpl' => '{$x}{$y|upper}{"$x{$y}{$y|cat:"<"}"}{$x nofilter}', 'index.php' => "<?php\n\$s = new Smarty();\n\$s->setDefaultModifiers($modifiers);\n"]);
    $lines = [];
    exec('php ' . escapeshellarg(dirname(__DIR__) . '/verify.php') . ' ' . escapeshellarg($p) . ' --seeds=20 2>&1', $lines, $code);
    $check($code === 0, "verify.php, default modifiers $modifiers", implode("\n", $lines));
}

foreach (['html' => [0, 'Autoescaping: assumed to be on for both sides (index.php:4)'], 'raw' => [1, 'different: templates/b.tpl']] as $mode => [$expected, $text]) {
    $lines = [];
    exec('php ' . escapeshellarg(dirname(__DIR__) . '/verify.php') . ' ' . escapeshellarg($d) . " templates/b --seeds=5 --autoescape=$mode 2>&1", $lines, $code);
    $check($code === $expected && str_contains(implode("\n", $lines), $text), "verify.php --autoescape=$mode, the project escapes", implode("\n", $lines));
}

exec('rm -rf ' . escapeshellarg($tmp));
echo $fail ? "$fail checks failed\n" : "all checks passed\n";
exit($fail ? 1 : 0);
