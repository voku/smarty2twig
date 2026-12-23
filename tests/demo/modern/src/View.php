<?php

declare(strict_types=1);

namespace Demo;

use Smarty;

final class View
{
    private Smarty $smarty;

    public function __construct(string $root)
    {
        $this->smarty = new Smarty();
        $this->smarty->setTemplateDir([$root . '/views']);
        $this->smarty->setCompileDir($root . '/cache/compiled');
        $this->smarty->setLeftDelimiter('<{');
        $this->smarty->setRightDelimiter('}>');
        $this->smarty->escape_html = true;
        $this->smarty->registerPlugin(Smarty::PLUGIN_MODIFIER, 'excerpt', static fn (string $s, int $n = 10): string => mb_substr($s, 0, $n) . '…');
        $this->smarty->registerPlugin(Smarty::PLUGIN_FUNCTION, 'asset', static fn (array $p, \Smarty_Internal_Template $t): string => '/assets/' . $p['file'] . '?v=1&x=2');
        $this->smarty->registerClass('Status', Status::class);
    }

    public function render(string $name, array $data = []): string
    {
        $this->smarty->assign($data);

        return $this->smarty->fetch("$name.tpl");
    }
}
