---
name: smarty2twig
description: Migrates a PHP project from Smarty to Twig with the smarty2twig converter - templates (.tpl) and PHP code - and checks that the pages still look the same. Use this skill whenever somebody wants to get rid of Smarty, convert or port .tpl templates to Twig, move a legacy Smarty application to Twig or Symfony, or asks what such a migration would cost, even if they don't mention smarty2twig. Don't translate Smarty templates by hand before trying it.
license: MIT
compatibility: PHP 8.1+ (with the tokenizer extension) and Composer
---

# Smarty to Twig with smarty2twig

The tool converts all templates in one run, installs a Twig based drop-in replacement for the `Smarty` class (`smarty-twig/`)
and renames the templates in the PHP code. So `new Smarty()`, `->assign()`, `->display()` and the project's plugins keep working.

Your job is the part the tool can't do: choose the options, fix what the report lists, and prove that the pages are still the same.
Don't translate templates by hand. Smarty and Twig differ in many small ways (scopes, `{strip}`, whitespace, loop variables, captures)
which the converter knows and which are easy to miss.

## 1. Get the tool

If this file is part of a smarty2twig checkout, the tool is two directories above it. Otherwise clone it **outside** of the project:

```bash
git clone --depth 1 https://github.com/voku/smarty2twig.git /tmp/smarty2twig
composer install --working-dir=/tmp/smarty2twig    # needed: Twig for linting, Smarty 4 for verify.php
```

## 2. Save the output of the old application

Do this first, with the untouched project: after the conversion there is no Smarty left to compare with.

- The working tree should be clean. Work on a branch, so everything can be undone.
- Find a way to render pages without a browser: a CLI entry point, `php -S` + `curl`, the project's own tests, or a small script
  which assigns typical data and calls `fetch()`. Cover different templates, the empty list and the error case, not only the start page.
- Save the HTML outside of the project (`/tmp/before/...`). Use `php -d display_errors=stderr`: PHP warnings contain the names of
  compiled files, they would differ in any case.

If the application can't run here (no database, missing credentials), go on with `verify.php` alone, and say so at the end.

## 3. Try it

```bash
php /tmp/smarty2twig/smarty2twig.php /path/to/project /tmp/try      # converts a copy, the project isn't touched
php /tmp/smarty2twig/verify.php /path/to/project                    # renders every template with Smarty and with Twig, made-up data
```

`smarty2twig.php` exits with `0` (fine), `1` (finished, but there are TODOs) or `2` (wrong arguments). Read `/tmp/try/smarty2twig-report.md`:

- **template directories**, **delimiters**, **autoescape**: detected, but wrong values spoil everything that follows.
  Override them with `--templates=DIR`, `--left= --right=`, `--autoescape=off|raw|html`.
- The number of templates. Too few: other extension (`--tpl-ext=.html`). Too many: `--skip=DIR` for third-party code and compiled templates.
- **Unknown plugins & functions**: find out where they are registered (a dependency?). If nowhere, the old page was broken, too.

`verify.php` takes the project **before** the conversion and converts the `.tpl` files itself. It exits with `1` if there are differences.

- "Different": look at each one, but it can also be the made-up data. "Only different whitespace" can be ignored.
- "Skipped" templates: Smarty couldn't render them with made-up data. Not checked, but not broken either. (Skipped *renderings* don't
  matter, as long as the template was rendered with some of the data sets.)
- Plugins, constants and PHP classes are replaced by stand-ins. "Same output" says nothing about them, that's what the saved pages are for.
- With hundreds of templates start with `--seeds=2` and a part of the path: `verify.php /path/to/project templates/admin --seeds=2 --show=20`.

## 4. Fix the findings in the Smarty version first

Whenever it's possible, change the `.tpl` and PHP files **before** the conversion, so that the tool can convert them. Then the old Smarty
can test the change, `verify.php` covers it, and the conversion can be repeated at any time. `verify.php` never sees manual changes in
`.twig` files, and `--force` overwrites them, so keep those few and make them last.

1. Fix the findings from the report and the ones it can't see (both below).
2. Render the pages again, still with Smarty, and diff them with `/tmp/before`. They have to be the same.
3. Commit (if you may), so the conversion is a separate step.

| Finding | Fix |
| --- | --- |
| `Twig: ...` in a `.twig` file | The template has a syntax error, usually caused by another TODO in the same file. Fix that one first. |
| inline template `fetch('string:...')` | Move it into a `.tpl` file. |
| dynamic `{capture name="x_$id"}` | `{capture assign=html}...{/capture}{append var=x index=$id value=$html}`, then `{$x[$id]}`. |
| `{php}`, `{include_php}` | Move the code to PHP and assign the result, or register a function plugin. |
| dynamic `{block name=$x}` or `{function name=$x}` | Fixed names with `{if}`, or a plain `{include}`. |
| assigning to object properties | Do it in PHP before the template is rendered. |
| `$smarty.current_dir` & other `$smarty.*` | Assign the value in PHP. |
| pre, post & variable filters (`registerFilter()`) | They have no effect anymore: apply the change to the templates. Output filters still work. |
| compiler plugins (`compiler.foo.php`, `registerPlugin('compiler', ...)`) | They return PHP code for Smarty's compiled templates: write a function or block plugin instead. |
| "default modifiers are ignored" | Use the same list of strings for all Smarty objects (`setDefaultModifiers(['trim', 'escape'])`, no variables), then they are added to the templates. Or add them to the `.tpl` files. An error means that the output isn't escaped anymore: XSS. |
| "default modifiers because of this line, they are added to all templates" | Nothing to do if all Smarty objects have them. Otherwise remove the line from the PHP code and add the modifiers to the `.tpl` files which need them. |
| "the project escapes its output" | `--autoescape=raw` would add `\|raw` to values which are escaped now. Convert without it, or with `--autoescape=html` if `--no-php` is used. |
| extensions of Smarty 5 (`addExtension()`) | Register their plugins with `registerPlugin()`. |
| own template resources (database) | Write the stored templates to files, convert them with `--no-php --templates=.`, store the result. Add a loader: `$smarty->getTwig()->setLoader(new ChainLoader([...]))`. |
| `{eval}`, stored template snippets | Same: the content has to be Twig code from now on. |
| security policy (`Smarty_Security`) | **Has no effect anymore.** Tell the user. If untrusted people edit templates, it needs Twig's sandbox: `$smarty->getTwig()->addExtension(new SandboxExtension($policy, true))`, for every Smarty object and before the first template. |
| `date_format` with month or day names (only reported if the project calls `setlocale()`) | Always English now. Use `format_datetime` of `twig/intl-extra` or format the date in PHP. |
| output cache | Every request renders the template. Only matters for slow pages. |

These differences are **not** in the report, so search for them:

- Classes with `__get()` but without `__isset()`: Twig prints nothing for `{$object->name}`. Add `__isset()`.
  `grep -rl --include=*.php --exclude-dir=vendor 'function __get' . | xargs -r grep -L 'function __isset'`
- `{foreach}` over a single value: Smarty runs once, Twig doesn't run at all. Pass an array.
- `{$string[0]}` is empty in Twig: use `|substr:0:1`.
- `|date_format` with something that isn't a date: Smarty prints today, Twig throws an exception.

The known differences are in the README of the tool.

## 5. Convert

Use the options you found in section 3.

```bash
php /tmp/smarty2twig/smarty2twig.php /path/to/project      # in place: writes the .twig files next to the .tpl files, keeps the .tpl files
cd /path/to/project && composer update twig/twig smarty/smarty      # if composer.json was changed
```

If Smarty wasn't installed with Composer: `composer require twig/twig:^3.21`, and `smarty-twig/bootstrap.php` has to be loaded before the
first `new Smarty()`.
A second path converts into a copy instead. The copy has no `.git`, `vendor` and `composer.lock`.

Read the diff of the PHP files. Template names which are put together at runtime (`$page . '.tpl'`) are renamed as well, but names in a
database or in config files are not: `grep -rn '\.tpl' --include=*.php --include=*.yml --include=*.json --include=*.xml --exclude-dir=vendor --exclude-dir=smarty-twig .`

Remaining problems are marked in the templates: `grep -rn 'TODO smarty2twig' --include=*.twig .`

## 6. Compare

Render the same pages again and diff them with the saved ones. Do it twice: the first run fills the Twig cache (`twig/` in the compile
directory, see `setCompileDir()`), the second one uses it. Expected differences:

- `|escape:'javascript'`: everything except letters and digits is written as `\u0022`, `\u0020`, ... The value of the string is the
  same. If there are many of them, decode the `\uXXXX` (and `\"`, `\'`, `\/`) in both files before you compare.
- whitespace, e.g. indentation or an empty line, and `date_format:"%e"` without the leading space
- `|escape` in a project with `$escape_html`: escaped once instead of twice

Everything else is a finding. Pay attention to text that is **missing**, because Twig prints nothing for unknown variables instead of
failing, and to `<`, `&` and quotes, which show whether the escaping is still the same. Fix the cause (section 4), convert again with
`--force`, compare again.

## 7. Clean up

- Remove the `.tpl` files if the comparison is fine: run the converter again with the same options and `--delete`. It keeps the `.tpl` file if the `.twig` file
  was changed by hand, remove those yourself.
- Remove `smarty2twig-report.md`, a bundled copy of Smarty and Smarty-only code (plugin directories are still needed!).
- Delete the compiled files of Smarty (`*.tpl.php` in the compile directory).
- `smarty-twig/` stays, the application needs it.
- Compare the pages a last time from a fresh clone + `composer install`: that finds files which only exist on this machine.

Tell the user: how many templates were converted, which pages you compared and how, the differences that are left, what you could **not**
check (skipped templates, pages without test data), and the security policy or cache if the project had one.

## Only the templates, for an own Twig or Symfony

```bash
php /tmp/smarty2twig/smarty2twig.php /path/to/project /path/to/output --no-php --autoescape=raw --ext=.html.twig
```

`--autoescape=raw` marks every value which was not escaped before with `|raw`: the output stays the same, and the places where an XSS
hole could be are easy to find. Don't just remove them all, some values are HTML on purpose. The templates still need a few functions
and filters: copy `runtime/SmartyTwig.php` and call `SmartyTwig::install($twig, ['/path/to/smarty/plugins'])`.
