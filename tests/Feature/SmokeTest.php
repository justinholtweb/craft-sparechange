<?php

declare(strict_types=1);

use CraftCms\Cms\Plugin\Plugins;
use Illuminate\Support\Facades\Schema;
use JustinHoltWeb\SpareChange\Database\Tables;
use JustinHoltWeb\SpareChange\Plugin;

it('installs Spare Change with its tables and a starter form', function () {
    expect(app(Plugins::class)->getPlugin('spare-change'))->toBeInstanceOf(Plugin::class);

    foreach ((new ReflectionClass(Tables::class))->getConstants() as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }

    expect(Plugin::getInstance()->forms->getAllForms())->not->toBeEmpty();
});

it('loads every class in src', function () {
    $base = dirname(__DIR__, 2).'/src';
    $count = 0;

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $class = 'JustinHoltWeb\\SpareChange\\'.str_replace(['/', '.php'], ['\\', ''], substr($file->getPathname(), strlen($base) + 1));
        expect(class_exists($class) || interface_exists($class) || enum_exists($class) || trait_exists($class))->toBeTrue($class);
        $count++;
    }

    expect($count)->toBeGreaterThan(80);
});
