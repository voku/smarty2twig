<?php
declare(strict_types=1);

/** Something we cannot convert; ends up as a TODO comment in the template and in the report. */
final class ConvertError extends RuntimeException
{
}

/** Splits a Smarty template into text / comment / literal / php / tag tokens. */
final class SmartyScanner
{
    public function __construct(public string $l = '{', public string $r = '}', public bool $autoLiteral = true, public bool $escape = false, public bool $modifiers = false)
    {
    }

    /** @return list<array{type: string, value: string, line: int, pos: int, end: int}> */
    public function tokenize(string $s): array
    {
        $out = [];
        $text = '';
        $textPos = 0;
        $n = strlen($s);
        $L = preg_quote($this->l, '~');
        $R = preg_quote($this->r, '~');
        $add = static function (string $type, string $value, int $pos, int $end) use (&$out, $s): void {
            $out[] = ['type' => $type, 'value' => $value, 'line' => substr_count($s, "\n", 0, $pos) + 1, 'pos' => $pos, 'end' => $end];
        };
        $flush = static function () use (&$text, &$textPos, $add): void {
            if ($text !== '') {
                $add('text', $text, $textPos, $textPos + strlen($text));
                $text = '';
            }
        };
        for ($p = str_starts_with($s, "\xEF\xBB\xBF") ? 3 : 0; $p < $n;) {
            $q = strpos($s, $this->l, $p);
            if ($q === false) {
                $q = $n;
            }
            if ($text === '') {
                $textPos = $p;
            }
            $text .= substr($s, $p, $q - $p);
            $p = $q;
            if ($p >= $n) {
                break;
            }
            $in = $p + strlen($this->l);
            if (!$this->isTagStart($s, $p)) {
                $text .= $this->l;
                $p = $in;
                continue;
            }
            if (($s[$in] ?? '') === '*') {
                $e = strpos($s, '*' . $this->r, $in + 1);
                if ($e === false) {
                    throw new ConvertError('Unclosed comment');
                }
                $flush();
                $end = $e + 1 + strlen($this->r);
                $add('comment', substr($s, $in + 1, $e - $in - 1), $p, $end);
                $p = $end;
                continue;
            }
            if (preg_match("~\\G$L\\s*(literal|php)\\s*$R(.*?)$L\\s*/\\1\\s*$R~is", $s, $m, 0, $p)) {
                $flush();
                $add(strtolower($m[1]), $m[2], $p, $p + strlen($m[0]));
                $p += strlen($m[0]);
                continue;
            }
            $e = $this->tagEnd($s, $in);
            if ($e === null) {
                $text .= $this->l; // a lonely "{"
                $p = $in;
                continue;
            }
            $flush();
            $end = $e + strlen($this->r);
            $add('tag', self::lowerName(trim(substr($s, $in, $e - $in))), $p, $end);
            $p = $end;
        }
        $flush();

        return $out;
    }

    /** {IF $a}, {/ForEach}: Smarty doesn't care about the case of its own tags */
    private static function lowerName(string $tag): string
    {
        return preg_replace_callback('~^(?:/\s*)?(?:if|else(?:\s*if)?|foreach(?:else)?|for(?:else)?|section(?:else)?|while|include|assign|append|capture|block|function|extends|strip|literal|nocache|call|break|continue|[lr]delim|config_load|insert|eval|debug|cycle|counter)\b(?![(:.])~i', static fn ($m) => strtolower($m[0]), $tag);
    }

    public function isTagStart(string $s, int $p): bool
    {
        $in = $p + strlen($this->l);
        if (substr_compare($s, $this->l, $p, strlen($this->l)) !== 0 || !isset($s[$in]) || substr($s, $in, strlen($this->r)) === $this->r) {
            return false;
        }

        return !$this->autoLiteral || !preg_match('~\G(?:' . preg_quote($this->l, '~') . ')+\s~', $s, $m, 0, $p); // "{ foo" and "{{ foo" are text
    }

    /** Position of the closing delimiter for a tag whose content starts at $p; knows about quotes and nested tags. */
    public function tagEnd(string $s, int $p): ?int
    {
        for ($n = strlen($s); $p < $n;) {
            $c = $s[$p];
            if (substr_compare($s, $this->r, $p, strlen($this->r)) === 0) {
                return $p;
            }
            if ($c === "'") {
                if (!preg_match("~\\G'(?:[^'\\\\]|\\\\.)*+'~s", $s, $m, 0, $p)) {
                    return null;
                }
                $p += strlen($m[0]);
            } elseif ($c === '"') {
                $p = $this->stringEnd($s, $p + 1);
                if ($p === null) {
                    return null;
                }
            } elseif ($this->isTagStart($s, $p)) {
                $e = $this->tagEnd($s, $p + strlen($this->l));
                if ($e === null) {
                    return null;
                }
                $p = $e + strlen($this->r);
            } else {
                ++$p;
            }
        }

        return null;
    }

    /** Position behind the closing quote of a string whose content starts at $p */
    private function stringEnd(string $s, int $p): ?int
    {
        for ($n = strlen($s); $p < $n;) {
            if ($s[$p] === '\\') {
                $p += 2;
            } elseif ($s[$p] === '"') {
                return $p + 1;
            } elseif ($this->isTagStart($s, $p) && ($e = $this->tagEnd($s, $p + strlen($this->l))) !== null) {
                $p = $e + strlen($this->r);
            } else {
                ++$p;
            }
        }

        return null;
    }
}

/**
 * Recursive descent parser for the inside of a Smarty tag. Produces small array based AST nodes:
 *
 *  [str,v] [num,v] [const,true|false|null] [bare,id] [var,name] [dynvar,ast] [attr,base,key,kind] [secidx,name,prop] [call,base,name,args]
 *  [func,name,args] [static,class|ast,member,args|null] [mod,name,base,args] [bin,op,l,r] [is,test,negated,l,r] [not,e] [neg,e] [cast,type,e]
 *  [tern,c,a,b] [elvis,a,b] [arr,[[k,v]..]] [dq,parts] [sub,source] [config,ast] [loopprop,name,prop] [inc,var,op,prefix,later,lazy] [tag,source]
 */
final class SmartyExpr
{
    /** not escaped inside of a string: "$x{$x->y()}" */
    public const VARIABLE = ['var', 'dynvar', 'attr', 'secidx', 'loopprop', 'call', 'tern', 'elvis', 'config'];
    /** no default modifiers either: "{$x + 1}" */
    public const CALCULATION = ['bin', 'is'];

    public int $p = 0;
    private int $n;
    private int $tern = 0;
    private bool $noArgs = false;
    /** 1 = inside of a string, 2 = inside of `backticks` in there, ... */
    private int $depth = 0;

    // PHP's own precedence, because Smarty just compiles to PHP
    private const OPS = [
        '**' => 100, '*' => 90, '/' => 90, '%' => 90, '+' => 80, '-' => 80, '<<' => 70, '>>' => 70, '<' => 60, '<=' => 60, '>' => 60, '>=' => 60,
        '==' => 50, '!=' => 50, '===' => 50, '!==' => 50, '<>' => 50, '<=>' => 50, 'matches' => 50, '&' => 45, '^' => 44, '&&' => 40, '||' => 35, '??' => 30, 'xor' => 10,
    ];
    private const WORDS = ['eq' => '==', 'ne' => '!=', 'neq' => '!=', 'gt' => '>', 'ge' => '>=', 'gte' => '>=', 'lt' => '<', 'le' => '<=', 'lte' => '<=',
        'mod' => '%', 'and' => '&&', 'or' => '||', 'xor' => 'xor', 'matches' => 'matches'];

    /**
     * @param string $next see ahead(), if $s is only a part of a tag
     * @param bool   $lazy there was a && in the tag, so Smarty may skip the code behind it: $i++ can't be done in front of the tag
     */
    public function __construct(public string $s, private SmartyScanner $scan, private string $next = '', private bool $lazy = false)
    {
        $this->s = str_replace("\r\n", "\n", $s); // Smarty does the same
        $this->n = strlen($this->s);
    }

    // ---- helpers

    public function match(string $re): ?array
    {
        if (preg_match('~\G(?:' . $re . ')~s', $this->s, $m, 0, $this->p)) {
            $this->p += strlen($m[0]);

            return $m;
        }

        return null;
    }

    public function peek(string $re): bool
    {
        return (bool)preg_match('~\G(?:' . $re . ')~s', $this->s, $m, 0, $this->p);
    }

    public function eof(): bool
    {
        $this->match('\s+');

        return $this->p >= $this->n;
    }

    private function expect(string $re, string $what): void
    {
        $this->match('\s*(?:' . $re . ')') ?? $this->fail("expected $what");
    }

    public function fail(string $why): never
    {
        throw new ConvertError("$why near \"" . substr($this->s, max(0, $this->p - 12), 40) . '"');
    }

    // ---- expressions

    public function expr(): array
    {
        $c = $this->binary(0);
        if (!$this->match('\s*\?(?!\?)')) {
            return $c;
        }
        $this->lazy = true;
        if ($this->match('\s*:')) {
            return ['elvis', $c, $this->expr()];
        }
        [$start, $depth] = [$this->p, $this->depth];
        ++$this->tern;
        try {
            $a = $this->expr();
            $this->expect(':', '":" of the ternary');
        } catch (ConvertError) { // {$x ? $a|upper:$b} - the colon belongs to the ternary and not to the modifier
            [$this->p, $this->depth] = [$start, $depth];
            [$old, $this->noArgs] = [$this->noArgs, true];
            $a = $this->expr();
            $this->noArgs = $old;
            $this->expect(':', '":" of the ternary');
        } finally {
            --$this->tern;
        }

        return ['tern', $c, $a, $this->expr()];
    }

    private function binary(int $min): array
    {
        $l = $this->value();
        while ($op = $this->peekOp()) {
            [$name, $end, $prec, $extra] = $op;
            if ($prec < $min) {
                break;
            }
            $this->p = $end;
            if ($name === 'is') {
                [$test, $neg, $hasArg] = $extra;
                $l = ['is', $test, $neg, $l, $hasArg ? $this->value() : null];
            } elseif ($name === 'instanceof') {
                $class = $this->match('\s*(\\\\?\w+(?:\\\\\w+)*)');
                $l = ['is', 'instanceof', false, $l, $class ? ['str', ltrim($class[1], '\\')] : $this->value()];
            } else {
                $right = $name === '**' || $name === '??';
                $this->lazy = $this->lazy || in_array($name, ['&&', '||', '??'], true);
                $l = ['bin', $name, $l, $this->binary($right ? $prec : $prec + 1)];
            }
        }

        return $l;
    }

    /** @return array{string, int, int, mixed}|null */
    private function peekOp(): ?array
    {
        preg_match('~\G\s*~', $this->s, $m, 0, $this->p);
        $q = $this->p + strlen($m[0]);
        if ($q >= $this->n) {
            return null;
        }
        if (preg_match('~\G(===|!==|\*\*|==|!=|<>|<=>|<=|>=|<<|>>|&&|\|\||\?\?|->|=>|[<>*/%^&+-])~', $this->s, $m, 0, $q)) {
            return isset(self::OPS[$m[1]]) ? [$m[1], $q + strlen($m[1]), self::OPS[$m[1]], null] : null;
        }
        if ($q === $this->p && !str_contains(')]\'"', $this->s[$q - 1] ?? ' ')) {
            return null; // word operators need something in front of them
        }
        if (preg_match('~\Gis\s+(not\s+)?(?:(odd|even|div)\s+by\s+|(odd|even)\b|(in)\s+)~i', $this->s, $m, 0, $q)) {
            $test = strtolower($m[4] ?? '') ?: (strtolower($m[3] ?? '') ?: strtolower($m[2]) . ' by');

            return ['is', $q + strlen($m[0]), 62, [$test, trim($m[1]) !== '', !in_array($test, ['odd', 'even'], true)]];
        }
        if (preg_match('~\Ginstanceof\s+~i', $this->s, $m, 0, $q)) {
            return ['instanceof', $q + strlen($m[0]), 110, null];
        }
        if (preg_match('~\G(eq|neq|ne|gte|ge|gt|lte|le|lt|mod|and|or|xor|matches)\b(?!\s*=(?!=))~i', $this->s, $m, 0, $q)) {
            $op = self::WORDS[strtolower($m[1])];

            return [$op, $q + strlen($m[1]), self::OPS[$op], null];
        }

        return null;
    }

    public function value(bool $modifiers = true): array
    {
        $this->match('\s+');
        if ($this->match('!(?!=)\s*|(?i:not)(?:\s+|(?=\())')) {
            return ['not', $this->value($modifiers)];
        }
        if ($m = $this->match('(\+\+|--)\$(\w+)')) {
            return ['inc', $m[2], $m[1][0], true, $this->later($m[2]), $this->lazy];
        }
        if ($m = $this->match('[+-]\s*')) {
            $v = $this->value($modifiers);

            return $m[0][0] === '+' ? $v : ($v[0] === 'num' ? ['num', '-' . $v[1]] : ['neg', $v]);
        }
        if ($m = $this->match('\(\s*(int(?:eger)?|bool(?:ean)?|float|double|real|string|binary|array|object)\s*\)\s*')) {
            return ['cast', strtolower($m[1]), $this->value($modifiers)];
        }
        $v = $this->primary();
        if ($v[0] === 'var' && ($m = $this->match('\+\+|--'))) {
            return ['inc', $v[1], $m[0][0], false, $this->later($v[1]), $this->lazy];
        }
        $v = $this->read($v);

        return $modifiers ? $this->modifiers($v) : $v;
    }

    /** {foo($i, $i++)}: Twig counts in front of the whole tag, so correct the value of the first $i */
    private function read(array $v): array
    {
        $later = $v[0] === 'var' ? $this->later($v[1]) : 0;

        return $later === 0 ? $v : ['bin', $later > 0 ? '-' : '+', $v, ['num', (string)abs($later)]];
    }

    /** the sum of all $name++ (1) and $name-- (-1) behind the current position which Twig has already done */
    private function later(string $name): int
    {
        $code = $this->ahead();

        return preg_match_all('~\$' . $name . '\+\+|\+\+\$' . $name . '\b~', $code) - preg_match_all('~\$' . $name . '--|--\$' . $name . '\b~', $code);
    }

    /**
     * The code behind the current position (or the whole tag) whose ++ and -- are done in front of the tag. That's all, except of
     * what may be skipped (see $lazy), ($i++)|noprint (it never runs) and nested tags (they are done first, by Smarty too).
     */
    private function ahead(bool $all = false): string
    {
        $s = $this->s;
        if (($this->lazy && !$all) || !preg_match('~\+\+|--~', $s . $this->next)) {
            return '';
        }
        $code = '';
        $depth = $all ? 0 : $this->depth; // odd = inside of a string
        for ($p = $all ? 0 : $this->p; $p < $this->n;) {
            if ($this->scan->isTagStart($s, $p)) {
                $in = $p + strlen($this->scan->l);
                $end = $this->scan->tagEnd($s, $in) ?? $this->n;
                $isFirst = $depth % 2 === 0 || self::runsFirst(trim(substr($s, $in, $end - $in)));
                $depth += $isFirst ? 0 : 1;
                $p = $isFirst ? $end + strlen($this->scan->r) : $in;
            } elseif ($depth % 2 === 1) {
                $depth += match (true) {
                    $s[$p] === '"' => -1,
                    $s[$p] === '`' && ($s[$p + 1] ?? '') === '$' => 1,
                    default => 0,
                };
                $p += $s[$p] === '\\' ? 2 : 1;
            } elseif ($depth > 0 && ($s[$p] === '`' || substr_compare($s, $this->scan->r, $p, strlen($this->scan->r)) === 0)) {
                --$depth;
                $p += $s[$p] === '`' ? 1 : strlen($this->scan->r);
            } elseif ($s[$p] === '"') {
                ++$depth;
                ++$p;
            } elseif (preg_match('~\G(?:;|&&|\|\||\?|\|\s*@?\s*default\s*:|(?<![\w$.>:#-])(?:and|or)\b(?!\s*=(?!=)))~i', $s, $m, 0, $p)) { // {for $i=0; $i<9; $i++}
                return $code;
            } elseif (preg_match('~\G(?:(\((?:[^()]++|(?1))*+\))\s*\|\s*@?noprint\b|\'(?:[^\'\\\\]|\\\\.)*+\')~s', $s, $m, 0, $p)) {
                $p += strlen($m[0]);
            } else {
                $code .= $s[$p++];
            }
        }

        return $code . $this->next;
    }

    /** a nested tag in a string: Smarty evaluates "{$i}" and "{$i + 1}" together with the string, but "{$i++}", "{$i|foo}" and "{foo}" before the whole tag */
    private static function runsFirst(string $body): bool
    {
        return !preg_match('~^[$(!\d]~', $body) || preg_match('~^\$\w+(?:\+\+|--)$|[^|\s]\s*\|\s*@?[A-Za-z_]~', $body);
    }

    /** "|foo:1:2|@bar" */
    public function modifiers(array $v): array
    {
        while ($m = $this->match('\s*\|(?!\|)\s*@?\s*([A-Za-z_]\w*)')) {
            $args = [];
            $this->lazy = $this->lazy || ($m[1] === 'default' && $this->peek('\s*:'));
            while (preg_match('~\G(\s*):(?!:)\s*~', $this->s, $c, 0, $this->p) && !($this->tern > 0 && ($this->noArgs || $c[1] !== ''))) {
                $this->p += strlen($c[0]);
                $args[] = $this->value(false);
            }
            while ($args && $m[1] === 'cat' && ($op = $this->match('(\s?)([-+*/%])\1(?=[\d$(])'))) { // |cat:$x+1 = |cat:($x+1), at least in Smarty 2
                $l = array_pop($args);
                $r = $this->value(false);
                $args[] = $l[0] === 'bin' && in_array($op[2], ['*', '/', '%'], true) && in_array($l[1], ['+', '-'], true)
                    ? ['bin', $l[1], $l[2], ['bin', $op[2], $l[3], $r]] : ['bin', $op[2], $l, $r];
            }
            $v = ['mod', $m[1], $v, $args];
        }

        return $v;
    }

    private function primary(): array
    {
        $c = $this->s[$this->p] ?? '';
        if ($c === '$') {
            return $this->variable();
        }
        if ($c === '"') {
            return $this->doubleQuoted();
        }
        if ($m = $this->match("'((?:[^'\\\\]|\\\\.)*+)'")) {
            return ['str', strtr($m[1], ['\\\\' => '\\', "\\'" => "'"])];
        }
        if ($c === '(') {
            ++$this->p;

            return $this->group(function () {
                $e = $this->expr();
                $this->expect('\)', '")"');

                return $e;
            });
        }
        if ($this->match('\[')) {
            return $this->arrayItems('\]');
        }
        if ($this->match('array\s*\(')) {
            return $this->arrayItems('\)');
        }
        if ($this->match('#')) {
            $name = ($m = $this->match('[A-Za-z_]\w*')) ? ['str', $m[0]] : $this->variable();
            $this->expect('#', '"#"');

            return $this->accessors(['config', $name]);
        }
        if ($m = $this->match('0[xX][0-9a-fA-F]+')) {
            return ['num', (string)hexdec($m[0])];
        }
        if ($m = $this->match('(?:\d+(?:\.\d+)?|\.\d+)(?![A-Za-z_\d])')) {
            return ['num', $m[0][0] === '.' ? '0' . $m[0] : $m[0]];
        }
        if ($this->scan->isTagStart($this->s, $this->p)) {
            return $this->nestedTag();
        }
        if ($m = $this->match('\\\\?\d*[A-Za-z_]\w*(?:\\\\\w+)*')) {
            $id = $m[0];
            if ($this->match('::')) {
                $m = $this->match('\$?\w+') ?? $this->fail('expected a class member');

                return $this->accessors(['static', ltrim($id, '\\'), $m[0], $this->peek('\(') ? $this->args() : null]);
            }
            if ($this->peek('\s*\(')) {
                return $this->accessors(['func', ltrim($id, '\\'), $this->args()], true);
            }

            return in_array(strtolower($id), ['true', 'false', 'null'], true) ? ['const', strtolower($id)] : ['bare', $id];
        }
        $this->fail($this->p >= $this->n ? 'unexpected end of tag' : 'unexpected "' . $c . '"');
    }

    private function group(callable $fn): array
    {
        [$t, $a] = [$this->tern, $this->noArgs];
        [$this->tern, $this->noArgs] = [0, false];
        $v = $fn();
        [$this->tern, $this->noArgs] = [$t, $a];

        return $v;
    }

    /** @return list<array> */
    private function args(): array
    {
        $this->expect('\(', '"("');

        return $this->group(function () {
            $args = [];
            while (!$this->match('\s*\)')) {
                $args[] = $this->expr();
                if (!$this->match('\s*,')) {
                    $this->expect('\)', '")"');
                    break;
                }
            }

            return $args;
        });
    }

    private function arrayItems(string $close): array
    {
        [$t, $a] = [$this->tern, $this->noArgs];
        [$this->tern, $this->noArgs] = [0, false];
        $items = [];
        while (!$this->match('\s*' . $close)) {
            $v = $this->expr();
            $items[] = $this->match('\s*=>') ? [$v, $this->expr()] : [null, $v];
            if (!$this->match('\s*,')) {
                $this->expect($close, 'the end of the array');
                break;
            }
        }
        [$this->tern, $this->noArgs] = [$t, $a];

        return ['arr', $items];
    }

    /** $foo.bar[0]->baz()  -  also $foo_{$bar}, $$foo, $foo@index, $foo[section] */
    public function variable(): array
    {
        $this->expect('\$', 'a variable');
        $parts = [];
        if ($this->peek('\$')) {
            return $this->accessors(['dynvar', $this->variable()]);
        }
        while (true) {
            if ($m = $this->match($parts ? '\w+' : '[A-Za-z_]\w*')) {
                $parts[] = $m[0];
            } elseif ($this->scan->isTagStart($this->s, $this->p)) {
                $parts[] = $this->braced();
            } else {
                break;
            }
        }
        if (!$parts) {
            $this->fail('expected a variable name');
        }

        return $this->accessors(count($parts) === 1 && is_string($parts[0]) ? ['var', $parts[0]] : ['dynvar', count($parts) === 1 ? $parts[0] : ['dq', $parts]]);
    }

    /** the expression inside of {...} */
    private function braced(): array
    {
        $this->p += strlen($this->scan->l);

        return $this->group(function () {
            $e = $this->expr();
            $this->expect(preg_quote($this->scan->r, '~'), $this->scan->r);

            return $e;
        });
    }

    private function accessors(array $v, bool $objectsOnly = false): array
    {
        while (true) {
            if (!$objectsOnly && $this->match('\.(?=[\w$]|' . preg_quote($this->scan->l, '~') . ')')) {
                if ($m = $this->match('\w+')) {
                    $key = ctype_digit($m[0]) ? ['num', $m[0]] : ['str', $m[0]];
                } elseif ($m = $this->match('\$(\w+)(?:@(\w+))?')) {
                    $key = isset($m[2]) ? ['loopprop', $m[1], $m[2]] : $this->read(['var', $m[1]]);
                } else {
                    $key = $this->braced();
                }
                $v = ['attr', $v, $key, '.'];
            } elseif (!$objectsOnly && $this->match('\[\s*\]')) {
                $v = ['attr', $v, null, '['];
            } elseif (!$objectsOnly && ($m = $this->match('\[\s*(?!(?:true|false|null)\b)([A-Za-z_]\w*)\s*(?:\.\s*(\w+)\s*)?\]'))) {
                $v = ['attr', $v, ['secidx', $m[1], $m[2] ?? null], '['];
            } elseif (!$objectsOnly && $this->match('\[')) {
                $key = $this->group(fn () => $this->expr());
                $this->expect('\]', '"]"');
                $v = ['attr', $v, $key, '['];
            } elseif ($this->match('\s*->\s*')) {
                $parts = [];
                while (true) {
                    if ($m = $this->match('\w+')) {
                        $parts[] = $m[0];
                    } elseif (!$parts && ($m = $this->match('\$(\w+)'))) {
                        $parts[] = ['var', $m[1]];
                    } elseif ($this->scan->isTagStart($this->s, $this->p)) {
                        $parts[] = $this->braced();
                    } else {
                        break;
                    }
                }
                if (!$parts) {
                    $this->fail('expected a property name');
                }
                $name = count($parts) === 1 ? (is_string($parts[0]) ? ['str', $parts[0]] : $parts[0]) : ['dq', $parts];
                $v = $this->peek('\(') ? ['call', $v, $name, $this->args()] : ['attr', $v, $name, '->'];
                $objectsOnly = false;
            } elseif ($v[0] === 'var' && ($m = $this->match('@(\w+)'))) {
                $v = ['loopprop', $v[1], $m[1]];
            } elseif ($this->match('::')) {
                $m = $this->match('\$?\w+') ?? $this->fail('expected a class member');
                $v = ['static', $v, $m[0], $this->peek('\(') ? $this->args() : null];
            } elseif ($this->peek('\(') && $v[0] !== 'func') {
                $this->fail('calling a variable is not supported');
            } else {
                return $v;
            }
        }
    }

    // ---- strings

    private function doubleQuoted(): array
    {
        ++$this->p;
        ++$this->depth;
        $parts = [];
        $buf = $source = '';
        $complex = false;
        $flush = static function () use (&$parts, &$buf): void {
            if ($buf !== '') {
                $parts[] = self::unescape($buf);
                $buf = '';
            }
        };
        while (true) {
            if ($this->p >= $this->n) {
                $this->fail('unclosed string');
            }
            $c = $this->s[$this->p];
            if ($c === '"') {
                ++$this->p;
                break;
            }
            if ($c === '\\') {
                $buf .= substr($this->s, $this->p, 2);
                $source .= self::unescape(substr($this->s, $this->p, 2));
                $this->p += 2;
            } elseif ($c === '`' && ($this->s[$this->p + 1] ?? '') === '$') {
                $flush();
                ++$this->p;
                $from = $this->p;
                ++$this->depth;
                $parts[] = $this->group(fn () => $this->expr());
                --$this->depth;
                $source .= $this->scan->l . substr($this->s, $from, $this->p - $from) . $this->scan->r;
                $this->expect('`', 'a closing backtick');
            } elseif ($m = $this->match('\$(smarty(?:\.\w+)+)')) {
                $flush();
                $parts[] = (new self('$' . $m[1], $this->scan))->variable();
                $source .= $this->scan->l . $m[0] . $this->scan->r;
            } elseif ($m = $this->match('\$([A-Za-z_]\w*)')) {
                $flush();
                $parts[] = $this->read(['var', $m[1]]);
                $source .= $this->scan->l . $m[0] . $this->scan->r;
            } elseif ($this->scan->isTagStart($this->s, $this->p)) {
                $flush();
                $from = $this->p;
                $tag = $this->nestedTag(true);
                $source .= self::unescape(substr($this->s, $from, $this->p - $from));
                $complex = $complex || $tag[0] === 'sub';
                $parts[] = $tag;
            } else {
                $buf .= $c;
                $source .= $c;
                ++$this->p;
            }
        }
        --$this->depth;
        if ($complex) { // "a{if $b}c{/if} $d": convert the whole string as a small template of its own
            return ['sub', $source];
        }
        $flush();
        if (!$parts) {
            return ['str', ''];
        }

        return count($parts) === 1 ? (is_string($parts[0]) ? ['str', $parts[0]] : ($parts[0][0] === 'dq' ? $parts[0] : ['dq', $parts])) : ['dq', $parts];
    }

    public static function unescape(string $s): string
    {
        return preg_replace_callback('~\\\\(u\{[0-9a-fA-F]+\}|x[0-9a-fA-F]{1,2}|[0-7]{1,3}|.)~s', static fn ($m) => match (true) {
            isset($m[1][1]) && $m[1][0] === 'u' => mb_chr((int)hexdec(substr($m[1], 2, -1))),
            isset($m[1][1]) && $m[1][0] === 'x' => chr((int)hexdec(substr($m[1], 1))),
            ctype_digit($m[1]) => chr(octdec($m[1]) & 255),
            default => ['n' => "\n", 't' => "\t", 'r' => "\r", 'v' => "\v", 'e' => "\e", 'f' => "\f", '\\' => '\\', '$' => '$', '"' => '"'][$m[1]] ?? $m[0],
        }, $s);
    }

    /** a complete tag used as a value */
    private function nestedTag(bool $inString = false): array
    {
        $in = $this->p + strlen($this->scan->l);
        $end = $this->scan->tagEnd($this->s, $in) ?? $this->fail('unclosed tag');
        $body = trim(substr($this->s, $in, $end - $in));
        $source = substr($this->s, $this->p, $end + strlen($this->scan->r) - $this->p);
        $this->p = $end + strlen($this->scan->r);
        if ($body === 'ldelim' || $body === 'rdelim') {
            return ['str', $body === 'ldelim' ? $this->scan->l : $this->scan->r];
        }
        $isFirst = !$inString || self::runsFirst($body); // {foo a=$i++ b={$i}}: a tag outside of a string is always done first
        if ($isFirst && preg_match('~\$\w+(?:\+\+|--)~', $this->lazy ? $this->s : $body)) {
            return ['sub', $source];
        }
        if (preg_match('~^([$"\'#(\[!]|\\\\?\w+(\\\\\w+)*(\(|::))~', $body)) {
            $e = new self($body, $this->scan, $this->ahead($isFirst), !$isFirst && $this->lazy);
            $ast = $e->expr();
            $this->lazy = $this->lazy || (!$isFirst && $e->lazy);
            $nofilter = in_array([null, ['bare', 'nofilter']], $e->attributes(), true);
            $isVar = (in_array($body[0], ['$', '#'], true) && in_array($ast[0], self::VARIABLE, true)) || in_array($ast[0], self::CALCULATION, true);
            if (($this->scan->escape || $this->scan->modifiers) && !$nofilter && !($inString && $isVar)) { // "$x{$x}{$x|upper}": only the last one is escaped (yes, really)
                $ast = $ast[0] === 'str' && !$this->scan->modifiers ? ['str', htmlspecialchars($ast[1], ENT_QUOTES)] : ['esc', $ast];
            }

            return in_array($ast[0], ['num', 'str'], true) ? $ast : ['dq', [$ast]]; // the output of a tag is always a string
        }
        if (preg_match('~^(/|if\b|else|foreach|section|for\b|while|include|capture|literal|assign|strip|block|nocache|call\b|function\b)~', $body)) {
            return ['sub', $source];
        }

        return ['tag', $source];
    }

    // ---- attributes:  foo=1 bar="x" file=foo.tpl nocache

    /** @return list<array{?string, array}> */
    public function attributes(): array
    {
        $out = [];
        while (!$this->eof()) {
            if ($m = $this->match('([A-Za-z_][\w:-]*|\d+)\s*=(?![=>])\s*')) {
                $out[] = [$m[1], $this->attributeValue()];
            } elseif ($m = $this->match('([A-Za-z_]\w*)(?=\s|$)')) {
                $out[] = [null, in_array(strtolower($m[1]), ['true', 'false', 'null'], true) ? ['const', strtolower($m[1])] : ['bare', $m[1]]];
            } else {
                $start = $this->p;
                $out[] = [null, $this->attributeValue()];
                if ($this->p === $start) {
                    $this->fail('unexpected input');
                }
            }
            if (!$this->eof() && !ctype_space($this->s[$this->p - 1]) && !str_contains('\'")]', $this->s[$this->p - 1])) {
                $this->fail('unexpected input');
            }
        }

        return $out;
    }

    private function attributeValue(): array
    {
        // unquoted strings: file=foo/bar.tpl
        if ($m = $this->match('(?![\d.]+(?:\s|$))(?!\\\\?\w+(?:\\\\\w+)*(?:\(|::))[A-Za-z_./][\w./:-]*(?=\s|$)')) {
            $word = $m[0];

            return match (true) {
                in_array(strtolower($word), ['true', 'false', 'null'], true) => ['const', strtolower($word)],
                (bool)preg_match('~^\w+$~', $word) => ['bare', $word],
                default => ['str', $word],
            };
        }

        $start = $this->p;
        try {
            $value = $this->expr();
            if ($this->eof() || !preg_match('~[\w$`./:-]~', $this->s[$this->p]) || ctype_space($this->s[$this->p - 1])) {
                return $value;
            }
        } catch (ConvertError $e) {
        }
        [$end, $this->p] = [$this->p, $start];
        if ($m = $this->match('(?=[^\s"\'=]*[$`])[\w$`./:>\[\]-]+(?=\s|$)')) { // Smarty 2: value=$a$b, id=foo_$x, text=`$a``$b`
            return (new self('"' . $m[0] . '"', $this->scan))->expr();
        }
        $this->p = $end;

        return $value ?? throw $e;
    }
}
