<?php
/**
 * SmartyTwig — runtime for projects converted by smarty2twig.
 *
 *  1. SmartyTwig           drop-in replacement for the `Smarty` class, renders the converted *.twig files
 *  2. SmartyTwigExtension  the Smarty features Twig has no equivalent for (plugins, {strip}, {break}, {html_options}, ...)
 *
 * Plain Twig / Symfony, without the drop-in class:   SmartyTwig::install($twig, ['/path/to/plugins']);
 */

declare(strict_types=0);

use Twig\Compiler;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\Extension\GlobalsInterface;
use Twig\Markup;
use Twig\Attribute\FirstClassTwigCallableReady;
use Twig\Node\BlockNode;
use Twig\Node\BlockReferenceNode;
use Twig\Node\CaptureNode;
use Twig\Node\Expression\FilterExpression;
use Twig\Node\ForNode;
use Twig\Node\ModuleNode;
use Twig\Node\Node;
use Twig\Node\Nodes;
use Twig\Node\TextNode;
use Twig\NodeVisitor\NodeVisitorInterface;
use Twig\Token;
use Twig\TokenParser\AbstractTokenParser;
use Twig\TwigFilter;
use Twig\TwigFunction;

class SmartyTwigException extends RuntimeException
{
}

/** stands in for Smarty_Security, Smarty_Resource, ... */
#[AllowDynamicProperties]
class SmartyTwigStub
{
}

/** the $compiler of modifiercompiler plugins */
#[AllowDynamicProperties]
class SmartyTwigCompiler
{
    public bool $raw = false;

    public function setRawOutput(bool $raw): void
    {
        $this->raw = $raw;
    }

    public function getSmarty(): SmartyTwig
    {
        return SmartyTwig::last();
    }

    public function __get(string $name)
    {
        return $name === 'smarty' || $name === 'template' ? SmartyTwig::last() : null;
    }
}

// ------------------------------------------------------------------------------------------------ drop-in Smarty class

#[AllowDynamicProperties]
class SmartyTwig
{
    const SMARTY_VERSION = '4.0.0-twig';
    const SCOPE_LOCAL = 1;
    const SCOPE_PARENT = 2;
    const SCOPE_TPL_ROOT = 4;
    const SCOPE_ROOT = 8;
    const SCOPE_SMARTY = 16;
    const SCOPE_GLOBAL = 32;
    const PLUGIN_FUNCTION = 'function';
    const PLUGIN_BLOCK = 'block';
    const PLUGIN_COMPILER = 'compiler';
    const PLUGIN_MODIFIER = 'modifier';
    const PLUGIN_MODIFIERCOMPILER = 'modifiercompiler';
    const FILTER_PRE = 'pre';
    const FILTER_POST = 'post';
    const FILTER_OUTPUT = 'output';
    const FILTER_VARIABLE = 'variable';
    const DEBUG_OFF = 0;
    const DEBUG_ON = 1;
    const DEBUG_INDIVIDUAL = 2;
    const CLEAR_EXPIRED = -1;
    const CACHING_OFF = 0;
    const CACHING_LIFETIME_CURRENT = 1;
    const CACHING_LIFETIME_SAVED = 2;
    const COMPILECHECK_OFF = 0;
    const COMPILECHECK_ON = 1;
    const COMPILECHECK_CACHEMISS = 2;

    /** Where plugin files (function.foo.php, modifier.bar.php, ...) are searched; filled by bootstrap.php */
    public static array $defaultPluginDirs = [];
    /** Extension of the converted templates; "foo.tpl" is mapped to "foo<ext>" at runtime. */
    public static string $twigExt = '.twig';
    public static string $tplExt = '.tpl';
    /** 'html' if the Smarty project was running with $escape_html = true */
    public static string|false $defaultAutoescape = false;
    /** @var list<string> default modifiers like 'escape:url', if they are part of the converted templates */
    public static array $templateModifiers = [];
    /** the project was running with Smarty 5 */
    public static bool $smarty5 = false;

    /** raw values, like $tpl_vars */
    public static array $global_tpl_vars = [];
    private const SETTINGS = ['template_dir', 'compile_dir', 'config_dir', 'cache_dir', 'plugins_dir', 'escape_html', 'default_modifiers'];
    private static ?self $last = null;
    private static ?self $running = null;

    // Smarty 2 style config through properties is still very common
    public $template_dir = './templates';
    public $compile_dir = './templates_c';
    public $config_dir = './configs';
    public $cache_dir = './cache';
    public $plugins_dir = [];
    public $escape_html = null;
    /** they are part of the converted templates, only "escape" has an effect here: it turns on the autoescaping */
    public $default_modifiers = [];
    public $debugging = false;
    public $caching = 0;
    public $cache_lifetime = 3600;
    public $compile_check = true;
    public $force_compile = false;
    public $error_reporting = null;
    public $left_delimiter = '{';
    public $right_delimiter = '}';

    /** @var array<string, mixed> raw values (not Smarty_Variable objects) */
    public $tpl_vars = [];
    /** plugins & templates do $template->smarty->... */
    public $smarty;
    public ?string $template_resource = null;
    public $parent = null;

    /** @internal */ public array $registered = [];
    /** @internal */ public array $configVars = [];
    /** while a template is running: the config variables without the ones which are local in a template */
    private ?ArrayObject $globalConfig = null;
    /** an object of createTemplate() or createData(): $smarty has the settings and plugins */
    private bool $isChild = false;
    /** if createTemplate() has made this object for its template: the one it was called on */
    private ?self $origin = null;
    private SmartyTwigShared $shared;

    public function __construct()
    {
        $this->smarty = $this;
        $this->shared = new SmartyTwigShared();
        self::$last = $this;
        if (isset($_SERVER['SCRIPT_NAME'])) {
            self::$global_tpl_vars['SCRIPT_NAME'] = $_SERVER['SCRIPT_NAME']; // {$SCRIPT_NAME} always exists
        }
    }

    /** like in Smarty: a clone has its own settings, variables and plugins */
    public function __clone()
    {
        if ($this->isChild) {
            return;
        }
        if (self::$smarty5) { // the plugins and filters are still the same ones
            $this->registered = &$this->smarty->registered;
        }
        foreach (self::SETTINGS as $name) { // they can be references, see child()
            $value = $this->$name;
            unset($this->$name);
            $this->$name = $value;
        }
        $this->configVars = $this->globalConfig?->getArrayCopy() ?? $this->configVars;
        $this->globalConfig = $this->origin = null;
        $this->smarty = $this;
    }

    // ---- variables

    public function assign($var, $value = null, $nocache = false)
    {
        foreach (is_array($var) ? $var : [$var => $value] as $k => $v) {
            if ($k !== '') {
                $this->tpl_vars[$k] = $v;
            }
        }

        return $this;
    }

    public function assignByRef($var, &$value, $nocache = false)
    {
        $this->tpl_vars[$var] = &$value;

        return $this;
    }

    public function assignGlobal($var, $value = null, $nocache = false)
    {
        self::$global_tpl_vars[$var] = $value;

        return $this;
    }

    public function append($var, $value = null, $merge = false, $nocache = false)
    {
        foreach (is_array($var) ? $var : [$var => $value] as $k => $v) {
            $cur = (array)($this->tpl_vars[$k] ?? []);
            if ($merge && is_array($v)) {
                $cur = array_replace($cur, $v);
            } else {
                $cur[] = $v;
            }
            $this->tpl_vars[$k] = $cur;
        }

        return $this;
    }

    public function appendByRef($var, &$value, $merge = false)
    {
        return $this->append($var, $value, $merge);
    }

    public function clearAssign($var)
    {
        foreach ((array)$var as $k) {
            unset($this->tpl_vars[$k]);
        }

        return $this;
    }

    public function clearAllAssign()
    {
        $this->tpl_vars = [];

        return $this;
    }

    public function getTemplateVars($name = null, $parent = null, $searchParents = true)
    {
        $all = $this->allVars();

        return $name === null ? $all : ($all[$name] ?? null);
    }

    public function hasVariable($name): bool
    {
        return isset($this->allVars()[$name]);
    }

    public function getGlobal($name = null)
    {
        return match (true) {
            $name === null => self::$global_tpl_vars,
            array_key_exists($name, self::$global_tpl_vars) => self::$global_tpl_vars[$name],
            default => '',
        };
    }

    public function getVariable($name)
    {
        return new ArrayObject(['value' => $this->getTemplateVars($name)], ArrayObject::ARRAY_AS_PROPS);
    }

    public function getValue($name)
    {
        return $this->getTemplateVars($name);
    }

    private function allVars(): array
    {
        $inherited = $this->parent instanceof self ? $this->parent->allVars() : self::$global_tpl_vars;

        return $this->tpl_vars + $inherited;
    }

    // ---- rendering

    public function fetch($template = null, $cacheId = null, $compileId = null, $parent = null, $display = false)
    {
        if ($parent === true || $display === true) { // Smarty 2: fetch($tpl, $cache_id, $compile_id, $display)
            echo $this->fetch($template, $cacheId, $compileId);

            return null;
        }
        foreach ([$template, $cacheId, $parent] as $arg) {
            if ($arg instanceof self && $arg !== $this) {
                if ($arg === $template) { // fetch($templateObject)
                    return $arg->fetch();
                }
                return $this->createTemplate((string)$template, $arg, null, null, false)->fetch(); // fetch($tpl, $data)
            }
        }
        $name = $template ?? $this->template_resource ?? throw new SmartyTwigException('No template given.');
        $smarty = $this->smarty;
        [$running, self::$running] = [self::$running, $smarty];
        $config = SmartyTwigExtension::savedConfig($smarty, true); // {config_load} is local, also if there is an exception
        $isOutermost = $smarty->globalConfig === null;
        $smarty->globalConfig ??= $config;
        $smarty->configVars = $this->getConfigVars();
        $user = $smarty->shared->user ?? $smarty->origin;
        try {
            $html = $this->getTwig()->render((string)$name, $this->allVars());
            foreach ($smarty->registered['output'] ?? [] as $filter) {
                $html = $filter($html, $this);
            }
        } finally {
            SmartyTwigExtension::restoreConfig($smarty, $config);
            $smarty->globalConfig = $isOutermost ? null : $smarty->globalConfig;
            [self::$last, self::$running] = [$running ?? $user ?? $smarty, $running];
            $user?->getTwig();
        }

        return $html;
    }

    public function display($template = null, $cacheId = null, $compileId = null, $parent = null)
    {
        echo $this->fetch($template, $cacheId, $compileId, $parent === true ? null : $parent);
    }

    public function templateExists($name)
    {
        $user = $this->smarty->shared->user;
        try {
            return $this->getTwig()->getLoader()->exists((string)$name);
        } finally {
            $user?->getTwig();
        }
    }

    public function createTemplate($template, $cacheId = null, $compileId = null, $parent = null, $doClone = true)
    {
        $smarty = $this->smarty;
        if ($doClone && !self::$smarty5) { // $tpl->escape_html = true, $tpl->registerPlugin(), ... are only for this template
            $smarty = clone $smarty;
            $smarty->origin = $this->smarty->origin ?? $this->smarty;
        }
        $tpl = $smarty->child();
        $tpl->template_resource = (string)$template;
        $tpl->parent = $this->smarty;
        foreach ([$cacheId, $parent] as $arg) {
            if (is_array($arg)) {
                $tpl->tpl_vars = $arg;
            } elseif ($arg instanceof self) {
                $tpl->parent = $arg;
            }
        }

        return $tpl;
    }

    public function createData($parent = null)
    {
        $data = $this->smarty->child();
        $data->parent = $parent;

        return $data;
    }

    /** a copy without variables; not "new static()", because constructors of subclasses can do everything */
    private function child(): static
    {
        $child = clone $this;
        $child->isChild = true;
        $child->smarty = $this;
        $child->tpl_vars = $child->configVars = [];
        $child->parent = $child->template_resource = null;
        foreach (self::$smarty5 ? [] : self::SETTINGS as $name) { // $tpl->escape_html is $tpl->smarty->escape_html; Smarty 5 has no such properties
            $child->$name = &$this->$name;
        }

        return $child;
    }

    // ---- plugins

    public function registerPlugin($type, $name, $callback, $cacheable = true, $cacheAttr = null)
    {
        $this->smarty->registered[$type][$name] = $callback;

        return $this;
    }

    public function unregisterPlugin($type, $name)
    {
        unset($this->smarty->registered[$type][$name]);

        return $this;
    }

    public function registerObject($name, $object, ...$ignored)
    {
        $this->smarty->registered['object'][$name] = $object;

        return $this;
    }

    public function getRegisteredObject($name)
    {
        return $this->smarty->registered['object'][$name] ?? throw new SmartyTwigException("Object '$name' is not registered");
    }

    public function unregisterObject($name)
    {
        unset($this->smarty->registered['object'][$name]);

        return $this;
    }

    public function registerClass($name, $class)
    {
        $this->smarty->registered['class'][$name] = $class;

        return $this;
    }

    public function registerFilter($type, $callback, $name = null)
    {
        if ($type === 'output') {
            $name ??= self::filterName($callback);
            if ($name === null) {
                $this->smarty->registered['output'][] = $callback;
            } else {
                $this->smarty->registered['output'][$name] = $callback;
            }
        } else {
            trigger_error("smarty2twig: '$type' filters have no Twig equivalent and are ignored", E_USER_WARNING);
        }

        return $this;
    }

    public function unregisterFilter($type, $name)
    {
        unset($this->smarty->registered[$type][is_string($name) ? $name : self::filterName($name) ?? '']);

        return $this;
    }

    /** like in Smarty: a filter which is registered twice only runs once; closures replace each other in Smarty 4, in Smarty 5 they have no name */
    private static function filterName($callback): ?string
    {
        return match (true) {
            is_array($callback) => (is_object($callback[0]) ? $callback[0]::class : $callback[0]) . "_$callback[1]",
            is_string($callback) => $callback,
            default => self::$smarty5 ? null : 'closure',
        };
    }

    public function loadFilter($type, $name)
    {
        if ($type === 'output' && $name === 'trimwhitespace') {
            return $this; // cosmetics only
        }
        $fn = "smarty_{$type}filter_$name";
        self::loadPluginFile("{$type}filter.$name.php");

        return $this->registerFilter($type, $fn);
    }

    public function unloadFilter($type, $name)
    {
        return $this->unregisterFilter($type, "smarty_{$type}filter_$name");
    }

    /** @internal finds the callback of a registered or file based Smarty plugin */
    public static function plugin(string $type, string $name): ?callable
    {
        $cb = self::last()->smarty->registered[$type][$name] ?? null;
        if ($cb !== null) {
            return is_string($cb) && !is_callable($cb) ? null : (is_callable($cb) ? $cb : null);
        }
        $fn = "smarty_{$type}_$name";
        if (!function_exists($fn)) {
            self::loadPluginFile("$type.$name.php");
        }

        return function_exists($fn) ? $fn : null;
    }

    private static function loadPluginFile(string $file): bool
    {
        foreach (array_merge((array)(self::last()->smarty->plugins_dir ?? []), self::$defaultPluginDirs) as $dir) {
            if (is_file("$dir/$file")) {
                include_once "$dir/$file";

                return true;
            }
        }

        return false;
    }

    /** @internal the object handed to Smarty plugins as $template / $smarty; writes end up in the Twig context */
    public static function pluginTemplate(array $context): self
    {
        $tpl = self::last()->smarty->child();
        $tpl->template_resource = '';
        $tpl->tpl_vars = $context;

        return $tpl;
    }

    // ---- config files

    public function configLoad($file, $section = null)
    {
        $vars = self::parseConfig($this->findConfig($file), $section);
        if ($this !== $this->smarty && $this->smarty->globalConfig === null) { // $smarty->createTemplate('foo.tpl')->configLoad('foo.conf')
            $this->configVars = array_replace($this->configVars, $vars);
        } else {
            SmartyTwigExtension::addConfig($vars, $this->smarty, $this === $this->smarty ? 'global' : 'local');
        }

        return $this;
    }

    public function getConfigVars($name = null)
    {
        $vars = match (true) {
            $this === $this->smarty => $this->globalConfig?->getArrayCopy() ?? $this->configVars,
            $this->parent instanceof self => array_replace($this->parent->getConfigVars(), $this->configVars),
            default => array_replace($this->smarty->configVars, $this->configVars), // plugins get the ones of the running template
        };

        return $name === null ? $vars : ($vars[$name] ?? '');
    }

    /** like getConfigVars($name), but null if it doesn't exist */
    public function getConfigVariable($name = null)
    {
        return $this->getConfigVars()[$name ?? ''] ?? null;
    }

    public function hasConfigVariable($name): bool
    {
        return isset($this->getConfigVars()[$name]);
    }

    public function clearConfig($name = null)
    {
        $clear = static fn (array $vars) => $name === null ? [] : array_diff_key($vars, [$name => true]);
        $global = $this->smarty->globalConfig;
        if ($global !== null && $this === $this->smarty) { // the running templates keep them
            $global->exchangeArray($clear($global->getArrayCopy()));
        } else {
            $this->configVars = $clear($this->configVars);
        }
        if ($global !== null && $this !== $this->smarty) { // only the ones of the template
            $this->smarty->configVars = $clear($this->smarty->configVars) + $global->getArrayCopy();
        }

        return $this;
    }

    /** @internal */
    public function findConfig(string $file): string
    {
        $file = preg_replace('~^file:~', '', $file);
        foreach (array_merge([''], (array)$this->smarty->config_dir) as $dir) {
            $path = $dir === '' ? $file : rtrim($dir, '/') . '/' . $file;
            if (is_file($path)) {
                return $path;
            }
        }
        throw new SmartyTwigException("Unable to load config file '$file' from " . implode(', ', (array)$this->smarty->config_dir));
    }

    /** @internal */
    public static function parseConfig(string $path, $section = null): array
    {
        $src = str_replace(["\r\n", "\r"], "\n", (string)file_get_contents($path));
        $vars = [];
        $cur = null;
        $re = '~\G(?:\h*(?:[#;][^\n]*)?\n'                                      // blank / comment
            . '|\h*\[\h*(?<hidden>\.?)(?<sec>[^\]\n]+?)\h*\]\h*(?:\n|$)'        // [section]
            . '|\h*(?<k>\w[\w.-]*)\h*=\h*(?:"""(?<t>.*?)"""|"(?<d>(?:\\\\.|[^"\\\\])*)"|\'(?<s>(?:\\\\.|[^\'\\\\])*)\'|(?<b>[^\n]*?))\h*(?:\n|$)'
            . '|[^\n]*\n)~s';
        for ($p = 0, $n = strlen($src); $p < $n && preg_match($re, $src, $m, PREG_UNMATCHED_AS_NULL, $p) && $m[0] !== ''; $p += strlen($m[0])) {
            if (isset($m['sec'])) {
                $cur = $m['hidden'] === '.' ? false : $m['sec'];
            } elseif (isset($m['k']) && $cur !== false && ($cur === null || in_array($cur, (array)$section, true))) {
                $b = $m['b'];
                $vars[$m['k']] = $m['t'] ?? (isset($m['d']) ? stripcslashes($m['d']) : null) ?? $m['s'] ?? match (true) {
                    (bool)preg_match('~^(true|yes|on)$~i', $b) => true,
                    (bool)preg_match('~^(false|no|off)$~i', $b) => false,
                    (bool)preg_match('~^-?\d+$~', $b) => (int)$b,
                    is_numeric($b) => (float)$b,
                    default => $b,
                };
            }
        }

        return $vars;
    }

    // ---- directories & settings

    public function setTemplateDir($dir)
    {
        $this->template_dir = $dir;

        return $this;
    }

    public function addTemplateDir($dir, $key = null)
    {
        $dirs = (array)$this->template_dir;
        foreach ((array)$dir as $k => $d) {
            $key = $key ?? (is_string($k) ? $k : null);
            $key === null ? $dirs[] = $d : $dirs[$key] = $d;
            $key = null;
        }
        $this->template_dir = $dirs;

        return $this;
    }

    public function getTemplateDir($index = null)
    {
        $dirs = array_map(self::slash(...), (array)$this->template_dir);

        return $index === null ? $dirs : ($dirs[$index] ?? null);
    }

    public function prependTemplateDir($dir)
    {
        $dirs = (array)$this->template_dir;
        array_unshift($dirs, $dir); // keeps the keys of 'theme' => 'foo/'
        $this->template_dir = $dirs;

        return $this;
    }

    public function getConfigDir($index = null)
    {
        $dirs = array_map(self::slash(...), (array)$this->config_dir);

        return $index === null ? $dirs : ($dirs[$index] ?? null);
    }

    public function getPluginsDir()
    {
        return array_map(self::slash(...), (array)$this->plugins_dir);
    }

    public function getCompileDir()
    {
        return self::slash($this->compile_dir);
    }

    public function getCacheDir()
    {
        return self::slash($this->cache_dir);
    }

    private static function slash($dir): string
    {
        return rtrim((string)$dir, '/') . '/';
    }

    public function addPluginsDir($dir)
    {
        $this->plugins_dir = array_merge((array)$this->plugins_dir, (array)$dir);

        return $this;
    }

    public function addConfigDir($dir, $key = null)
    {
        $this->config_dir = array_merge((array)$this->config_dir, (array)$dir);

        return $this;
    }

    public function isCached(...$ignored)
    {
        return false; // Smarty's output cache is not emulated; Twig only caches compiled templates
    }

    /** Smarty 3; unknown variables are never an error in Twig */
    public static function muteExpectedErrors()
    {
    }

    public static function unmuteExpectedErrors()
    {
    }

    public function isMutingUndefinedOrNullWarnings(): bool
    {
        return true;
    }

    /** snake_case (Smarty 2), get/set of settings, and everything that is a no-op with Twig */
    public function __call($name, $args)
    {
        static $noop = ['enablesecurity', 'disablesecurity', 'testinstall', 'loadplugin', 'setautoloadfilters', 'addautoloadfilters',
            'addliterals', 'registercacheresource', 'registerresource', 'registerdefaultpluginhandler', 'registerdefaulttemplatehandler',
            'registerdefaultconfighandler', 'unregistercacheresource', 'unregisterresource', 'gettags', '_checkplugins', 'triggererror', 'usesubdirs',
            'muteundefinedornullwarnings'];
        static $counting = ['clearcache', 'clearallcache', 'clearcachebyid', 'clearcompiledtemplate', 'compilealltemplates', 'compileallconfig'];

        if (preg_match('~^(register|unregister)_(function|block|modifier|compiler_function)$~', $name, $m)) {
            return $this->{$m[1] . 'Plugin'}(str_replace('_function', '', $m[2]), ...array_slice($args, 0, 2));
        }
        $camel = lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $name))));
        if ($name === 'trigger_error') {
            return trigger_error('Smarty error: ' . $args[0], $args[1] ?? E_USER_WARNING);
        }
        if (in_array(strtolower($camel), $noop, true)) {
            return $this;
        }
        if (in_array(strtolower($camel), $counting, true)) {
            return 0; // the number of files
        }
        if ($camel !== $name && method_exists($this, $camel)) {
            if (str_ends_with($camel, 'ByRef')) { // __call() has no references, so assign_by_ref() is a by-value assign
                return $this->{substr($camel, 0, -5)}(...$args);
            }

            return $this->$camel(...$args);
        }
        if (preg_match('~^([gs]et)([A-Z]\w*)$~', $camel, $m)) {
            $prop = strtolower(preg_replace('~(?<!^)[A-Z]~', '_$0', $m[2]));
            if ($m[1] === 'get') {
                return $this->$prop ?? null;
            }
            $this->$prop = $args[0] ?? null;

            return $this;
        }
        throw new BadMethodCallException("smarty2twig: Smarty::$name() is not supported by the Twig runtime");
    }

    // ---- Twig

    /**
     * The underlying Twig environment, e.g. to add your own extensions while migrating.
     * It's always the same object, also for clones of $smarty: it may have a sandbox, another loader, ... Only the settings are changed.
     */
    public function getTwig(): Environment
    {
        $s = $this->smarty;
        if ($s !== $this) {
            return $s->getTwig();
        }
        $shared = $this->shared;
        $shared->user = $this;
        if (self::$running === null) { // the plugins belong to the settings
            self::$last = $this;
        }
        $settings = [(array)$this->template_dir, $this->compile_dir, $this->autoescape()];
        if ($settings === $shared->settings) { // legacy code changes the public properties at any time
            return $shared->twig;
        }
        [$dirs, $compileDir, $autoescape] = $settings;
        if ($shared->twig === null) {
            $shared->loader = new SmartyTwigLoader($dirs);
            $shared->twig = new SmartyTwigEnvironment($shared->loader, ['cache' => self::cacheDir($compileDir), 'auto_reload' => true, 'autoescape' => $autoescape, 'strict_variables' => false]);
            self::install($shared->twig, [], true);
        } else {
            if ($dirs !== $shared->settings[0]) {
                $shared->loader->setDirs($dirs);
                self::forgetTemplates($shared->twig->getLoader());
            }
            $compileDir === $shared->settings[1] || $shared->twig->setCache(self::cacheDir($compileDir));
            $autoescape === $shared->settings[2] || $shared->twig->getExtension(Twig\Extension\EscaperExtension::class)->setDefaultStrategy($autoescape);
        }
        $shared->settings = $settings;

        return $shared->twig;
    }

    /** @internal before every template, also for {include}: a plugin can change the settings, or use getTwig() of a clone */
    public static function useSettings(Environment $twig): void
    {
        if (self::$running?->shared->twig === $twig) {
            self::$running->getTwig();
        }
    }

    /** ChainLoader::exists() remembers its results */
    private static function forgetTemplates(Twig\Loader\LoaderInterface $loader): void
    {
        if (!$loader instanceof Twig\Loader\ChainLoader) {
            return;
        }
        array_map(self::forgetTemplates(...), $loader->getLoaders());
        if (property_exists($loader, 'hasSourceCache')) {
            (function () {
                $this->hasSourceCache = [];
            })->call($loader);
        } else { // the only public method which does it, but the chain gets longer every time
            $loader->addLoader(new Twig\Loader\ArrayLoader());
        }
    }

    private static function cacheDir($compileDir): string|false
    {
        is_string($compileDir) && !is_dir($compileDir) && @mkdir($compileDir, 0777, true); // like Smarty

        return is_string($compileDir) && is_dir($compileDir) && is_writable($compileDir) ? rtrim($compileDir, '/') . '/twig' : false;
    }

    private function autoescape(): string|false
    {
        $modifiers = preg_replace('~[\s@"\']+~', '', array_filter((array)$this->default_modifiers, is_string(...)));
        if (preg_grep('~^(?:escape|htmlspecialchars|htmlentities)\b~', array_diff($modifiers, self::$templateModifiers))) {
            return 'html'; // also with $escape_html = false; 'escape:url' is only ok if the templates do it
        }

        return $this->escape_html === null ? self::$defaultAutoescape : ($this->escape_html ? 'html' : false);
    }

    public function setDefaultModifiers($modifiers)
    {
        $this->default_modifiers = (array)$modifiers;

        return $this;
    }

    public function addDefaultModifiers($modifiers)
    {
        $this->default_modifiers = array_merge((array)$this->default_modifiers, (array)$modifiers);

        return $this;
    }

    /** Adds everything the converted templates need to an existing Twig environment. */
    public static function install(Environment $twig, array $pluginDirs = [], bool $lazy = false): Environment
    {
        self::$defaultPluginDirs = array_merge(self::$defaultPluginDirs, $pluginDirs);
        self::$last ??= new self();
        $twig->addExtension(new SmartyTwigExtension());
        if (!$twig->hasExtension(Twig\Extension\StringLoaderExtension::class)) {
            $twig->addExtension(new Twig\Extension\StringLoaderExtension());
        }

        // Smarty can call every PHP function and every plugin, so let Twig do the same for names it doesn't know.
        // $lazy: unknown names are only a problem if the code is executed (the function may be loaded later), again like Smarty.
        $twig->registerUndefinedFunctionCallback(static function (string $name) use ($lazy) {
            if ($name === 'dump') { // {debug} without the DebugExtension
                return (new Twig\Extension\DebugExtension())->getFunctions()[0];
            }
            if (self::plugin('function', $name)) {
                return new TwigFunction($name, static function (array &$context, array $params = []) use ($name) {
                    return SmartyTwigExtension::callFunction($context, $name, $params);
                }, ['needs_context' => true, 'is_safe' => ['html']]);
            }

            return $lazy || function_exists($name) || self::plugin('modifier', $name) ? new TwigFunction($name, static function (array &$context, ...$a) use ($name) {
                if (function_exists($name)) {
                    return $name(...$a);
                }
                if (SmartyTwig::plugin('function', $name)) {
                    return SmartyTwigExtension::callFunction($context, $name, ...$a);
                }
                $cb = SmartyTwig::plugin('modifier', $name) ?? throw new SmartyTwigException("Unknown function or plugin '$name'"); // {my_modifier($x)}

                return $cb(...$a);
            }, ['needs_context' => true]) : false;
        });
        $twig->registerUndefinedFilterCallback(static function (string $name) use ($lazy) {
            if (self::plugin('modifier', $name) || self::plugin('modifiercompiler', $name)) {
                return new TwigFilter($name, static fn ($v, ...$a) => SmartyTwigExtension::callModifier($v, $name, $a));
            }

            return $lazy || function_exists($name) ? new TwigFilter($name, static fn (...$a) => function_exists($name) ? $name(...$a) : SmartyTwigExtension::callModifier($a[0], $name, array_slice($a, 1))) : false;
        });

        return $twig;
    }

    /** @internal */
    public static function last(): self
    {
        return self::$running ?? self::$last ??= new self();
    }
}

/** @internal what an object has in common with its clones */
final class SmartyTwigShared
{
    public ?Environment $twig = null;
    public ?SmartyTwigLoader $loader = null;
    /** @var array{}|array{array, mixed, string|false} the settings $twig is using */
    public array $settings = [];
    /** whose settings they are */
    public ?SmartyTwig $user = null;
}

/** Older versions of Twig compile a template only once, even if it's used with and without autoescaping: whoever came first decided about it. */
class SmartyTwigEnvironment extends Environment
{
    public function getTemplateClass(string $name, ?int $index = null): string
    {
        SmartyTwig::useSettings($this);
        $strategy = $this->getExtension(Twig\Extension\EscaperExtension::class)->getDefaultStrategy($name);

        return parent::getTemplateClass($name) . ($strategy === false ? '' : '_' . preg_replace('~\W~', '_', $strategy)) . ($index === null ? '' : "___$index");
    }
}

/** Accepts the old names, too: "foo.tpl", "file:foo.tpl", "[key]foo.tpl" and absolute paths. */
class SmartyTwigLoader extends Twig\Loader\FilesystemLoader
{
    /** @var list<string> */
    private array $dirs = [];

    public function __construct(array $dirs)
    {
        parent::__construct();
        $this->setDirs($dirs);
    }

    /** replaces the template directories, but not what the application has added with addPath() */
    public function setDirs(array $dirs): void
    {
        $added = [];
        foreach ($this->getNamespaces() as $namespace) {
            $added[$namespace] = array_diff($this->getPaths($namespace), $this->dirs);
        }
        $this->setPaths([__DIR__]); // only a directory which exists clears all caches of Twig
        $this->paths = [self::MAIN_NAMESPACE => []];
        $this->dirs = [];
        foreach ($dirs as $key => $dir) {
            if (is_dir((string)$dir)) {
                $this->addPath((string)$dir);
                $this->addPath((string)$dir, (string)$key === (string)(int)$key ? "dir$key" : (string)$key);
                $this->dirs[] = rtrim((string)$dir, '/\\');
            }
        }
        foreach ($added as $namespace => $paths) {
            array_map(fn ($path) => $this->addPath($path, $namespace), $paths);
        }
    }

    /** _self is always the name of the converted file, no matter if the PHP code uses "foo.tpl" or "foo.twig" */
    public function getSourceContext(string $name): Twig\Source
    {
        return parent::getSourceContext(preg_replace('~' . preg_quote(SmartyTwig::$tplExt, '~') . '$~', SmartyTwig::$twigExt, $name));
    }

    protected function findTemplate(string $name, bool $throw = true): ?string
    {
        $name = preg_replace(['~^file:~', '~^\[(\d+)\]~', '~^\[(\w+)\]~', '~' . preg_quote(SmartyTwig::$tplExt, '~') . '$~'], ['', '@dir$1/', '@$1/', SmartyTwig::$twigExt], $name);
        if (preg_match('~^(/|[A-Za-z]:[\\\\/])~', $name) && is_file($name)) {
            return $name;
        }

        return parent::findTemplate($name, $throw);
    }
}

// ------------------------------------------------------------------------------------------------ Twig extension

class SmartyTwigExtension extends AbstractExtension implements GlobalsInterface
{
    private static array $blockVars = [];
    private static array $exports = [];
    /** @var array<string, array<string, mixed>> template => variables created inside of a loop, see assigned() */
    private static array $assigned = [];
    private static int $exportId = 0;
    /** @var WeakMap<ArrayObject, array{SmartyTwig, bool}>|null config variables as they were before the running templates, see savedConfig() */
    private static ?WeakMap $savedConfigs = null;
    private static array $cycles = [];
    private static array $counters = [];

    public function getGlobals(): array
    {
        return ['smarty' => new SmartyTwigVars()];
    }

    public function getTokenParsers(): array
    {
        return [new SmartyTwigStripParser('strip'), new SmartyTwigStripParser('nostrip'), new SmartyTwigBlockParser(), new SmartyTwigJumpParser('break'), new SmartyTwigJumpParser('continue')];
    }

    public function getNodeVisitors(): array
    {
        return [new SmartyTwigLoopVisitor(), new SmartyTwigStripVisitor()];
    }

    public function getFunctions(): array
    {
        $ctx = ['needs_context' => true, 'is_safe' => ['html']];
        $html = ['is_safe' => ['html']];
        $f = [
            new TwigFunction('smarty_function', [self::class, 'callFunction'], $ctx),
            new TwigFunction('smarty_object', [self::class, 'callObject'], $ctx),
            new TwigFunction('smarty_insert', [self::class, 'callInsert'], $ctx),
            new TwigFunction('smarty_assign', [self::class, 'assign'], ['needs_context' => true]),
            new TwigFunction('smarty_assigned', [self::class, 'assigned'], ['needs_context' => true]),
            new TwigFunction('smarty_export', [self::class, 'export']),
            new TwigFunction('smarty_import', [self::class, 'import'], ['needs_context' => true]),
            new TwigFunction('smarty_import_start', [self::class, 'importStart'], ['needs_context' => true]),
            new TwigFunction('smarty_block_vars', [self::class, 'blockVars'], ['needs_context' => true]),
            new TwigFunction('smarty_php', static fn (string $fn, ...$args) => $fn(...$args)),
            new TwigFunction('smarty_ref', [self::class, 'callRef'], ['needs_context' => true]),
            new TwigFunction('smarty_static', [self::class, 'callStatic']),
            new TwigFunction('smarty_constant', static fn (string $what, $class = null) => constant(self::resolveClass($what, $class))),
            new TwigFunction('smarty_instanceof', static fn ($o, $class) => $o instanceof $class),
            new TwigFunction('smarty_to_array', static fn ($v) => (array)$v),
            new TwigFunction('smarty_array_set', [self::class, 'arraySet']),
            new TwigFunction('smarty_array_get', [self::class, 'arrayGet']),
            new TwigFunction('smarty_inc', [self::class, 'inc'], ['needs_context' => true]),
            new TwigFunction('smarty_config_load', [self::class, 'configLoad']),
            new TwigFunction('smarty_config_save', [self::class, 'configSave'], ['needs_context' => true]),
            new TwigFunction('smarty_config_restore', [self::class, 'configRestore'], ['needs_context' => true]),
            new TwigFunction('smarty_section', [self::class, 'section']),
            new TwigFunction('smarty_range', [self::class, 'range']),
            new TwigFunction('smarty_forever', static function () { for ($i = 0; ; ++$i) { yield $i; } }),
            new TwigFunction('smarty_cycle', [self::class, 'cycle'], $ctx),
        ];
        foreach (['counter', 'html_options', 'html_radios', 'html_checkboxes', 'html_image', 'html_table', 'html_select_date', 'html_select_time', 'mailto', 'math'] as $name) {
            $method = lcfirst(str_replace('_', '', ucwords($name, '_')));
            $f[] = new TwigFunction($name, [self::class, $method], $ctx);
        }
        $f[] = new TwigFunction('fetch', static fn (array $p) => file_get_contents($p['file']), $html);

        return $f;
    }

    public function getFilters(): array
    {
        $map = [
            'smarty_modifier' => fn ($v, $name, array $args = []) => self::callModifier($v, $name, $args),
            'smarty_escape' => [self::class, 'escape'],
            'smarty_date_format' => [self::class, 'dateFormat'],
            'smarty_capitalize' => [self::class, 'capitalize'],
            'smarty_default' => static fn ($v, $default = '') => $v === null || $v === '' ? $default : $v, // Twig's default replaces false & [], too
            'truncate' => [self::class, 'truncate'],
            'regex_replace' => [self::class, 'regexReplace'],
            'spacify' => static fn ($s, $c = ' ') => implode((string)$c, mb_str_split((string)$s)),
            'strip' => static fn ($s, $r = ' ') => preg_replace('!\s+!u', $r, (string)$s),
            'strip_tags' => static fn ($s, $space = true) => $space === true || $space === 'true' ? preg_replace('!<[^>]*?>!', ' ', (string)$s) : strip_tags((string)$s),
            'indent' => static fn ($s, $n = 4, $c = ' ') => preg_replace('!^!m', str_repeat($c, (int)$n), (string)$s),
            'wordwrap' => [self::class, 'wordwrap'],
            'mb_wordwrap' => [self::class, 'wordwrap'],
            'count_characters' => static fn ($s, $ws = false) => $ws ? mb_strlen((string)$s) : preg_match_all('/[^\s]/u', (string)$s),
            'count_words' => static fn ($s) => preg_match_all('/\p{L}[\p{L}\p{Mn}\p{Pd}\'\x{2019}]*/u', (string)$s),
            'count_sentences' => static fn ($s) => preg_match_all('#\w[\.\?\!](\W|$)#Su', (string)$s),
            'count_paragraphs' => static fn ($s) => preg_match_all('#[\r\n]+#', (string)$s) + 1,
            'unescape' => static fn ($s, $type = 'html', $cs = null) => match ($type) {
                'html' => htmlspecialchars_decode((string)$s, ENT_QUOTES),
                'htmlall', 'entity' => html_entity_decode((string)$s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401, 'UTF-8'),
                'url' => rawurldecode((string)$s),
                default => $s,
            },
            'from_charset' => static fn ($s, $cs = 'ISO-8859-1') => mb_convert_encoding((string)$s, 'UTF-8', $cs),
            'to_charset' => static fn ($s, $cs = 'ISO-8859-1') => mb_convert_encoding((string)$s, $cs, 'UTF-8'),
            'debug_print_var' => static fn ($v) => '<pre>' . htmlspecialchars(print_r($v, true)) . '</pre>',
        ];
        $filters = [];
        foreach ($map as $name => $cb) {
            $filters[] = new TwigFilter($name, $cb, match ($name) {
                'smarty_default' => ['node_class' => SmartyTwigDefaultFilter::class],
                'debug_print_var' => ['is_safe' => ['html']],
                'smarty_escape' => ['is_safe_callback' => static function (Node $args): array {
                    foreach ($args as $type) { // only the html types are safe
                        return $type instanceof Twig\Node\Expression\ConstantExpression && in_array($type->getAttribute('value'), ['html', 'htmlall'], true) ? ['html'] : [];
                    }

                    return ['html'];
                }],
                default => [],
            });
        }

        return $filters;
    }

    // ---- plugin bridge. $context is taken by reference: that's what makes $smarty->assign() inside of old plugins work

    public static function callFunction(array &$context, string $name, array $params = [])
    {
        $cb = SmartyTwig::plugin('function', $name) ?? throw new SmartyTwigException("Smarty function plugin '$name' not found");

        return self::withTemplate($context, static fn ($tpl) => $cb($params, $tpl));
    }

    public static function callModifier($value, string $name, array $args = [])
    {
        if ($cb = SmartyTwig::plugin('modifier', $name)) {
            return $cb($value, ...$args);
        }
        if ($cb = SmartyTwig::plugin('modifiercompiler', $name)) { // returns PHP code, so: compile it once & run it
            static $compiled = [];
            $a = array_merge([$value], $args);
            [$fn, $compiler] = $compiled[$name . count($a)] ??= [
                eval('return static function (array $a) { return ' . $cb(array_map(static fn ($i) => "\$a[$i]", array_keys($a)), $compiler = new SmartyTwigCompiler()) . '; };'),
                $compiler,
            ];

            return $compiler->raw ? new Markup((string)$fn($a), 'UTF-8') : $fn($a);
        }
        throw new SmartyTwigException("Smarty modifier plugin '$name' not found");
    }

    public static function callObject(array &$context, string $object, string $method, array $params = [])
    {
        $o = SmartyTwig::last()->getRegisteredObject($object);

        return self::withTemplate($context, static fn ($tpl) => is_callable([$o, $method]) ? $o->$method($params, $tpl) : $o->$method);
    }

    public static function callInsert(array &$context, string $name, array $params = [])
    {
        $fn = SmartyTwig::plugin('insert', $name) ?? "insert_$name";

        return self::withTemplate($context, static fn ($tpl) => $fn($params, $tpl));
    }

    private static function resolveClass(string $what, $class = null): string
    {
        [$class, $member] = $class === null ? explode('::', $what, 2) : [$class, $what];

        return (is_object($class) && !$class instanceof Markup ? $class::class : SmartyTwig::last()->smarty->registered['class'][(string)$class] ?? $class) . "::$member";
    }

    /** @param object|string|null $class if it isn't part of $what */
    public static function callStatic(string $what, array $args = [], $class = null)
    {
        [$class, $member] = explode('::', self::resolveClass($what, $class), 2);

        return $member[0] === '$' ? $class::${substr($member, 1)} : [$class, $member](...$args);
    }

    /**
     * PHP functions which change their parameters: {if preg_match($re, $text, $match)}, {array_shift($list)}
     *
     * @param array<int, list<string>> $refs position of the parameter => [variable, key, ...]
     */
    public static function callRef(array &$context, string $fn, array $args, array $refs)
    {
        foreach ($refs as $i => $path) {
            $ref = &$context;
            foreach ($path as $key) {
                $ref = &$ref[$key instanceof Markup ? (string)$key : $key];
            }
            $args[$i] = &$ref;
            unset($ref);
        }

        return $fn(...$args);
    }

    /** @internal */
    public static function withTemplate(array &$context, callable $fn)
    {
        $tpl = SmartyTwig::pluginTemplate($context);
        ob_start(); // quite some old plugins echo instead of return
        try {
            $result = $fn($tpl);
        } finally {
            $echoed = ob_get_clean();
        }
        $context = $tpl->tpl_vars + $context;

        return $echoed === '' ? $result : $echoed . $result;
    }

    // ---- variables

    public static function assign(array &$context, string $name, $value, ?string $self = null): void
    {
        $context[$name] = $value;
        if ($self !== null) {
            self::$assigned[$self][$name] = $value;
        }
    }

    /** Twig drops the variables which were created inside of a loop. */
    public static function assigned(array &$context, string $self, bool $inLoop = false): void
    {
        $context = (self::$assigned[$self] ?? []) + $context;
        if (!$inLoop) {
            unset(self::$assigned[$self]);
        }
    }

    /** {assign scope=parent|root|global}: remember the value ... ($from: the template, null = visible on all levels) */
    public static function export(array $vars, ?string $from = null): void
    {
        foreach ($vars as $k => $v) {
            self::$exports[$k] = [$v, $from, ++self::$exportId];
        }
    }

    /** ... and pick it up after the {% include %}. $keep = false: the same template, but this {include} has no scope, so forget it */
    public static function import(array &$context, string $self, bool $keep = true): void
    {
        $seen = $keep ? $context['_smarty_import'] ?? 0 : $context['_smarty_import_start'];
        foreach (self::$exports as $k => [$v, $from, $id]) {
            if ($id > $seen && $from !== $self) {
                $keep && $context[$k] = $v;
                if ($from !== null || !$keep) {
                    unset(self::$exports[$k]);
                }
            }
        }
        $context['_smarty_import'] = self::$exportId;
    }

    /** in front of an {% include %} without a scope: everything older still belongs to somebody else */
    public static function importStart(array &$context): void
    {
        $context['_smarty_import_start'] = self::$exportId;
    }

    /** @param string $scope local: only in this template, parent: also in the ones which include it, global: also in the next fetch() */
    public static function configLoad($file, $section = null, string $scope = 'local'): void
    {
        $smarty = SmartyTwig::last();
        self::addConfig(SmartyTwig::parseConfig($smarty->findConfig($file), $section), $smarty->smarty, $scope);
    }

    /** @internal {config_load}, and plugins: $smarty->configLoad() is global, $template->configLoad() is local */
    public static function addConfig(array $vars, SmartyTwig $smarty, string $scope): void
    {
        $smarty->configVars = array_replace($smarty->configVars, $vars);
        foreach (self::$savedConfigs ?? [] as $saved => [$owner, $isFetch]) {
            if ($owner === $smarty && ($scope === 'global' || ($scope === 'parent' && !$isFetch))) {
                $saved->exchangeArray($vars + $saved->getArrayCopy());
            }
        }
    }

    /** @internal the current config variables, for restoreConfig(); they get the ones with a larger scope, too */
    public static function savedConfig(SmartyTwig $smarty, bool $isFetch = false): ArrayObject
    {
        self::$savedConfigs ??= new WeakMap();
        self::$savedConfigs[$saved = new ArrayObject($smarty->configVars)] = [$smarty, $isFetch];

        return $saved;
    }

    /** @internal */
    public static function restoreConfig(SmartyTwig $smarty, ArrayObject $saved): void
    {
        $smarty->configVars = $saved->getArrayCopy();
        unset(self::$savedConfigs[$saved]);
    }

    /**
     * The first line of a template with a local {config_load}, and in front of an {% include %} if the included template can't restore them.
     * It's part of the context: recursive templates have their own, and it's gone after an exception.
     */
    public static function configSave(array &$context): void
    {
        $context['_smarty_config'][] = self::savedConfig(SmartyTwig::last()->smarty);
    }

    /** ... and the last line, or behind the {% include %} */
    public static function configRestore(array &$context): void
    {
        self::restoreConfig(SmartyTwig::last()->smarty, array_pop($context['_smarty_config']));
        if (!$context['_smarty_config']) {
            unset($context['_smarty_config']);
        }
    }

    /** Smarty has one scope per template, Twig has one per block: remember the variables at the end of a block, get them after it. */
    public static function blockVars(array &$context, string $block, ?array $vars = null): void
    {
        if ($vars !== null) {
            self::$blockVars[$block] = $vars + (self::$blockVars[$block] ?? []);

            return;
        }
        $context = (self::$blockVars[$block] ?? []) + $context;
        unset(self::$blockVars[$block]);
    }

    /** {if $a && $i++}: $i++ (or $i--), but only if Twig gets there */
    public static function inc(array &$context, string $name, int $by = 1)
    {
        $old = $context[$name] ?? null;
        $old = $new = $old instanceof Markup ? (string)$old : $old;
        $by > 0 ? ++$new : --$new;
        $context[$name] = $new;

        return $old;
    }

    /** {if $a && isset($array[$i++])} */
    public static function arrayGet($array, array $path)
    {
        foreach ($path as $key) {
            $array = is_array($array) || $array instanceof ArrayAccess ? $array[$key] ?? null : (is_object($array) ? $array->$key ?? null : null);
        }

        return $array;
    }

    public static function arraySet($array, array $path, $value)
    {
        if ($array instanceof ArrayAccess) { // {$object.key = 1}
            $key = array_shift($path);
            if (!$path) {
                $array[$key] = $value;
            } elseif (($array[$key] ?? null) instanceof ArrayAccess) {
                self::arraySet($array[$key], $path, $value);
            }

            return $array;
        }
        $array = (array)($array ?? []);
        $ref = &$array;
        foreach ($path as $key) {
            if (!is_array($ref) && !$ref instanceof ArrayAccess) {
                $ref = [];
            }
            if ($key === null) {
                $ref = &$ref[];
            } else {
                $ref = &$ref[$key instanceof Markup ? (string)$key : $key];
            }
        }
        $ref = $value;

        return $array;
    }

    // ---- loops

    /** the index list of {section loop= start= step= max= show=} */
    public static function section($loop, array $o = []): array
    {
        $n = match (true) { // exactly like Smarty: it doesn't count objects
            is_array($loop) => count($loop),
            is_object($loop) && !$loop instanceof Markup => 1,
            default => max(0, (int)(string)($loop ?? 0)),
        };
        $step = (int)($o['step'] ?? 1) ?: 1;
        if (!($o['show'] ?? true)) {
            return [];
        }
        $start = $o['start'] ?? null;
        if ($start === null) {
            $start = $step > 0 ? 0 : $n - 1;
        } elseif ($start < 0) {
            $start = max($step > 0 ? 0 : -1, $n + (int)$start);
        } else {
            $start = min((int)$start, $step > 0 ? $n : $n - 1);
        }
        $max = isset($o['max']) && $o['max'] >= 0 ? (int)$o['max'] : PHP_INT_MAX;
        $out = [];
        for ($i = $start; $i >= 0 && $i < $n && count($out) < $max; $i += $step) {
            $out[] = $i;
        }

        return $out;
    }

    /** {for $i=a to b step c}: unlike Twig's range() this never counts backwards by accident */
    public static function range($from, $to, $step = 1): array
    {
        $out = [];
        if ($step != 0) {
            for ($i = $from; $step > 0 ? $i <= $to : $i >= $to; $i += $step) {
                $out[] = $i;
            }
        }

        return $out;
    }

    public static function cycle(array &$context, array $p = [])
    {
        $c = &self::$cycles[$p['name'] ?? 'default'];
        if (isset($p['values'])) {
            if (isset($c['values']) && $c['values'] !== $p['values']) {
                $c['index'] = 0;
            }
            $c['values'] = $p['values'];
        }
        $c['delimiter'] = $p['delimiter'] ?? $c['delimiter'] ?? ',';
        $values = is_array($c['values'] ?? '') ? $c['values'] : explode($c['delimiter'], $c['values'] ?? '');
        if (!isset($c['index']) || !empty($p['reset'])) {
            $c['index'] = 0;
        }
        $value = $values[$c['index']] ?? '';
        if ($p['advance'] ?? true) {
            $c['index'] = $c['index'] >= count($values) - 1 ? 0 : $c['index'] + 1;
        }
        if (isset($p['assign'])) {
            $context[$p['assign']] = $value;

            return null;
        }

        return $p['print'] ?? true ? $value : null;
    }

    public static function counter(array &$context, array $p = [])
    {
        $c = &self::$counters[$p['name'] ?? 'default'];
        $c ??= ['skip' => 1, 'direction' => 'up', 'count' => 1, 'assign' => null];
        if (isset($p['start'])) {
            $c['count'] = (int)$p['start'];
        }
        $c['assign'] = !empty($p['assign']) ? $p['assign'] : $c['assign'];
        if ($c['assign'] !== null) {
            $context[$c['assign']] = $c['count'];
        }
        $result = $p['print'] ?? empty($c['assign']) ? $c['count'] : null;
        $c['skip'] = $p['skip'] ?? $c['skip'];
        $c['direction'] = $p['direction'] ?? $c['direction'];
        $c['count'] += $c['direction'] === 'down' ? -$c['skip'] : $c['skip'];

        return $result;
    }

    /** only used when the equation itself is dynamic, everything else is converted to plain Twig math */
    public static function math(array &$context, array $p)
    {
        $eq = (string)($p['equation'] ?? '');
        $vars = array_diff_key($p, ['equation' => 1, 'format' => 1, 'assign' => 1]);
        $allowed = ['int', 'abs', 'ceil', 'acos', 'acosh', 'cos', 'cosh', 'exp', 'floor', 'log', 'log10', 'max', 'min', 'pi', 'pow', 'rand', 'round', 'asin', 'asinh', 'sin', 'sinh', 'sqrt', 'srand', 'atan', 'atanh', 'tan', 'tanh'];
        $code = preg_replace_callback('~[a-zA-Z_]\w*~', static function ($m) use ($vars, $allowed) {
            if (array_key_exists($m[0], $vars)) {
                return '(' . (0 + $vars[$m[0]]) . ')';
            }

            return in_array($m[0], $allowed, true) ? $m[0] : throw new SmartyTwigException("math: '$m[0]' is not allowed");
        }, $eq);
        if (!preg_match('~^[\w\s.+\-*/%(),<>=?:!&|^]+$~', $code)) {
            throw new SmartyTwigException("math: illegal characters in '$eq'");
        }
        $result = eval("return $code;");
        $result = isset($p['format']) ? sprintf($p['format'], $result) : $result;
        if (!empty($p['assign'])) {
            $context[$p['assign']] = $result;

            return null;
        }

        return $result;
    }

    // ---- modifiers

    public static function escape($s, string $type = 'html', ?string $charset = null, bool $double = true): string
    {
        $s = (string)$s;
        $charset = $charset ?: 'UTF-8';

        return match ($type) {
            'html', 'force' => htmlspecialchars($s, ENT_QUOTES, $charset, $double),
            'htmlall' => htmlentities(mb_convert_encoding($s, 'UTF-8', $charset), ENT_QUOTES, 'UTF-8', $double),
            'url' => rawurlencode($s),
            'urlpathinfo' => str_replace('%2F', '/', rawurlencode($s)),
            'quotes' => preg_replace("%(?<!\\\\)'%", "\\'", $s),
            'hex' => $s === '' ? '' : '%' . implode('%', str_split(bin2hex($s), 2)),
            'hexentity' => implode('', array_map(static fn ($c) => '&#x' . strtoupper(dechex(mb_ord($c))) . ';', mb_str_split($s))),
            'decentity' => implode('', array_map(static fn ($c) => '&#' . mb_ord($c) . ';', mb_str_split($s))),
            'nonstd' => implode('', array_map(static fn ($c) => mb_ord($c) >= 126 ? '&#' . mb_ord($c) . ';' : $c, mb_str_split($s))),
            'mail' => str_replace(['@', '.'], [' [AT] ', ' [DOT] '], $s),
            'javascript' => strtr($s, ['\\' => '\\\\', "'" => "\\'", '"' => '\\"', "\r" => '\\r', "\n" => '\\n', '</' => '<\/', '<!--' => '<\!--', '<s' => '<\s', '<S' => '<\S', '`' => '\\`', '${' => '\\$\\{']),
            default => $s,
        };
    }

    public static function dateFormat($value, ?string $format = null, $default = ''): string
    {
        $empty = static fn ($v) => empty($v) || $v === '0000-00-00' || $v === '0000-00-00 00:00:00';
        $value = $empty($value) ? $default : $value;
        if ($empty($value)) {
            return '';
        }
        $time = self::timestamp($value);
        $format ??= '%b %e, %Y';
        if (!str_contains($format, '%')) {
            return date($format, $time);
        }

        return self::strftime($format, $time);
    }

    private static function timestamp($v): int
    {
        if (empty($v) || $v === true) {
            return time();
        }
        if ($v instanceof DateTimeInterface) {
            return $v->getTimestamp();
        }
        $v = (string)$v;
        if (strlen($v) === 14 && ctype_digit($v)) {
            return (int)strtotime(preg_replace('~^(\d{8})(\d\d)(\d\d)(\d\d)$~', '$1 $2:$3:$4', $v));
        }

        return is_numeric($v) ? (int)$v : (strtotime($v) ?: time());
    }

    /** strftime() is gone in PHP 9; month & day names are english, like Twig's own |date */
    public static function strftime(string $format, int $time): string
    {
        static $map = ['a' => 'D', 'A' => 'l', 'd' => 'd', 'u' => 'N', 'w' => 'w', 'V' => 'W', 'b' => 'M', 'h' => 'M', 'B' => 'F', 'm' => 'm', 'G' => 'o', 'y' => 'y', 'Y' => 'Y',
            'H' => 'H', 'I' => 'h', 'M' => 'i', 'p' => 'A', 'P' => 'a', 'r' => 'h:i:s A', 'R' => 'H:i', 'S' => 's', 'T' => 'H:i:s', 'X' => 'H:i:s', 'z' => 'O', 'Z' => 'T',
            'c' => 'D M j H:i:s Y', 'D' => 'm/d/y', 'F' => 'Y-m-d', 's' => 'U', 'x' => 'm/d/y'];

        return preg_replace_callback('~%(.)~s', static fn ($m) => match ($m[1]) {
            'e' => sprintf('%2d', date('j', $time)), 'k' => sprintf('%2d', date('G', $time)), 'l' => sprintf('%2d', date('g', $time)),
            'j' => sprintf('%03d', date('z', $time) + 1), 'C' => substr(date('Y', $time), 0, 2), 'g' => substr(date('o', $time), 2),
            'n' => "\n", 't' => "\t", '%' => '%',
            default => isset($map[$m[1]]) ? date($map[$m[1]], $time) : $m[0],
        }, $format);
    }

    public static function capitalize($s, bool $digits = false, bool $lcRest = false): string
    {
        $s = (string)$s;
        $up = $lcRest ? mb_convert_case($s, MB_CASE_TITLE) : preg_replace_callback("!(^|[^\\p{L}'])([\\p{Ll}])!Su", static fn ($m) => $m[1] . mb_strtoupper($m[2]), $s);
        if (!$digits && preg_match_all('!\b([\p{L}]*[\p{N}]+[\p{L}]*)\b!u', $s, $all, PREG_OFFSET_CAPTURE)) {
            foreach ($all[1] as $m) {
                $up = substr_replace($up, mb_strtolower($m[0]), $m[1], strlen($m[0]));
            }
        }

        return preg_replace_callback("!((^|\\s)['\"])(\\w)!u", static fn ($m) => $m[1] . mb_strtoupper($m[3]), $up);
    }

    public static function truncate($s, $length = 80, $etc = '...', $breakWords = false, $middle = false): string
    {
        $s = (string)$s;
        if ($length === 0 || $s === '') {
            return '';
        }
        if (!(mb_strlen($s) > $length)) { // no, that's not the same as "<=" if $length is true or 'foo'
            return $s;
        }
        $length = (int)$length;
        $length -= min($length, mb_strlen((string)$etc));
        if ($middle) {
            return mb_substr($s, 0, intdiv($length, 2)) . $etc . mb_substr($s, -intdiv($length, 2), $length);
        }
        if (!$breakWords) {
            $s = preg_replace('/\s+?(\S+)?$/u', '', mb_substr($s, 0, $length + 1));
        }

        return mb_substr($s, 0, $length) . $etc;
    }

    public static function regexReplace($s, $search, $replace, $limit = -1)
    {
        $noEval = static fn ($re) => preg_replace_callback('~[a-zA-Z\s]+$~', static fn ($m) => preg_replace('~[e\s]~', '', $m[0]), (string)$re);

        return preg_replace(is_array($search) ? array_map($noEval, $search) : $noEval($search), $replace, (string)$s, $limit);
    }

    public static function wordwrap($s, $width = 80, $break = "\n", $cut = false): string
    {
        $out = '';
        $length = 0;
        $previousSpace = false;
        foreach (preg_split('!(\s)!Su', (string)$s, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_DELIM_CAPTURE) as $word) {
            foreach ($cut && mb_strlen($word) > $width ? mb_str_split($word, (int)$width) : [$word] as $token) {
                $space = (bool)preg_match('!^\s$!u', $token);
                $len = mb_strlen($token);
                $length += $len;
                if ($length > $width) {
                    $out = $previousSpace ? mb_substr($out, 0, -1) : $out;
                    if (!$space) {
                        $out .= $out === '' ? '' : $break;
                        $length = $len;
                    }
                } elseif ($token === "\n") {
                    $length = 0;
                }
                $previousSpace = $space;
                $out .= $token;
            }
        }

        return $out;
    }

    // ---- {html_*} & friends

    private static function h($s): string
    {
        return htmlspecialchars((string)$s, ENT_COMPAT, 'UTF-8', false);
    }

    private static function extra(array $p, array $known): string
    {
        $html = '';
        foreach (array_diff_key($p, array_flip($known)) as $k => $v) {
            if (in_array($k, ['disabled', 'readonly'], true) && !empty($p['strict'])) {
                $html .= $v === true || $v === $k ? " $k=\"$k\"" : '';
            } elseif (!is_array($v)) {
                $html .= " $k=\"" . self::h($v) . '"';
            }
        }

        return $html;
    }

    /** @return array<array{mixed, mixed}> */
    private static function pairs(array $p): array
    {
        $pairs = [];
        if (isset($p['options']) || isset($p['radios']) || isset($p['checkboxes'])) {
            foreach (self::arr($p['options'] ?? $p['radios'] ?? $p['checkboxes']) as $k => $v) {
                $pairs[] = [$k, $v];
            }
        } else {
            $out = array_values(self::arr($p['output'] ?? []));
            foreach (array_values(self::arr($p['values'] ?? [])) as $i => $v) {
                $pairs[] = [$v, $out[$i] ?? ''];
            }
        }

        return $pairs;
    }

    private static function isPrintable($v): bool
    {
        return is_object($v) ? method_exists($v, '__toString') : !is_array($v);
    }

    /** the values of selected= */
    private static function selected(array $p): array
    {
        $key = array_key_exists('selected', $p) ? 'selected' : 'checked';

        return array_key_exists($key, $p) ? array_map(self::h(...), array_filter(is_array($p[$key]) ? $p[$key] : [$p[$key]], self::isPrintable(...))) : [];
    }

    private static function arr($v): array
    {
        return $v instanceof Traversable ? iterator_to_array($v) : (array)$v;
    }

    public static function htmlOptions(array &$context, array $p): string
    {
        $selected = self::selected($p);
        $class = self::h($p['class'] ?? '');
        $id = self::h($p['id'] ?? '');
        $render = static function (array $pairs, string $id, int &$idx) use (&$render, $selected, $class): string {
            $html = '';
            foreach ($pairs as [$k, $v]) {
                if (!self::isPrintable($v) && !is_array($v)) {
                    continue; // like Smarty
                }
                if (is_array($v)) {
                    $sub = 0;
                    $html .= '<optgroup label="' . self::h($k) . "\">\n" . $render(array_map(null, array_keys($v), array_values($v)), $id === '' ? '' : "$id-$idx", $sub) . "</optgroup>\n";
                } else {
                    $html .= '<option value="' . self::h($k) . '"' . (in_array(self::h($k), $selected, true) ? ' selected="selected"' : '')
                        . ($class === '' ? '' : " class=\"$class option\"") . ($id === '' ? '' : " id=\"$id-$idx\"") . '>' . self::h($v) . "</option>\n";
                }
                ++$idx;
            }

            return $html;
        };
        $idx = 0;
        $html = $render(self::pairs($p), $id, $idx);
        if (!empty($p['name']) && (array_key_exists('options', $p) || array_key_exists('values', $p))) {
            $html = '<select name="' . self::h($p['name']) . '"' . ($class === '' ? '' : " class=\"$class\"") . ($id === '' ? '' : " id=\"$id\"")
                . self::extra($p, ['name', 'class', 'id', 'options', 'values', 'output', 'selected', 'strict']) . ">\n$html</select>\n";
        }

        return $html;
    }

    public static function htmlRadios(array &$context, array $p): ?string
    {
        return self::inputs($context, $p, 'radio');
    }

    public static function htmlCheckboxes(array &$context, array $p): ?string
    {
        return self::inputs($context, $p, 'checkbox');
    }

    private static function inputs(array &$context, array $p, string $type): ?string
    {
        $name = (string)($p['name'] ?? $type);
        $sel = self::selected($p);
        $sel = $type === 'radio' && count($sel) > 0 && is_array($p['selected'] ?? $p['checked'] ?? null) ? [] : $sel; // there can only be one
        $labels = (bool)($p['labels'] ?? true);
        $extra = self::extra($p, ['name', 'separator', 'escape', 'labels', 'label_ids', 'options', 'radios', 'checkboxes', 'values', 'output', 'checked', 'selected', 'assign', 'strict']);
        $out = [];
        foreach (self::pairs($p) as [$value, $label]) {
            if (!self::isPrintable($label)) {
                $out[] = ''; // like Smarty
                continue;
            }
            $id = $labels && !empty($p['label_ids']) ? self::h(preg_replace('![^\w\-\.]!u', '_', $name . '_' . $value)) : null;
            $out[] = ($labels ? ($id === null ? '<label>' : "<label for=\"$id\">") : '')
                . "<input type=\"$type\" name=\"" . self::h($name) . ($type === 'checkbox' ? '[]' : '') . '" value="' . self::h($value) . '"'
                . ($id === null ? '' : " id=\"$id\"") . (in_array(self::h($value), $sel, true) ? ' checked="checked"' : '') . $extra . ' />'
                . ($p['escape'] ?? true ? self::h($label) : $label) . ($labels ? '</label>' : '') . ($p['separator'] ?? '');
        }
        if (!empty($p['assign'])) {
            $context[$p['assign']] = $out;

            return null;
        }

        return implode("\n", $out);
    }

    public static function htmlImage(array &$context, array $p): string
    {
        $file = (string)($p['file'] ?? '');
        if (!isset($p['width'], $p['height'])) {
            $size = @getimagesize($path = ($file[0] ?? '') === '/' ? ($p['basedir'] ?? $_SERVER['DOCUMENT_ROOT'] ?? '') . $file : $file);
            if (!$size) { // Smarty prints nothing, too
                trigger_error("html_image: unable to read '$path'");

                return '';
            }
            $p += ['width' => $size[0], 'height' => $size[1]];
        }
        $link = $p['link'] ?? $p['href'] ?? null;

        return ($link === null ? '' : '<a href="' . self::h($link) . '">') . '<img src="' . self::h(($p['path_prefix'] ?? '') . $file) . '" alt="' . self::h($p['alt'] ?? '')
            . '" width="' . self::h($p['width']) . '" height="' . self::h($p['height']) . '"'
            . self::extra($p, ['file', 'height', 'width', 'dpi', 'path_prefix', 'basedir', 'alt', 'link', 'href']) . ' />' . ($link === null ? '' : '</a>');
    }

    public static function htmlTable(array &$context, array $p): string
    {
        $loop = (array)($p['loop'] ?? []);
        $cols = empty($p['cols']) ? 3 : $p['cols'];
        $heads = is_array($cols) ? $cols : (is_numeric($cols) ? [] : explode(',', (string)$cols));
        $n = $heads ? count($heads) : (int)$cols;
        $rows = (int)($p['rows'] ?? 3);
        if (empty($p['rows'])) {
            $rows = (int)ceil(count($loop) / max(1, $n));
        } elseif (empty($p['cols']) && ($p['inner'] ?? 'cols') !== 'rows') {
            $n = (int)ceil(count($loop) / max(1, $rows));
        }
        $attr = static fn ($a, int $i) => ($a = is_array($a) ? $a[$i % count($a)] : $a) ? " $a" : '';
        $caption = isset($p['caption']) ? "<caption" . (($p['caption_pos'] ?? 'top') !== 'top' ? " align=\"{$p['caption_pos']}\"" : '') . ">{$p['caption']}</caption>\n" : '';
        $html = '<table ' . ($p['table_attr'] ?? 'border="1"') . ">\n$caption";
        $order = ($p['hdir'] ?? 'right') === 'right' ? range(0, $n - 1) : range($n - 1, 0);
        if ($heads) {
            $html .= "<thead><tr>\n";
            foreach ($order as $i => $c) {
                $html .= '<th' . $attr($p['th_attr'] ?? '', $i) . '>' . $heads[$c] . "</th>\n";
            }
            $html .= "</tr></thead>\n";
        }
        $html .= "<tbody>\n";
        for ($r = 0; $r < $rows; ++$r) {
            $html .= '<tr' . $attr($p['tr_attr'] ?? '', $r) . ">\n";
            $row = ($p['vdir'] ?? 'down') === 'down' ? $r : $rows - 1 - $r;
            foreach ($order as $i => $c) {
                $x = ($p['inner'] ?? 'cols') === 'rows' ? $c * $rows + $row : $row * $n + $c;
                $html .= '<td' . $attr($p['td_attr'] ?? '', $i) . '>' . ($x < count($loop) ? $loop[$x] ?? '' : $p['trailpad'] ?? '&nbsp;') . "</td>\n";
            }
            $html .= "</tr>\n";
        }

        return $html . "</tbody>\n</table>\n";
    }

    private static function select(array $p, string $part, string $prefix, array $options, ?string $selected): string
    {
        $key = strtolower($part);
        $name = isset($p['field_array']) && $p['field_array'] !== '' ? "{$p['field_array']}[$prefix$part]" : $prefix . $part;
        $sep = $p['option_separator'] ?? "\n";
        $id = isset($p["{$key}_id"]) ? ($p["{$key}_id"] ?: $name) : (isset($p['all_id']) ? $p['all_id'] . $name : null);
        $known = ['time', 'month_names', 'prefix', 'field_array', 'field_order', 'field_separator', 'option_separator', 'start_year', 'end_year', 'reverse_years', 'year_as_text', 'use_24_hours', 'minute_interval', 'second_interval'];
        $attrs = array_filter($p, static fn ($k) => !preg_match('~^(all|day|month|year|hour|minute|second|meridian)_(extra|empty|id|size|format|value_format)$|^display_~', $k), ARRAY_FILTER_USE_KEY);
        $extra = (empty($p['all_extra']) ? '' : " {$p['all_extra']}") . (empty($p["{$key}_extra"]) ? '' : ' ' . $p["{$key}_extra"]) . self::extra($attrs, $known);
        if ($part === 'Year' && !empty($p['year_as_text'])) {
            return '<input type="text" name="' . self::h($name) . '" value="' . self::h($selected) . '" size="4" maxlength="4"' . $extra . ' />';
        }
        $html = '<select name="' . self::h($name) . '"' . ($id === null ? '' : ' id="' . self::h($id) . '"') . (empty($p["{$key}_size"]) ? '' : ' size="' . (int)$p["{$key}_size"] . '"') . "$extra>$sep";
        $empty = $p["{$key}_empty"] ?? $p['all_empty'] ?? null;
        if ($empty !== null) {
            $html .= '<option value="">' . self::h($empty) . "</option>$sep";
        }
        foreach ($options as [$raw, $value, $text]) {
            $html .= '<option value="' . self::h($value) . '"' . ($selected !== null && $selected !== '' && $raw == $selected ? ' selected="selected"' : '') . '>' . self::h($text) . "</option>$sep";
        }

        return $html . '</select>';
    }

    public static function htmlSelectDate(array &$context, array $p): string
    {
        $prefix = (string)($p['prefix'] ?? 'Date_');
        $time = $p['time'] ?? null;
        if (is_array($time)) {
            $time = $time[$p['field_array'] ?? ''] ?? $time;
            [$y, $m, $d] = [$time[$prefix . 'Year'] ?? date('Y'), $time[$prefix . 'Month'] ?? date('m'), $time[$prefix . 'Day'] ?? date('d')];
        } elseif ($time === null && array_key_exists('time', $p)) {
            $y = $m = $d = null;
        } elseif (is_string($time) && preg_match('/(\d*)-(\d*)-(\d*)/', $time, $x)) {
            [$y, $m, $d] = array_map(static fn ($v) => $v === '' ? null : (string)(int)$v, array_slice($x, 1));
        } else {
            [$y, $m, $d] = explode('-', date('Y-m-d', $time === null ? time() : self::timestamp($time)));
        }
        $year = static function ($v): int {
            $v = str_replace(' ', '', (string)($v ?? ''));

            return $v === '' ? (int)date('Y') : (in_array($v[0], ['+', '-'], true) ? (int)date('Y') + (int)$v : (int)$v);
        };
        [$from, $to] = [$year($p['start_year'] ?? null), $year($p['end_year'] ?? null)];
        $years = range(min($from, $to), max($from, $to));
        $years = empty($p['reverse_years']) ? $years : array_reverse($years);
        $parts = [];
        if ($p['display_years'] ?? true) {
            $parts['Y'] = self::select($p, 'Year', $prefix, array_map(static fn ($i) => [$i, $i, $i], $years), $y);
        }
        if ($p['display_months'] ?? true) {
            $parts['M'] = self::select($p, 'Month', $prefix, array_map(static function ($i) use ($p) {
                $t = mktime(0, 0, 0, $i, 1, 2000);

                return [$i, self::strftime($p['month_value_format'] ?? '%m', $t), $p['month_names'][$i] ?? self::strftime($p['month_format'] ?? '%B', $t)];
            }, range(1, 12)), $m);
        }
        if ($p['display_days'] ?? true) {
            $parts['D'] = self::select($p, 'Day', $prefix, array_map(static fn ($i) => [$i, sprintf($p['day_value_format'] ?? '%d', $i), sprintf($p['day_format'] ?? '%02d', $i)], range(1, 31)), $d);
        }
        $order = array_flip(str_split(strtoupper($p['field_order'] ?? 'MDY')));
        $parts = array_intersect_key($parts, $order);
        uksort($parts, static fn ($a, $b) => $order[$a] <=> $order[$b]);

        return implode($p['field_separator'] ?? "\n", $parts);
    }

    public static function htmlSelectTime(array &$context, array $p): string
    {
        $prefix = (string)($p['prefix'] ?? 'Time_');
        $time = $p['time'] ?? null;
        if (is_array($time)) {
            $time = $time[$p['field_array'] ?? ''] ?? $time;
            $time = strtotime(($time[$prefix . 'Hour'] ?? date('H')) . ':' . ($time[$prefix . 'Minute'] ?? date('i')) . ':' . ($time[$prefix . 'Second'] ?? date('s')) . ' ' . ($time[$prefix . 'Meridian'] ?? ''));
        }
        [$h, $i, $s] = $time === null && array_key_exists('time', $p) ? [null, null, null] : explode('-', date('H-i-s', $time === null ? time() : self::timestamp($time)));
        $is24 = $p['use_24_hours'] ?? true;
        $list = static fn (string $k, iterable $r) => array_map(static fn ($v) => [$v, sprintf($p["{$k}_value_format"] ?? '%02d', $v), sprintf($p["{$k}_format"] ?? '%02d', $v)], $r);
        $parts = [];
        if ($p['display_hours'] ?? true) {
            $parts[] = self::select($p, 'Hour', $prefix, $list('hour', $is24 ? range(0, 23) : range(1, 12)), $h === null || $is24 ? $h : (string)(((int)$h + 11) % 12 + 1));
        }
        foreach (['Minute' => $i, 'Second' => $s] as $part => $v) {
            $key = strtolower($part);
            if ($p["display_{$key}s"] ?? true) {
                $step = max(1, (int)($p["{$key}_interval"] ?? 1));
                $parts[] = self::select($p, $part, $prefix, $list($key, range(0, 59, $step)), $v === null ? null : (string)($v - $v % $step));
            }
        }
        if (($p['display_meridian'] ?? true) && !$is24) {
            $parts[] = self::select($p, 'Meridian', $prefix, [['am', 'am', 'AM'], ['pm', 'pm', 'PM']], (int)$h === 0 ? null : ($h < 12 ? 'am' : 'pm')); // nothing is selected at midnight, like in Smarty
        }

        return implode($p['field_separator'] ?? "\n", $parts);
    }

    public static function mailto(array &$context, array $p): string
    {
        $address = (string)($p['address'] ?? '');
        $text = (string)($p['text'] ?? $address);
        $query = [];
        foreach ($p as $k => $v) {
            if (in_array($k, ['cc', 'bcc', 'followupto'], true) && !empty($v)) {
                $query[] = "$k=" . str_replace(['%40', '%2C'], ['@', ','], rawurlencode($v));
            } elseif (in_array($k, ['subject', 'newsgroups'], true)) {
                $query[] = "$k=" . rawurlencode($v);
            }
        }
        $address .= $query ? '?' . implode('&', $query) : '';
        $extra = $p['extra'] ?? '';
        $link = '<a href="mailto:' . htmlspecialchars($address, ENT_QUOTES | ENT_SUBSTITUTE) . "\" $extra>" . htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE) . '</a>';

        return match ($p['encode'] ?? 'none') {
            'javascript' => '<script type="text/javascript">document.write(unescape(\'' . self::escape($link, 'hex') . '\'))</script>',
            'javascript_charcode' => '<script type="text/javascript">document.write(String.fromCharCode(' . implode(',', array_map('ord', str_split($link))) . '))</script>',
            'hex' => '<a href="&#109;&#97;&#105;&#108;&#116;&#111;&#58;' . preg_replace_callback('!\w!', static fn ($m) => '%' . bin2hex($m[0]), $address)
                . "\" $extra>" . implode('', array_map(static fn ($c) => '&#x' . bin2hex($c) . ';', str_split($text))) . '</a>',
            default => $link,
        };
    }

    /** {textformat} */
    public static function textformat(array $p, string $content): string
    {
        $wrap = ($p['style'] ?? '') === 'email' ? 72 : (int)($p['wrap'] ?? 80);
        [$indent, $first, $char, $br] = [(int)($p['indent'] ?? 0), (int)($p['indent_first'] ?? 0), $p['indent_char'] ?? ' ', $p['wrap_char'] ?? "\n"];
        $paragraphs = preg_split('![\r\n]{2}!', $content);
        foreach ($paragraphs as &$t) {
            if ($t) {
                $t = str_repeat($char, $first) . preg_replace(['!\s+!u', '!(^\s+)|(\s+$)!u'], [' ', ''], $t);
                $t = self::wordwrap($t, $wrap - $indent, $br, $p['wrap_cut'] ?? false);
                $t = $indent > 0 ? preg_replace('!^!m', str_repeat($char, $indent), $t) : $t;
            }
        }

        return implode($br . $br, $paragraphs);
    }

    // ---- block plugins, see SmartyTwigBlockNode

    /** @internal calls the block plugin; $content is null for the opening tag */
    public static function callBlock(array &$context, string $name, array $params, $content, bool &$repeat): string
    {
        $cb = $name === 'textformat' ? static function ($p, $c, $tpl) {
            $text = $c === null ? '' : self::textformat($p, $c);
            isset($p['assign']) && $c !== null && $tpl->assign($p['assign'], $text);

            return isset($p['assign']) ? '' : $text;
        } : SmartyTwig::plugin('block', $name);
        if ($cb === null && str_contains($name, '->')) {
            [$o, $m] = explode('->', $name);
            $cb = [SmartyTwig::last()->getRegisteredObject($o), $m];
        }
        if ($cb === null) {
            throw new SmartyTwigException("Smarty block plugin '$name' not found");
        }

        return (string)self::withTemplate($context, static function ($tpl) use ($cb, $params, $content, &$repeat) {
            return $cb(...[$params, $content, $tpl, &$repeat]);
        });
    }

    /** @internal Smarty's {strip} for template text (variables are left alone) */
    public static function stripText(string $text): string
    {
        $re = '![\t ]*[\r\n]+[\t ]*!';
        if (!str_contains($text, '<')) {
            return preg_replace($re, '', $text);
        }
        $store = [];
        $text = preg_replace_callback('#(<script[^>]*>.*?</script[^>]*>)|(<textarea[^>]*>.*?</textarea[^>]*>)|(<pre[^>]*>.*?</pre[^>]*>)#is', static function ($m) use (&$store) {
            $store[] = $m[0];

            return '@!@SMARTY:' . (count($store) - 1) . ':SMARTY@!@';
        }, $text);
        $text = preg_replace([
            '#(:SMARTY@!@|>)[\040\011]+(?=@!@SMARTY:|<)#s', '#(:SMARTY@!@|>)[\040\011]*[\n]\s*(?=@!@SMARTY:|<)#s',
            '#(([a-z0-9]\s*=\s*("[^"]*?")|(\'[^\']*?\'))|<[a-z0-9_]+)\s+([a-z/>])#is', '#>[\040\011]+$#Ss', '#>[\040\011]*[\n]\s*$#Ss', $re,
        ], ['\1 \2', '\1\2', '\1 \5', '> ', '>', ''], $text);

        return preg_replace_callback('#@!@SMARTY:([0-9]+):SMARTY@!@#', static fn ($m) => $store[$m[1]], $text);
    }
}

/** {{ smarty.get.foo }}, {{ smarty.config.title }}, ... */
class SmartyTwigVars implements ArrayAccess
{
    public function offsetExists(mixed $k): bool
    {
        return $this->offsetGet($k) !== null;
    }

    public function offsetGet(mixed $k): mixed
    {
        return match ($k) {
            'get' => $_GET, 'post' => $_POST, 'request' => $_REQUEST, 'cookies' => $_COOKIE, 'server' => $_SERVER, 'env' => $_ENV ?: getenv(), 'session' => $_SESSION ?? [],
            'files' => $_FILES, 'now' => time(), 'config' => SmartyTwig::last()->smarty->configVars, 'version' => SmartyTwig::SMARTY_VERSION,
            default => null,
        };
    }

    public function offsetSet(mixed $k, mixed $v): void
    {
    }

    public function offsetUnset(mixed $k): void
    {
    }
}

// ------------------------------------------------------------------------------------------------ Twig tags

/** {% strip %}...{% endstrip %}: done at compile time, exactly like Smarty does it. {% nostrip %} is for {literal} inside of it. */
class SmartyTwigStripParser extends AbstractTokenParser
{
    public function __construct(private string $tag)
    {
    }

    public function parse(Token $token): Node
    {
        $this->parser->getStream()->expect(Token::BLOCK_END_TYPE);
        $body = $this->parser->subparse(fn (Token $t) => $t->test('end' . $this->tag), true);
        $this->parser->getStream()->expect(Token::BLOCK_END_TYPE);
        if ($this->tag === 'strip') {
            return new Nodes([self::strip($body)], $token->getLine());
        }
        $wrapper = new Nodes([$body], $token->getLine());
        $wrapper->setAttribute('nostrip', true);

        return $wrapper;
    }

    public static function strip(Node $node): Node
    {
        if ($node instanceof TextNode) {
            $node->setAttribute('data', SmartyTwigExtension::stripText($node->getAttribute('data')));
        } elseif ($node instanceof BlockReferenceNode) {
            $node->setAttribute('strip', true); // the content is somewhere else, see SmartyTwigStripVisitor
        } elseif ($node->hasAttribute('nostrip')) {
            return $node;
        }
        foreach ($node as $child) {
            self::strip($child);
        }

        return $node;
    }

    public function getTag(): string
    {
        return $this->tag;
    }
}

/** {% strip %}{% block foo %}...{% endblock %}{% endstrip %} */
class SmartyTwigStripVisitor implements NodeVisitorInterface
{
    private array $blocks = [];

    public function enterNode(Node $node, Environment $env): Node
    {
        if ($node instanceof ModuleNode) {
            $this->blocks = [];
        } elseif ($node instanceof BlockReferenceNode && $node->hasAttribute('strip')) {
            $this->blocks[$node->getAttribute('name')] = true;
        } elseif ($node instanceof BlockNode && isset($this->blocks[$node->getAttribute('name')])) {
            SmartyTwigStripParser::strip($node->getNode('body'));
        }

        return $node;
    }

    public function leaveNode(Node $node, Environment $env): ?Node
    {
        return $node;
    }

    public function getPriority(): int
    {
        return -10;
    }
}

/** {% smarty_block 'name' with {...} %}...{% endsmarty_block %}: runs a Smarty block plugin, including $repeat */
class SmartyTwigBlockParser extends AbstractTokenParser
{
    public function parse(Token $token): Node
    {
        $stream = $this->parser->getStream();
        $name = $stream->expect(Token::STRING_TYPE)->getValue();
        $nodes = [];
        if ($stream->nextIf(Token::NAME_TYPE, 'with')) {
            $nodes['params'] = $this->parser->parseExpression();
        }
        $stream->expect(Token::BLOCK_END_TYPE);
        $body = $this->parser->subparse(static fn (Token $t) => $t->test('endsmarty_block'), true);
        $stream->expect(Token::BLOCK_END_TYPE);
        $nodes['capture'] = $capture = new CaptureNode($body, $token->getLine());
        $capture->setAttribute('raw', true);

        return new SmartyTwigBlockNode($nodes, ['name' => $name], $token->getLine());
    }

    public function getTag(): string
    {
        return 'smarty_block';
    }
}

#[Twig\Attribute\YieldReady]
class SmartyTwigBlockNode extends Node
{
    public function compile(Compiler $compiler): void
    {
        $v = '$_sb' . $compiler->getVarName();
        $name = var_export($this->getAttribute('name'), true);
        $call = static fn (string $content) => "yield SmartyTwigExtension::callBlock(\$context, $name, {$v}p, $content, {$v}r);\n";
        $compiler->addDebugInfo($this)->write("{$v}p = ");
        $this->hasNode('params') ? $compiler->subcompile($this->getNode('params')) : $compiler->raw('[]');
        $compiler->raw(";\n")->write("{$v}r = true;\n")->write($call('null'))
            ->write("while ({$v}r) {\n")->indent()->write("{$v}c = ")->subcompile($this->getNode('capture'))->raw("\n")
            ->write("{$v}r = false;\n")->write($call("(string) {$v}c"))->outdent()->write("}\n");
    }
}

/** {% break %} and {% continue %} */
class SmartyTwigJumpParser extends AbstractTokenParser
{
    public function __construct(private string $kind)
    {
    }

    public function parse(Token $token): Node
    {
        $levels = $this->parser->getStream()->nextIf(Token::NUMBER_TYPE);
        $this->parser->getStream()->expect(Token::BLOCK_END_TYPE);

        return new SmartyTwigJumpNode([], ['kind' => $this->kind, 'levels' => $levels ? (int)$levels->getValue() : 1, 'label' => null, 'targets' => []], $token->getLine());
    }

    public function getTag(): string
    {
        return $this->kind;
    }
}

#[Twig\Attribute\YieldReady]
class SmartyTwigJumpNode extends Node
{
    public function compile(Compiler $compiler): void
    {
        foreach ($this->getAttribute('targets') as $names) { // leave the inner loops: that's what Twig does after a loop
            $compiler->write("\$_parent = \$context['_parent'];\n");
            foreach (['_seq', '_key', '_parent', '_iterated', 'loop', ...$names] as $name) {
                $compiler->write('unset($context[')->string($name)->raw("]);\n");
            }
            $compiler->write("\$context = array_intersect_key(\$context, \$_parent) + \$_parent;\n");
        }
        if ($this->getAttribute('kind') === 'break') {
            $compiler->write("\$context['_iterated'] = true;\n")->write('break ' . $this->getAttribute('levels') . ";\n"); // _iterated: a {% break %} must not run the {% else %} branch
        } else {
            $compiler->write('goto ' . $this->getAttribute('label') . ";\n");
        }
    }
}

#[Twig\Attribute\YieldReady]
class SmartyTwigLabelNode extends Node
{
    public function compile(Compiler $compiler): void
    {
        $compiler->write($this->getAttribute('label') . ":\n");
    }
}

/** Twig's for loop updates `loop` at the end of its body, so "continue" has to jump there and must not skip it. */
class SmartyTwigLoopVisitor implements NodeVisitorInterface
{
    private array $labels = [];
    private int $n = 0;

    public function enterNode(Node $node, Environment $env): Node
    {
        if ($node instanceof ForNode) {
            $this->labels[] = ['smarty_continue_' . ++$this->n, false, [$node->getNode('key_target')->getAttribute('name'), $node->getNode('value_target')->getAttribute('name')]];
        } elseif ($node instanceof SmartyTwigJumpNode) {
            $i = count($this->labels) - $node->getAttribute('levels');
            $node->setAttribute('targets', array_column(array_reverse(array_slice($this->labels, max(0, $i + 1))), 2));
            if ($i < 0) {
                throw new Twig\Error\SyntaxError('{% ' . $node->getAttribute('kind') . ' %} outside of a loop.', $node->getTemplateLine());
            }
            if ($node->getAttribute('kind') === 'continue') {
                $node->setAttribute('label', $this->labels[$i][0]);
                $this->labels[$i][1] = true;
            }
        }

        return $node;
    }

    public function leaveNode(Node $node, Environment $env): ?Node
    {
        if ($node instanceof ForNode) {
            [$label, $used] = array_pop($this->labels);
            if ($used) {
                $body = $node->getNode('body'); // [user body, ForLoopNode]
                $body->setNode('0', new Nodes([$body->getNode('0'), new SmartyTwigLabelNode([], ['label' => $label], $node->getTemplateLine())]));
            }
        }

        return $node;
    }

    public function getPriority(): int
    {
        return 0;
    }
}

/** like the default filter of Twig: no error for undefined variables if strict_variables is enabled */
class SmartyTwigDefaultFilter extends FilterExpression
{
    #[FirstClassTwigCallableReady]
    public function __construct(Node $node, TwigFilter $filter, Node $arguments, int $lineno)
    {
        $node->hasAttribute('ignore_strict_check') && $node->setAttribute('ignore_strict_check', true);
        parent::__construct($node, $filter, $arguments, $lineno);
    }
}
