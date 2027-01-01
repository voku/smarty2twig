# Test suites of other projects

Templates from the tests of Smarty itself and of similar projects. `tests/run.php` renders every case with real Smarty 4 and with
the converted Twig and compares the output, in three modes (without `$escape_html`, with it, and with `|raw`), and with a default
modifier. So the suites only need templates and data, the expected results of the original tests are not used.

| File | Cases | From | License |
| --- | --- | --- | --- |
| `smarty.txt` | 1166 | [smarty-php/smarty](https://github.com/smarty-php/smarty) v4.6.5 (90a4fc6fe7), `tests/UnitTests` | LGPL-3.0, [`LICENSE-smarty`](LICENSE-smarty) |
| `jsmart.txt` | 648 | [umakantp/jsmart](https://github.com/umakantp/jsmart) (3ec0ce2657), [miroshnikov/jsmart](https://github.com/miroshnikov/jsmart) (98b66e0a35): Smarty in JavaScript | MIT, © 2016 Max Miroshnikov, © 2021 Umakant Patil |
| `oxid.txt` | 307 | [OXID-eSales/smarty-to-twig-converter](https://github.com/OXID-eSales/smarty-to-twig-converter) (fe6299f678), [AuchKeiner/to-twig](https://github.com/AuchKeiner/to-twig) (5bc8bf8911): converters | MIT, © 2013 sankar suda |
| `syntax.txt` | 577 | [Osso/smartytotwig](https://github.com/Osso/smartytotwig) (3f5a5e695c): converter, [3n9/smartyast](https://github.com/3n9/smartyast) (5ca39e8563): parser | MIT, © 2014 Alessio Deiana, © 2026 3n9 |
| `regressions.txt` | 68 | our own: bugs found by code reviews, not taken from another project | MIT |
| `modifiers.txt` | 30 | our own: default modifiers | MIT |

The cases are adapted, not copied one to one: reduced to templates and data, with other names for the test classes and functions
(see `plugins.php`), and combined with more variants. Only used for testing, nothing of it ends up in converted projects.

Left out: tests of Smarty's API, cache, security policies and resources, invalid templates (there is no output to compare with),
output which depends on the time or on the network, plugins which only exist in one project (`{oxmultilang}`, `{t}`), and one
`{block append}` + `$smarty.block.child` case where Smarty 4 never comes back.

## Format

Cases are separated by a line with `---`, the part in front of the first one contains comments and default files.

```
{include file="foo.tpl"} {$x}
>>> foo.tpl
another template
>>> app.conf
config = file
>>> data.json
{"x": "the variables"}
>>> settings.json
{"left": "[{", "right": "}]"}
```

All settings are optional:

| Setting | |
| --- | --- |
| `left`, `right`, `auto_literal` | like in Smarty |
| `modes` | only `off`, `html` or `raw`, e.g. because `{$x\|escape}` isn't escaped twice on purpose |
| `default_modifiers` | `["trim", "escape:\"url\""]` |
| `twig` | the output of Twig, for the known differences of the main README. The test fails if there is no difference anymore. |
| `report` | can't be converted, this text has to be in a warning or error of the report |
| `then` | more templates, fetched after this one with the same Smarty object: `["foo.tpl"]`; their output is added |
| `smarty5` | the output of Smarty 5.9.5, for syntax which Smarty 4 doesn't know |

```bash
php tests/run.php '#oxid-12-off' -v     # one case in one mode
php tests/run.php '{cycle'              # everything which contains this text
for i in 1 2 3 4; do php tests/run.php $i/4 & done; wait     # in parallel
```
