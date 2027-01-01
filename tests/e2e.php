<?php
/** php tests/e2e.php  -  runs the demo projects with Smarty, converts them, runs them again and compares the output */
declare(strict_types=1);

$tool = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/smarty2twig-e2e-' . getmypid();
$run = static function (string $cmd, ?int &$code = null): string {
    exec("$cmd 2>&1", $out, $code);

    return implode("\n", $out);
};
$fail = 0;
foreach (['legacy' => ['index.php', 'cart.php', 'api.php'], 'modern' => ['public/index.php']] as $demo => $pages) {
    $old = "$tmp/$demo-smarty";
    $new = "$tmp/$demo-twig";
    mkdir($old, 0777, true);
    $run('cp -r ' . escapeshellarg(__DIR__ . "/demo/$demo/.") . ' ' . escapeshellarg($old));
    if ($demo === 'legacy') { // a bundled Smarty
        mkdir("$old/libs/smarty/sysplugins", 0777, true);
        file_put_contents("$old/libs/smarty/Smarty.class.php", "<?php\nrequire_once '$tool/vendor/smarty/smarty/libs/Smarty.class.php';\n");
    }
    foreach ([$old, $new] as $i => $dir) {
        if ($i) {
            echo $run('php ' . escapeshellarg("$tool/smarty2twig.php") . ' ' . escapeshellarg($old) . ' ' . escapeshellarg($new), $code), "\n";
            echo $run('find ' . escapeshellarg($new) . ' -name "*.php" -not -path "*/smarty-twig/SmartyTwig.php" -print0 | xargs -0 -n1 php -l | grep -v "^No syntax errors"');
        }
        mkdir("$dir/vendor");
        file_put_contents("$dir/vendor/autoload.php", "<?php\nrequire_once '$tool/vendor/autoload.php';\n"
            . ($i && is_file("$dir/composer.json") ? implode('', array_map(static fn ($f) => "require_once __DIR__ . '/../$f';\n", json_decode(file_get_contents("$dir/composer.json"), true)['autoload']['files'])) : '')); // = composer update
        foreach (['templates_c', 'cache/compiled'] as $c) {
            @mkdir("$dir/$c", 0777, true);
        }
    }
    foreach ($pages as $page) {
        $php = 'php -d error_reporting=' . (E_ALL & ~E_DEPRECATED & ~E_WARNING & ~E_NOTICE) . ' -d display_errors=1 ';
        foreach (['first', 'cached'] as $pass) {
            $expected = $run($php . escapeshellarg("$old/$page"));
            $actual = $run($php . escapeshellarg("$new/$page"));
            $ok = $expected === $actual && strlen($expected) > 200;
            $fail += $ok ? 0 : 1;
            echo $ok ? 'ok   ' : 'FAIL ', "$demo/$page ($pass run, ", strlen($expected), " bytes)\n";
        }
        if (!$ok) {
            file_put_contents("$tmp/a", $expected);
            file_put_contents("$tmp/b", $actual);
            echo $run("diff $tmp/a $tmp/b"), "\n";
        }
    }
    echo "\n";
}
isset($argv[1]) ? print("kept: $tmp\n") : $run('rm -rf ' . escapeshellarg($tmp));
exit($fail ? 1 : 0);
