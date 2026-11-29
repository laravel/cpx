<?php

use Cpx\Runtime\CakeLoader;
use Cpx\Runtime\Context;
use Cpx\Runtime\ReplLauncher;

function cakeApplicationFixture(string $root, string $namespace, bool $withContainer = true, bool $withBootstrap = true): void
{
    mkdir("{$root}/src", 0755, true);
    mkdir("{$root}/config", 0755, true);

    file_put_contents("{$root}/composer.json", json_encode([
        'require' => ['cakephp/cakephp' => '^5.0'],
        'autoload' => ['psr-4' => ["{$namespace}\\" => 'src/']],
    ], JSON_THROW_ON_ERROR));

    $containerMethod = $withContainer ? <<<'PHP'

        public function getContainer(): object
        {
            return new class
            {
                public string $role = 'container';
            };
        }
    PHP : '';

    $bootstrapMethod = $withBootstrap ? <<<'PHP'

        public function bootstrap(): void
        {
            $GLOBALS['cpxCakeApplicationBooted'] = true;
        }
    PHP : '';

    file_put_contents("{$root}/src/Application.php", <<<PHP
    <?php

    namespace {$namespace};

    class Application
    {
        public function __construct(
            public string \$configDir,
        ) {}
    {$bootstrapMethod}
    {$containerMethod}
    }
    PHP);

    require_once "{$root}/src/Application.php";
}

test('it does not support projects without an autoload root', function () {
    expect((new CakeLoader)->supports(new Context('/somewhere', null)))->toBeFalse();
});

test('it does not support projects missing the bootstrap file', function () {
    $root = $this->temporaryDirectory('cpx-cake');
    mkdir("{$root}/config", 0755, true);
    file_put_contents("{$root}/config/paths.php", '<?php');

    expect((new CakeLoader)->supports(new Context($root, $root)))->toBeFalse();
});

test('it supports projects via composer.json', function () {
    $root = $this->temporaryDirectory('cpx-cake');
    file_put_contents("{$root}/composer.json", json_encode([
        'require' => ['cakephp/cakephp' => '^5.0'],
    ], JSON_THROW_ON_ERROR));

    expect((new CakeLoader)->supports(new Context($root, $root)))->toBeTrue();
});

test('it supports projects via config paths and bootstrap files', function () {
    $root = $this->temporaryDirectory('cpx-cake');
    mkdir("{$root}/config", 0755, true);
    file_put_contents("{$root}/config/paths.php", '<?php');
    file_put_contents("{$root}/config/bootstrap.php", '<?php');

    expect((new CakeLoader)->supports(new Context($root, $root)))->toBeTrue();
});

test('it boots the application and exposes it with the container', function () {
    unset($GLOBALS['cpxCakeApplicationBooted']);

    $root = $this->temporaryDirectory('cpx-cake');
    cakeApplicationFixture($root, 'CpxCakeFixtureBoot');

    $variables = (new CakeLoader)->boot(new Context($root, $root));

    expect($variables)->toHaveKeys(['app', 'container'])
        ->and($variables['app'])->toBeInstanceOf('CpxCakeFixtureBoot\Application')
        ->and($variables['app']->configDir)->toBe("{$root}/config")
        ->and($variables['container']->role)->toBe('container')
        ->and($GLOBALS['cpxCakeApplicationBooted'] ?? false)->toBeTrue();

    unset($GLOBALS['cpxCakeApplicationBooted']);
});

test('it exposes the application without a container when unavailable', function () {
    unset($GLOBALS['cpxCakeApplicationBooted']);

    $root = $this->temporaryDirectory('cpx-cake');
    cakeApplicationFixture($root, 'CpxCakeFixtureNoContainer', withContainer: false);

    $variables = (new CakeLoader)->boot(new Context($root, $root));

    expect($variables)->toHaveKeys(['app'])
        ->and($variables)->not->toHaveKey('container')
        ->and($GLOBALS['cpxCakeApplicationBooted'] ?? false)->toBeTrue();

    unset($GLOBALS['cpxCakeApplicationBooted']);
});

test('it exposes no variables when the application class is missing bootstrap', function () {
    $root = $this->temporaryDirectory('cpx-cake');
    cakeApplicationFixture($root, 'CpxCakeFixtureNoBootstrap', withBootstrap: false);

    expect((new CakeLoader)->boot(new Context($root, $root)))->toBe([]);
});

test('it exposes no variables when no application class is discoverable', function () {
    $root = $this->temporaryDirectory('cpx-cake');
    file_put_contents("{$root}/composer.json", json_encode([
        'require' => ['cakephp/cakephp' => '^5.0'],
    ], JSON_THROW_ON_ERROR));

    expect((new CakeLoader)->boot(new Context($root, $root)))->toBe([]);
});

test('it relies on the bundled psysh instead of a native repl', function () {
    // cakephp/repl has no non-interactive mode, so the bundled shell stays
    // strictly more capable (booted variables plus --execute support).
    expect(new CakeLoader)->not->toBeInstanceOf(ReplLauncher::class);
});
