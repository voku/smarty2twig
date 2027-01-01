# smarty2twig 🔥

[![CI](https://github.com/voku/smarty2twig/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/voku/smarty2twig/actions/workflows/ci.yml)

Converts a whole PHP project from Smarty to Twig: the templates **and** the PHP side.
One-shot tool: run it, read the report, click through the app, throw the tool away.

```bash
composer install
php smarty2twig.php /path/to/project /path/to/converted-copy
php verify.php /path/to/project          # optional: compares the real Smarty with the converted templates
```

Without the second path the project is converted **in place** (commit first!). `--dry-run` only shows the summary,
`--help` lists all options.

## What happens

| Before | After |
| --- | --- |
| `foo.tpl` | `foo.twig` (`--ext=.html.twig` if you like) |
| `new Smarty()`, `->assign()`, `->display('foo.tpl')` | same code, but `Smarty` is now a Twig based drop-in class (`smarty-twig/`), `'foo.tpl'` becomes `'foo.twig'` |
| `require '.../Smarty.class.php'` | `require_once '.../smarty-twig/bootstrap.php'` |
| `smarty/smarty` in `composer.json` | `twig/twig` + autoload of the bootstrap file |
| your plugins (`registerPlugin()`, `function.foo.php`, `modifier.bar.php`, ...) | keep working, call them as `{{ foo({a: 1}) }}`, `{{ x\|bar }}`, `{% smarty_block 'baz' with {...} %}` |

```smarty
{foreach from=$products item=p name=list}
  {$smarty.foreach.list.iteration}. {$p.name|escape|upper}{if !$smarty.foreach.list.last}, {/if}
{foreachelse}nothing{/foreach}
```
```twig
{% for p in products %}
  {{ loop.index }}. {{ p.name|escape|upper }}{% if not loop.last %}, {% endif %}
{% else %}nothing{% endfor %}
```

Everything which needs your attention is in `smarty2twig-report.md` with file and line: TODOs (exit code 1),
warnings, plugins which could not be found.

## Let a coding agent do it

[`skills/smarty2twig/SKILL.md`](skills/smarty2twig/SKILL.md) tells a coding agent how to run the whole migration: save the old pages, choose the
options, fix the findings, convert, compare. For Claude Code copy the directory into your skills, for other agents just hand over the file:

```bash
mkdir -p ~/.claude/skills && cp -r skills/smarty2twig ~/.claude/skills/
```

> Migrate this project from Smarty to Twig, follow https://github.com/voku/smarty2twig/blob/main/skills/smarty2twig/SKILL.md

## Autoescaping

- `off` (default): Twig runs without autoescaping, exactly like Smarty. Safe for the migration, but XSS holes stay XSS holes.
- `raw`: for a Twig with autoescaping (Symfony). Values which were not escaped get a visible `|raw`: grep for it and clean up.
  Not for projects which escape already, they need `html`.
- `html`: the project already uses `$smarty->escape_html = true` or a default modifier like `escape` or `htmlspecialchars` (detected). Values which are explicitly escaped as well,
  `{$x|escape}`, are escaped once instead of twice. Smarty also escapes tags inside of other tags (`{foo a={$x}}`,
  `"a{$x|upper}"`, but not `"a{$x}"`): that's the `|e` in the converted code.

Other default modifiers, `$smarty->setDefaultModifiers(['trim', 'escape:"url"'])`, don't exist in Twig. They are added to the templates: `{$x}` becomes
`{{ x|trim|url_encode }}`. That only works if the PHP code contains the same list of strings for all Smarty objects, otherwise they are ignored and the report says so.

## Using the templates with your own Twig / Symfony

```php
SmartyTwig::install($twig, ['/path/to/smarty/plugins']); // adds the few functions, filters and tags Twig doesn't have
```

Convert with `--no-php --autoescape=raw --ext=.html.twig` and copy `runtime/SmartyTwig.php` into your project.

## Has to be done by hand (the report tells you where)

- `{php}` blocks and other PHP inside of templates
- inline templates (`fetch('string:...')`), templates from a database (`Smarty_Resource_Custom`)
- **security policies (`Smarty_Security`) have no effect anymore** and, like in Smarty without a policy, templates can call
  every PHP function: use Twig's sandbox if untrusted people edit templates, `$smarty->getTwig()->addExtension(...)`
- pre/post filters; the output cache (every request renders the template)

## Known differences

- `$smarty.template` is `foo.twig` now, and its name without the directory (like in Smarty 3+).
- `'a'|cat:$x+1|cat:'b'|cat:'c'` contains the "b", like in Smarty 2. Smarty 3-5 drop it (only the last `|cat` after a sum counts).
- `{foreach}` over a string/number: Smarty runs once, Twig doesn't run at all.
- `{math}` with an empty or non-numeric value: Smarty prints nothing, Twig calculates with 0 or throws a TypeError.
- `|date_format:"%e"` isn't padded with a space: "1. May" instead of " 1. May".
- `|date_format` with month/day names is always english, `setlocale()` is ignored (warning).
- Smarty 5 with `$escape_html`: `{$x|escape nofilter}` and `{$x|escape|raw}` print `$x` without any escaping (!), Twig escapes it.
- `|escape:'javascript'` and `htmlall` use Twig's escaper: other characters, same meaning.
- `|date_format` with a value that isn't a date: Smarty prints the current date, Twig throws an exception.
- `|strlen` counts characters, not bytes; `{$string[0]}`, a character of a string, is empty in Twig.
- `|count` of a string: Smarty prints 1, Twig the number of characters.
- `|nl2br` with `$escape_html`: Smarty escapes the `<br />` as well, Twig prints line breaks.
- `$smarty.section.foo.last` with `step=2`: if `loop` is a variable, Smarty 4 only sets it when `max` ends the loop early, Twig always does.
- `{include file=$foo}` of a template whose `{block}`s are overridden by another one: Twig prints the original blocks (warning).
- `{/foo|upper}`, a modifier for a block plugin which repeats its content: Twig applies it once, to everything.
- Whitespace can differ in rare cases, e.g. a `{strip}` which starts and ends in different blocks.
- Magic `__get()` without `__isset()`: Twig treats the property as missing.

## Tests

```bash
php tests/run.php    # snippets: real Smarty 4 vs. converted Twig
php tests/e2e.php    # two demo projects: run, convert, run again, compare
php tests/cli.php    # command line options
```

The snippets are our own (`tests/cases.php`), bugs found in real projects (`tests/dogfood.txt`) and about 2700 more from the tests of
Smarty itself, two JavaScript versions of Smarty, three other converters and a Smarty parser: [`tests/suites`](tests/suites/README.md).

`verify.php` does the same with the templates of a whole project. `--show=20` shows more differences, `--autoescape=raw` and
`--autoescape=html` check these modes, `--tpl-ext=.tpl.html` is for other file names. The data is made up, so some templates can't
be rendered ("skipped"), and not every difference is a bug. The converter was checked this way with more than 20 open source projects,
e.g. CiviCRM, SuiteCRM, vtiger, YetiForce, Tiki, JTL-Shop, thirty bees, TestLink, Centreon and Piwigo.

Smarty 4 is the reference. Smarty 2/3 syntax is supported but was not compared with those versions. Smarty 5 was tested with
one application: [postfixadmin](https://github.com/postfixadmin/postfixadmin), before and after the conversion, page by page.
