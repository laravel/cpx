<?php

declare(strict_types=1);

arch()->preset()->php();

arch('it will not use dd(), ddd(), env(), or exit()')
    ->expect(['dd', 'ddd', 'env', 'exit'])
    ->each->not->toBeUsed();

arch('it will not use risky security functions')
    ->expect([
        'md5',
        'sha1',
        'uniqid',
        'rand',
        'mt_rand',
        'tempnam',
        'str_shuffle',
        'shuffle',
        'array_rand',
        'exec',
        'shell_exec',
        'system',
        'passthru',
        'create_function',
        'unserialize',
        'extract',
        'mb_parse_str',
        'dl',
        'assert',
    ])
    ->each->not->toBeUsed();

arch('the package source declares strict types')
    ->expect('Cpx')
    ->toUseStrictTypes();

test('the app does not call proc_open directly', function () {
    // CpxRequire runs inside the dependency-free child, where ProcessRunner is unavailable by design.
    // ExecCommandTest closes a raw stdout pipe mid-stream to prove ProcessRunner reports failed writes.
    // ChildScriptTest captures a raw child's stdout to prove the child-runtime autoloader declines unknown classes.
    // ProcessRunner inherits the console via proc_open on Windows, where Symfony TTY support is unavailable.
    $offenders = sourceFilesContaining('proc_open', except: [
        'src/Process/ProcessRunner.php',
        'src/Runtime/CpxRequire.php',
        'tests/Feature/ExecCommandTest.php',
        'tests/Unit/ChildScriptTest.php',
    ]);

    expect($offenders)->toBe([]);
});

test('only the process runner uses the symfony process component', function () {
    // ProcessRunnerTest checks Process::isTtySupported() to skip when no TTY is available.
    $offenders = sourceFilesContaining('Symfony\\Component\\Process', except: [
        'src/Process/ProcessRunner.php',
        'tests/Unit/ProcessRunnerTest.php',
    ]);

    expect($offenders)->toBe([]);
});

/**
 * @return list<string>
 */
function sourceFilesContaining(string $needle, array $except = []): array
{
    $files = [];
    $root = realpath(__DIR__.'/..');

    if ($root === false) {
        return [];
    }

    $except[] = 'tests/ArchTest.php';

    foreach (['src', 'tests'] as $directory) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$directory}"));

        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));

            if (in_array($path, $except, true)) {
                continue;
            }

            if (str_contains((string) file_get_contents($file->getPathname()), $needle)) {
                $files[] = $path;
            }
        }
    }

    sort($files);

    return $files;
}
