<?php

use Cpx\Runtime\BootFileLoader;
use Cpx\Runtime\Context;

function bootFile(string $root, string $contents): void
{
    mkdir("{$root}/.cpx", 0755, true);
    file_put_contents("{$root}/.cpx/boot.php", $contents);
}

test('it does not support projects without an autoload root', function () {
    expect((new BootFileLoader)->supports(new Context('/somewhere', null)))->toBeFalse();
});

test('it does not support projects without a boot file', function () {
    $root = $this->temporaryDirectory('cpx-boot-file');

    expect((new BootFileLoader)->supports(new Context($root, $root)))->toBeFalse();
});

test('it supports projects with a boot file', function () {
    $root = $this->temporaryDirectory('cpx-boot-file');
    bootFile($root, '<?php');

    expect((new BootFileLoader)->supports(new Context($root, $root)))->toBeTrue();
});

test('it exposes the variables the boot file returns', function () {
    $root = $this->temporaryDirectory('cpx-boot-file');
    bootFile($root, <<<'PHP'
    <?php

    $app = new ArrayObject(['booted' => true]);

    return ['app' => $app, 'env' => 'local'];
    PHP);

    $variables = (new BootFileLoader)->boot(new Context($root, $root));

    expect($variables)->toHaveKeys(['app', 'env'])
        ->and($variables['app']['booted'])->toBeTrue()
        ->and($variables['env'])->toBe('local');
});

test('it exposes no variables when the boot file returns nothing', function () {
    $root = $this->temporaryDirectory('cpx-boot-file');
    bootFile($root, '<?php $GLOBALS["cpxBootFileRan"] = true;');

    expect((new BootFileLoader)->boot(new Context($root, $root)))->toBe([])
        ->and($GLOBALS['cpxBootFileRan'] ?? false)->toBeTrue();

    unset($GLOBALS['cpxBootFileRan']);
});

test('it rejects a boot file that returns a non-array', function () {
    $root = $this->temporaryDirectory('cpx-boot-file');
    bootFile($root, '<?php return "nope";');

    (new BootFileLoader)->boot(new Context($root, $root));
})->throws(RuntimeException::class, 'must return an array of variables, got string');

test('it rejects keys that are not valid variable names', function (array $variables, string $name) {
    $root = $this->temporaryDirectory('cpx-boot-file');
    bootFile($root, '<?php return '.var_export($variables, true).';');

    expect(fn () => (new BootFileLoader)->boot(new Context($root, $root)))
        ->toThrow(RuntimeException::class, "returned [{$name}], which is not a valid variable name");
})->with([
    'list' => [['first'], '0'],
    'dash' => [['my-app' => 1], 'my-app'],
    'leading digit' => [['1app' => 1], '1app'],
    'this' => [['this' => 1], 'this'],
    'trailing newline' => [["app\n" => 1], "app\n"],
]);
