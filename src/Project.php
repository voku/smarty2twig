<?php
declare(strict_types=1);

/** Everything the converter has to know about the project as a whole. */
final class Project
{
    public string $ext = '.twig';
    public string $tplExt = '.tpl';
    /** off = same as Smarty's default, raw = add |raw for an autoescaping Twig, html = the project uses $escape_html */
    public string $autoescape = 'off';
    /** @var array{string, int}|null file & line of the PHP code which turns on the escaping */
    public ?array $escapedBy = null;
    /** a default modifier escapes, not (only) $escape_html: Smarty 5 has no exceptions for it, {$x|raw} is escaped, too */
    public bool $escapeModifier = false;
    /** @var array{list<string>, list<string>} default modifiers which are added to the templates: before the escaping, after it (then the first one of them escapes) */
    public array $defaultModifiers = [[], []];
    /** @var list<string> the same for Smarty */
    public array $smartyModifiers = [];
    /** @var list<array{?list<string>, string, int, list<string>}> default modifiers in the PHP code: null = not a list of strings, then the last one is what is known about it */
    private array $modifierLists = [];
    private bool $escapeHtml = false;
    public string $left = '{';
    public string $right = '}';
    public bool $autoLiteral = true;
    /** Smarty 5 escapes differently together with $escape_html */
    public bool $smarty5 = false;
    /** only for verify.php: Smarty's own javascript & htmlall escaping, Twig's version is equivalent but looks different */
    public bool $exactEscape = false;
    /** @var array<string, array<string, string>> type => name => where it was found */
    public array $plugins = ['function' => [], 'block' => [], 'modifier' => []];
    /** @var array<string, list<array{file: string, partial: string, defaults: array}>> {function name=...} */
    public array $functions = [];
    public array $exportedNames = [];
    /** @var array<string, array<string, bool>> file => captures which are used by the template that includes it (true) or by all */
    public array $exportedCaptures = [];
    /** @var array<string, string> {include file='foo.tpl' scope=parent}: name => scope of the variables which are assigned in there */
    public array $includeScopes = [];
    /** @var array<string, true> names of the templates whose {config_load} would change the config variables of the template which includes them */
    public array $localConfig = [];
    public string $allTemplates = '';
    public bool $usesLocale = false;
    /** @var array<string, true> names of the variables which are assigned in PHP */
    public array $phpAssigned = [];
    /** things the runtime can't do for you */
    private const PHP_NOTES = [
        ['error', '~\bSmarty_Security\b|->\s*(?:enableSecurity|setSecurityPolicy)\s*\(|->\s*(?:security_policy|security)\s*=\s*(?!false)~i',
            'the security policy of Smarty has NO effect anymore; if somebody else can edit the templates, use the sandbox of Twig'],
        ['error', '~\bextends\s+\\\\?Smarty_(?:Resource|CacheResource)\w*|->\s*register_?Resource\s*\(~i',
            'own template resources (database, ...) are not supported: convert the stored templates and use a Twig loader'],
        ['error', '~->\s*(?:fetch|display|createTemplate)\s*\(\s*[\'"](?:string|eval):~i',
            'inline Smarty template (string:/eval:), move it into a template file'],
        ['error', '~\bSmarty\\\\(?:\{[^}]*\b)?Extension\\\\(?:\{[^}]*\b)?(?:Base|ExtensionInterface)\b~', 'extensions of Smarty 5 are not supported, register their plugins with registerPlugin()'],
        ['warn', '~register_?Filter\s*\(\s*(?:[\'"](?:pre|post|variable)[\'"]|[\w\\\\]*::FILTER_(?:PRE|POST|VARIABLE))|register_(?:pre|post)filter\s*\(|(?:load_?Filter|addAutoloadFilters)\s*\(\s*[\'"](?:pre|post|variable)~i',
            'pre, post & variable filters are ignored (they work with Smarty source code), change the templates instead'],
        ['info', '~->\s*caching\s*=\s*(?!false|0\b)|->\s*setCaching\s*\(\s*(?!false|0\b|\w+::CACHING_OFF)~i',
            'the output cache of Smarty is not emulated, every request renders the template'],
        ['warn', '~register_?Default(?:Template|Plugin|Config)Handler\s*\(~i', 'default handlers are ignored'],
    ];
    /** @var array<string, string> left => right, from the PHP code */
    private array $phpDelimiters = [];
    /** @var array<string, array{string, string}> templates which don't use $left & $right */
    public array $fileDelimiters = [];
    /** @var array<string, true> names of the {block}s which assign variables for the code after them */
    public array $blockVars = [];
    /** @var array<string, true> $smarty->registerClass() */
    public array $registeredClasses = [];
    /** directories with the project's own Smarty plugins, relative to the project */
    public array $pluginDirs = [];

    /** @var array<string, string> relative path => source */
    public array $templates = [];
    /** @var array<string, string> relative path => converted source */
    public array $output = [];
    /** @var list<string> */
    public array $phpFiles = [];
    /** @var list<string> template directories, relative to the project */
    public array $roots = [];
    /** @var list<array{level: string, file: string, line: int, message: string}> */
    public array $messages = [];
    /** @var array<string, array<string, list<string>>> kind => name => locations */
    public array $unknown = [];

    private array $constants = [];
    private array $phpFunctions = [];
    private array $exporters = [];
    private array $basenames = [];
    public array $cache = [];

    /** a default modifier which escapes HTML: 'escape', 'escape:"htmlall"', 'htmlspecialchars', ... Unknown types count as HTML, it's the safe side. */
    public const ESCAPES_HTML = '~^(?:html(?:specialchars|entities)\b|escape\b(?!\s*:\s*(["\']?)(?:url|urlpathinfo|quotes|javascript|hex|hexentity|decentity|nonstd|mail)\1\s*(?::|$)))~';

    /** modifiers which do the same before and after the escaping */
    public const ANY_ORDER = ['trim', 'strip'];

    private const SKIP_DIRS = ['vendor', 'node_modules', '.git', '.svn', '.hg', '.idea', 'templates_c', 'compile', 'compiled', 'smarty-twig'];
    /** plugins which are part of Smarty 2-5 */
    private const BUNDLED = 'assign_debug_info block.textformat function.assign function.assign_debug_info function.config_load function.counter function.cycle function.debug function.eval function.fetch function.html_checkboxes '
        . 'function.html_image function.html_options function.html_radios function.html_select_date function.html_select_time function.html_table function.mailto function.math function.popup function.popup_init '
        . 'function.php function.include_php modifier.capitalize modifier.cat modifier.count modifier.count_characters modifier.count_paragraphs modifier.count_sentences modifier.count_words modifier.date_format '
        . 'modifier.debug_print_var modifier.default modifier.escape modifier.explode modifier.implode modifier.indent modifier.join modifier.lower modifier.mb_wordwrap modifier.nl2br modifier.noprint modifier.number_format '
        . 'modifier.regex_replace modifier.replace modifier.spacify modifier.string_format modifier.strip modifier.strip_tags modifier.truncate modifier.unescape modifier.upper modifier.wordwrap modifier.from_charset '
        . 'modifier.to_charset modifier.json_encode modifier.round modifier.str_repeat modifier.strlen modifier.substr modifier.in_array modifier.split';

    public function __construct(public string $dir)
    {
    }

    // ---- scan

    /**
     * @param list<string> $extraSkip
     * @param array<string, mixed> $override settings which win against the detected ones
     */
    public function scan(array $extraSkip = [], array $override = []): void
    {
        $files = $this->files($extraSkip);
        foreach ($files as $file) {
            if (str_ends_with($file, '.php') || str_ends_with($file, '.inc') || str_ends_with($file, '.phtml')) {
                if (!preg_match('~\.tpl(\.cache)?\.php$~', $file)) {
                    $this->phpFiles[] = $file;
                    $this->scanPhp($file, (string)file_get_contents("$this->dir/$file"));
                }
            } elseif (str_ends_with($file, $this->tplExt)) {
                $this->templates[$file] = (string)file_get_contents("$this->dir/$file");
                $this->basenames[basename($file)] = true;
            }
        }
        $this->allTemplates = implode("\n", $this->templates);
        $this->pluginDirs = array_values(array_unique($this->pluginDirs));
        foreach ($override as $k => $v) {
            $this->$k = $v;
        }
        if ($this->escapedBy && $this->autoescape === 'raw') {
            $this->report('error', ...$this->escapedBy, message: 'the project escapes its output: with --autoescape=raw it gets lost, convert without this option');
        } elseif ($this->escapedBy && $this->autoescape === 'html') {
            $this->report('info', ...$this->escapedBy, message: 'autoescape `html` because of this line: every Smarty object escapes now, unless it has $escape_html = false');
        }
        isset($override['left']) || $this->findDelimiters();
        $this->findDefaultModifiers();
        $this->findRoots();
        $this->scanTemplates();
    }

    /** @return list<string> */
    private function files(array $extraSkip): array
    {
        $out = [];
        $walk = function (string $rel) use (&$walk, &$out, $extraSkip): void {
            $abs = rtrim("$this->dir/$rel", '/');
            // Smarty itself: only look for plugins which have been dropped into its plugins folder
            if (is_file("$abs/Smarty.class.php") && ($rel !== '' || is_dir("$abs/sysplugins") || is_dir("$abs/internals"))) {
                foreach (glob("$abs/plugins/*.php") ?: [] as $f) {
                    $this->addPluginFile(ltrim("$rel/plugins/" . basename($f), '/'), true);
                }

                return;
            }
            if (is_file("$abs/src/Smarty.php") && is_file("$abs/src/debug.tpl") && $rel !== '') { // a bundled Smarty 5
                return;
            }
            foreach (scandir($abs) ?: [] as $f) {
                $path = ltrim("$rel/$f", '/');
                if ($f === '.' || $f === '..' || is_link("$abs/$f") || in_array($path, $extraSkip, true)) {
                    continue;
                }
                if (is_dir("$abs/$f")) {
                    in_array($f, self::SKIP_DIRS, true) || $walk($path);
                } else {
                    $out[] = $path;
                }
            }
        };
        $walk('');

        return $out;
    }

    private function addPluginFile(string $file, bool $inSmarty = false): bool
    {
        if (!preg_match('~(?:^|/)(function|block|modifier|modifiercompiler|insert|compiler|prefilter|postfilter|outputfilter)\.(\w+)\.php$~', $file, $m)) {
            return false;
        }
        $type = $m[1] === 'modifiercompiler' ? 'modifier' : $m[1];
        if ($inSmarty && (in_array("$type.$m[2]", explode(' ', self::BUNDLED), true) || $m[2] === 'htmlspecialchars' || $m[2] === 'trimwhitespace')) {
            return false;
        }
        if ($type === 'compiler' || str_ends_with($type, 'filter') && $type !== 'outputfilter') {
            $this->report('warn', $file, 0, "$type plugins generate Smarty specific code and have to be ported by hand");
        }
        $this->plugins[$type][$m[2]] = $file;
        $this->pluginDirs[] = dirname($file);

        return true;
    }

    private function scanPhp(string $file, string $src): void
    {
        $this->addPluginFile($file);
        if (!preg_match('~(^|/)tests?/~i', $file) && preg_match_all('~\bdefine\s*\(\s*[\'"](\w+)[\'"]|\bconst\s+(?:\w+\s+)?([A-Z_]\w*)\s*=~', $src, $m)) {
            $this->constants += array_fill_keys(array_filter(array_merge($m[1], $m[2])), true);
        }
        if (preg_match_all('~\bfunction\s+&?\s*(\w+)\s*\(~', $src, $m)) {
            $this->phpFunctions += array_fill_keys(array_map('strtolower', $m[1]), true);
        }
        if (preg_match_all('~(?:->|::)(?:assign|append)\w*\s*\(\s*[\'"](\w+)[\'"]~', $src, $m)) {
            $this->phpAssigned += array_fill_keys($m[1], true);
        }
        $type = '(?:[\'"](\w+)[\'"]|\\\\?[\w\\\\]*Smarty\w*::PLUGIN_(\w+)|(?:self|static)::PLUGIN_(\w+))';
        if (preg_match_all("~registerPlugin\\s*\\(\\s*$type\\s*,\\s*['\"](\\w+)['\"]~", $src, $all, PREG_SET_ORDER)) {
            foreach ($all as $m) {
                $this->plugins[$kind = str_replace('compiler', '', strtolower($m[1] . $m[2] . $m[3])) ?: 'compiler'][$m[4]] = $file;
                $kind === 'compiler' && $this->report('warn', $file, 0, "compiler plugins generate Smarty specific code and have to be ported by hand: {{$m[4]}}");
            }
        }
        if (preg_match_all('~register_(function|block|modifier)\s*\(\s*[\'"](\w+)[\'"]~', $src, $all, PREG_SET_ORDER)) {
            foreach ($all as $m) {
                $this->plugins[$m[1]][$m[2]] = $file;
            }
        }
        if (preg_match_all('~(?:(left)|right)_?delimiter[\'"]?\s*(?:=>?|,)\s*([\'"])(.+?)\2|set(?:(Left)|Right)Delimiter\s*\(\s*([\'"])(.+?)\5~i', $src, $all, PREG_SET_ORDER)) {
            $left = null;
            foreach ($all as $m) {
                $value = stripslashes(($m[6] ?? '') !== '' ? $m[6] : $m[3]);
                if ($m[1] !== '' || ($m[4] ?? '') !== '') {
                    $left = $value;
                } elseif ($left !== null) {
                    $this->phpDelimiters[$left] = $value;
                }
            }
        }
        if (preg_match('~auto_literal\s*=\s*false|setAutoLiteral\s*\(\s*false~i', $src)) {
            $this->autoLiteral = false;
        }
        if (preg_match('~escape_html\s*=\s*true|setEscapeHtml\s*\(\s*true~i', $src, $m, PREG_OFFSET_CAPTURE)) {
            $this->autoescape = 'html';
            $this->escapeHtml = true;
            $this->escapedBy ??= [$file, substr_count($src, "\n", 0, $m[0][1]) + 1];
        }
        $this->scanDefaultModifiers($file, $src);
        $this->smarty5 = $this->smarty5 || preg_match('~\bSmarty\\\\Smarty\b~', $src);
        if (preg_match_all('~(?:registerClass|register_class)\s*\(\s*[\'"](\w+)[\'"]~', $src, $m)) {
            $this->registeredClasses += array_fill_keys($m[1], true);
        }
        if (stripos($src, 'smarty') !== false) {
            foreach (self::PHP_NOTES as [$level, $regex, $message]) {
                if (preg_match($regex, $src, $m, PREG_OFFSET_CAPTURE)) {
                    $this->report($level, $file, substr_count($src, "\n", 0, $m[0][1]) + 1, $message);
                }
            }
        }
        $this->usesLocale = $this->usesLocale || str_contains($src, 'setlocale(');
    }

    /** $smarty->default_modifiers = ['escape:"html"'], ->addDefaultModifiers('escape'), 'default_modifiers' => ['trim'] */
    private function scanDefaultModifiers(string $file, string $src): void
    {
        if (!preg_match('~default_?modifiers~i', $src)) {
            return;
        }
        $src = implode('', array_map(static fn ($t) => is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? str_repeat("\n", substr_count($t[1], "\n")) : $t[1]) : $t, token_get_all($src)));
        $string = '\'(?:[^\'\\\\]|\\\\.)*+\'|"(?:[^"\\\\]|\\\\.)*+"';
        $value = "(?<value>(?:$string|\\[(?&list)\\]|\\((?&list)\\)|[^'\"\\[\\]();,])*+)(?(DEFINE)(?<list>(?&value)(?:,(?&value))*+))";
        preg_match_all("~(?<declared>\\$)?default_modifiers(?<key>['\"]\\s*\\]?)?\\s*(?<add>\\[\\s*\\]\\s*)?=(?!=)>?$value|(?<!function )(?<call>set|add)DefaultModifiers\\s*\\((?<args>(?&value))~is", $src, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $last = null;
        foreach ($all as $m) {
            $m = array_map(static fn ($x) => $x[0], $m) + ['line' => substr_count($src, "\n", 0, $m[0][1]) + 1, 'args' => '', 'call' => ''];
            $code = trim($m['value'] . $m['args']);
            $modifiers = self::stringList($code);
            if ($modifiers === [] && ($m['declared'] !== '' || $m['key'] !== '')) {
                continue; // the default value
            }
            preg_match_all("~$string~s", $code, $strings);
            $names = $modifiers ?? array_map(static fn ($s) => substr($s, 1, -1), $strings[0]); // $x ? ['escape'] : []
            if (preg_grep(self::ESCAPES_HTML, $names)) {
                $this->autoescape = 'html';
                $this->escapeModifier = true;
                $this->escapedBy ??= [$file, $m['line']];
            }
            if ($last !== null && $modifiers !== null && ($m['add'] !== '' || strtolower($m['call']) === 'add') && $this->modifierLists[$last][0] !== null) {
                array_push($this->modifierLists[$last][0], ...$modifiers); // most likely the same object
            } else {
                $this->modifierLists[] = [$modifiers, $file, $m['line'], preg_grep('~\w~', $names) ?: [preg_replace('~\s+~', ' ', $code)]];
                $last = array_key_last($this->modifierLists);
            }
        }
    }

    /** @return ?list<string> array('foo', "bar"), ['foo'], 'foo' or null; null if there is something else */
    private static function stringList(string $code): ?array
    {
        $list = [];
        $isKey = false;
        foreach (token_get_all("<?php $code;") as $t) {
            if (is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING) {
                $s = substr($t[1], 1, -1);
                $s = $t[1][0] === "'" ? strtr($s, ['\\\\' => '\\', "\\'" => "'"]) : SmartyExpr::unescape($s);
                $list[] = trim(preg_replace('~:\s*(?!(?:true|false|null)\b)([A-Za-z]\w*)\s*(?=:|$)~i', ':"$1"', $s), ' @'); // escape:html, @escape
            } elseif (is_array($t) && $t[0] === T_DOUBLE_ARROW) { // 'key' => 'foo', 0 => 'foo'
                $isKey && array_pop($list);
            } elseif (!in_array($t, ['[', ']', '(', ')', ',', ';'], true) && !in_array($t[0], [T_OPEN_TAG, T_WHITESPACE, T_ARRAY, T_LNUMBER], true) && !($t[0] === T_STRING && strtolower($t[1]) === 'null')) {
                return null;
            }
            $isKey = is_array($t) && ($t[0] === T_CONSTANT_ENCAPSED_STRING || ($isKey && $t[0] === T_WHITESPACE));
        }

        return $list;
    }

    /**
     * Smarty adds the default modifiers to everything that gets printed: {$x} is {$x|trim}. That's done in the templates, only the escaping of
     * HTML is left to Twig. The templates are the same for every Smarty object, so the modifiers have to be the same, too.
     */
    private function findDefaultModifiers(): void
    {
        $isHtml = static fn (string $m) => (bool)preg_match(self::ESCAPES_HTML, $m);
        $others = static fn (array $list) => array_values(array_filter($list, static fn ($m) => !$isHtml($m)));
        $sets = array_unique(array_map(static fn ($l) => json_encode($l[0] === null ? $l[3] : array_map(static fn ($m) => $isHtml($m) ? 'escape' : $m, $l[0])), $this->modifierLists));
        $onlyModifier = $this->escapeModifier && !$this->escapeHtml;
        $plain = '~^escape\s*(?:$|:\s*(["\']?)html\1\s*(?::|$))~'; // does nothing in Smarty 5 if there is $escape_html, too
        $this->escapeModifier = $onlyModifier || array_filter(array_merge(...array_map(static fn ($l) => $l[0] ?? $l[3], $this->modifierLists)), static fn ($m) => $isHtml($m) && !preg_match($plain, $m));
        [$list, $file, $line] = $this->modifierLists[0] ?? [[], '', 0];
        $valid = $list !== null && count($sets) < 2;
        foreach ($valid ? $others($list) : [] as $m) {
            try {
                $x = new SmartyExpr("|$m", $this->scanner(''));
                $x->modifiers([]);
                $valid = $valid && $x->eof();
            } catch (ConvertError) {
                $valid = false;
            }
        }
        if (!$valid) {
            foreach ($this->modifierLists as [$list, $file, $line, $names]) {
                $ignored = $others($list ?? $names);
                if ($ignored) {
                    $this->report(preg_grep('~escape|html|url~i', $ignored) ? 'error' : 'warn', $file, $line, 'default modifiers are ignored, '
                        . ($list === null ? 'this is not a list of strings' : (count($sets) > 1 ? 'they are not the same everywhere' : 'syntax error')) . ', add them to the templates: ' . implode(', ', $ignored));
                }
            }

            return;
        }
        $last = array_key_last(array_filter($list, $isHtml));
        if ($last === null || $this->autoescape !== 'html' || !$onlyModifier) {
            $this->defaultModifiers = [$others($list), []];
            $this->smartyModifiers = $others($list);
        } else {
            $after = array_slice($list, $last);
            $before = $others(array_slice($list, 0, $last));
            while (isset($after[1]) && in_array($after[1], self::ANY_ORDER, true)) {
                $before[] = array_splice($after, 1, 1)[0];
            }
            $once = preg_match('~^escape\s*:[^:]*:[^:]*:\s*["\']?(?:false|0)\b~i', $after[0]); // &amp; isn't escaped again
            $this->defaultModifiers = [$before, count($after) > 1 || $once ? $after : []];
            $this->smartyModifiers = $list;
        }
        $added = array_merge(...$this->defaultModifiers);
        $added && $this->report('info', $file, $line, 'default modifiers because of this line, they are added to all templates, also to the ones of other Smarty objects: ' . implode(', ', $added));
    }

    /** Template directories are guessed from the {include}s, unless they are given. */
    private function findRoots(): void
    {
        if (!$this->templates) {
            return;
        }
        if (!$this->roots) {
            $votes = [];
            preg_match_all('~(?:file\s*=\s*|include\s+|extends\s+)["\']?(?:file:)?([\w][\w./-]*' . preg_quote($this->tplExt, '~') . ')~', $this->allTemplates, $m);
            foreach (array_unique($m[1]) as $name) {
                foreach (array_keys($this->templates) as $file) {
                    if ($file === $name || str_ends_with($file, "/$name")) {
                        $root = rtrim(substr($file, 0, -strlen($name)), '/');
                        $votes[$root] = ($votes[$root] ?? 0) + 1 + substr_count($name, '/');
                    }
                }
            }
            foreach (array_keys($this->templates) as $file) { // directories which are called "templates" are a good guess, too
                if (preg_match('~^(.*?/)?(templates?|tpl|tpls|views|smarty)(?=/)~i', $file, $m)) {
                    $votes[$m[0]] = ($votes[$m[0]] ?? 0) + 0.1;
                }
            }
            arsort($votes);
            // a directory inside of a better candidate is only a sub directory
            $top = $votes[''] ?? 0; // full paths, or the project is the template directory
            unset($votes['']);
            foreach ($votes as $root => $n) {
                $root = (string)$root;
                if ($top >= 1 && $n < $top / 2 && !preg_match('~(^|/)(templates?|tpls?|views|smarty)$~i', $root)) {
                    continue;
                }
                foreach ($this->roots as $better) {
                    if ($root === $better || str_starts_with("$root/", "$better/") || str_starts_with("$better/", "$root/")) {
                        continue 2;
                    }
                }
                $this->roots[] = $root;
            }
            $top >= 1 && $this->roots[] = '';
        }
        foreach (array_keys($this->templates) as $file) {
            if ($this->rootOf($file) === null) {
                $this->roots[] = dirname($file) === '.' ? '' : dirname($file);
            }
        }
    }

    private function rootOf(string $file): ?string
    {
        $best = null;
        foreach ($this->roots as $root) {
            if (($root === '' || str_starts_with($file, "$root/")) && ($best === null || strlen($root) > strlen($best))) {
                $best = $root;
            }
        }

        return $best;
    }

    private function scanTemplates(): void
    {
        $includes = $captures = [];
        foreach ($this->templates as $file => $src) {
            if (preg_match_all('~\bcapture\s+(?:[^}]*?\bname\s*=\s*)?["\']?(\w+)["\']?(?=[\s}>\]])~', $src, $m)) {
                $captures[$file] = $m[1];
            }
            if (preg_match_all('~(?:include|extends)\b[^}]*?(?:file\s*=\s*)?["\']?([\w./-]+' . preg_quote($this->tplExt, '~') . ')~', $src, $m)) {
                $includes[$file] = array_map('basename', $m[1]);
            }
            if (preg_match_all('~(?:var\s*=\s*["\']?(\w+)|\$(\w+)[^=}\s]*\s*=)[^}]*\bscope\s*=\s*["\']?(?:parent|root|global|tpl_root|smarty)\b|\bscope\s*=\s*["\']?(?:parent|root|global|tpl_root|smarty)\b[^}]*var\s*=\s*["\']?(\w+)~', $src, $m)) {
                $this->exporters[basename($file)] = true;
                $this->exportedNames = array_values(array_unique(array_filter(array_merge($this->exportedNames, $m[1], $m[2], $m[3]))));
            }
            if (preg_match_all('~' . preg_quote($this->left($file), '~') . '\s*include\b(?=[^}]*?["\'\s=/]([\w.-]+' . preg_quote($this->tplExt, '~') . '))[^}]*\bscope\s*=\s*["\']?(parent|root|global|tpl_root|smarty)\b~i', $src, $m, PREG_SET_ORDER)) {
                foreach ($m as [, $name, $scope]) {
                    $this->includeScopes[$name] = strtolower($scope) === 'parent' ? $this->includeScopes[$name] ?? 'parent' : 'root';
                    strtolower($scope) === 'parent' || $this->exporters[basename($file)] = true;
                }
            }
            if (stripos($src, $this->left($file) . 'function') === false) {
                continue;
            }
            $scanner = $this->scanner($file);
            try {
                $tokens = $scanner->tokenize($src);
            } catch (ConvertError) {
                continue; // reported later
            }
            foreach ($tokens as $i => $t) {
                if ($t['type'] !== 'tag' || !preg_match('~^function\s+(.*)$~s', $t['value'], $m)) {
                    continue;
                }
                try {
                    $name = null;
                    $defaults = [];
                    foreach ((new SmartyExpr($m[1], $scanner))->attributes() as [$k, $v]) {
                        if ($k === 'name' || ($k === null && $name === null)) {
                            $name = (string)$v[1];
                        } elseif ($k !== null) {
                            $defaults[$k] = $v;
                        }
                    }
                } catch (ConvertError) {
                    continue;
                }
                if ($name !== null) {
                    $body = '';
                    for ($j = $i + 1; isset($tokens[$j]) && !($tokens[$j]['type'] === 'tag' && preg_match('~^/\s*function~', $tokens[$j]['value'])); ++$j) {
                        $body .= $tokens[$j]['type'] . $tokens[$j]['value'];
                    }
                    $this->functions[$name][] = ['file' => $file, 'defaults' => $defaults, 'body' => md5($body), 'partial' => "_functions/$name$this->ext"];
                }
            }
        }
        foreach ($this->functions as $name => &$defs) {
            if (count(array_unique(array_column($defs, 'body'))) > 1) { // same name, different code
                foreach ($defs as &$d) {
                    $d['partial'] = '_functions/' . preg_replace('~\W+~', '_', basename($d['file'], $this->tplExt)) . "_$name$this->ext";
                }
                unset($d);
            }
        }
        unset($defs);
        foreach ($captures as $file => $names) { // {$smarty.capture.foo} is global in Smarty, so it can come from an included file
            foreach (array_unique($names) as $name) {
                if (preg_match('~(?:!|\bnot\s|\bempty\s*\(|\bisset\s*\()\s*\$smarty\.capture\.' . $name . '\b.*?\bcapture\s+(?:[^}]*?\bname\s*=\s*)?["\']?' . $name . '\b~s', $this->templates[$file])) { // {if !$smarty.capture.foo}{capture name=foo}1{/capture}...{/if} = include once
                    $this->exportedCaptures[$file]["capture_$name"] = false;
                    $this->exportedNames[] = "capture_$name";
                    $this->exporters[basename($file)] = true;
                    continue;
                }
                foreach ($includes as $f => $list) {
                    if ($f !== $file && in_array(basename($file), $list, true) && !in_array($name, $captures[$f] ?? [], true) && preg_match('~\bsmarty\.capture\.' . $name . '\b~', $this->templates[$f])) {
                        $this->exportedCaptures[$file]["capture_$name"] = true;
                        $this->exportedNames[] = "capture_$name";
                        $this->exporters[basename($file)] = true;
                    }
                }
            }
        }
        foreach ($this->includeScopes ? $this->templates : [] as $file => $src) {
            if (isset($this->includeScopes[basename($file)]) && preg_match_all('~\b(?:var|assign|append)\s*=?\s*["\']?(\w+)|\$(\w+)[^=}\s]*\s*=(?![=>])~', $src, $m)) {
                $this->exportedNames = array_values(array_unique(array_filter(array_merge($this->exportedNames, $m[1], $m[2]))));
            }
        }
        $this->findLocalConfig($includes);
        do { // templates which include an exporter are exporters, too
            $n = count($this->exporters);
            foreach ($this->exporters ? $includes : [] as $file => $list) {
                if (array_intersect_key(array_flip($list), $this->exporters)) {
                    $this->exporters[basename($file)] = true;
                }
            }
        } while ($n !== count($this->exporters));
    }

    /** {config_load} is local in Smarty: the template which includes this one doesn't see the variables */
    private function findLocalConfig(array $includes): void
    {
        $reads = $dynamic = [];
        foreach ($this->templates as $file => $src) {
            if (preg_match('~#\w+#|\bsmarty\.config\b~', $src)) {
                $reads[$file] = true;
            }
            if (preg_match('~' . preg_quote($this->left($file), '~') . '\s*include\s+(?:file\s*=\s*)?["\'`]*\$~', $src)) {
                $dynamic[$file] = true;
            }
        }
        do { // {include 'a.tpl'}{include 'b.tpl'}: b.tpl doesn't see the variables of a.tpl
            $n = count($reads);
            $names = array_flip(array_map('basename', array_keys($reads)));
            foreach (array_diff_key($this->templates, $reads) as $file => $_) {
                if (($reads && isset($dynamic[$file])) || array_intersect_key($names, array_flip($includes[$file] ?? []))) {
                    $reads[$file] = true;
                }
            }
        } while ($n !== count($reads));
        $queue = array_keys($reads);
        $below = [];
        while (($file = array_pop($queue)) !== null) { // everything which is included by a template that reads config variables
            foreach (isset($dynamic[$file]) ? array_map('basename', array_keys($this->templates)) : $includes[$file] ?? [] as $name) {
                if (!isset($below[$name])) {
                    $below[$name] = true;
                    array_push($queue, ...array_filter(array_keys($this->templates), static fn ($f) => basename($f) === $name));
                }
            }
        }
        foreach ($this->templates as $file => $src) {
            if (isset($below[basename($file)]) && str_contains($src, 'config_load')) {
                $this->localConfig[basename($file)] = true;
            }
        }
    }

    public function scanner(string $file): SmartyScanner
    {
        [$left, $right] = $this->delimiters($file);

        return new SmartyScanner($left, $right, $this->autoLiteral, $this->autoescape === 'html', $this->defaultModifiers !== [[], []]);
    }

    /** @return array{string, string} */
    public function delimiters(string $file): array
    {
        return $this->fileDelimiters[$file] ?? [$this->left, $this->right];
    }

    public function left(string $file): string
    {
        return $this->delimiters($file)[0];
    }

    /**
     * The templates know it best: every {$foo}, <{if ...}>, [{include ...}] is a vote. The delimiters in the PHP code are only
     * a hint, because they can be constants, somewhere in a dependency, or different for some of the templates.
     */
    private function findDelimiters(): void
    {
        $pairs = $this->phpDelimiters + ['{{' => '}}', '<{' => '}>', '[{' => '}]', '<!--{' => '}-->', '<%' => '%>', '{%' => '%}', '{' => '}'];
        uksort($pairs, static fn ($a, $b) => strlen($b) <=> strlen($a));
        $re = [];
        foreach ($pairs as $l => $r) {
            [$l, $r] = [preg_quote((string)$l, '~'), preg_quote($r, '~')];
            $names = $l === '\<' ? '(?!)' : "/?section\b|/[a-z]\w*\s*(?=$r)"; // <section> and </body> are HTML
            $re[] = "$l(?=(?:/?(?:if|else|elseif|foreach|include|assign|literal|capture|strip|block|extends)\b|$names|\\$[A-Za-z_])(?:(?!$l|$r).)*$r)";
        }
        $votes = [];
        foreach ($this->templates as $file => $src) {
            if (preg_match_all('~' . implode('|', $re) . '~is', $src, $m)) {
                $votes[$file] = array_count_values($m[0]);
            }
        }
        $total = [];
        foreach ($votes as $list) {
            foreach ($list as $l => $n) {
                $total[$l] = ($total[$l] ?? 0) + $n;
            }
        }
        if (!$total) {
            [$this->left, $this->right] = $this->phpDelimiters ? [(string)array_key_last($this->phpDelimiters), end($this->phpDelimiters)] : ['{', '}'];

            return;
        }
        uksort($total, static fn ($a, $b) => $total[$b] <=> $total[$a] ?: strlen((string)$a) <=> strlen((string)$b)); // [{$x}] can be a JS array, too
        $this->left = (string)array_key_first($total);
        $this->right = $pairs[$this->left];
        $isCommon = []; // {{ is the main delimiter in most of the files which have it, so {$x} in there is only text for the next step
        foreach ($this->phpDelimiters as $l => $_) {
            $users = array_filter($votes, static fn ($list) => isset($list[$l]));
            $isCommon[$l] = 2 * count(array_filter($users, fn ($list) => $list[$l] > ($list[$this->left] ?? 0))) >= count($users);
        }
        foreach ($votes as $file => $list) { // some projects switch the delimiters for some of the templates
            foreach (array_intersect_key($this->phpDelimiters, $list) as $l => $r) {
                if ($l !== $this->left && (!isset($list[$this->left]) || ($isCommon[$l] && $list[$l] * 10 >= $list[$this->left]))) {
                    $this->fileDelimiters[$file] = [$l, $r];
                }
            }
        }
    }

    // ---- convert

    public function convert(): void
    {
        $first = [$this->messages, $this->unknown, $this->output];
        $this->convertTemplates();
        if ($this->blockVars) { // now we know which blocks pass variables to the code after them, the child templates can come last
            [$this->messages, $this->unknown, $this->output] = $first;
            $this->convertTemplates();
        }
    }

    private function convertTemplates(): void
    {
        foreach ($this->templates as $file => $src) {
            try {
                $twig = (new TemplateConverter($this, $file, $this->scanner($file)))->convert($src);
            } catch (ConvertError $e) {
                $this->report('error', $file, 0, 'not converted: ' . $e->getMessage());
                continue;
            }
            $this->output[$this->mapExtension($file)] = $twig;
        }
    }

    // ---- called by the converter

    public function report(string $level, string $file, int $line, string $message): void
    {
        $this->messages[] = compact('level', 'file', 'line', 'message');
    }

    public static function short(string $s): string
    {
        $s = trim(preg_replace('~\s+~', ' ', $s));

        return mb_strlen($s) > 110 ? mb_substr($s, 0, 107) . '...' : $s;
    }

    public function isConstant(string $name): bool
    {
        return isset($this->constants[$name]) || (preg_match('~^[A-Z][A-Z0-9]*_?[A-Z0-9_]*$~', $name) && defined($name));
    }

    public function isKnownPlugin(string $name): bool
    {
        return isset($this->plugins['function'][$name]) || isset($this->plugins['block'][$name]) || isset($this->plugins['compiler'][$name]) || isset($this->functions[$name]);
    }

    /** is there a parent or child (see {extends}) of $file which reads that variable? */
    public function isReadInFamily(string $re, string $file): bool
    {
        $family = &$this->cache['family'];
        if ($family === null) {
            $id = static fn (string $name) => basename($name);
            $family = [];
            foreach ($this->templates as $f => $src) {
                $l = preg_quote($this->left($f), '~');
                if (preg_match("~{$l}extends\s+(?:file\s*=\s*)?[\"']?([^\"'\s]+)~i", $src, $m)) {
                    [$a, $b] = [$family[$id($f)] ?? $id($f), $family[$id($m[1])] ?? $id($m[1])];
                    foreach ($family as $k => $v) {
                        $v === $b && $family[$k] = $a;
                    }
                    $family[$id($f)] = $family[$id($m[1])] = $a;
                }
            }
        }
        $mine = $family[basename($file)] ?? null;
        if ($mine === null) {
            return false;
        }
        $this->cache[$re] ??= array_keys(array_filter($this->templates, static fn ($src) => (bool)preg_match("~$re~", $src)));

        return array_filter($this->cache[$re], static fn ($f) => $f !== $file && ($family[basename($f)] ?? null) === $mine) !== [];
    }

    public function hasFunction(string $name): bool
    {
        return isset($this->phpFunctions[strtolower(basename(str_replace('\\', '/', $name)))]);
    }

    public function isTemplate(string $name): bool
    {
        return str_ends_with($name, $this->tplExt) && isset($this->basenames[basename($name)]);
    }

    public function mapExtension(string $name): string
    {
        return str_ends_with($name, $this->tplExt) ? substr($name, 0, -strlen($this->tplExt)) . $this->ext : $name;
    }

    /** ./foo.tpl & ../foo.tpl => path below the template directory */
    public function resolveRelative(string $file, string $name): string
    {
        $root = (string)$this->rootOf($file);
        $dir = dirname($file) === '.' ? '' : dirname($file);
        $parts = [];
        foreach (explode('/', "$dir/$name") as $p) {
            if ($p === '..') {
                array_pop($parts);
            } elseif ($p !== '.' && $p !== '') {
                $parts[] = $p;
            }
        }
        $path = implode('/', $parts);
        if ($root !== '' && !str_starts_with($path, "$root/")) {
            $this->report('warn', $file, 0, "\"$name\" is outside of the template directory \"$root\"");

            return $path;
        }

        return $root === '' ? $path : substr($path, strlen($root) + 1);
    }

    /** Twig only allows word characters: "foo-bar" => foo_bar, but that may exist already */
    public function blockName(string $name): string
    {
        $id = preg_replace(['~\W~', '~^(?=\d)~'], '_', $name);

        return $id !== $name && preg_match('~block\s+(?:name\s*=\s*)?["\']?' . $id . '\b(?!-)~', $this->allTemplates) ? preg_replace('~\W~', '__', $name) : $id;
    }

    /** "a_2" for the content which the next level of {extends} adds to the block "a", see blockLevel(): there can be a real {block a_2}, too */
    public function innerBlockName(string $id, int $level): string
    {
        $used = &$this->cache['block names'];
        if ($used === null) {
            preg_match_all('~\bblock\s([^\n]*)~', $this->allTemplates, $m);
            preg_match_all('~[\w.-]+~', implode("\n", $m[1]), $m);
            $used = array_fill_keys(array_map($this->blockName(...), array_unique($m[0])), true);
        }
        for ($name = "{$id}_$level"; isset($used[$name]); $name .= '_');

        return $name;
    }

    /**
     * Does this template (null = any template) have an {extends} and a local {config_load}? Nothing in there runs after the output
     * of the parent, so the template which includes it has to restore the config variables.
     */
    public function leaksConfig(?string $name): bool
    {
        $leaks = &$this->cache['leaks config'];
        if ($leaks === null) {
            $leaks = [];
            foreach ($this->localConfig ? array_keys($this->templates) : [] as $file) {
                $seen = [];
                for ($f = $file; $f !== null && !isset($seen[$f]) && preg_match('~' . preg_quote($this->left($f), '~') . 'extends\b~i', $this->templates[$f]); $f = $this->parentOf($f)) {
                    $seen[$f] = true;
                    if (isset($this->localConfig[basename($f)])) {
                        $leaks[basename($file)] = true;
                    }
                }
            }
        }

        return $name === null ? $leaks !== [] : isset($leaks[basename($name)]);
    }

    /** @return string|null path of the included template, if it has blocks which are overridden by a template with {extends} */
    public function includeWithOverriddenBlocks(string $file, string $name): ?string
    {
        $path = $this->findTemplate($file, $name);

        return $path !== null && !preg_match('~' . preg_quote($this->left($path), '~') . 'extends\b~', $this->templates[$path]) && array_intersect_key($this->includedBlocks($path), $this->overriddenBlocks()) ? $path : null;
    }

    private function findTemplate(string $file, string $name): ?string
    {
        $name = preg_replace('~^file:~', '', $name);
        if (preg_match('~^\.\.?/~', $name)) {
            $name = $this->resolveRelative($file, $name);
        }
        foreach (array_unique([(string)$this->rootOf($file), ...$this->roots]) as $root) {
            if (isset($this->templates[$path = ltrim("$root/$name", '/')])) {
                return $path;
            }
        }

        return null;
    }

    /** @return array<string, true> blocks of a template and the templates which are included there */
    private function includedBlocks(string $file, array $parents = []): array
    {
        if (isset($this->cache["blocks $file"])) {
            return $this->cache["blocks $file"];
        }
        if (isset($parents[$file])) { // recursive templates can't be inlined
            return [];
        }
        $l = preg_quote($this->left($file), '~');
        preg_match_all("~{$l}block\s+(?:name\s*=\s*)?[\"']?([\w-]+)~", $this->templates[$file], $m);
        $blocks = array_fill_keys($m[1], true);
        preg_match_all("~{$l}include\s+(?:file\s*=\s*)?[\"']?([\w./:-]+)~", $this->templates[$file], $m);
        foreach (array_unique($m[1]) as $name) {
            $path = $this->findTemplate($file, $name);
            if ($path !== null) {
                if (isset($parents[$path]) || $path === $file) {
                    return [];
                }
                $blocks += $this->includedBlocks($path, $parents + [$file => true]);
            }
        }

        return $this->cache["blocks $file"] = $blocks;
    }

    /** @return array<string, true> blocks of all templates with {extends} */
    private function overriddenBlocks(): array
    {
        $blocks = &$this->cache['overridden'];
        if ($blocks === null) {
            $blocks = [];
            foreach ($this->templates as $f => $src) {
                $l = preg_quote($this->left($f), '~');
                if (preg_match("~{$l}extends\b~", $src) && preg_match_all("~{$l}block\s+(?:name\s*=\s*)?[\"']?([\w-]+)~", $src, $m)) {
                    $blocks += array_fill_keys($m[1], true);
                }
            }
        }

        return $blocks;
    }

    /** is there another template which reads that variable? */
    public function isReadElsewhere(string $re, string $file): bool
    {
        $this->cache[$re] ??= array_keys(array_filter($this->templates, static fn ($src) => (bool)preg_match("~$re~", $src)));

        return array_diff($this->cache[$re], [$file]) !== [];
    }

    /** @return string|null path of the template in the {extends} tag */
    private function parentOf(string $file): ?string
    {
        $parents = &$this->cache['parents'];
        if ($parents === null) {
            $parents = [];
            foreach ($this->templates as $f => $src) {
                if (preg_match('~' . preg_quote($this->left($f), '~') . 'extends\s+(?:file\s*=\s*)?["\']?([^"\'\s]+)~i', $src, $m)) {
                    $parents[$f] = $this->findTemplate($f, rtrim($m[1], $this->delimiters($f)[1]));
                }
            }
        }

        return $parents[$file] ?? null;
    }

    /** @return array<string, bool|string> names of the {block}s of a template => does it use append, prepend or $smarty.block.child? "nested" = it's in another block */
    private function blocksOf(string $file): array
    {
        $blocks = &$this->cache["outer blocks $file"];
        if ($blocks !== null) {
            return $blocks;
        }
        $blocks = [];
        try {
            $depth = 0;
            $name = '';
            foreach ($this->scanner($file)->tokenize($this->templates[$file]) as $t) {
                if ($t['type'] !== 'tag') {
                    continue;
                }
                if (preg_match('~^block\s+(?:name\s*=\s*)?["\']?([^"\'\s]+)(.*)~s', $t['value'], $m)) {
                    if (++$depth === 1) {
                        $name = $m[1];
                        $blocks[$name] = ($blocks[$name] ?? false) || preg_match('~\b(append|prepend)\b~', $m[2]);
                    } else {
                        $blocks[$m[1]] ??= 'nested';
                    }
                } elseif (preg_match('~^/\s*block\b~', $t['value'])) {
                    --$depth;
                } elseif ($depth === 1 && preg_match('~^(\$smarty\.block\.child|(block_)?child\b)~i', $t['value'])) {
                    $blocks[$name] = true;
                }
            }
        } catch (ConvertError) {
            // reported later
        }

        return $blocks;
    }

    /**
     * Twig replaces a block together with everything the templates in between added to it with append, prepend or $smarty.block.child,
     * so these have an inner block for the next level: a (parent) <- a { parent() a_2 {} } (child) <- a_2 (grandchild)
     */
    public function blockLevel(string $file, string $block): int
    {
        $level = 1;
        $seen = [$file => true];
        while (($file = $this->parentOf($file)) !== null && !isset($seen[$file]) && ($this->blocksOf($file)[$block] ?? false) !== 'nested') {
            $seen[$file] = true;
            $level += $this->parentOf($file) !== null && ($this->blocksOf($file)[$block] ?? false) ? 1 : 0;
        }

        return $level;
    }

    /** is there a template which extends $file (or one of its children) and has the same block? */
    public function isOverridden(string $file, string $block): bool
    {
        foreach (array_keys($this->templates) as $f) {
            $seen = [];
            for ($parent = $this->parentOf($f); $parent !== null && !isset($seen[$parent]); $parent = $this->parentOf($parent)) {
                $seen[$parent] = true;
                if ($parent === $file && isset($this->blocksOf($f)[$block])) {
                    return true;
                }
            }
        }

        return false;
    }

    /** a template with {block}s which are overridden somewhere, but it isn't part of an {extends} itself */
    public function hasOverriddenIncludes(): ?string
    {
        $parents = array_filter(array_map($this->parentOf(...), array_combine($files = array_keys($this->templates), $files)));
        foreach ($files as $f) {
            if (!isset($parents[$f]) && !in_array($f, $parents, true) && array_intersect_key($this->includedBlocks($f), $this->overriddenBlocks())) {
                return $f;
            }
        }

        return null;
    }

    /** does {include file=$name} (or something in there) use {assign scope=parent}? null: dynamic name */
    public function exportsVariables(?string $name): bool
    {
        return $name === null ? $this->exporters !== [] : isset($this->exporters[basename($name)]);
    }

    public function functionFor(string $name, string $file): array
    {
        foreach ($this->functions[$name] as $fn) {
            if ($fn['file'] === $file) {
                return $fn;
            }
        }

        return $this->functions[$name][0];
    }

    public function addPartial(string $file, string $partial, string $code): void
    {
        $this->output[ltrim($this->rootOf($file) . "/$partial", '/')] ??= $code; // defined twice: the first one wins
    }

    public function unknownPlugin(string $kind, string $name, string $file, int $line): void
    {
        $this->unknown[$kind][$name][] = "$file:$line";
    }

    // ---- PHP side

    /** "foo.tpl" => "foo.twig", require 'Smarty.class.php' => our bootstrap */
    public function rewritePhp(string $file, string $src, string $bootstrap): string
    {
        $up = str_repeat('/..', substr_count($file, '/'));
        $src = preg_replace_callback('~\b(?:require|include)(?:_once)?\b(?:(?!;|\?>).)*?(?:Smarty\.class|SmartyBC\.class|smarty/libs/bootstrap|smarty/libs/Autoloader)\.php[\'"]\s*\)?(\s*;)?~is',
            static fn ($m) => "require_once __DIR__ . '$up/$bootstrap'" . ($m[1] ?? ''), $src) ?? $src;
        if (!str_contains($src, $this->tplExt)) {
            return $src;
        }
        $out = '';
        $ext = preg_quote($this->tplExt, '~');
        foreach (token_get_all($src) as $t) {
            if (is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING && preg_match("~^(['\"])(.*)$ext\\1$~s", $t[1], $m)) {
                $known = $m[2] === '' || preg_match('~[/_.-]$~', $m[2]) || $this->isTemplate($m[2] . $this->tplExt);
                $out .= $known ? $m[1] . $m[2] . $this->ext . $m[1] : $t[1];
            } elseif (is_array($t) && $t[0] === T_ENCAPSED_AND_WHITESPACE && str_ends_with($t[1], $this->tplExt)) {
                $out .= substr($t[1], 0, -strlen($this->tplExt)) . $this->ext;
            } else {
                $out .= is_array($t) ? $t[1] : $t;
            }
        }

        return $out;
    }

    /** smarty/smarty => twig/twig */
    public function rewriteComposer(string $json, string $bootstrap): ?string
    {
        $c = json_decode($json);
        if (!$c instanceof stdClass) {
            return null;
        }
        $found = false;
        foreach (['require', 'require-dev'] as $k) {
            foreach (isset($c->$k) ? array_keys((array)$c->$k) : [] as $package) {
                if ($package === 'smarty/smarty') {
                    unset($c->$k->{$package});
                    $found = true;
                }
            }
        }
        if (!$found) {
            return null;
        }
        $c->require ??= new stdClass();
        $c->require->{'twig/twig'} ??= '^3.21';
        $c->autoload ??= new stdClass();
        $c->autoload->files = array_values(array_unique(array_merge($c->autoload->files ?? [], [$bootstrap])));

        return json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    public function bootstrap(): string
    {
        $dirs = implode('', array_map(static fn ($d) => "\n    __DIR__ . " . var_export('/../' . $d, true) . ',', $this->pluginDirs));
        $ext = var_export($this->ext, true);
        $tplExt = var_export($this->tplExt, true);
        $escape = $this->autoescape === 'off' ? 'false' : "'html'";
        $smarty5 = $this->smarty5 ? 'true' : 'false';
        $modifiers = implode(', ', array_map(static fn ($m) => var_export(preg_replace('~[\s"\']+~', '', $m), true), preg_grep('~^escape\b~', $this->defaultModifiers[0])));

        return <<<PHP
        <?php
        /**
         * Generated by smarty2twig: "new Smarty()" gives you a Twig based drop-in replacement from now on.
         * It has to be loaded before the real Smarty class.
         */

        foreach ([__DIR__ . '/../vendor/autoload.php', __DIR__ . '/vendor/autoload.php'] as \$autoload) {
            if (!class_exists(Twig\\Environment::class) && is_file(\$autoload)) {
                require_once \$autoload;
            }
        }
        if (!class_exists(Twig\\Environment::class)) {
            throw new RuntimeException('Twig is missing, please run: composer require twig/twig:^3.21');
        }
        if (class_exists('Smarty', false) && !class_exists('SmartyTwig', false)) {
            throw new RuntimeException('The original Smarty class is already loaded, ' . __FILE__ . ' has to be included first.');
        }

        require_once __DIR__ . '/SmartyTwig.php';

        SmartyTwig::\$twigExt = $ext;
        SmartyTwig::\$tplExt = $tplExt;
        SmartyTwig::\$defaultAutoescape = $escape;
        SmartyTwig::\$templateModifiers = [$modifiers];
        SmartyTwig::\$smarty5 = $smarty5;
        SmartyTwig::\$defaultPluginDirs = [$dirs
        ];

        foreach (['Smarty', 'SmartyBC', 'Smarty_Internal_Template', 'Smarty_Internal_Data', 'Smarty_Data', 'Smarty\\Smarty', 'Smarty\\Template', 'Smarty\\Data'] as \$alias) {
            class_exists(\$alias, false) || class_alias(SmartyTwig::class, \$alias);
        }
        foreach (['Smarty_Security', 'Smarty_Resource', 'Smarty_Resource_Custom', 'Smarty_CacheResource', 'Smarty_CacheResource_Custom', 'Smarty_CacheResource_KeyValueStore'] as \$alias) {
            class_exists(\$alias, false) || class_alias(SmartyTwigStub::class, \$alias); // no function, but classes which extend them can be loaded
        }
        foreach (['Smarty_Internal_TemplateCompilerBase', 'Smarty_Internal_SmartyTemplateCompiler', 'Smarty\\Compiler\\BaseCompiler', 'Smarty\\Compiler\\Template'] as \$alias) {
            class_exists(\$alias, false) || class_alias(SmartyTwigCompiler::class, \$alias);
        }
        foreach (['SmartyException', 'SmartyCompilerException', 'Smarty\\Exception', 'Smarty\\CompilerException'] as \$alias) {
            class_exists(\$alias, false) || class_alias(SmartyTwigException::class, \$alias);
        }

        PHP;
    }
}
