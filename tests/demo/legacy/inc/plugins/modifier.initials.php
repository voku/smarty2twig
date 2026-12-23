<?php
function smarty_modifier_initials($name, $glue = '.')
{
    return implode($glue, array_map(static function ($p) { return $p[0]; }, explode(' ', $name))) . $glue;
}
