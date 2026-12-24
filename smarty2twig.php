#!/usr/bin/env php
<?php
/**
 * smarty2twig - converts a PHP project from Smarty to Twig. One-shot tool: run it, check the report, throw it away.
 */
declare(strict_types=1);

error_reporting(E_ALL);
require __DIR__ . '/src/SmartyParser.php';
require __DIR__ . '/src/TemplateConverter.php';
require __DIR__ . '/src/Project.php';

const USAGE = <<<TXT
Usage: php smarty2twig.php <project> [<output>] [options]

  <output>               convert a copy of the project (recommended). Without it the project is converted in place:
                         the .twig files are created next to the .tpl files.

  --dry-run              only print the report
  --delete               in place mode: remove the converted .tpl files
  --force                overwrite existing files
  --no-php               don't touch PHP files & composer.json, don't install the runtime
  --templates=DIR        template directory, relative to the project (repeatable; default: guessed from the {include}s)
  --skip=DIR             ignore this directory (repeatable)
  --tpl-ext=.tpl         extension of the Smarty templates
  --ext=.twig            extension of the Twig templates, e.g. .html.twig
  --left={ --right=}     Smarty delimiters (default: detected from the PHP code)
  --no-auto-literal      "{ foo }" is a tag, too (Smarty 2)
  --autoescape=MODE      off   Twig runs without autoescaping, exactly like Smarty's default
                         raw   print unescaped values with |raw, for Twig environments with autoescaping (Symfony)
                         html  the project already uses \$smarty->escape_html = true (detected)

TXT;

exit(main(array_slice($argv, 1)));

function main(array $argv): int
{
    $args = [];
    $opt = ['templates' => [], 'skip' => []];
    foreach ($argv as $a) {
        if (!str_starts_with($a, '--')) {
            $args[] = $a;
            continue;
        }
        [$k, $v] = explode('=', substr($a, 2), 2) + [1 => true];
        if (!in_array($k, ['dry-run', 'delete', 'force', 'no-php', 'templates', 'skip', 'tpl-ext', 'ext', 'left', 'right', 'no-auto-literal', 'autoescape', 'help'], true)) {
            fwrite(STDERR, "Unknown option --$k\n\n" . USAGE);

            return 2;
        }
        is_array($opt[$k] ?? null) ? $opt[$k][] = trim((string)$v, '/') : $opt[$k] = $v;
    }
    if (isset($opt['help']) || !$args || count($args) > 2 || !in_array($opt['autoescape'] ?? 'off', ['off', 'raw', 'html'], true)) {
        echo USAGE;

        return isset($opt['help']) ? 0 : 2;
    }
    $source = realpath($args[0]);
    if ($source === false || !is_dir($source)) {
        fwrite(STDERR, "$args[0] is not a directory\n");

        return 2;
    }
    $dry = isset($opt['dry-run']);
    $force = isset($opt['force']);
    $target = $source;
    if (isset($args[1])) {
        $target = $args[1];
        if (!$dry) {
            if (is_dir($target) && count(scandir($target)) > 2 && !$force) {
                fwrite(STDERR, "$target is not empty (use --force to overwrite)\n");

                return 2;
            }
            is_dir($target) || mkdir($target, 0777, true);
            $target = realpath($target);
            if ($target === $source) {
                fwrite(STDERR, "<output> has to be a different directory, leave it out to convert in place\n");

                return 2;
            }
        }
    }

    // ---- convert

    $p = new Project($source);
    $dot = static fn (string $e) => '.' . ltrim($e, '.');
    $p->ext = $dot((string)($opt['ext'] ?? '.twig'));
    $p->tplExt = $dot((string)($opt['tpl-ext'] ?? '.tpl'));
    $p->roots = $opt['templates'];
    $skip = $opt['skip'];
    if ($target !== $source && str_starts_with("$target/", "$source/")) {
        $skip[] = substr($target, strlen($source) + 1);
    }
    $p->scan($skip, array_intersect_key($opt, ['left' => 1, 'right' => 1, 'autoescape' => 1]) + (isset($opt['no-auto-literal']) ? ['autoLiteral' => false] : []));
    if (!$p->templates) {
        fwrite(STDERR, "No *$p->tplExt files found in $source\n");

        return 1;
    }
    $p->convert();

    // ---- write

    $write = static function (string $file, string $content) use ($target, $dry): void {
        if (!$dry) {
            $path = "$target/$file";
            is_dir(dirname($path)) || mkdir(dirname($path), 0777, true);
            if (file_put_contents($path, $content) === false) {
                throw new RuntimeException("Can't write $path");
            }
        }
    };
    if ($target !== $source && !$dry) {
        copyProject($source, $target, array_merge($skip, array_keys($p->templates)));
    }
    $n = 0;
    $written = [];
    foreach ($p->output as $file => $twig) {
        if ($target === $source && !$force && is_file("$target/$file") && file_get_contents("$target/$file") !== $twig) {
            $p->report('error', $file, 0, 'exists already and is different, skipped (use --force to overwrite)');
            continue;
        }
        $write($file, $twig);
        $written[$file] = true;
        ++$n;
    }
    if ($target === $source && isset($opt['delete']) && !$dry) {
        foreach (array_keys($p->templates) as $file) {
            isset($written[$p->mapExtension($file)]) && unlink("$target/$file"); // only if this run has written the converted version
        }
    }

    $phpChanges = [];
    if (!isset($opt['no-php'])) {
        $write('smarty-twig/SmartyTwig.php', (string)file_get_contents(__DIR__ . '/runtime/SmartyTwig.php'));
        $write('smarty-twig/bootstrap.php', $p->bootstrap());
        foreach ($p->phpFiles as $file) {
            $old = (string)file_get_contents("$source/$file");
            $new = $p->rewritePhp($file, $old, 'smarty-twig/bootstrap.php');
            if ($new !== $old) {
                $write($file, $new);
                $phpChanges[] = $file;
            }
        }
        if (is_file("$source/composer.json") && ($json = $p->rewriteComposer((string)file_get_contents("$source/composer.json"), 'smarty-twig/bootstrap.php')) !== null) {
            $write('composer.json', $json);
            $phpChanges[] = 'composer.json';
        }
    }

    $linted = lint($p);
    $report = report($p, $phpChanges, $linted, isset($opt['no-php']));
    $write('smarty2twig-report.md', $report);

    // ---- summary

    $count = array_count_values(array_column($p->messages, 'level')) + ['error' => 0, 'warn' => 0, 'info' => 0];
    foreach ($p->messages as $m) {
        if ($m['level'] === 'error') {
            echo "  TODO  $m[file]" . ($m['line'] ? ":$m[line]" : '') . "  $m[message]\n";
        }
    }
    echo ($count['error'] ? "\n" : ''), $dry ? '[dry run] ' : '', count($p->templates), " Smarty templates -> $n Twig templates",
        $linted === null ? ' (not linted: run "composer install" in ' . __DIR__ . ')' : ", $linted[0] of $linted[1] compile with Twig", "\n";
    echo count($phpChanges), " other files changed, $count[error] TODOs, $count[warn] warnings, ", array_sum(array_map('count', $p->unknown)), " unknown plugins/functions\n";
    if (!$dry) {
        echo "Report: $target/smarty2twig-report.md\n";
    }

    return $count['error'] ? 1 : 0;
}

/** everything except of dependencies and VCS data */
function copyProject(string $from, string $to, array $skip): void
{
    $skip = array_flip($skip);
    $walk = static function (string $rel) use (&$walk, $from, $to, $skip): void {
        foreach (scandir("$from/$rel") as $f) {
            $path = ltrim("$rel/$f", '/');
            if (in_array($f, ['.', '..', '.git', '.svn', '.hg', 'node_modules'], true) || $path === 'vendor' || $path === 'composer.lock' || isset($skip[$path])) {
                continue;
            }
            if (is_link("$from/$path")) {
                @symlink(readlink("$from/$path"), "$to/$path");
            } elseif (is_dir("$from/$path")) {
                is_dir("$to/$path") || mkdir("$to/$path", fileperms("$from/$path") & 0777, true);
                $walk($path);
            } else {
                copy("$from/$path", "$to/$path");
                chmod("$to/$path", fileperms("$from/$path") & 0777);
            }
        }
    };
    $walk('');
}

/** @return array{int, int}|null number of valid templates, total */
function lint(Project $p): ?array
{
    if (!is_file(__DIR__ . '/vendor/autoload.php')) {
        return null;
    }
    require_once __DIR__ . '/vendor/autoload.php';
    require_once __DIR__ . '/runtime/SmartyTwig.php';
    $twig = SmartyTwig::install(new Twig\Environment(new Twig\Loader\ArrayLoader($p->output), ['autoescape' => $p->autoescape === 'off' ? false : 'html']));
    $twig->addExtension(new Twig\Extension\DebugExtension());
    // unknown names are part of the report, don't fail here
    $twig->registerUndefinedFunctionCallback(static fn (string $name) => new Twig\TwigFunction($name, static fn () => ''));
    $twig->registerUndefinedFilterCallback(static fn (string $name) => new Twig\TwigFilter($name, static fn ($v) => $v));
    $ok = 0;
    set_error_handler(static function (int $no, string $message) use (&$deprecation): bool {
        $deprecation = $message;

        return true;
    });
    foreach ($p->output as $file => $code) {
        $deprecation = null;
        try {
            token_get_all($twig->compileSource(new Twig\Source($code, $file)), TOKEN_PARSE);
            ++$ok;
            if ($deprecation !== null) {
                $p->report('warn', $file, 0, $deprecation);
            }
        } catch (Twig\Error\Error $e) {
            $p->report('error', $file, $e->getTemplateLine(), 'Twig: ' . $e->getRawMessage());
        } catch (ParseError $e) {
            $p->report('error', $file, 0, 'the compiled Twig template is broken: ' . $e->getMessage());
        }
    }
    restore_error_handler();

    return [$ok, count($p->output)];
}

function report(Project $p, array $phpChanges, ?array $linted, bool $noPhp): string
{
    $md = "# smarty2twig report\n\n" . count($p->templates) . ' Smarty templates, ' . ($linted ? "$linted[0] of $linted[1] Twig templates compile" : 'not linted') . ".\n\n"
        . '- template directories: ' . implode(', ', array_map(static fn ($r) => '`' . ($r ?: '.') . '`', $p->roots)) . "\n"
        . "- delimiters: `$p->left` `$p->right`, autoescape: `$p->autoescape`\n";
    if ($p->fileDelimiters) {
        $md .= '- other delimiters (' . implode(', ', array_unique(array_map(static fn ($d) => "`$d[0]` `$d[1]`", $p->fileDelimiters))) . ') in: ' . implode(', ', array_map(static fn ($f) => "`$f`", array_keys($p->fileDelimiters))) . "\n";
    }
    foreach ($p->plugins as $type => $list) {
        if ($list) {
            $md .= "- own $type plugins: " . implode(', ', array_map(static fn ($n) => "`$n`", array_keys($list))) . "\n";
        }
    }
    $where = static fn (array $m) => "`$m[file]" . ($m['line'] ? ":$m[line]" : '') . '`';
    $titles = ['error' => 'TODO: could not be converted', 'warn' => 'Please check', 'info' => 'Good to know'];
    foreach ($titles as $level => $title) {
        $list = array_filter($p->messages, static fn ($m) => $m['level'] === $level);
        if ($list) {
            $md .= "\n## $title (" . count($list) . ")\n\n";
            foreach ($list as $m) {
                $md .= '- ' . $where($m) . ' ' . $m['message'] . "\n";
            }
        }
        if ($level === 'error' && $p->unknown) {
            $md .= "\n## Unknown plugins & functions\n\nNot found in the project, so they have to be registered somewhere (a dependency?), otherwise Twig will complain at runtime.\n\n";
            foreach ($p->unknown as $kind => $names) {
                foreach ($names as $name => $places) {
                    $md .= "- $kind `$name`: " . implode(', ', array_map(static fn ($x) => "`$x`", array_slice(array_unique($places), 0, 5))) . (count($places) > 5 ? ', ... (' . count($places) . 'x)' : '') . "\n";
                }
            }
        }
    }
    if (!$noPhp) {
        $md .= "\n## Next steps\n\n1. " . (in_array('composer.json', $phpChanges, true) ? 'Run `composer update` (smarty/smarty was replaced by twig/twig, `smarty-twig/bootstrap.php` is autoloaded).'
                : 'Run `composer require twig/twig:^3.21` and make sure that `smarty-twig/bootstrap.php` is included before the first `new Smarty()`.')
            . "\n2. Empty the old compile directory and remove Smarty itself, if it was bundled with the project.\n3. Click through the application.\n";
        if ($phpChanges) {
            $md .= "\nChanged files:\n\n" . implode('', array_map(static fn ($f) => "- `$f`\n", $phpChanges));
        }
    }

    return $md;
}
