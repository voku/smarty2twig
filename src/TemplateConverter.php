<?php
declare(strict_types=1);

/** An open {block tag}; holds the converted children until it is closed. */
final class Frame
{
    /** @var list<array> [t,text,isLiteral,strip] | [c,code,out|stmt|tag,keepNewline] | [g,Frame] */
    public array $items = [];
    /** variables assigned somewhere / unconditionally in here */
    public array $assigned = [];
    public array $defined = [];
    public array $x = [];

    public function __construct(public string $tag, public int $line = 0, public int $pos = 0)
    {
    }
}

/** Converts one Smarty template. */
final class TemplateConverter
{
    private const TWIG_FUNCTIONS = ['attribute', 'block', 'constant', 'cycle', 'date', 'dump', 'enum', 'enum_cases', 'html_classes', 'include', 'max', 'min', 'parent', 'random', 'range', 'source', 'template_from_string'];
    private const TWIG_FILTERS = ['abs', 'batch', 'capitalize', 'column', 'convert_encoding', 'data_uri', 'date', 'date_modify', 'default', 'e', 'escape', 'filter', 'find', 'first', 'format', 'invoke', 'join',
        'json_encode', 'keys', 'last', 'length', 'lower', 'map', 'merge', 'nl2br', 'number_format', 'raw', 'reduce', 'replace', 'reverse', 'round', 'shuffle', 'slice', 'sort', 'spaceless', 'split', 'striptags', 'title', 'trim', 'upper', 'url_encode'];
    private const RESERVED = ['and', 'or', 'xor', 'not', 'in', 'is', 'matches', 'starts', 'ends', 'has', 'true', 'false', 'null', 'none', 'TRUE', 'FALSE', 'NULL', 'NONE', '_self', '_context', '_charset', 'if'];
    /** a plugin with the same name has no chance */
    private const BUILT_IN = ['append', 'assign', 'block', 'break', 'call', 'capture', 'config_load', 'continue', 'debug', 'else', 'eval', 'extends', 'for', 'foreach', 'foreachelse', 'forelse', 'function', 'include', 'ldelim', 'make_nocache', 'nocache', 'rdelim', 'section', 'sectionelse', 'strip'];
    private const CONFIG_SAVE = '{% do smarty_config_save() %}';
    private const RUNTIME_FUNCTIONS = ['counter', 'html_options', 'html_radios', 'html_checkboxes', 'html_image', 'html_table', 'html_select_date', 'html_select_time', 'mailto', 'math', 'fetch'];
    private const RUNTIME_FILTERS = ['truncate', 'regex_replace', 'spacify', 'strip', 'strip_tags', 'indent', 'wordwrap', 'mb_wordwrap', 'count_characters', 'count_words', 'count_sentences', 'count_paragraphs', 'unescape', 'from_charset', 'to_charset', 'debug_print_var'];
    private const STRFTIME = ['a' => 'D', 'A' => 'l', 'd' => 'd', 'e' => 'j', 'u' => 'N', 'w' => 'w', 'V' => 'W', 'b' => 'M', 'h' => 'M', 'B' => 'F', 'm' => 'm', 'G' => 'o', 'y' => 'y', 'Y' => 'Y', 'H' => 'H', 'k' => 'G', 'I' => 'h', 'l' => 'g',
        'M' => 'i', 'p' => 'A', 'P' => 'a', 'r' => 'h:i:s A', 'R' => 'H:i', 'S' => 's', 'T' => 'H:i:s', 'X' => 'H:i:s', 'z' => 'O', 'Z' => 'T', 'c' => 'D M j H:i:s Y', 'D' => 'm/d/y', 'F' => 'Y-m-d', 's' => 'U', 'x' => 'm/d/y', 'n' => "\n", 't' => "\t", '%' => '%'];

    // operator precedence of the generated code; everything below 100 gets parentheses in front of a filter
    private const PRIMARY = 100;
    private const MUL = 60;
    private const ADD = 30;
    private const CONCAT = 28;
    private const CMP = 20;
    private const NOT = 16;
    private const AND = 15;
    private const OR = 10;
    private const LOW = 0;

    private string $src = '';
    /** @var list<Frame> */
    private array $stack = [];
    /** @var list<Frame> open loops, innermost last */
    private array $loops = [];
    /** closed loops: name => twig source expression */
    private array $closedLoops = [];
    /** loop variables which are gone: name => line */
    private array $goneVars = [];
    private array $renamed = [];
    /** code which has to go in front of the current tag */
    private array $pre = [];
    private int $line = 1;
    private int $pos = 0;
    private int $end = 0;
    private int $strip = 0;
    /** inside of a {strip} for Twig, but not for Smarty */
    private bool $stripEnded = false;
    private int $counter = 0;
    /** @var array<string, true> names of the blocks which are placeholders for $smarty.block.child, see blockChild() */
    private array $childBlocks = [];
    private bool $isChild = false;
    private bool $isCondition = false;
    private bool $isRaw = false;
    private bool $keepEscape = false;
    private bool $inString = false;
    /** the last tag was an inlined {include file='string:...'} or {eval} */
    private bool $eatsNewline = false;
    private bool $hasLocalConfig = false;
    /** @var array<string, true> variables which are (sometimes) something else than an array */
    private array $notArray = [];

    public function __construct(private Project $project, private string $file, private SmartyScanner $scan)
    {
    }

    public function convert(string $src): string
    {
        // the PHP tag in front of the compiled template eats the first newline, unless there is code which loads something
        $isEaten = !str_contains($src, $this->scan->l . 'block') && !$this->loadsPlugins($src);
        $code = $this->render($this->uniqueBlocks($this->items($src)), $isEaten);

        $code = $isEaten ? preg_replace('~^\r?\n~', '', $code) : $code;

        return $this->hasLocalConfig ? self::CONFIG_SAVE . (preg_match('~^\r?\n~', $code) ? "\n" : '') . $code : $code; // Twig eats the newline after a tag
    }

    private function loadsPlugins(string $src): bool
    {
        $names = ['modifier' => ['capitalize', 'count', 'date_format', 'debug_print_var', 'explode', 'implode', 'mb_wordwrap', 'number_format', 'regex_replace', 'replace', 'spacify', 'truncate', 'wordwrap'],
            'function' => ['counter', 'cycle', 'fetch', 'html_checkboxes', 'html_image', 'html_options', 'html_radios', 'html_select_date', 'html_select_time', 'html_table', 'mailto', 'math', 'textformat']];
        foreach (['modifier' => 'modifier', 'function' => 'function', 'block' => 'function'] as $type => $k) {
            $own = $this->project->plugins[$type] ?? [];
            $names[$k] = array_diff($names[$k], array_keys($own));
            foreach ($own as $name => $file) {
                basename($file) === "$type.$name.php" && $names[$k][] = $name;
            }
        }

        return (bool)preg_match('~\|\s*@?(' . (implode('|', $names['modifier']) ?: '(?!)') . ')\b|' . preg_quote($this->scan->l, '~') . '(' . (implode('|', $names['function']) ?: '(?!)') . ')\b~', $src);
    }

    private function items(string $src): array
    {
        $this->src = $src;
        $this->stack = [new Frame('root')];
        $this->run($this->scan->tokenize($src));
        while (count($this->stack) > 1) {
            $f = end($this->stack);
            if ($f->tag === 'strip') { // that's fine for Smarty: up to the end of the file
                $this->close('strip');
                continue;
            }
            $this->report('error', 'unclosed {' . $f->tag . '}', $f->line);
            $this->line = $f->line;
            $this->close($f->tag);
        }

        if ($this->hasLocalConfig) {
            $this->stmt('do smarty_config_restore()');
        }

        return $this->isChild ? $this->filterChild($this->stack[0]->items) : $this->stack[0]->items;
    }

    /** {block}s of an included file can be overridden in Smarty, but not in Twig. So put the file right in here: {% with {params} %}...{% endwith %} */
    private function inlineInclude(string $file, array $vars): void
    {
        $f = $this->push('inline');
        $this->mark('with' . ($vars ? ' ' . $this->hash($vars) : ''), str_contains($this->project->templates[$file], $this->project->left($file) . 'block'));
        $this->strip && $this->mark('nostrip', true);
        [$messages, $unknown] = [$this->project->messages, $this->project->unknown]; // the file is converted on its own, too
        $included = new self($this->project, $file, $this->project->scanner($file));
        $included->childBlocks = &$this->childBlocks; // it's the same Twig file
        $items = $included->items($this->project->templates[$file]);
        $included->hasLocalConfig && $f->items[] = ['c', self::CONFIG_SAVE, 'stmt', true];
        array_push($f->items, ...$items);
        [$this->project->messages, $this->project->unknown] = [$messages, $unknown];
        $this->strip && $this->mark('endnostrip');
        $this->mark('endwith');
        array_pop($this->stack);
        $this->add(['g', $f]);
        $this->report('info', "$file is inlined, because other templates override its {block}s");
    }

    private function report(string $level, string $message, ?int $line = null): void
    {
        $this->project->report($level, $this->file, $line ?? $this->line, $message);
    }

    // ================================================================================================== output buffer

    private function top(): Frame
    {
        return $this->stack[count($this->stack) - 1];
    }

    private function push(string $tag): Frame
    {
        return $this->stack[] = new Frame($tag, $this->line, $this->pos);
    }

    private function add(array $item): void
    {
        $top = $this->top();
        foreach ($this->pre as $p) {
            $top->items[] = $p;
        }
        $this->pre = [];
        $top->items[] = $item;
    }

    private function stmt(string $code): void
    {
        $this->add(['c', '{% ' . $code . ' %}', 'stmt', false]);
    }

    private function mark(string $code, bool $keepNewline = false): void
    {
        $this->add(['c', $code === '' ? '' : '{% ' . $code . ' %}', 'tag', $keepNewline]);
    }

    private function out(array $ast, bool $nofilter = false): void
    {
        $this->isRaw = false;
        $this->keepEscape = $nofilter;
        for ($a = $ast; $a[0] === 'mod'; $a = $a[2]) {
            $this->keepEscape = $this->keepEscape || $a[1] === 'raw';
        }
        [$code, $prec] = $this->e($ast, true);
        $this->keepEscape = false;
        $nofilter = $nofilter || $this->isRaw || ($this->inString && in_array($ast[0], SmartyExpr::VARIABLE, true)); // "a{if $b}{$c}{/if}" is escaped later, as a whole
        if (($this->project->autoescape === 'raw' && $this->needsRaw($ast)) || ($nofilter && $this->project->autoescape === 'html')) {
            $code = ($prec < self::PRIMARY ? "($code)" : $code) . '|raw';
        } elseif ($this->project->autoescape === 'html' && $this->isHtmlConstant($ast)) {
            $code = ($prec < self::PRIMARY ? "($code)" : $code) . '|e';
        }
        $this->add(['c', '{{ ' . $code . ' }}', 'out', false]);
    }

    /** Twig doesn't escape constants, {{ '<b>' }} and {{ x ? '<b>' : y }}, Smarty does */
    private function isHtmlConstant(array $ast): bool
    {
        return match ($ast[0]) {
            'str', 'const' => (bool)preg_match('~[<>&"\']~', (string)$ast[1]),
            'dq' => count($ast[1]) === 1 && (is_array($ast[1][0]) ? $this->isHtmlConstant($ast[1][0]) : $this->isHtmlConstant(['str', $ast[1][0]])),
            'tern' => $this->isHtmlConstant($ast[2]) || $this->isHtmlConstant($ast[3]),
            'elvis' => $this->isHtmlConstant($ast[1]) || $this->isHtmlConstant($ast[2]),
            'bin' => $ast[1] === '??' && ($this->isHtmlConstant($ast[2]) || $this->isHtmlConstant($ast[3])),
            default => false,
        };
    }

    private function needsRaw(array $ast): bool
    {
        if ($ast[0] === 'mod' && isset($this->project->plugins['modifier'][$ast[1]])) {
            return true; // the project's own version, even if it's called "escape"
        }
        $params = match ($ast[0] . ' ' . (is_string($ast[1] ?? null) ? strtolower($ast[1]) : '')) {
            'mod date_format', 'mod number_format' => $ast[3],
            'func date' => array_slice($ast[2], 0, 1),
            'func number_format' => array_slice($ast[2], 1),
            default => [],
        };
        if (array_filter($params, fn ($x) => $x[0] !== 'num' && preg_match('~[<>&"\']~', $this->literal($x) ?? '<'))) {
            return true; // {$x|date_format:$format}
        }

        return match ($ast[0]) {
            'num', 'loopprop', 'str', 'bin', 'is', 'not', 'inc', 'tag', 'raw' => false,
            'mod' => $ast[1] === 'escape'
                ? !in_array($this->literal($ast[3][0] ?? ['str', 'html']), ['html', 'url', 'urlpathinfo', ...($this->project->exactEscape ? [] : ['htmlall', 'js', 'javascript'])], true)
                : !in_array($ast[1], ['htmlspecialchars', 'htmlentities', 'count', 'sizeof', 'strlen', 'date_format', 'number_format', 'urlencode', 'rawurlencode', 'intval', ...($ast[3] ? [] : ['nl2br'])], true),
            'func' => !in_array(strtolower($ast[1]), ['count', 'sizeof', 'strlen', 'date', 'time', 'number_format', 'htmlspecialchars', 'htmlentities', 'urlencode', 'rawurlencode', 'intval'], true),
            default => true,
        };
    }

    /** Twig doesn't allow output outside of blocks in templates with {% extends %}, Smarty silently ignores it. */
    private function filterChild(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            if ($item[0] === 't') {
                if (trim($item[1]) === '') {
                    $out[] = $item;
                } else {
                    $this->report('info', 'dropped text outside of {block} (Smarty ignores it, too): ' . Project::short($item[1]), 0);
                }
            } elseif ($item[0] === 'c') {
                if ($item[2] !== 'out') {
                    $out[] = $item;
                } else {
                    $this->report('info', 'dropped output outside of {block} (Smarty ignores it, too): ' . Project::short($item[1]), 0);
                }
            } elseif (in_array($item[1]->tag, ['block', 'capture', 'sub'], true)) {
                $out[] = $item;
            } elseif ($item[1]->tag === 'strip') { // {strip}{block a}..{/block}{/strip} => {% block a %}{% strip %}..{% endstrip %}{% endblock %}
                [$open, $close] = [$item[1]->items[0], $item[1]->items[count($item[1]->items) - 1]];
                $this->stripBlocks($item[1], $open, $close);
                array_push($out, ...$this->filterChild(array_slice($item[1]->items, 1, -1)));
            } else {
                $blocks = $item[1]->tag === 'if' ? $this->blocksIn($item[1]) : [];
                foreach (array_keys($blocks) as $name) {
                    $out[] = ['c', "{% block $name %}", 'tag', true];
                    array_push($out, ...$this->conditionalBlock($item[1], $name));
                    $out[] = ['c', '{% endblock %}', 'tag', false];
                    $out[] = ['t', "\n", false, false];
                }
                if ($blocks) {
                    $this->removeBlocks($item[1]);
                }
                $item[1]->items = $this->filterChild($item[1]->items);
                if (!$blocks || array_filter($item[1]->items, static fn ($i) => $i[0] === 'g' || ($i[0] === 'c' && $i[2] === 'stmt'))) {
                    $out[] = $item;
                }
            }
        }

        return $out;
    }

    private function stripBlocks(Frame $f, array $open, array $close): void
    {
        foreach ($f->items as [$type, $sub]) {
            if ($type === 'g' && $sub->tag === 'block') {
                array_splice($sub->items, 1, 0, [$open]);
                array_splice($sub->items, -1, 0, [$close]);
            } elseif ($type === 'g') {
                $this->stripBlocks($sub, $open, $close);
            }
        }
    }

    /** {if a}{block x}..{/block}{/if} in a child template is not possible in Twig => {% block x %}{% if a %}..{% else %}{{ parent() }}{% endif %}{% endblock %} */
    private function conditionalBlock(Frame $if, string $name): array
    {
        $out = $content = [];
        $hasElse = false;
        foreach ($if->items as $i => $item) {
            if ($item[0] === 'c' && preg_match('~^\{% (if|elseif|else|endif)\b~', $item[1], $m)) {
                if ($i > 0) {
                    array_push($out, ...($content ?: [['c', '{{ parent() }}', 'out', false]]));
                }
                if ($m[1] === 'endif' && !$hasElse) {
                    array_push($out, ['c', '{% else %}', 'tag', false], ['c', '{{ parent() }}', 'out', false]);
                }
                $hasElse = $hasElse || $m[1] === 'else';
                $item[3] = true;
                $out[] = $item;
                $content = [];
            } elseif ($item[0] === 'g' && $item[1]->tag === 'block' && $item[1]->x['name'] === $name) {
                $content = array_slice($item[1]->items, 1, -1);
            } elseif ($item[0] === 'g' && $item[1]->tag === 'if' && isset($this->blocksIn($item[1])[$name])) {
                $content = $this->conditionalBlock($item[1], $name);
            }
        }

        return $out;
    }

    /** Smarty allows to use a block name more than once, Twig doesn't. */
    private function uniqueBlocks(array $items): array
    {
        if ($this->isChild) { // overridden twice: the first one is the child of the second one
            $first = [];
            foreach ($items as $i => $item) {
                if ($item[0] !== 'g' || $item[1]->tag !== 'block') {
                    continue;
                }
                $name = $item[1]->x['name'];
                if (!isset($first[$name])) {
                    $first[$name] = $i;
                    continue;
                }
                $isParent = static fn (array $c) => $c[0] === 'c' && $c[1] === '{{ parent() }}';
                $second = array_slice($item[1]->items, 1, -1);
                $prefix = $item[1]->x['mode'] === 'append' ? [array_shift($second)] : [];
                $suffix = $item[1]->x['mode'] === 'prepend' ? [array_pop($second)] : [];
                $child = $items[$first[$name]][1];
                $merged = [];
                foreach (array_slice($child->items, 1, -1) as $c) {
                    $isParent($c) ? array_push($merged, ...$second) : $merged[] = $c;
                }
                $child->items = array_merge([$child->items[0]], $prefix, $merged, $suffix, [end($child->items)]);
                unset($items[$i]);
                $this->report('info', "merged the two {block name=$name}", $item[1]->line);
            }
        }
        $seen = [];
        $walk = function (array $items) use (&$walk, &$seen): array {
            foreach ($items as $i => $item) {
                if ($item[0] !== 'g') {
                    continue;
                }
                $f = $item[1];
                if ($f->tag === 'block' && $f->items && str_starts_with($f->items[0][1], '{% block ')) {
                    $name = $f->x['name'];
                    $code = $this->render(array_slice($f->items, 1, -1));
                    if (isset($seen[$name]) && $seen[$name] === $code) {
                        $items[$i] = ['c', "{{ block('$name') }}", 'out', false];
                        continue;
                    }
                    if (isset($seen[$name])) {
                        for ($n = 2; isset($seen["{$name}_$n"]); ++$n);
                        $overridden = $this->project->isReadElsewhere('\bblock\s+(?:name\s*=\s*)?["\']?' . $name . '\b', $this->file);
                        $this->report($overridden ? 'warn' : 'info', "{block name=$name} exists twice, the second one is now called \"{$name}_$n\"" . ($overridden ? ', please check if it has to be overridden, too' : ''), $f->line);
                        $name .= "_$n";
                        $f->items[0][1] = "{% block $name %}";
                    }
                    $seen[$name] = $code;
                }
                $f->items = $walk($f->items);
            }

            return array_values($items);
        };

        return $walk(array_values($items));
    }

    private function blocksIn(Frame $if): array
    {
        $names = [];
        foreach ($if->items as $item) {
            if ($item[0] === 'g' && $item[1]->tag === 'block') {
                $names[$item[1]->x['name']] = true;
            } elseif ($item[0] === 'g' && $item[1]->tag === 'if') {
                $names += $this->blocksIn($item[1]);
            }
        }

        return $names;
    }

    private function removeBlocks(Frame $if): void
    {
        $if->items = array_values(array_filter($if->items, static fn ($i) => $i[0] !== 'g' || $i[1]->tag !== 'block'));
        foreach ($if->items as $k => $item) {
            if ($item[0] === 'g' && $item[1]->tag === 'if' && $this->blocksIn($item[1])) {
                $this->removeBlocks($item[1]);
            }
        }
    }

    private function render(array $items, bool $isFile = false): string
    {
        $segments = [];
        $walk = static function (array $items) use (&$walk, &$segments): void {
            foreach ($items as $item) {
                if ($item[0] === 'g') {
                    $walk($item[1]->items);
                } elseif ($item[1] !== '') {
                    $last = count($segments) - 1;
                    if ($item[0] === 't' && $last >= 0 && $segments[$last][0] === 't' && array_slice($segments[$last], 2) === array_slice($item, 2)) {
                        $segments[$last][1] .= $item[1];
                    } else {
                        $segments[] = $item;
                    }
                }
            }
        };
        $walk($items);
        $segments = $this->moveComments($segments, $isFile);

        $out = '';
        foreach ($segments as $i => $s) {
            if ($s[0] === 'c') {
                $out .= $s[1];
                continue;
            }
            $prev = $segments[$i - 1] ?? null;
            $text = $s[1];
            if ($s[3] && $prev && $prev[1] === '{% strip %}' && ($segments[$i - 2][3] ?? false) && $segments[$i - 2][0] === 't' && preg_match('~\n\s*$~', $segments[$i - 2][1])) {
                $text = ltrim($text); // {strip} in {strip}: Smarty doesn't separate the text at the tag
            }
            $noStrip = ($s[4] ?? false) && str_contains($text, "\n");
            if ($noStrip) {
                if ($prev && $prev[0] === 'c' && $prev[2] !== 'out' && !$this->keepsNewline($segments, $i - 1)) {
                    $text = preg_replace('~^\r?\n~', '', $text); // the wrapper around the text keeps it
                }
            } elseif ($s[3] && $prev && (($prev[0] === 'c' && !str_starts_with($prev[1], '{#')) || str_ends_with($out, '{% endnostrip %}')) && preg_match('~^[ \t]*[\r\n]~', $text)) {
                $out = preg_replace('~\s?(?<!-)([%}#]\})$~', ' -$1', $out); // {strip}: the indentation after a tag has to go, too
            } elseif ($prev && str_starts_with($prev[1], '{{ smarty_insert(')) {
                $text = preg_replace('~^\r?\n~', '', $text); // the only function whose PHP code eats the newline
            } elseif ($prev && $text[0] === "\n" && $this->keepsNewline($segments, $i - 1)) {
                $text = "\n" . $text; // Twig eats the first newline after a tag, Smarty doesn't in this case
            }
            $out .= $this->escapeText($text, $s[2], ($segments[$i + 1][0] ?? '') === 'c', $noStrip);
        }

        return $out;
    }

    private function keepsNewline(array $segments, int $i): bool
    {
        $s = $segments[$i];
        $noCode = ['{% endstrip %}', '{% nostrip %}', '{% endnostrip %}'];
        if (!in_array($s[1], $noCode, true)) {
            return $s[0] === 'c' && $s[3];
        }
        for (--$i; $i > 0; --$i) { // {/strip} itself doesn't create any PHP code, so it depends on what's in front of it
            [$type, $code] = $segments[$i];
            if (!str_starts_with($code, '{#') && !in_array($code, $noCode, true) && !($type === 't' && $segments[$i][3] && trim($code) === '' && str_contains($code, "\n"))) {
                break;
            }
        }

        return $segments[$i][0] === 't' || $segments[$i][2] === 'out' || $segments[$i][3];
    }

    /** Smarty drops comments including the next newline before anything else happens to the text around them. */
    private function moveComments(array $segments, bool $isFile): array
    {
        $isComment = static fn (?array $s) => $s && $s[0] === 'c' && str_starts_with($s[1], '{#');
        $eaten = null;
        for ($i = 0; $i < count($segments) - 1; ++$i) {
            if (!$isComment($segments[$i]) || $segments[$i + 1][0] !== 't' || $segments[$i + 1][2]) {
                continue;
            }
            $text = $segments[$i + 1][1];
            if ($segments[$i + 1][3]) { // {strip}: text + comment + text => text + comment
                $segments[$i + 1][1] = preg_replace('~^\r?\n~', '', $text);
                for ($k = $i; $isComment($segments[$k - 1] ?? null); --$k); // the first one of {* a *}{* b *}
                array_splice($segments, $k, 0, array_splice($segments, $i + 1, 1));
                if ($k > 0 && $segments[$k - 1][0] === 't' && array_slice($segments[$k - 1], 2) === array_slice($segments[$k], 2)) {
                    $segments[$k - 1][1] .= $segments[$k][1];
                    array_splice($segments, $k, 1);
                    --$i;
                }
            } elseif (preg_match('~^\r?\n\r?\n~', $text . (isset($segments[$i + 2]) && $segments[$i + 2][0] === 't' && trim($text, "\r\n") === '' ? $segments[$i + 2][1] : ''))) {
                for ($k = $i - 1; $k >= 0 && ($isComment($segments[$k]) || ($k > 0 && $segments[$k][0] === 't' && in_array($segments[$k][1], ["\n", "\r\n"], true) && $isComment($segments[$k - 1]))); --$k);
                if ($k !== $eaten && ($k < 0 ? $isFile : $segments[$k][0] === 'c' && $segments[$k][2] !== 'out' && !$this->keepsNewline($segments, $k))) { // {/if}{* comment *}: there is another newline after the tag
                    $eaten = $k;
                    $segments[$i + 1][1] = preg_replace('~^\r?\n~', '', $text);
                }
            }
        }

        return array_values(array_filter($segments, static fn ($s) => $s[1] !== ''));
    }

    private function escapeText(string $s, bool $literal, bool $beforeCode, bool $noStrip): string
    {
        $n = preg_match_all('~\{[{%#]~', $s);
        if (($n > 2 || ($literal && $n > 0)) && !str_contains($s, 'endverbatim')) {
            $s = '{% verbatim %}' . $s . '{% endverbatim %}';
        } else {
            $s = preg_replace('~\{[{%#]~', "{{ '$0' }}", $s);
            if ($beforeCode && str_ends_with($s, '{')) { // "{" . "{{ foo }}"
                $s = substr($s, 0, -1) . "{{ '{' }}";
            }
        }
        if ($noStrip && $s !== '') {
            $s = '{% nostrip %}' . ($s[0] === "\n" ? "\n" : '') . $s . '{% endnostrip %}';
        }

        return $s;
    }

    // ================================================================================================== tags

    private function run(array $tokens): void
    {
        $base = $this->line - 1;
        $outer = [$this->line, $this->pos, $this->end];
        $isRoot = $base === 0 && count($this->stack) === 1;
        foreach ($tokens as $t) {
            $this->line = $base + $t['line'];
            if ($isRoot) {
                [$this->pos, $this->end] = [$t['pos'], $t['end']];
            }
            [$this->eatsNewline, $eatsNewline] = [false, $this->eatsNewline];
            switch ($t['type']) {
                case 'text':
                    if ($eatsNewline) {
                        $t['value'] = preg_replace('~^\r?\n~', '', $t['value']);
                    }
                    $this->add(['t', $t['value'], false, $this->strip > 0, $this->stripEnded]);
                    break;
                case 'literal':
                    $this->add(['t', $t['value'], true, false, $this->strip > 0 || $this->stripEnded]);
                    break;
                case 'comment':
                    $this->add(['c', '{#' . str_replace(['#}', '{#'], ['# }', '{ #'], $t['value']) . '#}', 'tag', false]);
                    break;
                case 'php':
                    $this->todo('{php}' . $t['value'] . '{/php}', '{php} blocks have to be moved into PHP code');
                    break;
                case 'tag':
                    $depth = count($this->stack);
                    try {
                        $this->pre = [];
                        $this->tag($t['value']);
                    } catch (ConvertError | Error $e) {
                        $this->pre = [];
                        $this->recover($t['value'], ($e instanceof Error ? 'bug in smarty2twig: ' : '') . $e->getMessage(), $depth);
                    }
            }
        }
        [$this->line, $this->pos, $this->end] = $outer;
    }

    private function todo(string $source, string $why): void
    {
        $this->report('error', $why . ': ' . Project::short($source));
        $this->add(['c', '{# TODO smarty2twig: ' . str_replace(['#}', '{#'], ['# }', '{ #'], $source) . ' (' . str_replace('#}', '# }', $why) . ') #}', 'tag', false]);
    }

    /** A tag could not be converted: leave a TODO, but keep the block structure intact. */
    private function recover(string $body, string $why, int $depth): void
    {
        while (count($this->stack) > $depth) {
            array_pop($this->stack);
        }
        $this->todo($this->scan->l . $body . $this->scan->r, $why);
        if (preg_match('~^(if|foreach|section|for|while)\b~', $body, $m)) {
            $f = $this->push($m[1]);
            if ($m[1] === 'if') {
                $this->mark('if false');
            } else {
                $f->x = ['kind' => $m[1], 'item' => '_', 'name' => null, 'src' => '[]', 'key' => null, 'open' => fn () => 'for _ in []'];
                $this->mark('');
                $this->loops[] = $f;
            }
        } elseif (preg_match('~^(elseif|else\s+if)\b~', $body)) {
            $this->top()->tag === 'if' && $this->mark('elseif false');
        } elseif (preg_match('~^(capture|block|function)\b~', $body, $m)) {
            $f = $this->push($m[1]);
            $f->x = ['names' => ['capture_unknown_' . ++$this->counter], 'append' => null, 'name' => 'unknown_' . $this->counter, 'mode' => '', 'loops' => $this->loops];
        } elseif (preg_match('~^(\w+)~', $body, $m) && $this->isBlockPlugin($m[1])) {
            $this->push($m[1])->x = ['close' => ''];
        }
    }

    private function isBlockPlugin(string $name): bool
    {
        return isset($this->project->plugins['block'][$name]) || preg_match('~' . preg_quote($this->scan->l, '~') . '\s*/' . $name . '\b~', $this->src);
    }

    private function tag(string $body): void
    {
        if ($body === '$smarty.block.child') {
            $this->blockChild();

            return;
        }
        if ($body === '$smarty.block.parent') { // not a variable: it's printed as it is
            $this->out($this->parse($body)->expr());

            return;
        }
        if (preg_match('~^(?:block_)?(child|parent)\b(?!\s*[(|:])(.*)$~is', $body, $m) && !$this->project->isKnownPlugin(preg_split('~\s~', $body)[0])) {
            $assign = $this->named($this->parse($m[2])->attributes())['assign'] ?? null;
            $var = $assign === null ? null : $this->varName($assign, 'assign=');
            $var !== null && $this->mark('set ' . $this->wname($var));
            strtolower($m[1]) === 'child' ? $this->blockChild() : $this->out($this->parse('$smarty.block.parent')->expr());
            if ($var !== null) {
                $this->mark('endset');
                $this->capturedVar($var);
            }

            return;
        }
        if (preg_match('~^/\s*(\w+)(?:->\w+)?\s*(\|.*)?~s', $body, $m)) {
            $this->close($m[1]);
            if (isset($m[2])) { // {/foo|upper}
                $name = '_str' . ++$this->counter;
                $f = new Frame('sub', $this->line, $this->pos);
                $f->items = [['c', "{% set $name %}", 'tag', false], array_pop($this->top()->items), ['c', '{% endset %}', 'tag', false]];
                $this->add(['g', $f]);
                $this->out($this->parse($m[2])->modifiers(['raw', "$name ~ ''", self::CONCAT]), true);
            }

            return;
        }
        if (!preg_match('~^(?!not\s|(?:true|false|null)\s*(?:$|[|&?!=<>+*/-]))([A-Za-z_]\w*)(.*)$~is', $body, $m)) {
            $this->expressionTag($body);

            return;
        }
        [, $name, $rest] = $m;
        if (in_array($name, ['if', 'elseif', 'while'], true)) {
            $this->{'tag' . ucfirst($name)}($rest);

            return;
        }
        if ($name === 'else' && preg_match('~^\s+if\b(.*)$~s', $rest, $m)) {
            $this->tagElseif($m[1]);

            return;
        }
        if (preg_match('~^(\\\\\w|::|\()~', $rest) && !isset($this->project->functions[$name])) { // {foo($x)} {Foo::bar()}
            $this->expressionTag($body);

            return;
        }
        if (trim($rest) === '' && ($this->project->isConstant($name) || (preg_match('~^[A-Z][A-Z0-9_]+$~', $name) && !$this->project->isKnownPlugin($name)))) {
            if (!$this->project->isConstant($name)) {
                $this->report('warn', "{{$name}} is neither a known plugin nor a constant of this project - assuming it's a constant");
            }
            $this->printed(['raw', "constant('$name')", self::PRIMARY]);

            return;
        }
        $method = 'tag' . str_replace('_', '', ucwords($name, '_'));
        if (method_exists($this, $method) && (in_array($name, self::BUILT_IN, true) || !isset($this->project->plugins['function'][$name]))) {
            $this->$method($this->parse($rest));

            return;
        }
        $x = $this->parse($rest);
        if ($mm = $x->match('->(\w+)')) { // {object->method foo=1}
            $mods = $x->modifiers(['raw', '', self::PRIMARY]);
            $attrs = $x->attributes();
            if (preg_match('~' . preg_quote($this->scan->l, '~') . '\s*/' . $name . '->' . $mm[1] . '\b~', $this->src)) {
                $this->openBlockPlugin($name, "$name->$mm[1]", $attrs);
            } else {
                $call = ['raw', 'smarty_object(' . $this->str($name) . ', ' . $this->str($mm[1]) . ', ' . $this->hash($attrs) . ')', self::PRIMARY];
                $this->out($ast = $this->replaceRaw($mods, $call), $ast[0] === 'mod' && $this->needsRaw($ast));
            }

            return;
        }
        if (isset($this->project->functions[$name])) {
            $this->callTemplateFunction($name, $x->attributes());

            return;
        }
        if ($this->isBlockPlugin($name)) {
            $this->openBlockPlugin($name, $name, $x->attributes());

            return;
        }
        $mods = $x->modifiers(['raw', '', self::PRIMARY]); // {foo|upper bar=1}
        $attrs = $x->attributes();
        $ast = $this->replaceRaw($mods, $call = $this->pluginCall($name, $attrs));
        if ($call[0] === 'func') { // {strlen ($x)}
            $this->printed($ast);
        } else {
            $this->out($ast, $ast[0] === 'mod' && $this->needsRaw($ast)); // the output of a plugin isn't escaped, {lang|upper key='x'} neither
        }
    }

    private function replaceRaw(array $mods, array $call): array
    {
        return $mods[0] === 'mod' ? ['mod', $mods[1], $this->replaceRaw($mods[2], $call), $mods[3]] : $call;
    }

    private function parse(string $s): SmartyExpr
    {
        return new SmartyExpr($s, $this->scan);
    }

    private function done(SmartyExpr $x): void
    {
        if (!$x->eof()) {
            $x->fail('unexpected input');
        }
    }

    /** {$foo}, {$foo = 1}, {"bar"|upper}, {foo($x)}, {#config#} */
    private function expressionTag(string $body): void
    {
        $x = $this->parse($body);
        if ($body[0] === '$') {
            $target = $x->variable();
            if ($x->match('\s*=(?![=>])\s*')) {
                $value = $x->expr();
                $this->assign($target, $value, $this->named($x->attributes()));

                return;
            }
            $x->p = 0;
        }
        $ast = $x->expr();
        $attrs = $x->attributes();
        $assign = $this->named($attrs)['assign'] ?? null;
        if ($assign !== null) { // {$x|upper assign=y}
            $this->assign(['var', $this->varName($assign, 'assign=')], $ast);

            return;
        }
        $flags = array_map(static fn ($a) => $a[1][1] ?? null, $attrs);
        $after = null;
        $isPlain = $this->inString && in_array($ast[0], [...SmartyExpr::VARIABLE, ...SmartyExpr::CALCULATION], true);
        if ($ast[0] === 'inc') { // {$i++}
            [, $var, $op, $prefix] = $ast;
            $set = ['c', '{% set ' . $this->wname($var) . ' = ' . $this->vname($var) . " $op 1 %}", 'stmt', !$prefix];
            $this->assigned($var);
            $prefix ? $this->add($set) : $after = $set; // Smarty keeps the newline after the output
            $ast = ['var', $var];
        }
        $this->printed($ast, in_array('nofilter', $flags, true), $isPlain);
        $after && $this->add($after);
    }

    /** the output of an expression, with the default modifiers and {setfilter} */
    private function printed(array $ast, bool $nofilter = false, bool $isPlain = false): void
    {
        for ($i = count($this->stack) - 1; $i > 0 && $this->stack[$i]->tag !== 'setfilter'; --$i);
        $filters = $i > 0 && !$nofilter ? $this->stack[$i]->x['filters'] : null; // {setfilter upper}{$x}{/setfilter}
        if ($filters && $this->project->smarty5) { // instead of the default modifiers, and before the escaping
            $this->out($this->replaceRaw($filters, $ast));

            return;
        }
        if (!$nofilter && !$isPlain) {
            [$ast, $nofilter] = $this->defaultModifiers($ast);
        }
        if ($filters) {
            $isHtml = $this->project->autoescape === 'html';
            $ast = $this->replaceRaw($filters, $isHtml && !$nofilter ? ['mod', 'escape', $ast, []] : $ast);
            $nofilter = $isHtml;
        }
        $this->out($ast, $nofilter);
    }

    /**
     * {$x} => {$x|trim}
     *
     * @return array{array, bool} the expression, is it escaped already?
     */
    private function defaultModifiers(array $ast): array
    {
        [$before, $after] = $this->project->defaultModifiers;
        $last = null;
        if (($before || $after) && $this->project->autoescape === 'html' && $this->escapesHtml($ast) && ($ast[1] === 'nl2br' || !array_diff($before, Project::ANY_ORDER))) { // once, not twice
            $last = $ast;
            $ast = $ast[2];
        }
        $ast = $this->modify($ast, $before);
        if (!$after) {
            return [$last ? ['mod', $last[1], $ast, $last[3]] : $ast, false];
        }
        $ast = $this->modify($ast, $after);

        return [($last[1] ?? '') === 'nl2br' ? ['raw', $this->filter($ast, 'raw')[0] . '|nl2br', self::PRIMARY] : $ast, true];
    }

    private function modify(array $ast, array $modifiers): array
    {
        foreach ($modifiers as $m) {
            $ast = $this->parse("|$m")->modifiers($ast);
            if ($ast[1] === 'escape' && $this->literal($ast[3][0] ?? null) === 'javascript' && !isset($this->project->plugins['modifier']['escape'])) {
                $ast[1] = 'smarty_escape'; // exactly like Smarty: it's used for every value, Twig turns the number -5 into \u002D5
            }
        }

        return $ast;
    }

    /** is it HTML after this modifier? */
    private function escapesHtml(array $ast): bool
    {
        return $ast[0] === 'mod' && !isset($this->project->plugins['modifier'][$ast[1]])
            && ($ast[1] === 'escape' ? in_array($this->literal($ast[3][0] ?? ['str', 'html']), ['html', 'htmlall'], true) : in_array($ast[1], ['htmlspecialchars', 'htmlentities', ...($ast[3] ? [] : ['nl2br'])], true));
    }

    // ---- attributes

    /** @param list<string> $order names of the attributes without a name, it's the position that counts: {section foo loop=$x} */
    private function named(array $attrs, array $order = []): array
    {
        $out = $short = [];
        foreach ($attrs as $i => [$k, $v]) {
            if ($k === null && isset($order[$i])) {
                $short[$order[$i]] = $v;
            } elseif ($k === null) {
                $out[] = $v;
            } else {
                $out[$k] = $v;
            }
        }

        return $out + $short;
    }

    /** static string value of an attribute, null if it's dynamic */
    private function literal(?array $ast): ?string
    {
        return $ast !== null && in_array($ast[0], ['str', 'bare', 'num', 'const'], true) ? $ast[1] : null;
    }

    /** name of a variable given as foo, "foo" or $foo */
    private function varName(?array $ast, string $what): string
    {
        $name = $ast !== null && $ast[0] === 'var' ? $ast[1] : $this->literal($ast);
        if ($name === null || !preg_match('~^[A-Za-z_]\w*$~', $name)) {
            throw new ConvertError("$what has to be a simple name");
        }

        return $name;
    }

    /** {foo: 1, 'b-c': 2} */
    private function hash(array $attrs): string
    {
        $out = [];
        $i = 0;
        foreach ($attrs as [$k, $v]) {
            if ($k === null) { // {foo flag} or {foo 'value'}
                [$k, $v] = $v[0] === 'bare' ? [$v[1], ['const', 'true']] : [(string)$i++, $v];
            }
            $out[] = $this->key($k) . ': ' . $this->c($v);
        }
        if ($out && $i === count($out)) {
            return '[' . implode(', ', array_map(static fn ($s) => substr($s, strpos($s, ': ') + 2), $out)) . ']';
        }

        return $out ? '{' . implode(', ', $out) . '}' : '{}';
    }

    private function key(string $k): string
    {
        return preg_match('~^([A-Za-z_]\w*|0|[1-9]\d*)$~', $k) && !in_array(strtolower($k), self::RESERVED, true) ? $k : $this->str($k);
    }

    // ---- if

    /** @param array|null $assign the code for {while $x = foo()} goes in here: the value which ends the loop isn't assigned */
    private function condition(string $s, ?array &$assign = null): string
    {
        $x = $this->parse($s);
        $open = (bool)$x->match('\s*\(\s*(?=\$)');
        $x->match('\s+');
        if ($x->peek('\$\w[^=]*=(?![=>])')) { // {if $x = foo()} {if ($x[] = 1)}
            try {
                $target = $x->variable();
            } catch (ConvertError) {
                $target = null;
            }
            if ($target && $x->match('\s*=(?![=>])')) {
                $assigned = $target;
                $value = $x->expr();
                $open && $x->match('\s*\)');
                $x->match('\s+nocache\b');
                $this->done($x);
                for ($t = $target; $t[0] === 'attr' && $this->literal($t[2]) !== null; $t = $t[1]);
                if ($t[0] === 'attr' || $assign !== null) { // $x[] can't be read, and $x[$i++] only once: use the value
                    $target = $value;
                    if ($this->literal($value) === null) {
                        $target = ['raw', '_value' . ++$this->counter, self::PRIMARY];
                        $code = $this->c($value);
                        $this->pre[] = ['c', "{% set $target[1] = $code %}", 'stmt', false];
                    }
                    $value = $target;
                }
                $before = count($this->pre);
                [$code] = $this->assignCode($assigned, $value);
                $this->pre[] = ['c', "{% $code %}", 'stmt', false];
                if ($assign !== null) {
                    $assign = array_splice($this->pre, $before);
                }

                return $this->c($target);
            }
        }
        $x = $this->parse($s);
        $ast = $x->expr();
        $x->match('\s+nocache\b');
        $this->done($x);
        $this->isCondition = true;

        return $this->c($ast);
    }

    private function tagIf(string $rest): void
    {
        $c = $this->condition($rest);
        $pre = $this->pre;
        $this->pre = [];
        $this->push('if')->x['pre'] = $pre;
        $this->mark("if $c");
    }

    private function tagElseif(string $rest): void
    {
        $f = $this->need('if');
        $f->defined = []; // only in the previous branch
        $c = $this->condition($rest);
        if (!$this->pre) {
            $this->mark("elseif $c");

            return;
        }
        [$pre, $this->pre] = [$this->pre, []]; // {elseif $x = foo()} is only evaluated if Smarty gets there: {% else %}{% set x = foo() %}{% if x %}
        $this->mark('else');
        $if = $this->push('if');
        $if->line = $f->line;
        $if->x = ['pre' => $pre, 'isElseif' => true];
        $this->mark("if $c");
    }

    private function tagElse(SmartyExpr $x): void
    {
        $f = $this->top();
        if (!in_array($f->tag, ['if', 'foreach', 'section', 'for'], true)) {
            throw new ConvertError('{else} without {if}');
        }
        $f->defined = []; // only in the previous branch
        $this->mark('else');
    }

    private function tagForeachelse(SmartyExpr $x): void
    {
        $this->need('foreach')->defined = [];
        $this->mark('else');
    }

    private function tagSectionelse(SmartyExpr $x): void
    {
        $this->need('section')->defined = [];
        $this->mark('else');
    }

    private function tagForelse(SmartyExpr $x): void
    {
        $this->need('for')->defined = [];
        $this->mark('else');
    }

    private function need(string $tag): Frame
    {
        $f = $this->top();

        return $f->tag === $tag ? $f : throw new ConvertError("no open {{$tag}}");
    }

    // ---- loops

    private function openLoop(string $tag, array $x, callable $open): Frame
    {
        $pre = $this->pre;
        $this->pre = [];
        $f = $this->push($tag);
        $f->x = $x + ['kind' => $tag, 'pre' => $pre, 'open' => $open, 'name' => null, 'item' => null, 'key' => null, 'src' => null];
        $this->mark(''); // filled in by close(), when it is known how the loop is used
        $this->loops[] = $f;
        foreach (['item', 'key'] as $k) {
            if (isset($x[$k])) {
                $this->wname($x[$k]); // $loop has to be renamed
            }
        }

        return $f;
    }

    private function tagForeach(SmartyExpr $x): void
    {
        if ($x->eof() || $x->peek('\s*\w+\s*=')) { // {foreach from=$x item=y key=k name=n}
            $a = $this->named($x->attributes(), ['from', 'item', 'key', 'name']);
            $from = $a['from'] ?? throw new ConvertError('{foreach} without "from"');
            $item = $this->varName($a['item'] ?? null, '{foreach item=}');
            $key = isset($a['key']) ? $this->varName($a['key'], '{foreach key=}') : null;
        } else { // {foreach $x as $k => $y}
            $from = $x->expr();
            if (!$x->peek('\s*(?i:as)\s+\$')) { // {foreach $x item=y} {foreach $x y}
                $a = $this->named($x->attributes(), ['item', 'key', 'name']);
                $item = $this->varName($a['item'] ?? null, '{foreach item=}');
                $key = isset($a['key']) ? $this->varName($a['key'], '{foreach key=}') : null;
            } else {
                $m = $x->match('\s*(?i:as)\s+\$(\w+)(?:\s*=>\s*\$(\w+))?') ?? $x->fail('expected "as $var"');
                [$key, $item] = isset($m[2]) ? [$m[1], $m[2]] : [null, $m[1]];
                $a = $this->named($x->attributes());
            }
        }
        $src = $this->c($from);
        $this->openLoop('foreach', ['item' => $item, 'key' => $key, 'name' => $this->literal($a['name'] ?? null), 'src' => $src], function (Frame $f) use ($src, $item) {
            return 'for ' . ($f->x['key'] !== null ? $this->wname($f->x['key']) . ', ' : '') . $this->wname($item) . ' in ' . $src;
        });
    }

    private function tagFor(SmartyExpr $x): void
    {
        $start = [];
        do {
            $var = $x->variable();
            $x->match('\s*=(?![=>])\s*') ?? $x->fail('unsupported {for}');
            $start[] = [$var, $x->expr()];
        } while ($x->match('\s*,\s*'));
        [$var, $from] = $start[0];
        if ($x->match('\s+(?i:to)\s+')) { // {for $i=1 to 10 step 2 max=3}
            $var[0] === 'var' && count($start) === 1 || $x->fail('unsupported {for}');
            $to = $x->expr();
            $step = $x->match('\s+(?i:step)\s+') ? $x->expr() : null;
            $a = $this->named($x->attributes());
            $step ??= $a['step'] ?? ['num', '1'];
        } else { // {for $i=0; $i<10; $i++}
            $x->match('\s*;\s*') ?? $x->fail('unsupported {for}');
            $cond = $x->expr();
            $x->match('\s*;\s*') ?? $x->fail('unsupported {for}');
            $a = [];
            $target = $x->variable();
            if ($m = $x->match('\s*(\+\+|--)')) {
                $next = ['bin', $m[1][0], $target, ['num', '1']];
            } else {
                $x->match('\s*=\s*') ?? $x->fail('unsupported {for} step');
                $next = $x->expr();
            }
            $x->attributes();
            $step = $next[0] === 'bin' && $next[2] === $var && in_array($next[1], ['+', '-'], true) && $next[3][0] === 'num' ? ['num', ($next[1] === '-' ? '-' : '') . $next[3][1]] : ['num', '0'];
            $ops = $step[1][0] !== '-' ? ['<=' => 0, '<' => -1, '!=' => -1] : ['>=' => 0, '>' => 1, '!=' => 1];
            if (count($start) > 1 || $var[0] !== 'var' || $target !== $var || $step[1] === '0' || $cond[0] !== 'bin' || $cond[2] !== $var || !isset($ops[$cond[1]])) {
                $this->openForever($start, $cond, $target, $next);

                return;
            }
            $to = $this->plus($cond[3], $ops[$cond[1]]);
        }
        $src = $this->rangeCode($from, $to, $step);
        if (isset($a['max'])) {
            $src = "($src)|slice(0, " . $this->c($a['max']) . ')';
        }
        $this->openLoop('for', ['item' => $var[1], 'src' => $src, 'for' => $step], fn () => 'for ' . $this->wname($var[1]) . ' in ' . $src);
    }

    /** {for $x=0, $y=10; $x<$y; $x=$x*2}: everything which isn't a simple range */
    private function openForever(array $start, array $cond, array $target, array $next): void
    {
        foreach ($start as [$var, $value]) {
            $this->assign($var, $value);
        }
        $src = $this->p($cond, self::OR) . ' ? smarty_forever() : []';
        $this->openLoop('for', ['kind' => 'while', 'item' => '_', 'src' => $src], static fn () => "for _ in $src");
        $this->mark('if not loop.first');
        $this->assign($target, $next);
        $this->mark('if not (' . $this->c($cond) . ') %}{% break %}{% endif %}{% endif');
    }

    private function plus(array $ast, int $n): array
    {
        if ($n === 0) {
            return $ast;
        }

        return $ast[0] === 'num' && ctype_digit($ast[1]) ? ['num', (string)((int)$ast[1] + $n)] : ['bin', $n > 0 ? '+' : '-', $ast, ['num', (string)abs($n)]];
    }

    private function rangeCode(array $from, array $to, array $step): string
    {
        if ($step === ['num', '1']) {
            [$a, $b] = [$this->p($from, self::ADD), $this->p($to, self::ADD)];
            if ($from[0] === 'num' && $to[0] === 'num') {
                return (float)$to[1] >= (float)$from[1] ? "$a..$b" : '[]';
            }

            return $this->p($to, self::ADD) . " >= $a ? $a..$b : []"; // Twig's 1..0 would count backwards
        }

        return 'smarty_range(' . $this->c($from) . ', ' . $this->c($to) . ', ' . $this->c($step) . ')';
    }

    private function tagWhile(string $rest): void
    {
        $f = $this->openLoop('while', ['item' => '_', 'src' => 'smarty_forever()'], static fn () => 'for _ in smarty_forever()');
        try {
            $assign = [];
            $c = $this->condition($rest, $assign); // it's evaluated inside of the Twig loop, so $foo@index is the one of the parent loop
        } catch (ConvertError $e) {
            array_pop($this->stack);
            array_pop($this->loops);
            throw $e;
        }
        while (($this->pre[0][0] ?? '') === 'g') { // {while "{$i++}" < 3}: a tag in a string is only evaluated once, in front of the loop
            $f->x['pre'][] = array_shift($this->pre);
        }
        $this->mark('if not (' . $c . ') %}{% break %}{% endif');
        array_map($this->add(...), $assign);
    }

    private function tagSection(SmartyExpr $x): void
    {
        $a = $this->named($x->attributes(), ['name', 'loop']);
        $name = $this->varName($a['name'] ?? null, '{section name=}');
        $loop = $a['loop'] ?? throw new ConvertError('{section} without "loop"');
        $var = $name === 'loop' || in_array($name, self::RESERVED, true) || preg_match('~\$' . $name . '\b|\b(var|item|key|assign)=["\']?' . $name . '\b~', $this->src) ? $name . '_idx' : $name;
        $src = $this->c($loop);
        $opts = [];
        foreach (['start', 'step', 'max', 'show'] as $k) {
            if (isset($a[$k])) {
                $opts[] = [$k, $a[$k]];
            }
        }
        $this->openLoop('section', ['item' => $var, 'name' => $name, 'src' => $src, 'loop' => $loop, 'array' => false, 'step' => $a['step'] ?? ['num', '1']], function (Frame $f) use ($var, $src, $opts, $loop) {
            $f->x['src'] = $list = match (true) {
                $opts !== [] => "smarty_section($src, " . $this->hash($opts) . ')',
                $f->x['array'] => $this->p($loop, self::PRIMARY) . '|keys',
                $loop[0] === 'num' && (int)$loop[1] > 0 => '0..' . ((int)$loop[1] - 1),
                default => "smarty_section($src)",
            };

            return "for $var in $list";
        });
    }

    /** $smarty.section.foo.loop: the number of items, start/step/max don't matter */
    private function sectionLoop(array $x): array
    {
        return match (true) {
            $x['loop'][0] === 'num' => [(string)max(0, (int)$x['loop'][1]), self::PRIMARY],
            $x['array'] => [$this->p($x['loop'], self::PRIMARY) . '|length', self::PRIMARY],
            default => ['smarty_section(' . $this->c($x['loop']) . ')|length', self::PRIMARY],
        };
    }

    private function closeLoop(Frame $f): void
    {
        array_pop($this->loops);
        $f->items[0][1] = '{% ' . ($f->x['open'])($f) . ' %}';
        $x = $f->x;
        foreach (array_filter([$x['name'], $x['item']]) as $n) {
            $this->closedLoops[$x['kind'] === 'section' ? 'section' : 'foreach'][$n] = $x['src'];
            $x['kind'] === 'section' && $this->closedLoops['sectionLoop'][$n] = $this->sectionLoop($x);
        }

        $here = [$this->top(), count($this->top()->items), $f];
        foreach ($this->goneVars as $n => $gone) {
            if ($gone['pos'] > $f->pos) {
                $this->goneVars[$n]['places'][] = $here; // it's gone after this loop, too
            }
        }

        // variables created inside of a Twig loop are gone after it, so define them in front of the loop
        $first = $this->loops ? $this->loops[0]->pos : $f->pos;
        $region = substr($this->src, $first, $f->pos - $first) . "\n" . substr($this->src, $this->end);
        foreach (array_keys($f->assigned) as $name) {
            foreach ($this->stack as $s) {
                if (isset($s->defined[$name])) {
                    continue 2;
                }
            }
            if (in_array($name, [$x['item'], $x['key']], true) || !$this->isUsed($name, $region)) {
                continue;
            }
            $w = $this->wname($name);
            $this->add(['c', "{% set $w = $w ?? null %}", 'stmt', false]);
            $this->top()->defined[$name] = true;
        }
        foreach (['item', 'key'] as $k) {
            if ($x[$k] !== null && $x['kind'] !== 'section') {
                $outer = array_filter($this->loops, static fn (Frame $l) => in_array($x[$k], [$l->x['item'], $l->x['key']], true));
                $known = array_filter($this->stack, static fn (Frame $s) => isset($s->defined[$x[$k]]));
                if (!$outer && ($x['kind'] === 'for' || (!$known && !isset($this->goneVars[$x[$k]])))) { // {foreach} restores the old value, {for} doesn't
                    $this->goneVars[$x[$k]] = ['line' => $this->line, 'pos' => $f->pos, 'loop' => $f, 'places' => [$here], 'block' => false];
                }
            }
        }
    }

    private function variableRegex(string $name): string
    {
        return str_starts_with($name, 'capture_') ? '\bsmarty\.capture\.' . preg_quote(substr($name, 8), '~') . '\b' : '\$' . $name . '\b';
    }

    /**
     * Smarty keeps the last value of the loop variable after the loop (if the variable didn't exist before), Twig doesn't:
     * {% set x_ = null %}{% for x in list %}{% set x_ = x %}...{% endfor %}{% set x = x ?? x_ %}{{ x }}
     */
    private function keepLoopVariable(string $name): void
    {
        $gone = $this->goneVars[$name];
        unset($this->goneVars[$name]);
        if ($gone['block']) {
            $this->report('warn', "\$$name is used after its loop (closed in line $gone[line]): Smarty keeps the last value, but Twig forgets it at the end of the {block}");

            return;
        }
        $w = $this->wname($name);
        $loop = $gone['loop'];
        $for = isset($loop->x['for']);
        if ($for || isset($loop->assigned[$name])) { // {for $i=1 to 3}: 4 after the loop
            for ($end = 1; !preg_match('~^\{% (else|endfor) ~', $loop->items[$end][0] === 'c' ? $loop->items[$end][1] : ''); ++$end);
            $this->insert($loop, $end, "{% set {$w}_ = " . ($for ? $this->binary('+', ['raw', $w, self::PRIMARY], $loop->x['for'])[0] : $w) . ' %}');
        }
        $this->insert($loop, 1, "{% set {$w}_ = $w %}");
        [$frame, $i, $outer] = end($gone['places']);
        $this->insert($frame, $i, "{% set {$w}_ = " . 'null %}');
        for (++$i; ($frame->items[$i][1] ?? null) !== $outer; ++$i);
        $this->insert($frame, $i + 1, "{% set $w = " . ($for ? '' : "$w ?? ") . "{$w}_ %}");
        $frame->assigned[$name] = $frame->defined[$name] = true;
    }

    private function insert(Frame $frame, int $i, string $code): void
    {
        array_splice($frame->items, $i, 0, [['c', $code, 'stmt', false]]);
        foreach ($this->goneVars as $n => $other) {
            foreach ($other['places'] as $k => [$f, $j]) {
                if ($f === $frame && $j > $i) {
                    ++$this->goneVars[$n]['places'][$k][1];
                }
            }
        }
    }

    private function isUsed(string $name, string $region): bool
    {
        $re = $this->variableRegex($name);
        if (preg_match('~' . $re . '~', $region)) {
            return true;
        }

        return str_contains($region, $this->scan->l . 'include') && $this->project->isReadElsewhere($re, $this->file);
    }

    private function tagBreak(SmartyExpr $x): void
    {
        $this->jump('break', $x);
    }

    private function tagContinue(SmartyExpr $x): void
    {
        $this->jump('continue', $x);
    }

    private function jump(string $what, SmartyExpr $x): void
    {
        $n = (int)($x->match('\s*(\d+)')[1] ?? 1);
        if (count($this->loops) < $n) {
            throw new ConvertError("{{$what}} outside of a loop");
        }
        $this->mark($what . ($n > 1 ? " $n" : ''));
    }

    /** $foo@index, $smarty.foreach.foo.index, $smarty.section.foo.index */
    private function loopProp(string $kind, string $name, string $prop): array
    {
        for ($i = count($this->loops) - 1, $depth = 0; $i >= 0; --$i, ++$depth) {
            $f = $this->loops[$i];
            $isSection = $f->x['kind'] === 'section';
            if (($kind === 'section') !== $isSection || !in_array($name, $kind === 'item' ? [$f->x['item']] : [$f->x['name']], true)) {
                continue;
            }
            $loop = str_repeat('loop.parent.', $depth) . 'loop.';
            if ($isSection) {
                $step = $f->x['step'];
                switch ($prop) {
                    case 'index': return [$f->x['item'], self::PRIMARY];
                    case 'index_prev': return $this->e(['bin', '-', ['raw', $f->x['item'], self::PRIMARY], $step]);
                    case 'index_next': return $this->e(['bin', '+', ['raw', $f->x['item'], self::PRIMARY], $step]);
                    case 'loop': return $this->sectionLoop($f->x);
                }
            } elseif ($prop === 'key') {
                $f->x['key'] ??= $name . '_key';

                return [$this->vname($f->x['key']), self::PRIMARY];
            } elseif ($prop === 'value') {
                return [$this->vname($f->x['item']), self::PRIMARY];
            }

            return match ($prop) {
                'index' => [$loop . 'index0', self::PRIMARY],
                'iteration', 'rownum' => [$loop . 'index', self::PRIMARY],
                'total' => [$loop . 'length', self::PRIMARY],
                'first', 'last' => [$loop . $prop, self::PRIMARY],
                'show' => ['true', self::PRIMARY], // we are inside, so there is something to show
                default => throw new ConvertError("unknown loop property \"$prop\""),
            };
        }
        $src = $this->closedLoops[$kind === 'section' ? 'section' : 'foreach'][$name] ?? null;
        if ($src !== null) { // after the loop
            $src = preg_match('~^\w+(\.\w+)*(\([^()]*\))?$~', $src) ? $src : "($src)";
            $isSection = $kind === 'section';
            if ($isSection && $prop === 'index' && str_starts_with($src, 'smarty_section(') && str_contains($src, ', {')) {
                throw new ConvertError("loop property \"$prop\" of \"$name\" is not available after the loop");
            }
            if ($isSection && $prop === 'loop') {
                return $this->closedLoops['sectionLoop'][$name];
            }
            switch ($prop) {
                case 'total': case 'rownum': return ["$src|length", self::PRIMARY];
                case 'iteration': return $isSection ? ["$src|length + 1", self::ADD] : ["$src|length", self::PRIMARY];
                case 'index': return $isSection ? ["$src|length", self::PRIMARY] : ["$src|length - 1", self::ADD];
                case 'first': return ["$src|length == 1", self::CMP];
                case 'show': case 'last': return ["$src|length > 0", self::CMP];
            }
            throw new ConvertError("loop property \"$prop\" of \"$name\" is not available after the loop");
        }
        $map = ['index' => 'index0', 'iteration' => 'index', 'rownum' => 'index', 'total' => 'length', 'first' => 'first', 'last' => 'last'];
        $me = preg_quote(basename($this->file), '~');
        if (!isset($map[$prop]) || !$this->project->isReadElsewhere('^(?=.*\binclude\b[^\n]*(?:' . $me . '|=\s*"?`?\$)).*\b(?:name|item)\s*=\s*["\']?' . $name . '\b|^(?=.*\binclude\b[^\n]*(?:' . $me . '|=\s*"?`?\$)).*\bas\s+(?:\$\w+\s*=>\s*)?\$' . $name . '\b', $this->file)) {
            $this->report('warn', "there is no loop \"$name\", Smarty prints nothing for its property \"$prop\"");

            return ['null', self::PRIMARY];
        }
        $this->report('warn', "no loop \"$name\" in this file, assuming the template is included from within the loop: loop.$map[$prop]");

        return ['loop.' . $map[$prop], self::PRIMARY];
    }

    // ---- assignments

    private function assigned(string $name): void
    {
        $this->top()->assigned[$name] = true;
        $this->top()->defined[$name] = true;
        unset($this->goneVars[$name]);
    }

    private function tagAssign(SmartyExpr $x): void
    {
        $a = $this->named($x->attributes());
        $var = $a['var'] ?? $a[0] ?? throw new ConvertError('{assign} without "var"');
        $value = $a['value'] ?? $a[isset($a['var']) ? 0 : 1] ?? throw new ConvertError('{assign} without "value"');
        $name = $this->literal($var);
        $this->assign($name !== null && preg_match('~^[A-Za-z_]\w*$~', $name) ? ['var', $name] : ['dynvar', $var], $value, $a);
    }

    private function assign(array $target, array $value, array $attrs = []): void
    {
        [$code, $name] = $this->assignCode($target, $value);
        $this->stmt($code);
        $this->export($name, $attrs);
    }

    private function export(?string $name, array $attrs): void
    {
        $scope = strtolower((string)$this->literal($attrs['scope'] ?? null));
        if (in_array($scope, ['', 'local', '1'], true) && !in_array(['bare', 'noscope'], $attrs, true)) {
            $scope = $this->project->includeScopes[basename($this->file)] ?? '';
        }
        if ($scope !== '' && $scope !== 'local' && $scope !== '1' && $name !== null) {
            $this->stmt('do smarty_export({' . $this->key($name) . ': ' . $this->vname($name) . '}' . ($scope === 'parent' ? ', _self' : '') . ')');
        }
    }

    /** @return array{string, ?string} the twig statement & the variable name */
    private function assignCode(array $target, array $value): array
    {
        $v = $this->c($value);
        $path = [];
        for ($t = $target; $t[0] === 'attr'; $t = $t[1]) {
            if ($t[3] === '->') {
                throw new ConvertError('assigning to object properties is not possible in Twig');
            }
            array_unshift($path, $t[2]);
        }
        if ($t[0] === 'dynvar') {
            if ($path) {
                throw new ConvertError('assignment to an element of a dynamic variable');
            }

            foreach ($this->loops as $f) {
                $f->x['dynamic'] = true;
            }

            return ['do smarty_assign(' . $this->c($t[1]) . ', ' . $v . ($this->loops ? ', _self' : '') . ')', null];
        }
        if ($t[0] !== 'var' || $t[1] === 'smarty') {
            throw new ConvertError('unsupported assignment');
        }
        $read = $this->vname($t[1]);
        $name = $this->wname($t[1]);
        $isDefined = (bool)array_filter($this->stack, static fn (Frame $f) => isset($f->defined[$t[1]]));
        $this->assigned($t[1]);
        if (!$path) {
            if ($value[0] !== 'arr') {
                $this->notArray[$t[1]] = true;
            }

            return ["set $name = $v", $t[1]];
        }
        // |merge renumbers integer keys, so it's only used if there are none
        $hasIntKeys = isset($this->project->phpAssigned[$t[1]]) || preg_match('~\$' . $t[1] . '(\[\s*[^\]\s\'"]|\.[\d$])[^}|]*=(?![=>])|=>~', $this->src);
        if (count($path) === 1 && ($path[0] === null || $path[0][0] === 'str') && !$hasIntKeys && !isset($this->notArray[$t[1]])) {
            $old = $isDefined ? $read : "($read ?? " . ($path[0] === null ? '[]' : '{}') . ')';

            return ["set $name = $old|merge(" . ($path[0] === null ? "[$v]" : '{' . $this->key($path[0][1]) . ": $v}") . ')', $t[1]];
        }
        $keys = implode(', ', array_map(fn ($k) => $k === null ? 'null' : $this->c($k), $path));

        return ["set $name = smarty_array_set($read ?? [], [$keys], $v)", $t[1]];
    }

    private function tagAppend(SmartyExpr $x): void
    {
        $a = $this->named($x->attributes());
        $var = ['var', $this->varName($a['var'] ?? $a[0] ?? null, '{append var=}')];
        $this->assign(['attr', $var, $a['index'] ?? null, '['], $a['value'] ?? $a[1] ?? throw new ConvertError('{append} without "value"'), $a);
    }

    private function tagCapture(SmartyExpr $x): void
    {
        $a = $this->named($x->attributes());
        $f = $this->push('capture');
        $f->x = ['names' => [], 'append' => isset($a['append']) ? $this->varName($a['append'], '{capture append=}') : null];
        $name = $a['name'] ?? $a[0] ?? null;
        if (isset($a['assign'])) {
            $f->x['names'][] = $this->varName($a['assign'], '{capture assign=}');
        }
        if ($name !== null || !$f->x['names']) {
            $name = $name === null ? 'default' : ($this->literal($name) ?? throw new ConvertError('dynamic {capture name=}'));
            if (!$f->x['names'] || preg_match('~smarty\.capture\.' . preg_quote($name, '~') . '\b~', $this->project->allTemplates)) {
                $f->x['names'][] = 'capture_' . preg_replace('~\W~', '_', $name);
            }
        }
    }

    // ---- includes, inheritance

    private function tagInclude(SmartyExpr $x): void
    {
        $a = $this->named($x->attributes());
        $file = $a['file'] ?? $a[0] ?? throw new ConvertError('{include} without "file"');
        $vars = [];
        foreach ($a as $k => $v) {
            if (is_string($k) && !in_array($k, ['file', 'assign', 'scope', 'cache_lifetime', 'compile_id', 'cache_id', 'caching', 'nocache', 'inline'], true)) {
                $vars[] = [$k, $v];
            }
        }
        if (($a['inline'] ?? null) !== null || isset($a['cache_lifetime']) || isset($a['caching'])) {
            $this->report('info', 'dropped the caching attributes of {include}');
        }
        $name = $this->literal($file);
        if ($name !== null && preg_match('~^(?:string|eval):(.*)$~s', $name, $m)) {
            $this->inlineString($m[1], $vars, isset($a['assign']) ? $this->varName($a['assign'], '{include assign=}') : null);
            $this->eatsNewline = true;

            return;
        }
        if ($name !== null && !isset($a['assign']) && (!$this->isChild || array_filter($this->stack, static fn (Frame $f) => $f->tag === 'block'))
            && ($inline = $this->project->includeWithOverriddenBlocks($this->file, $name)) !== null) {
            $this->inlineInclude($inline, $vars);

            return;
        }
        if ($name === null && ($other = $this->project->hasOverriddenIncludes()) !== null) {
            $this->report('warn', "dynamic {include}: if that's a template with {block}s which are overridden, like $other, Twig prints the original blocks. Please write down the possible names: {if \$x == 'a'}{include 'a.tpl'}{/if}");
        }
        $isScoped = !in_array($this->literal($a['scope'] ?? null), [null, 'local'], true);
        $exports = $isScoped || $this->project->exportsVariables($name);
        $dropsExports = !$exports && $name !== null && isset($this->project->includeScopes[basename($name)]); // included with a scope somewhere else
        $dropsExports && $this->stmt('do smarty_import_start()');
        $leaksConfig = $this->project->leaksConfig($name);
        $leaksConfig && $this->stmt('do smarty_config_save()');
        $this->includeCode($this->templateName($file), $vars, isset($a['assign']) ? $this->varName($a['assign'], '{include assign=}') : null);
        $leaksConfig && $this->stmt('do smarty_config_restore()');
        if ($isScoped && $name === null) {
            $this->report('warn', 'dynamic {include} with a scope: please add this scope to the {assign}s in the included templates');
        }
        if ($dropsExports) {
            $this->stmt('do smarty_import(_self, false)');
        } elseif ($exports) {
            $this->stmt('do smarty_import(_self)');
            foreach ($this->project->exportedNames as $name) {
                $this->top()->assigned[$name] = true;
            }
        }
    }

    /** {include file='string:Hello {$name}'} {eval var='Hello {$name}'} */
    private function inlineString(string $source, array $vars, ?string $assign): void
    {
        $strip = $this->strip;
        $this->strip = 0;
        $f = $this->push('sub');
        $strip && $this->mark('nostrip', true);
        $this->run($this->scan->tokenize($source));
        if ($this->top() !== $f) {
            throw new ConvertError('unclosed tag inside of a string');
        }
        $strip && $this->mark('endnostrip');
        array_pop($this->stack);
        $this->strip = $strip;
        if ($vars) {
            array_unshift($f->items, ['c', '{% with ' . $this->hash($vars) . ' %}', 'tag', false]);
            $f->items[] = ['c', '{% endwith %}', 'tag', false];
        }
        if ($assign !== null) {
            array_unshift($f->items, ['c', '{% set ' . $this->wname($assign) . ' %}', 'tag', false]);
            $f->items[] = ['c', '{% endset %}', 'tag', false];
        }
        $this->add(['g', $f]);
        if ($assign !== null) {
            $this->capturedVar($assign);
        }
    }

    private function includeCode(string $template, array|string $vars, ?string $assign, bool $isFunction = false): void
    {
        $vars = is_array($vars) ? ($vars ? $this->hash($vars) : '') : $vars;
        if ($isFunction && $assign === null) { // the function keeps a newline after the tag, exactly like Smarty
            $this->add(['c', "{{ include($template" . ($vars !== '' ? ", $vars" : '') . ') }}', 'out', false]);

            return;
        }
        $code = "include $template" . ($vars !== '' ? " with $vars" : '');
        if ($assign !== null) {
            $this->add(['c', '{% set ' . $this->wname($assign) . " %}{% $code %}{% endset %}", 'stmt', $isFunction]);
            $this->assigned($assign);
            $this->notArray[$assign] = true;
            $this->needsString($assign) && $this->add(['c', '{% set ' . $this->wname($assign) . ' = ' . $this->vname($assign) . " ~ '' %}", 'stmt', $isFunction]);
        } else {
            $this->add(['c', "{% $code %}", 'out', false]);
        }
    }

    private function templateName(array $ast): string
    {
        if ($ast[0] === 'bare') {
            $ast = ['str', $ast[1]];
        }
        if ($ast[0] === 'dq') { // file names don't need to be escaped
            $ast[1] = array_map(fn ($p) => is_array($p) && $p[0] === 'esc' ? $this->modify($p[1], $this->project->defaultModifiers[0]) : $p, $ast[1]);
        }
        if ($ast[0] === 'str') {
            return $this->str($this->mapTemplate($ast[1], true));
        }
        if ($ast[0] === 'mod' && $ast[1] === 'cat' && ($ast[3][array_key_last($ast[3])][0] ?? '') === 'str') { // $foo|cat:'.tpl'
            $last = array_key_last($ast[3]);
            $ast[3][$last][1] = $this->project->mapExtension($ast[3][$last][1]);
        }
        $first = &$ast;
        while ($first[0] === 'mod') { // './'|cat:$foo
            $first = &$first[2];
        }
        if ($first[0] === 'dq') {
            $first = &$first[1][0];
        } elseif ($first[0] === 'str') {
            $first = &$first[1];
        }
        if (is_string($first) && preg_match('~^(?:file:)?(\.\.?/(?:.*/)?)([^/]*)$~s', $first, $m)) { // "./$foo.tpl"
            $first = substr($this->project->resolveRelative($this->file, $m[1] . 'x'), 0, -1) . $m[2];
        }
        unset($first);
        if ($ast[0] === 'dq') {
            if (is_string($ast[1][0] ?? null)) {
                if (preg_match('~^(string|eval):~', $ast[1][0], $m)) {
                    $this->report('warn', "{$m[1]}: templates are compiled at runtime - the content has to be Twig code now");
                    $ast[1][0] = substr($ast[1][0], strlen($m[0]));

                    return 'template_from_string(' . $this->c(['dq', $ast[1]]) . ')';
                }
                $ast[1][0] = preg_replace('~^file:~', '', $ast[1][0]);
            }
            $last = array_key_last($ast[1]);
            if (is_string($ast[1][$last])) {
                $ast[1][$last] = $this->project->mapExtension($ast[1][$last]);
            }
        }
        [$code, $prec] = $this->e($ast);

        return $prec < self::PRIMARY && $prec !== self::CONCAT ? "($code)" : $code;
    }

    private function mapTemplate(string $name, bool $force = false): string
    {
        if ($force) {
            $name = preg_replace('~^file:~', '', $name);
            if (preg_match('~^\[(\w+)\](.*)$~', $name, $m)) {
                $name = '@' . (ctype_digit($m[1]) ? 'dir' : '') . $m[1] . '/' . $m[2];
            } elseif (preg_match('~^\.\.?/~', $name)) {
                $name = $this->project->resolveRelative($this->file, $name);
            } elseif (preg_match('~^(\w{2,}):~', $name, $m)) {
                $this->report('warn', "template resource \"$m[1]:\" needs a custom Twig loader");
            }

            return $this->project->mapExtension($name);
        }

        return $this->project->isTemplate($name) ? $this->project->mapExtension($name) : $name;
    }

    private function tagExtends(SmartyExpr $x): void
    {
        $a = $this->named($x->attributes());
        $this->isChild = true;
        $this->mark('extends ' . $this->templateName($a['file'] ?? $a[0] ?? throw new ConvertError('{extends} without "file"')));
    }

    private function tagBlock(SmartyExpr $x): void
    {
        $a = $this->named($x->attributes());
        $name = $this->literal($a['name'] ?? $a[0] ?? null) ?? throw new ConvertError('dynamic block names are not possible in Twig');
        $flags = array_map(fn ($v) => $this->literal($v), array_filter($a, 'is_int', ARRAY_FILTER_USE_KEY));
        $isOverriding = $this->isChild && !$this->inBlock();
        $f = $this->push('block');
        $id = $this->project->blockName($name);
        $level = $isOverriding ? $this->project->blockLevel($this->file, $name) : 1;
        $f->x = ['name' => $level > 1 ? $this->project->innerBlockName($id, $level) : $id, 'child' => false, 'pre' => [], 'assign' => isset($a['assign']) ? $this->varName($a['assign'], 'assign=') : null];
        $f->x['mode'] = trim((in_array('append', $flags, true) || isset($a['append']) ? 'append' : '') . (in_array('prepend', $flags, true) || isset($a['prepend']) ? ' prepend' : ''));
        if ($f->x['mode'] !== '' && !$this->isChild) {
            $this->report('info', "{block name=$name {$f->x['mode']}} in a template without {extends}: there is nothing to {$f->x['mode']} to");
            $f->x['mode'] = '';
        }
        $f->x['hide'] = in_array('hide', $flags, true) || isset($a['hide']);
        // the next template with this block doesn't replace all of it, see Project::blockLevel()
        $f->x['inner'] = $isOverriding && $this->project->isOverridden($this->file, $name) ? $this->project->innerBlockName($id, $level + 1) : null;
        $f->x['overriding'] = $isOverriding;
        $this->mark('block ' . $f->x['name'], true); // Smarty keeps the newline after {block}
        if ($f->x['mode'] === 'append') {
            $this->add(['c', '{{ parent() }}', 'out', false]);
            $this->blockImport($f->x['name']);
        }
        $f->x['start'] = count($f->items);
        if ($f->x['assign'] !== null) {
            $this->mark('set ' . $this->wname($f->x['assign']), true);
        }
    }

    /** Twig has no $smarty.block.child, but the block can simply start where the child is supposed to go. */
    private function blockChild(): void
    {
        for ($i = count($this->stack) - 1; $i > 0 && $this->stack[$i]->tag !== 'block'; --$i);
        $f = $this->stack[$i];
        if ($f->tag !== 'block') {
            throw new ConvertError('$smarty.block.child outside of a {block}');
        }
        $f->x['child'] = true;
        $name = $f->x['overriding'] ?? false ? $f->x['inner'] : $f->x['name'];
        if ($name === null) {
            $this->report('info', "no template overrides the {block} \"{$f->x['name']}\" of this one, so there is no \$smarty.block.child");

            return;
        }
        if (!isset($this->childBlocks[$name])) {
            $this->childBlocks[$name] = true;
            $this->mark("block $name %}{% endblock", !isset($this->project->blockVars[$name])); // Smarty keeps the newline
        } else { // Twig allows only one block with this name
            $this->add(['c', "{{ block('$name') }}", 'out', false]);
        }
        $this->blockImport($name, true);
    }

    private function inBlock(int $skip = 0): bool
    {
        return array_filter(array_slice($this->stack, 0, count($this->stack) - $skip), static fn (Frame $s) => $s->tag === 'block') !== [];
    }

    /** Smarty has one scope for the whole template, Twig has one for each block: take the variables out of it, if somebody needs them. */
    private function blockExport(Frame $f): void
    {
        $isChild = $this->isChild && !$this->inBlock(1); // then the order of the blocks depends on the parent
        $region = $isChild ? substr($this->src, 0, $f->pos) . "\n" . substr($this->src, $this->end) : substr($this->src, $this->loops ? $this->loops[0]->pos : $this->end);
        $vars = [];
        foreach (array_keys($f->assigned) as $name) {
            if ($this->isUsed($name, $region) || $this->project->isReadInFamily($this->variableRegex($name), $this->file)) {
                $vars[] = $this->key($name) . ': ' . $this->wname($name) . (isset($f->defined[$name]) ? '' : ' ?? null');
            }
        }
        if ($vars) {
            $this->project->blockVars[$f->x['name']] = true;
            $this->stmt("do smarty_block_vars('{$f->x['name']}', {" . implode(', ', $vars) . '})');
        }
    }

    private function blockImport(string $name, bool $keepNewline = false): void
    {
        if (isset($this->project->blockVars[$name])) {
            $this->add(['c', "{% do smarty_block_vars('$name') %}", 'stmt', $keepNewline]);
        }
    }

    // ---- {function}

    private function tagFunction(SmartyExpr $x): void
    {
        $a = $this->named($x->attributes());
        $name = $this->literal($a['name'] ?? $a[0] ?? null) ?? throw new ConvertError('dynamic {function} name');
        $f = $this->push('function');
        $f->x = ['name' => $name, 'loops' => $this->loops];
        $this->loops = [];
    }

    private function tagCall(SmartyExpr $x): void
    {
        $attrs = $x->attributes();
        $a = $this->named($attrs);
        $ast = $a['name'] ?? $a[0] ?? throw new ConvertError('{call} without "name"');
        $attrs = array_values(array_filter($attrs, static fn ($p) => $p[0] !== 'name' && $p[0] !== null));
        $name = $this->literal($ast);
        if ($name === null) {
            $attrs = array_values(array_filter($attrs, static fn ($p) => $p[0] !== 'assign'));
            $assign = isset($a['assign']) ? $this->varName($a['assign'], 'assign=') : null;
            $defaults = [];
            foreach (array_keys($this->project->functions) as $fn) {
                $defaults[] = [$fn, $this->project->functionFor($fn, $this->file)['defaults']];
            }
            $defaults = array_filter($defaults, static fn ($d) => $d[1] !== []);
            $vars = $attrs ? $this->hash($attrs) : '';
            if (count($defaults) > 5) {
                $this->report('warn', 'dynamic {call}: default values of the {function} are not passed');
            } elseif ($defaults) { // include("_functions/#{name}.twig", {a: {level: 0}, b: {x: 1}}[name] ?? {})
                $vars = '({' . implode(', ', array_map(fn ($d) => $this->key($d[0]) . ': ' . $this->hash(array_map(null, array_map('strval', array_keys($d[1])), array_values($d[1]))), $defaults)) . '}[' . $this->c($ast) . '] ?? {})' . ($attrs ? "|merge($vars)" : '');
            }
            $this->includeCode($this->c(['dq', ['_functions/', $ast, $this->project->ext]]), $vars, $assign, true);
        } else {
            isset($this->project->functions[$name]) || throw new ConvertError("unknown template function \"$name\"");
            $this->callTemplateFunction($name, $attrs);
        }
    }

    private function callTemplateFunction(string $name, array $attrs): void
    {
        $fn = $this->project->functionFor($name, $this->file);
        $vars = $fn['defaults']; // they win against variables of the same name in the caller's scope
        $assign = null;
        foreach ($attrs as [$k, $v]) {
            if ($k === 'assign') {
                $assign = $this->varName($v, 'assign=');
            } elseif ($k !== null) {
                $vars[$k] = $v;
            }
        }
        $this->includeCode($this->str($fn['partial']), array_map(null, array_map('strval', array_keys($vars)), array_values($vars)), $assign, true);
    }

    // ---- everything else

    private function tagStrip(SmartyExpr $x): void
    {
        $outer = null;
        for ($i = count($this->stack) - 1; $i > 0 && !$outer && !in_array($this->stack[$i]->tag, ['block', 'function', 'sub'], true); --$i) {
            $outer = $this->stack[$i]->tag === 'strip' ? $this->stack[$i] : null;
        }
        $isOpen = $outer && !isset($outer->x['ended']) && !isset($outer->x['endedInside']);
        $direct = $outer === $this->top();
        $this->push('strip')->x = ['outer' => $isOpen ? $outer : null, 'direct' => $direct, 'stripEnded' => $this->stripEnded];
        $this->stripEnded = false;
        $this->mark('strip');
        ++$this->strip;
    }

    private function tagNocache(SmartyExpr $x): void
    {
        $this->push('nocache');
    }

    private function tagLdelim(SmartyExpr $x): void
    {
        $this->add(['t', $this->scan->l, false, $this->strip > 0]);
    }

    private function tagMakeNocache(SmartyExpr $x): void
    {
        // there is no cache
    }

    private function tagRdelim(SmartyExpr $x): void
    {
        $this->add(['t', $this->scan->r, false, $this->strip > 0]);
    }

    private function tagConfigLoad(SmartyExpr $x): void
    {
        $a = $this->named($this->withoutNocache($x->attributes()), ['file', 'section']);
        $file = $a['file'] ?? throw new ConvertError('{config_load} without "file"');
        $scope = match ($this->literal($a['scope'] ?? null)) {
            'parent', 'tpl_root' => 'parent',
            'root', 'smarty', 'global' => 'global',
            default => null,
        };
        $isLocal = $scope === null && isset($this->project->localConfig[basename($this->file)]);
        $this->hasLocalConfig = $this->hasLocalConfig || ($isLocal && !$this->isChild); // with {extends}: see Project::leaksConfig()
        $this->mark('do smarty_config_load(' . $this->c($file) . (isset($a['section']) ? ', ' . $this->c($a['section']) : ($scope ? ', null' : '')) . ($scope ? ", '$scope'" : '') . ')', true);
    }

    private function tagDebug(SmartyExpr $x): void
    {
        $this->add(['c', '{{ dump() }}', 'out', false]);
        $this->report('warn', '{debug} became {{ dump() }}, which only prints something if the debug option of Twig is enabled');
    }

    private function tagEval(SmartyExpr $x): void
    {
        $a = $this->named($x->attributes());
        if (($a['var'] ?? $a[0] ?? ['?'])[0] === 'str') {
            $this->inlineString(($a['var'] ?? $a[0])[1], [], isset($a['assign']) ? $this->varName($a['assign'], 'assign=') : null);
            $this->eatsNewline = !isset($a['assign']);

            return;
        }
        $this->report('warn', '{eval}: the evaluated content has to be Twig code now');
        $code = 'template_from_string(' . $this->c($a['var'] ?? $a[0] ?? throw new ConvertError('{eval} without "var"')) . ')';
        isset($a['assign']) ? $this->assign(['var', $this->varName($a['assign'], 'assign=')], ['raw', "include($code)", self::PRIMARY]) : $this->add(['c', "{% include $code %}", 'out', false]);
    }

    private function tagInsert(SmartyExpr $x): void
    {
        $attrs = $x->attributes();
        $name = $this->named($attrs, ['name'])['name'] ?? throw new ConvertError('{insert} without "name"');
        $code = ['raw', 'smarty_insert(' . $this->c($name) . ', ' . $this->hash(array_filter($attrs, static fn ($a) => !in_array($a[0], ['name', 'assign', null], true))) . ')', self::PRIMARY];
        $assign = $this->named($attrs)['assign'] ?? null;
        $assign === null ? $this->out($code) : $this->assign(['var', $this->varName($assign, 'assign=')], $code);
    }

    private function tagIncludePhp(SmartyExpr $x): void
    {
        throw new ConvertError('{include_php} has to be moved into PHP code');
    }

    private function tagSetfilter(SmartyExpr $x): void
    {
        $this->push('setfilter')->x = ['filters' => $this->parse('|' . ltrim($x->s))->modifiers(['raw', '', self::PRIMARY])];
    }

    private function tagTextformat(SmartyExpr $x): void
    {
        $this->openBlockPlugin('textformat', 'textformat', $x->attributes());
    }

    private function tagMath(SmartyExpr $x): void
    {
        $attrs = $x->attributes();
        $a = $this->named($attrs);
        $eq = $this->literal($a['equation'] ?? null);
        if ($eq === null) {
            $this->out($this->pluginCall('math', $attrs));

            return;
        }
        // {math equation="x + y" x=1 y=$b}  =>  {{ 1 + b }}
        $ast = $this->parse(preg_replace_callback('~(?<![\w.$])[A-Za-z_]\w*(?!\w*\s*\()~', static fn ($m) => isset($a[$m[0]]) ? '$' . $m[0] : $m[0], $eq));
        $e = $ast->expr();
        $this->done($ast);
        $e = $this->substitute($e, array_diff_key($a, ['equation' => 1, 'format' => 1, 'assign' => 1]));
        if (isset($a['format'])) {
            $e = ['mod', 'string_format', $e, [$a['format']]];
        }
        if (!isset($a['assign'])) {
            $this->out($e);

            return;
        }
        $this->assign(['var', $this->varName($a['assign'], 'assign=')], $e);
        $items = &$this->top()->items;
        $items[array_key_last($items)][3] = true; // it's a plugin, so Smarty keeps the newline
    }

    private function substitute(array $ast, array $vars): array
    {
        if (($ast[0] ?? null) === 'var' && isset($vars[$ast[1]])) {
            return $vars[$ast[1]];
        }

        return array_map(fn ($n) => is_array($n) ? $this->substitute($n, $vars) : $n, $ast);
    }

    private function tagCycle(SmartyExpr $x): void
    {
        $attrs = $x->attributes();
        $a = $this->named($attrs);
        $values = $a['values'] ?? null;
        $top = $this->top();
        // {{ cycle([..], loop.index0) }} is only the same if there is exactly one unconditional {cycle} directly in the outermost loop
        $simple = array_diff_key($a, ['values' => 1, 'name' => 1, 'delimiter' => 1]) === [] && count($this->loops) === 1 && $top === $this->loops[0] && $top->tag !== 'while'
            && ($this->literal($values) !== null || ($values[0] ?? '') === 'arr') && preg_match_all('~' . preg_quote($this->scan->l, '~') . 'cycle\b~', $this->src) === 1 && !preg_match('~continue|' . preg_quote($this->scan->l, '~') . '\s*include\b~', $this->src); // an included {cycle} goes on with the same state
        if ($simple) {
            $list = $values[0] === 'arr' ? $values : ['arr', array_map(static fn ($v) => [null, ['str', $v]], explode($this->literal($a['delimiter'] ?? null) ?? ',', $this->literal($values)))];
            $this->out(['raw', 'cycle(' . $this->c($list) . ', loop.index0)', self::PRIMARY]);
        } else {
            $this->out($this->pluginCall('cycle', $attrs));
        }
    }

    // ---- plugins

    private function pluginCall(string $name, array $attrs): array
    {
        $attrs = $this->withoutNocache($attrs);
        $custom = isset($this->project->plugins['function'][$name]);
        $builtin = !$custom && ($name === 'cycle' || in_array($name, self::RUNTIME_FUNCTIONS, true));
        if (!$custom && !$builtin && $attrs && function_exists($name) && array_filter($attrs, static fn ($a) => $a[0] !== null) === []) { // {strlen ($x)}
            return ['func', $name, array_column($attrs, 1)];
        }
        if (!$custom && !$builtin) {
            $this->project->unknownPlugin('function', $name, $this->file, $this->line);
        }
        foreach ($attrs as [$k, $v]) {
            if ($k === 'assign' && ($var = $this->literal($v)) !== null) {
                $this->assigned($var); // done by the runtime
            }
        }
        $hash = $this->hash($attrs);
        if ($name === 'cycle' && $builtin) {
            return ['raw', "smarty_cycle($hash)", self::PRIMARY];
        }
        if ($custom && (in_array($name, self::TWIG_FUNCTIONS, true) || in_array($name, self::RUNTIME_FUNCTIONS, true) || str_starts_with($name, 'smarty_'))) {
            return ['raw', 'smarty_function(' . $this->str($name) . ($attrs ? ", $hash" : '') . ')', self::PRIMARY];
        }

        return ['raw', $name . '(' . ($attrs ? $hash : '') . ')', self::PRIMARY];
    }

    private function withoutNocache(array $attrs): array
    {
        return array_values(array_filter($attrs, static fn ($a) => $a !== [null, ['bare', 'nocache']]));
    }

    private function openBlockPlugin(string $tag, string $name, array $attrs): void
    {
        if ($name !== 'textformat' && !isset($this->project->plugins['block'][$name]) && !str_contains($name, '->')) {
            $this->project->unknownPlugin('block', $name, $this->file, $this->line);
        }
        $attrs = $this->withoutNocache($attrs);
        $hash = $attrs ? ' with ' . $this->hash($attrs) : '';
        $pre = $this->pre;
        $this->pre = [];
        foreach ($attrs as [$k, $v]) {
            if ($k === 'assign' && ($var = $this->literal($v)) !== null) {
                $this->assigned($var); // done by the plugin
            }
        }
        $this->push($tag)->x = ['close' => 'endsmarty_block', 'pre' => $pre];
        $this->mark('smarty_block ' . $this->str($name) . $hash);
    }

    // ---- closing tags

    private function close(string $tag): void
    {
        $f = $this->top();
        if ($f->tag === 'strip' && $tag !== 'strip' && ($this->stack[count($this->stack) - 2]->tag ?? '') === $tag) { // {if $a}{strip}..{/if}..{/strip}
            $this->close('strip');
            $this->close($tag);
            $this->tagStrip(new SmartyExpr('', $this->scan));

            return;
        }
        if ($tag === 'strip' && count($this->stack) === 1) {
            $this->report('warn', 'removed {/strip}, there is no {strip} in front of it (Smarty ignores it, too)');

            return;
        }
        if ($f->tag !== $tag || count($this->stack) === 1) {
            throw new ConvertError("{/$tag} doesn't match " . (count($this->stack) === 1 ? 'any open tag' : "the open {{$f->tag}} of line $f->line"));
        }
        $x = &$f->x;
        switch ($tag) {
            case 'if':
                $this->mark('endif');
                break;
            case 'foreach': case 'section': case 'for': case 'while':
                $this->mark('endfor', $tag === 'while'); // yes, Smarty keeps the newline after {/while}
                break;
            case 'strip':
                isset($x['ended']) && $this->mark('endnostrip', true);
                $this->mark('endstrip', true);
                --$this->strip;
                $this->stripEnded = $x['stripEnded'];
                if (isset($x['ended']) || isset($x['endedInside'])) {
                    $this->strip = ($x['ended'] ?? $x['endedInside']) - 1;
                }
                break;
            case 'capture':
                break;
            case 'nocache':
                break;
            case 'block':
                foreach ($this->goneVars as $n => $gone) {
                    $this->goneVars[$n]['block'] = $gone['block'] || $gone['pos'] > $f->pos;
                }
                if (($x['assign'] ?? null) !== null) { // {block name=foo assign=bar}
                    $this->mark('endset');
                    $this->capturedVar($x['assign']);
                }
                $this->blockExport($f);
                $inner = $x['inner'] ?? null;
                if ($x['mode'] !== '' && $inner !== null && !$x['child']) {
                    array_splice($f->items, $x['start'], 0, [['c', "{% block $inner %}", 'tag', true]]);
                    $this->mark('endblock');
                } elseif ($x['mode'] === '' || !$x['child']) {
                    $inner = null;
                }
                if (str_contains($x['mode'], 'prepend')) {
                    $content = array_slice($f->items, $x['start']);
                    $this->add(['c', '{{ parent() }}', 'out', false]);
                    if ($x['mode'] === 'append prepend') { // yes, before and after the parent
                        array_push($f->items, ...($inner !== null && !$x['child'] ? [['c', "{{ block('$inner') }}", 'out', false]] : $content));
                    }
                }
                $import = isset($this->project->blockVars[$x['name']]) && (!$this->isChild || $this->inBlock(1));
                $keepNewline = !$this->isChild || array_filter($this->stack, static fn (Frame $s) => $s->tag === 'block' && $s !== $f);
                $this->mark('endblock', $keepNewline && !$import); // Smarty keeps the newline after {/block}
                if ($x['overriding'] ?? false) {
                    if ($x['hide'] && $x['inner'] !== null && $x['child']) { // without a child it's the content of the parent
                        array_splice($f->items, 1, 0, [['c', "{% if block('$x[inner]') is not empty %}", 'tag', true]]);
                        array_splice($f->items, -1, 0, [['c', '{% else %}', 'tag', false], ['c', '{{ parent() }}', 'out', false], ['c', '{% endif %}', 'tag', false]]);
                    } elseif ($x['hide']) {
                        $this->report('info', "{block name=$x[name] hide}: removed, Smarty never shows it");
                        array_pop($this->stack);

                        return;
                    }
                } elseif ($x['child'] ?? false) {
                    $f->items[0][1] = ($x['hide'] ?? false) ? "{% if block('$x[name]') is not empty %}" : ''; // see blockChild()
                    $f->items[array_key_last($f->items)][1] = ($x['hide'] ?? false) ? '{% endif %}' : '';
                } elseif ($x['hide'] ?? false) { // only shown if there is a child block, which replaces the content
                    $f->items = [$f->items[0], end($f->items)];
                    $this->report('info', "{block name=$x[name] hide}: removed the content, Smarty never shows it");
                }
                break;
            case 'function':
                break;
            default:
                if (($x['close'] ?? '') !== '') {
                    $this->mark($x['close']);
                }
        }
        array_pop($this->stack);

        if ($tag === 'function') {
            $this->loops = $x['loops'];
            $partial = isset($this->project->functions[$x['name']]) ? $this->project->functionFor($x['name'], $this->file)['partial'] : '_functions/' . $x['name'] . $this->project->ext;
            if ($this->strip > 0) { // {strip}{function name=foo}...{/function}{/strip}
                $f->items = [['c', '{% strip %}', 'tag', false], ...$f->items, ['c', '{% endstrip %}', 'tag', false]];
            }
            $this->project->addPartial($this->file, $partial, $this->render($f->items));

            return;
        }
        if (in_array($tag, ['foreach', 'section', 'for', 'while'], true)) {
            $this->closeLoop($f);
        }
        foreach ($f->assigned as $name => $_) {
            $this->top()->assigned[$name] = true;
            if (in_array($tag, ['strip', 'nocache', 'capture', 'setfilter'], true)) {
                $this->top()->defined[$name] = true;
            }
        }
        foreach ($x['pre'] ?? [] as $p) {
            $this->add($p);
        }
        if ($tag === 'capture') {
            $names = $x['names'];
            $first = array_shift($names) ?? 'capture_tmp';
            array_unshift($f->items, ['c', '{% set ' . $this->wname($first) . ' %}', 'tag', false]);
            $f->items[] = ['c', '{% endset %}', 'tag', false];
            $this->add(['g', $f]);
            $this->assigned($first);
            $this->notArray[$first] = true;
            $w = $this->wname($first);
            if (array_filter([$first, ...$names], fn ($n) => $this->needsString($n))) {
                $this->stmt("set $w = $w ~ ''");
            }
            foreach ($names as $n) {
                $this->stmt("set $n = $w");
                $this->assigned($n);
                $this->notArray[$n] = true;
            }
            foreach (array_intersect([$first, ...$names], array_keys($this->project->exportedCaptures[$this->file] ?? [])) as $n) {
                $this->stmt("do smarty_export({{$n}: $n}" . ($this->project->exportedCaptures[$this->file][$n] ? ', _self)' : ')'));
            }
            if ($x['append'] !== null) {
                $value = $this->project->autoescape === 'html' || $this->scan->modifiers ? ['raw', "$w ~ ''", self::CONCAT] : ['raw', $w, self::PRIMARY];
                $this->assign(['attr', ['var', $x['append']], null, '['], $value);
            }

            return;
        }
        $this->add(['g', $f]);
        if ($x['dynamic'] ?? false) { // {foreach ...}{assign var="foo_$i" value=1}{/foreach}{$foo_3}
            $this->stmt('do smarty_assigned(_self' . ($this->loops ? ', true' : '') . ')');
        }
        if ($tag === 'strip' && $x['outer']) { // {strip} in {strip}: it's only a flag in Smarty, so the first {/strip} ends both
            if ($x['direct']) {
                $this->mark('nostrip');
            } else { // {strip}{if $a}{strip}..{/strip}..{/if}..{/strip}
                $this->stripEnded = true;
            }
            $x['outer']->x[$x['direct'] ? 'ended' : 'endedInside'] = $this->strip;
            $this->strip = 0;
        }
        if ($tag === 'block' && $import) {
            $this->blockImport($x['name'], $keepNewline);
        }
        if ($x['isElseif'] ?? false) {
            $this->close('if');
        }
    }

    /** after {% set foo %}...{% endset %} */
    private function capturedVar(string $name): void
    {
        $this->assigned($name);
        $this->notArray[$name] = true;
        $this->needsString($name) && $this->stmt('set ' . $this->wname($name) . ' = ' . $this->vname($name) . " ~ ''");
    }

    /**
     * Captures are strings in Smarty, but Markup objects in Twig: they are never escaped, and "> 1", "+ 1", "=== 'a'", is_string() etc.
     * don't work. That doesn't matter if they are only printed.
     */
    private function needsString(string $name, array $seen = []): bool
    {
        if ($name === 'capture_default' || $name === 'capture_tmp' || isset($seen[$name])) {
            return false;
        }
        $key = 'string:' . $this->file . ':' . $name;
        if (isset($this->project->cache[$key])) {
            return $this->project->cache[$key];
        }
        [$l, $r] = [preg_quote($this->scan->l, '~'), preg_quote($this->scan->r, '~')];
        $src = str_contains($this->src, $this->scan->l . 'include') || $this->isChild || $seen ? $this->project->allTemplates : $this->src;
        $var = str_starts_with($name, 'capture_') ? '\$' . substr($this->variableRegex($name), 2) : $this->variableRegex($name);
        $html = $this->project->autoescape === 'html' || $this->scan->modifiers;
        $harmless = '~' . $l . '\s*' . $var . ($html ? '\s+nofilter' : '(?:\s+nofilter)?') . '\s*' . $r // {$x}
            . '|' . $l . '(?:else\s*)?if\s+(?:!\s*|not\s+)?(?:' . $var . '|(?:isset|empty)\(\s*' . $var . '\s*\))\s*' . $r // {if $x} {if !empty($x)}
            . '|' . $l . '\s*' . $var . '\s*=(?!=)~'; // {$x = 1}
        $result = preg_match_all("~$var~", $src) > preg_match_all($harmless, $src);
        if ($result && !$html) { // {include file=.. foo=$x}: does the template only print $foo?
            $include = '~' . $l . 'include\b(?:(?!' . $r . ').)*?\s(\w+)\s*=\s*["\']?' . $var . '["\']?(?=\s|' . $r . ')~s';
            $n = preg_match_all($include, $src, $m);
            if ($n && preg_match_all("~$var~", $src) === preg_match_all($harmless, $src) + $n) {
                $result = array_filter(array_unique($m[1]), fn ($n) => $this->needsString($n, $seen + [$name => true])) !== [];
            }
        }

        return $this->project->cache[$key] = $result;
    }

    /** Converts a piece of template code which is used as a string: "a{if $b}c{/if}" */
    private function captureString(string $source): string
    {
        $name = '_str' . ++$this->counter;
        $pre = $this->pre;
        $this->pre = [];
        [$strip, $stripEnded] = [$this->strip, $this->stripEnded];
        [$this->strip, $this->stripEnded] = [0, $strip > 0 || $stripEnded];
        $f = $this->push('sub');
        $inString = $this->inString;
        $this->inString = true;
        try {
            $this->run($this->scan->tokenize($source));
        } finally {
            $this->inString = $inString;
        }
        while ($this->top() !== $f && count($this->stack) > 1) {
            throw new ConvertError('unclosed tag inside of a string');
        }
        array_pop($this->stack);
        [$this->strip, $this->stripEnded] = [$strip, $stripEnded];
        $keep = static function (Frame $f) use (&$keep): void { // Smarty keeps the newline after every tag in a string
            foreach ($f->items as &$item) {
                $item[0] === 'g' ? $keep($item[1]) : ($item[0] === 'c' && $item[2] !== 'out' && $item[3] = true);
            }
        };
        $keep($f);
        array_unshift($f->items, ['c', "{% set $name %}", 'tag', true]);
        $f->items[] = ['c', '{% endset %}', 'tag', false];
        for ($i = 0; ($pre[$i][0] ?? '') === 'g'; ++$i);
        array_splice($pre, $i, 0, [['g', $f]]); // Smarty does it before the $i++ of the tag
        $this->pre = $pre;

        return $name;
    }

    // ================================================================================================== expressions

    private function c(array $ast): string
    {
        return $this->e($ast)[0];
    }

    /** with parentheses if it binds weaker than $min */
    /** ... of and, or, xor: only true or false matters */
    private function operand(array $ast, int $min): string
    {
        $this->isCondition = true;

        return $this->p($ast, $min);
    }

    private function p(array $ast, int $min): string
    {
        [$code, $prec] = $this->e($ast);

        return $prec < $min ? "($code)" : $code;
    }

    /**
     * @param bool $out the value gets printed, so false, null & '' are all the same
     * @return array{string, int} code & precedence
     */
    private function e(array $a, bool $out = false): array
    {
        $isCondition = $this->isCondition;
        $this->isCondition = false;
        switch ($a[0]) {
            case 'raw':
                return [$a[1], $a[2]];
            case 'num':
                return [$a[1], $a[1][0] === '-' ? 90 : self::PRIMARY];
            case 'const':
                return [$a[1], self::PRIMARY];
            case 'str':
                return [$this->str($this->mapTemplate($a[1])), self::PRIMARY];
            case 'bare':
                if ($this->project->isConstant($a[1])) {
                    return ['constant(' . $this->str($a[1]) . ')', self::PRIMARY];
                }
                if (preg_match('~^[A-Z][A-Z0-9]*_[A-Z0-9_]+$~', $a[1])) {
                    $this->report('warn', "$a[1] looks like a constant, but it isn't defined in this project - converted to a string");
                }

                return [$this->str($this->mapTemplate($a[1])), self::PRIMARY];
            case 'dq':
                return $this->concat($a[1]);
            case 'esc': // 'a'|cat:{$x}: nested tags are escaped, too, and have the default modifiers
                [$isRaw, $keepEscape] = [$this->isRaw, $this->keepEscape];
                [$x, $isEscaped] = $this->defaultModifiers($a[1]);
                [$this->isRaw, $this->keepEscape] = [false, $isEscaped];
                [$code, $prec] = $this->e($x);
                $isEscaped = $isEscaped || $this->isRaw || $this->project->autoescape !== 'html'
                    || (!$this->needsRaw($x) && ($x[0] !== 'mod' || $x[1] !== 'escape' || (!$this->isRawPossible() && !in_array($this->literal($x[3][0] ?? null), ['js', 'javascript'], true))));
                [$this->isRaw, $this->keepEscape] = [$isRaw, $keepEscape];

                return $isEscaped ? [$code, $prec] : [($prec < self::PRIMARY ? "($code)" : $code) . '|e', self::PRIMARY];
            case 'sub':
                return [$this->captureString($a[1]) . " ~ ''", self::CONCAT];
            case 'tag':
                return $this->tagValue($a[1]);
            case 'var':
                return $this->variable($a[1]);
            case 'dynvar':
                return ['_context[' . $this->c($a[1]) . ']', self::PRIMARY];
            case 'attr':
                return $this->attribute($a);
            case 'secidx':
                return $this->sectionIndex($a);
            case 'loopprop':
                return $this->loopProp('item', $a[1], $a[2]);
            case 'config':
                return $a[1][0] === 'str' ? ['smarty.config' . $this->member($a[1]), self::PRIMARY] : ['smarty.config[' . $this->c($a[1]) . ']', self::PRIMARY];
            case 'call':
                return [$this->p($a[1], self::PRIMARY) . ($a[2][0] === 'str' ? '.' . $a[2][1] : '.(' . $this->c($a[2]) . ')') . '(' . $this->argList($a[3]) . ')', self::PRIMARY];
            case 'func':
                return $this->func($a[1], $a[2], $out);
            case 'mod':
                return $this->modifier($a[1], $a[2], $a[3], $out);
            case 'static':
                return $this->staticCall($a);
            case 'not':
                return $this->not($a[1], $isCondition);
            case 'neg':
                return ['-' . $this->p($a[1], self::PRIMARY), 90];
            case 'cast':
                return match ($a[1]) {
                    'array' => ['smarty_to_array(' . $this->c($a[2]) . ')', self::PRIMARY],
                    'int', 'integer' => [$this->p($a[2], self::PRIMARY) . '|intval', self::PRIMARY],
                    'float', 'double', 'real' => [$this->p($a[2], self::PRIMARY) . '|floatval', self::PRIMARY],
                    'bool', 'boolean' => [$this->p($a[2], self::PRIMARY) . '|boolval', self::PRIMARY],
                    'string', 'binary' => [$this->p($a[2], self::PRIMARY) . '|strval', self::PRIMARY],
                    default => throw new ConvertError("($a[1]) casts are not supported"),
                };
            case 'tern':
                $this->isCondition = true;

                return [$this->p($a[1], self::OR) . ' ? ' . $this->p($a[2], self::OR) . ' : ' . $this->p($a[3], self::OR), self::LOW];
            case 'elvis':
                return [$this->p($a[1], self::OR) . ' ?: ' . $this->p($a[2], self::OR), self::LOW];
            case 'arr':
                return $this->arr($a[1]);
            case 'bin':
                return $this->binary($a[1], $a[2], $a[3]);
            case 'is':
                return $this->isTest($a);
            case 'inc': // used as a value: do it before & correct the result
                [, $var, $op, $prefix, $later, $isLazy] = $a;
                [$name] = $this->variable($var);
                if ($isLazy) { // {if $a && $i++}: Smarty does it only if $a is true
                    $name = $var === 'loop' ? $this->wname($var) : $this->renamed[$var] ?? $var;
                    if ($name !== $var || !in_array($var, self::RESERVED, true)) {
                        $this->top()->assigned[$var] = true;
                    }

                    return ['smarty_inc(' . $this->str($name) . ($op === '-' ? ', -1' : '') . ')' . ($prefix ? " $op 1" : ''), $prefix ? self::ADD : self::PRIMARY];
                }
                $this->pre[] = ['c', '{% set ' . $this->wname($var) . " = $name $op 1 %}", 'stmt', false];
                $this->assigned($var);
                $name = $this->vname($var);
                $diff = $later + ($prefix ? 0 : (int)"{$op}1");

                return $diff === 0 ? [$name, self::PRIMARY] : [$name . ($diff > 0 ? ' - ' : ' + ') . abs($diff), self::ADD];
        }
        throw new ConvertError("unsupported expression ($a[0])");
    }

    public function str(string $s): string
    {
        if (preg_match('~[\x00-\x1f]~', $s) && !preg_match('~[\x00-\x08\x0b\x0c\x0e-\x1f]~', $s)) {
            return '"' . strtr($s, ['\\' => '\\\\', '"' => '\\"', '#{' => '\\#{', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t']) . '"';
        }

        return "'" . strtr($s, ['\\' => '\\\\', "'" => "\\'"]) . "'";
    }

    private function concat(array $parts): array
    {
        if (count($parts) === 1) {
            return is_string($parts[0]) ? [$this->str($parts[0]), self::PRIMARY] : $this->e($parts[0]);
        }
        $last = array_key_last($parts);
        if (is_string($parts[$last]) && preg_match('~^[^\s"\'<>]*$~', $parts[$last]) && str_ends_with($parts[$last], $this->project->tplExt)) { // "foo/$bar.tpl"
            $parts[$last] = $this->project->mapExtension($parts[$last]);
        }
        $codes = array_map(fn ($p) => is_string($p) ? $p : $this->e($p), $parts);
        $complex = array_filter($codes, static fn ($c) => is_array($c) && preg_match('~["{}]~', $c[0]));
        if (count($parts) > 2 && !$complex) {
            $s = '';
            foreach ($codes as $c) {
                $s .= is_array($c) ? '#{' . $c[0] . '}' : substr($this->str("\n" . $c), 3, -1);
            }

            return ['"' . $s . '"', self::PRIMARY];
        }

        return [implode(' ~ ', array_map(fn ($c) => is_string($c) ? $this->str($c) : ($c[1] < self::PRIMARY ? "($c[0])" : $c[0]), $codes)), self::CONCAT];
    }

    /** {foo bar=1} used as a value */
    private function tagValue(string $source): array
    {
        $body = trim(substr($source, strlen($this->scan->l), -strlen($this->scan->r)));
        if (preg_match('~^([A-Za-z_]\w*)(.*)$~s', $body, $m) && !isset($this->project->functions[$m[1]]) && !method_exists($this, 'tag' . str_replace('_', '', ucwords($m[1], '_'))) && !$this->isBlockPlugin($m[1])) {
            if (trim($m[2]) === '' && $this->project->isConstant($m[1])) {
                return $this->e(['bare', $m[1]]);
            }
            $x = $this->parse($m[2]);
            $mods = $x->modifiers(['raw', '', self::PRIMARY]);

            return $this->e($this->replaceRaw($mods, $this->pluginCall($m[1], $x->attributes())));
        }

        return [$this->captureString($source) . " ~ ''", self::CONCAT];
    }

    // ---- variables

    private function vname(string $name): string
    {
        if (isset($this->renamed[$name])) {
            return $this->renamed[$name];
        }
        if ($name === 'loop') {
            return str_repeat('loop.parent.', count($this->loops)) . 'loop';
        }

        return in_array($name, self::RESERVED, true) ? "_context['$name']" : $name;
    }

    /** name for writing */
    private function wname(string $name): string
    {
        if (in_array($name, self::RESERVED, true) || $name === 'loop') {
            $this->renamed[$name] = $name . '_';
        }

        return $this->renamed[$name] ?? $name;
    }

    private function variable(string $name): array
    {
        if (array_filter($this->loops, static fn (Frame $f) => $name === $f->x['item'] || $name === $f->x['key'])) {
            // the current value
        } elseif (isset($this->goneVars[$name])) {
            $this->keepLoopVariable($name);
        }

        return [$this->vname($name), self::PRIMARY];
    }

    private function member(array $key): string
    {
        return $key[0] === 'str' && preg_match('~^[A-Za-z_]\w*$~', $key[1]) && !in_array($key[1], self::RESERVED, true) ? '.' . $key[1] : '[' . $this->c($key) . ']';
    }

    private function attribute(array $a): array
    {
        $path = [];
        for ($t = $a; $t[0] === 'attr' && $t[3] !== '->'; $t = $t[1]) {
            array_unshift($path, $t[2]);
        }
        if ($t === ['var', 'smarty']) {
            return $this->smartyVar($path);
        }
        [, $base, $key, $kind] = $a;
        if ($key === null) {
            throw new ConvertError('[] is only allowed in assignments');
        }
        if ($this->hasLazyInc($a)) { // Twig evaluates x[..] twice in x[..] ?? null
            for ($keys = [], $t = $a; $t[0] === 'attr' && $this->hasLazyInc($t); $t = $t[1]) {
                array_unshift($keys, $this->c($t[2] ?? ['const', 'null']));
            }

            return ['smarty_array_get(' . $this->orNull($t) . ', [' . implode(', ', $keys) . '])', self::PRIMARY];
        }
        $b = $this->p($base, self::PRIMARY);
        if ($kind === '->') {
            return [$b . ($key[0] === 'str' ? '.' . $key[1] : '.(' . $this->c($key) . ')'), self::PRIMARY];
        }
        if ($key[0] === 'secidx' && $key[2] === null) {
            foreach ($this->loops as $f) {
                if ($f->x['kind'] === 'section' && $f->x['name'] === $key[1] && $f->x['src'] === $b) {
                    $f->x['array'] = true;
                }
            }
        }

        return [$b . $this->member($key), self::PRIMARY];
    }

    private function sectionIndex(array $a): array
    {
        [, $name, $prop] = $a;
        foreach ($this->loops as $f) {
            if ($f->x['kind'] === 'section' && $f->x['name'] === $name) {
                return $this->loopProp('section', $name, $prop ?? 'index');
            }
        }
        if ($prop !== null) {
            return $this->loopProp('section', $name, $prop);
        }
        if ($this->project->isConstant($name)) {
            return ["constant('$name')", self::PRIMARY];
        }
        $this->report('warn', "[$name]: there is no {section name=$name} in this file, assuming the template is included from within the section");

        return [$this->vname($name), self::PRIMARY];
    }

    /** $smarty.foo.bar */
    private function smartyVar(array $path): array
    {
        $keys = array_map(static fn ($k) => $k !== null && in_array($k[0], ['str', 'num'], true) ? $k[1] : null, $path);
        $rest = fn (int $n) => implode('', array_map(fn ($k) => $this->member($k), array_slice($path, $n)));
        switch (strtolower((string)($keys[0] ?? ''))) {
            case 'now':
                return ["'now'|date('U')", self::PRIMARY];
            case 'const':
                $code = 'constant(' . $this->c($path[1]) . ')';
                if (($const = $this->literal($path[1])) === null || !$this->project->isConstant($const)) { // null in Smarty, an exception in Twig
                    return isset($path[2]) ? ["($code ?? null)" . $rest(2), self::PRIMARY] : ["$code ?? null", self::LOW];
                }

                return [$code . $rest(2), self::PRIMARY];
            case 'capture':
                if (!isset($path[1])) {
                    throw new ConvertError('$smarty.capture as a whole is not available');
                }

                return $keys[1] === null ? ["_context['capture_' ~ " . $this->p($path[1], self::PRIMARY) . ']' . $rest(2), self::PRIMARY] : ['capture_' . preg_replace('~\W~', '_', $keys[1]) . $rest(2), self::PRIMARY];
            case 'foreach': case 'section':
                if (($keys[1] ?? null) === null || ($keys[2] ?? null) === null) {
                    throw new ConvertError('dynamic loop properties are not supported');
                }

                return $this->loopProp($keys[0], $keys[1], $keys[2]);
            case 'block':
                if (($keys[1] ?? '') === 'parent' && !$this->isChild) {
                    throw new ConvertError('$smarty.block.parent in a template without {extends}: if the PHP code adds the parent ("extends:a.tpl|b.tpl"), this file needs an {% extends %}');
                }

                return ($keys[1] ?? '') === 'parent' ? ['parent()', self::PRIMARY] : throw new ConvertError('$smarty.block.child inside of an expression');
            case 'template':
                return ['_self|basename', self::PRIMARY];
            case 'ldelim':
                return [$this->str($this->scan->l), self::PRIMARY];
            case 'rdelim':
                return [$this->str($this->scan->r), self::PRIMARY];
            case 'get': case 'post': case 'request': case 'cookies': case 'server': case 'env': case 'session': case 'files': case 'config': case 'version':
                return ['smarty' . $rest(0), self::PRIMARY];
        }
        if ($keys[0] === 'local' && isset($keys[1])) { // only in the Smarty of LiveStreet: variables of this template
            return [$this->vname($keys[1]) . $rest(2), self::PRIMARY];
        }
        throw new ConvertError('$smarty.' . ($keys[0] ?? '') . ' has no Twig equivalent');
    }

    // ---- operators

    private function not(array $x, bool $isCondition = false): array
    {
        if ($x[0] === 'is') {
            $x[2] = !$x[2];

            return $this->e($x);
        }
        if ($x[0] === 'func' && in_array(strtolower($x[1]), ['isset', 'is_null', 'empty', 'in_array'], true)) {
            $name = strtolower($x[1]);
            if ($name === 'in_array' && count($x[2]) >= 2) {
                return [$this->p($x[2][0], self::ADD) . ' not in ' . $this->p($x[2][1], self::ADD), self::CMP];
            }
            if ($name === 'empty' && !$isCondition) {
                return [$this->orNull($x[2][0]) . ' ? true : false', self::LOW];
            }
            if ($name === 'empty') {
                return [$this->isSafe($x[2][0]) ? $this->c($x[2][0]) : $this->c($x[2][0]) . ' ?? null', $this->isSafe($x[2][0]) ? self::PRIMARY : self::LOW];
            }
            if (count($x[2]) === 1) {
                return [$this->orNull($x[2][0]) . ' is ' . ($name === 'isset' ? 'null' : 'not null'), self::CMP];
            }
        }

        return ['not ' . $this->p($x, self::PRIMARY), self::NOT];
    }

    /** can't be undefined, so no "?? null" necessary */
    private function isSafe(array $ast): bool
    {
        return !in_array($ast[0], ['var', 'attr', 'dynvar'], true) || $this->hasLazyInc($ast);
    }

    /** is there a smarty_inc() in it? It must not be evaluated twice, and only if Smarty does it, too */
    private function hasLazyInc(array $ast): bool
    {
        return ($ast[0] === 'inc' && ($ast[5] ?? false) === true) || array_filter($ast, fn ($x) => is_array($x) && $x && $this->hasLazyInc($x));
    }

    private function orNull(array $ast): string
    {
        return $this->isSafe($ast) ? $this->p($ast, self::PRIMARY) : '(' . $this->c($ast) . ' ?? null)';
    }

    private function binary(string $op, array $l, array $r): array
    {
        if (in_array($op, ['==', '!=', '<>', '===', '!=='], true)) { // {if "$foo" == "bar"}: the cast to string is important if $foo is true
            $cast = fn (array $x, array $other) => $x[0] === 'dq' && count($x[1]) === 1 && is_array($x[1][0]) && $other !== ['str', ''] ? ['raw', $this->p($x[1][0], self::CONCAT) . " ~ ''", self::CONCAT] : $x;
            [$l, $r] = [$cast($l, $r), $cast($r, $l)];
        }
        switch ($op) {
            case '&&':
                return [$this->operand($l, self::AND) . ' and ' . $this->operand($r, self::AND), self::AND];
            case '||':
                return [$this->operand($l, self::OR) . ' or ' . $this->operand($r, self::OR), self::OR];
            case 'xor':
                return [$this->operand($l, self::PRIMARY) . ' xor ' . $this->operand($r, self::PRIMARY), self::LOW];
            case '??':
                return [$this->p($l, self::PRIMARY) . ' ?? ' . $this->p($r, self::PRIMARY), self::LOW];
            case '===': case '!==':
                return [$this->p($l, self::PRIMARY) . ' is ' . ($op === '!==' ? 'not ' : '') . 'same as(' . $this->c($r) . ')', self::CMP];
            case '==': case '!=': case '<>': case '<': case '>': case '<=': case '>=': case '<=>': case 'matches':
                return [$this->p($l, self::CMP + 1) . ' ' . ($op === '<>' ? '!=' : $op) . ' ' . $this->p($r, self::CMP + 1), self::CMP];
            case '+': case '-':
                return [$this->p($l, self::ADD) . " $op " . $this->p($r, self::ADD + 1), self::ADD];
            case '*': case '/': case '%':
                return [$this->p($l, self::MUL) . " $op " . $this->p($r, self::MUL + 1), self::MUL];
            case '**':
                return [$this->p($l, self::PRIMARY) . ' ** ' . $this->p($r, self::PRIMARY), 90];
            case '&': case '^':
                return [$this->p($l, self::PRIMARY) . ($op === '&' ? ' b-and ' : ' b-xor ') . $this->p($r, self::PRIMARY), self::LOW];
            case '<<':
                return [$this->p($l, self::PRIMARY) . ' * 2 ** ' . $this->p($r, self::PRIMARY), self::MUL];
            case '>>':
                return [$this->p($l, self::PRIMARY) . ' // 2 ** ' . $this->p($r, self::PRIMARY), self::MUL];
        }
        throw new ConvertError("unsupported operator $op");
    }

    private function isTest(array $a): array
    {
        [, $test, $neg, $l, $r] = $a;
        $is = $neg ? ' is not ' : ' is ';

        return match ($test) {
            'odd', 'even' => [$this->p($l, self::PRIMARY) . $is . $test, self::CMP],
            'odd by', 'even by' => ['(' . $this->p($l, self::PRIMARY) . ' // ' . $this->p($r, self::PRIMARY) . ')' . $is . substr($test, 0, -3), self::CMP],
            'div by' => [$this->p($l, self::PRIMARY) . $is . 'divisible by(' . $this->c($r) . ')', self::CMP],
            'in' => [$this->p($l, self::ADD) . ($neg ? ' not in ' : ' in ') . $this->p($r, self::ADD), self::CMP],
            'instanceof' => ['smarty_instanceof(' . $this->c($l) . ', ' . $this->c($r) . ')', self::PRIMARY],
        };
    }

    private function arr(array $items): array
    {
        $isList = array_filter($items, static fn ($i) => $i[0] !== null) === [];
        $next = 0;
        $out = [];
        foreach ($items as [$k, $v]) {
            $v = $this->c($v);
            if ($isList) {
                $out[] = $v;
                continue;
            }
            if ($k === null) {
                $k = ['num', (string)$next++];
            } elseif ($k[0] === 'num') {
                $next = max($next, (int)$k[1] + 1);
            }
            $k = $k[0] === 'bare' && !$this->project->isConstant($k[1]) ? ['str', $k[1]] : $k;
            $out[] = match (true) {
                $k[0] === 'str' => $this->key($k[1]),
                $k[0] === 'num' && $k[1][0] !== '-' => $k[1],
                default => '(' . $this->c($k) . ')',
            } . ': ' . $v;
        }

        return [$isList ? '[' . implode(', ', $out) . ']' : '{' . implode(', ', $out) . '}', self::PRIMARY];
    }

    private function staticCall(array $a): array
    {
        [, $class, $member, $args] = $a;
        if (is_array($class)) { // $smarty.const.Foo::BAR or $class::BAR
            if ($class[0] === 'attr' && $class[1] === ['attr', ['var', 'smarty'], ['str', 'const'], '.'] && $class[2][0] === 'str') {
                return ['constant(' . $this->str($class[2][1] . '::' . $member) . ')', self::PRIMARY];
            }
            if ($args === null && $member[0] !== '$') {
                return ["smarty_constant('$member', " . $this->c($class) . ')', self::PRIMARY];
            }

            return ['smarty_static(' . $this->staticMember($member, $args) . ', [' . $this->argList($args ?? []) . '], ' . $this->c($class) . ')', self::PRIMARY];
        }
        if ($args === null && $member === 'class') { // Foo::class
            return [$this->str(ltrim($class, '\\')), self::PRIMARY];
        }
        if ($args === null && $member[0] !== '$') {
            return [(isset($this->project->registeredClasses[$class]) ? 'smarty_constant(' : 'constant(') . $this->str("$class::$member") . ')', self::PRIMARY];
        }

        return ['smarty_static(' . $this->staticMember($member, $args, "$class::") . ($args ? ', [' . $this->argList($args) . ']' : '') . ')', self::PRIMARY];
    }

    /** {Foo::bar()}, {Foo::$bar} or {Foo::$bar()}: only the last one is a variable of the template */
    private function staticMember(string $member, ?array $args, string $class = ''): string
    {
        return $args === null || $member[0] !== '$' ? $this->str($class . $member) : ($class === '' ? '' : $this->str($class) . ' ~ ') . $this->c(['var', substr($member, 1)]);
    }

    private function argList(array $args): string
    {
        return implode(', ', array_map(fn ($a) => $this->c($a), $args));
    }

    /** $escape_html of Smarty 5: some modifiers turn it off for the whole tag. They can't do that if it's a default modifier that escapes. */
    private function isRawPossible(): bool
    {
        return $this->project->smarty5 && $this->project->autoescape === 'html' && !$this->project->escapeModifier;
    }

    /** x|filter(args) */
    private function filter(array $base, string $filter, array $args = [], bool $out = false): array
    {
        [$code, $prec] = $this->e($base, $out && !$this->isRawPossible()); // only the last |escape counts

        return [($prec < self::PRIMARY ? "($code)" : $code) . '|' . $filter . ($args ? '(' . $this->argList($args) . ')' : ''), self::PRIMARY];
    }

    // ---- functions & modifiers

    /** PHP functions, also used as modifiers: {count($x)} = {$x|count} */
    private function func(string $name, array $a, bool $out = false): array
    {
        $lc = strtolower($name);
        $n = count($a);
        $isStr = static fn (?array $x) => $x !== null && $x[0] === 'str';
        if ($n > 0) {
            switch ($lc) {
                case 'isset':
                    return [implode(' and ', array_map(fn ($x) => $this->orNull($x) . ' is not null', $a)), $n === 1 ? self::CMP : self::AND];
                case 'empty':
                    return $this->isSafe($a[0]) ? $this->not($a[0]) : ['not (' . $this->c($a[0]) . ' ?? null)', self::NOT];
                case 'is_null':
                    return [$this->orNull($a[0]) . ' is null', self::CMP];
                case 'count': case 'sizeof': case 'strlen': case 'mb_strlen':
                    if ($n > 1 && !in_array($this->literal($a[1]), ['0', 'false'], true)) { // COUNT_RECURSIVE
                        break;
                    }
                    return $this->filter($a[0], 'length');
                case 'in_array':
                    return $n >= 2 ? [$this->p($a[0], self::ADD) . ' in ' . $this->p($a[1], self::ADD), self::CMP] : throw new ConvertError('in_array() needs 2 arguments');
                case 'array_key_exists':
                    return [$this->p($a[1], self::PRIMARY) . $this->member($a[0]) . ' is defined', self::CMP];
                case 'strtolower': case 'mb_strtolower':
                    return $this->filter($a[0], 'lower');
                case 'strtoupper': case 'mb_strtoupper':
                    return $this->filter($a[0], 'upper');
                case 'implode': case 'join':
                    if ($n === 2) { // implode() accepts both orders
                        [$sep, $list] = $isStr($a[1]) && !$isStr($a[0]) ? [$a[1], $a[0]] : $a;

                        return $this->filter($list, 'join', [$sep]);
                    }

                    return $this->filter($a[0], 'join');
                case 'explode':
                    return $this->filter($a[1] ?? throw new ConvertError('explode() needs 2 arguments'), 'split', array_merge([$a[0]], array_slice($a, 2)));
                case 'nl2br':
                    if ($n > 1) { // <br> instead of <br />
                        return ['smarty_php(' . $this->str($name) . ', ' . $this->argList($a) . ')', self::PRIMARY];
                    }
                    if ($a[0][0] === 'mod' && $a[0][1] === 'escape' && !isset($this->project->plugins['modifier']['escape']) && in_array($this->literal($a[0][3][0] ?? ['str', 'html']), ['html', 'htmlall'], true) && !$this->isHtmlConstant($a[0][2])) {
                        return $this->filter($a[0][2], 'nl2br'); // Twig's nl2br escapes on its own, except of constants
                    }

                    if ($this->project->autoescape === 'html' && !$this->keepEscape) { // without |raw, the text has to be escaped
                        $x = $this->escapesHtml($a[0]) ? $a[0][2] : $a[0];

                        return $this->filter($this->isHtmlConstant($x) ? ['raw', '(' . $this->c($x) . ')|e', self::PRIMARY] : $a[0], 'nl2br');
                    }

                    return $this->filter(['raw', $this->filter($a[0], 'raw')[0], self::PRIMARY], 'nl2br');
                case 'htmlspecialchars': case 'htmlentities':
                    return $this->filter($a[0], 'escape', [], $out);
                case 'rawurlencode':
                    return $this->filter($a[0], 'url_encode');
                case 'strip_tags':
                    return $n === 1 ? $this->filter($a[0], 'striptags') : $this->filter($a[0], 'striptags', [$a[1]]);
                case 'trim': case 'number_format': case 'round': case 'json_encode':
                    return $this->filter($a[0], $lc, array_slice($a, 1));
                case 'abs':
                    return $this->filter($a[0], 'abs');
                case 'floor': case 'ceil':
                    return $this->filter($a[0], 'round', [['num', '0'], ['str', $lc]]);
                case 'array_merge':
                    $r = $this->filter($a[0], 'merge', [$a[1] ?? ['arr', []]]);
                    foreach (array_slice($a, 2) as $x) {
                        $r = [$r[0] . '|merge(' . $this->c($x) . ')', self::PRIMARY];
                    }

                    return $r;
                case 'array_keys':
                    return $n === 1 ? $this->filter($a[0], 'keys') : ['array_keys(' . $this->argList($a) . ')', self::PRIMARY];
                case 'array_reverse':
                    return $this->filter($a[0], 'reverse', array_slice($a, 1));
                case 'reset': case 'current':
                    return $this->filter($a[0], 'first');
                case 'end':
                    return $this->filter($a[0], 'last');
                case 'key':
                    return $this->filter($a[0], 'keys|first');
                case 'pow':
                    return $this->binary('**', $a[0], $a[1]);
                case 'sprintf':
                    return $this->filter($a[0], 'format', array_slice($a, 1));
                case 'date':
                    return $this->filter($a[1] ?? ['str', 'now'], 'date', [$a[0]]);
                case 'constant': case 'max': case 'min': case 'range':
                    return [$lc . '(' . $this->argList($a) . ')', self::PRIMARY];
                case 'print_r': case 'var_export':
                    return $this->filter($a[0], $lc, [['const', 'true']]);
            }
        }
        if ($lc === 'time' && $n === 0) {
            return ["'now'|date('U')", self::PRIMARY];
        }
        [$refs, $values] = $this->references($name, $a);
        if ($refs !== '') {
            return ['smarty_ref(' . $this->str($name) . ', [' . $this->argList($values) . '], ' . $refs . ')', self::PRIMARY];
        }
        $short = basename(str_replace('\\', '/', $name));
        if (!function_exists($name) && !$this->project->hasFunction($name) && !isset($this->project->plugins['modifier'][$name])) {
            $this->project->unknownPlugin('PHP function', $name, $this->file, $this->line);
        }
        if (str_contains($name, '\\') || isset($this->project->plugins['function'][$name]) || in_array($short, self::TWIG_FUNCTIONS, true) || in_array($short, self::RUNTIME_FUNCTIONS, true)) {
            return ['smarty_php(' . $this->str($name) . ($a ? ', ' . $this->argList($a) : '') . ')', self::PRIMARY];
        }

        return [$name . '(' . $this->argList($a) . ')', self::PRIMARY];
    }

    /**
     * {if preg_match($re, $text, $match)}: position of the parameter => variable which gets changed by the function
     *
     * @return array{string, list<array>} & the parameters without these variables, because {array_shift($x[$i++])} must not count twice
     */
    private function references(string $name, array $args): array
    {
        $refs = [];
        foreach (function_exists($name) ? (new ReflectionFunction($name))->getParameters() : [] as $param) {
            for ($i = $param->getPosition(); $param->isPassedByReference() && isset($args[$i]); ++$i) {
                $path = [];
                for ($t = $args[$i]; $t[0] === 'attr' && $t[2] !== null && $t[3] !== '->'; $t = $t[1]) {
                    array_unshift($path, $this->c($t[2]));
                }
                if ($t[0] === 'var' && $t[1] !== 'smarty') {
                    $this->assigned($t[1]);
                    $refs[] = "$i: [" . implode(', ', [$this->str($this->wname($t[1])), ...$path]) . ']';
                    $args[$i] = ['const', 'null'];
                }
                if (!$param->isVariadic()) {
                    break;
                }
            }
        }

        return [$refs ? '{' . implode(', ', $refs) . '}' : '', $args];
    }

    private function modifier(string $name, array $base, array $args, bool $out): array
    {
        for ($root = $base; $root[0] === 'mod'; $root = $root[2]);
        if ($root === ['attr', ['var', 'smarty'], ['str', 'template'], '.']) { // $smarty.template|basename:'.tpl', the file has a new name
            if ($name === 'dirname' && $base === $root && !$args && !$out) { // for {include file="$dir/foo.tpl"}
                return ['_self|dirname', self::PRIMARY];
            }
            if ($name === 'basename' && $base === $root && !isset($this->project->plugins['modifier'][$name])) {
                return $args ? $this->modifier($name, ['raw', '_self', self::PRIMARY], [['str', $this->project->ext]], $out) : $this->e($base);
            }
            $args = array_map(fn ($a) => $a[0] === 'str' ? ['str', str_replace([$this->project->tplExt, '\\' . $this->project->tplExt], [$this->project->ext, '\\' . $this->project->ext], $a[1])] : $a, $args);
        }
        if (isset($this->project->plugins['modifier'][$name])) { // the project's own plugin
            return in_array($name, self::TWIG_FILTERS, true) || in_array($name, self::RUNTIME_FILTERS, true) || str_starts_with($name, 'smarty_')
                ? $this->filter($base, 'smarty_modifier', $args ? [['str', $name], ['arr', array_map(static fn ($a) => [null, $a], $args)]] : [['str', $name]])
                : $this->filter($base, $name, $args);
        }
        $first = $this->literal($args[0] ?? null);
        switch ($name) {
            case 'raw': // Smarty 5: no escaping for the whole tag
                $this->isRaw = !$this->project->escapeModifier;

                return $this->e($base);
            case 'upper': case 'lower':
                return $this->filter($base, $name, [], $out);
            case 'escape':
                return $this->escape($base, $args, $out);
            case 'smarty_escape': // see modify()
                $this->isRaw = $this->isRaw || $this->isRawPossible();

                return $this->filter($base, 'smarty_escape', $args);
            case 'split': // Smarty 5
                return $this->filter($base, 'split', $args ?: [['str', ',']]);
            case 'default':
                return $this->defaultValue($base, $args ?: [['str', '']], $out);
            case 'cat':
                return [implode(' ~ ', array_map(fn ($x) => $this->p($x, self::PRIMARY), array_merge([$base], $args))), self::CONCAT];
            case 'count': case 'sizeof': case 'strlen':
                return $args && $name !== 'strlen' && !in_array($this->literal($args[0]), ['0', 'false'], true) ? $this->func('count', [$base, ...$args]) : $this->filter($base, 'length');
            case 'capitalize':
                return $this->filter($base, 'smarty_capitalize', $args);
            case 'date_format':
                return $this->dateFormat($base, $args, $out);
            case 'string_format':
                return $this->filter($args[0] ?? ['str', '%s'], 'format', [$base]);
            case 'replace':
                if (count($args) === 2) {
                    $k = $args[0][0] === 'str' ? $this->str($args[0][1]) : '(' . $this->c($args[0]) . ')';

                    return $first === '' ? $this->e($base) : [$this->p($base, self::PRIMARY) . "|replace({{$k}: " . $this->c($args[1]) . '})', self::PRIMARY];
                }
                break;
            case 'strip_tags':
                if ($first === 'false') {
                    return $this->filter($base, 'striptags');
                }

                return $this->filter($base, 'strip_tags');
            case 'noprint':
                return ["''", self::PRIMARY];
        }
        if (in_array($name, self::RUNTIME_FILTERS, true)) {
            return $this->filter($base, $name, $args);
        }
        if ($name === 'debug_print_var' || $name === 'var_dump') {
            return $this->filter($base, 'debug_print_var');
        }
        $result = $this->func($name, array_merge([$base], $args), $out);
        if (str_starts_with($result[0], $name . '(')) { // not known to func(): use the filter syntax
            return in_array($name, self::TWIG_FILTERS, true) ? $result : $this->filter($base, $name, $args);
        }

        return $result;
    }

    private function escape(array $base, array $args, bool $out): array
    {
        $type = $args ? $this->literal($args[0]) : 'html';
        $double = $this->literal($args[2] ?? null) !== 'false';
        if ($this->isRawPossible()) {
            if ($type === 'html' && !$this->keepEscape) { // it only does what the autoescaping does anyway ({$x|escape nofilter} isn't escaped at all, that can't be on purpose)
                return $out ? $this->filter($base, 'escape', [], true) : $this->e($base);
            }
            if ($type === 'quotes' || (!$out && in_array($type, ['htmlall', 'url', 'urlpathinfo', 'javascript'], true))) {
                $this->isRaw = true; // the other types turn the autoescaping off, for the whole tag
            }
        }
        if (!$out && !$this->project->exactEscape && in_array($type, ['javascript', 'js', 'htmlall'], true)) {
            return $this->filter($base, 'smarty_escape', [['str', $type], ...array_slice($args, 1)]); // |escape:'javascript'|replace:'%s':$x: Twig's escaper replaces the "%", too
        }
        if ($type === 'htmlall' && $double && $this->project->exactEscape) {
            return $this->filter($base, 'smarty_escape_htmlall', [], $out);
        }
        if ($double && in_array($type, ['html', 'htmlall'], true)) {
            return $this->filter($base, 'escape', [], $out);
        }
        if ($type === 'url') {
            return $this->filter($base, 'url_encode');
        }
        if ($type === 'javascript' || $type === 'js') {
            return $this->project->exactEscape ? $this->filter($base, 'smarty_escape_js', [], $out) : $this->filter($base, 'escape', [['str', 'js']], $out);
        }

        return $this->filter($base, 'smarty_escape', $args);
    }

    /**
     * Smarty only replaces undefined, null and ''. Twig also replaces false and [], which breaks {$show|default:true},
     * so |default is only used where it doesn't matter.
     */
    private function defaultValue(array $base, array $args, bool $out): array
    {
        $d = $args[0];
        // Smarty: null & '', Twig: false & [], too. That's only the same if it doesn't matter which empty value it is
        $same = in_array($d, [['str', ''], ['const', 'false'], ['const', 'null'], ...($out ? [] : [['num', '0'], ['arr', []]])], true);
        $r = $this->filter($base, $same ? 'default' : 'smarty_default', [$d], $out);
        if ($this->hasLazyInc($d) && !$this->isSafe($base)) { // {$x|default:$i++}
            $r = [$this->filter($base, 'smarty_default', [['const', 'null']])[0] . ' is null ? ' . $this->p($d, self::OR) . ' : ' . $this->c($base), self::LOW];
        }
        foreach (array_slice($args, 1) as $x) {
            $r = $this->defaultValue(['raw', $r[0], $r[1]], [$x], $out);
        }

        return $r;
    }

    private function dateFormat(array $base, array $args, bool $out): array
    {
        $format = $args ? $this->literal($args[0]) : '%b %e, %Y';
        $php = $format === null ? null : $this->phpDateFormat($format);
        $isNow = $base === ['attr', ['var', 'smarty'], ['str', 'now'], '.'] || ($base[0] === 'func' && strtolower($base[1]) === 'time');
        if ($php === null || count($args) > 2 || (!$isNow && !in_array($base[0], ['var', 'attr'], true))) {
            return $this->filter($base, 'smarty_date_format', $args);
        }
        if (preg_match('~%[aAbBhcxX]~', $format) && $this->project->usesLocale) {
            $this->report('warn', "date_format:\"$format\" depends on setlocale(), Twig's |date always prints english names (see format_datetime of twig/intl-extra)");
        }
        $filter = '|date(' . $this->str($php) . ')';
        if ($isNow) {
            return ["'now'$filter", self::PRIMARY];
        }
        $b = $this->c($base);
        if (isset($args[1]) && $args[1] !== ['str', '']) {
            return ["($b ?: " . $this->p($args[1], self::PRIMARY) . ")$filter", self::PRIMARY];
        }

        return ["$b ? $b$filter" . ($out ? '' : " : ''"), self::LOW]; // Twig prints the current date for empty values, Smarty prints nothing
    }

    /** strftime() format => date() format, null if that's not possible */
    private function phpDateFormat(string $format): ?string
    {
        if (!str_contains($format, '%')) {
            return $format;
        }
        $out = '';
        for ($i = 0, $n = strlen($format); $i < $n; ++$i) {
            if ($format[$i] !== '%') {
                $out .= (ctype_alpha($format[$i]) || $format[$i] === '\\' ? '\\' : '') . $format[$i];
            } elseif (isset(self::STRFTIME[$format[$i + 1] ?? ''])) {
                $out .= self::STRFTIME[$format[++$i]];
            } else {
                return null;
            }
        }

        return $out;
    }
}
