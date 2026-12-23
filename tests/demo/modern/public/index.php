<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
spl_autoload_register(static function (string $c): void {
    str_starts_with($c, 'Demo\\') && require __DIR__ . '/../src/' . substr($c, 5) . '.php';
});

$view = new Demo\View(dirname(__DIR__));
$data = [
    'user' => new Demo\User('Grace <Hopper>', ['edit']),
    'items' => ['a' => ['title' => 'First & last', 'html' => '<b>bold</b>', 'status' => 'open'], 'b' => ['title' => 'Second', 'html' => '<i>x</i>', 'status' => 'done']],
    'tree' => [['name' => 'root', 'children' => [['name' => 'leaf <1>', 'children' => []], ['name' => 'leaf 2', 'children' => []]]]],
    'empty' => [],
];
echo $view->render('home', $data), "\n=====\n", $view->render('home', ['items' => []] + $data);
try {
    $view->render('missing');
} catch (Exception $e) {
    echo "\nmissing template: exception\n";
}
