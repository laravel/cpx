<?php

use Cpx\Process\ProcessRunner;
use Cpx\Support\Interactivity;
use Laravel\Prompts\Support\Logger;
use Symfony\Component\Process\Process;

test('it returns the child exit code when using inherited stdio', function () {
    $directory = $this->temporaryDirectory('cpx-process');
    $binary = "{$directory}/exit-code";

    writeExecutable($binary, noopBinary(37));

    expect((new ProcessRunner)->run([PHP_BINARY, $binary]))->toBe(37);
});

test('it captures child output and forwards it to the configured logger', function () {
    $directory = $this->temporaryDirectory('cpx-process');
    $binary = "{$directory}/output";

    writeExecutable($binary, "#!/usr/bin/env php\n<?php fwrite(STDERR, 'composer diagnostic'); exit(23);\n");

    $logger = new class extends Logger
    {
        /** @var list<string> */
        public array $lines = [];

        public function __construct()
        {
            parent::__construct('test');
        }

        public function line(string $message): void
        {
            $this->lines[] = $message;
        }
    };

    $result = ProcessRunner::withLogger(
        $logger,
        fn () => (new ProcessRunner)->runWithOutput([PHP_BINARY, $binary]),
    );

    expect($result->exitCode)->toBe(23)
        ->and($result->output)->toBe('composer diagnostic')
        ->and($logger->lines)->toBe(['composer diagnostic']);
});

test('it forwards explicit environment variables to the child process', function () {
    $directory = $this->temporaryDirectory('cpx-process');
    $binary = "{$directory}/env-probe";
    $logFile = "{$directory}/env.txt";

    writeExecutable($binary, "#!/usr/bin/env php\n<?php file_put_contents('{$logFile}', getenv('CPX_TEST_ENV') === false ? 'unset' : getenv('CPX_TEST_ENV')); exit(0);\n");

    $status = (new ProcessRunner)->run([PHP_BINARY, $binary], ['CPX_TEST_ENV' => "line1\nline2 'quoted'"]);

    expect($status)->toBe(0)
        ->and(file_get_contents($logFile))->toBe("line1\nline2 'quoted'");
});

test('it runs the child process in the given working directory', function () {
    $directory = $this->temporaryDirectory('cpx-process');
    $binary = "{$directory}/cwd-probe";
    $logFile = "{$directory}/cwd.txt";

    writeExecutable($binary, "#!/usr/bin/env php\n<?php file_put_contents('{$logFile}', getcwd()); exit(0);\n");

    $status = (new ProcessRunner)->run([PHP_BINARY, $binary], [], $directory);

    expect($status)->toBe(0)
        ->and(realpath((string) file_get_contents($logFile)))->toBe(realpath($directory));
});

test('it delivers shell metacharacters as literal argv tokens', function () {
    $directory = $this->temporaryDirectory('cpx-process');
    $binary = "{$directory}/argv";
    $logFile = "{$directory}/argv.json";

    writeExecutable($binary, argvLoggingBinary($logFile));

    $status = (new ProcessRunner)->run([PHP_BINARY, $binary, 'two words', 'semi;colon', 'pipe|value', '$(touch injected)']);

    expect($status)->toBe(0)
        ->and(json_decode((string) file_get_contents($logFile), true))->toBe([
            'two words',
            'semi;colon',
            'pipe|value',
            '$(touch injected)',
        ])
        ->and(file_exists("{$directory}/injected"))->toBeFalse();
});

test('it forwards the supplied input to the child stdin', function () {
    $directory = $this->temporaryDirectory('cpx-process');
    $binary = "{$directory}/stdin-echo";
    $logFile = "{$directory}/stdin.txt";

    writeExecutable($binary, "#!/usr/bin/env php\n<?php file_put_contents('{$logFile}', stream_get_contents(STDIN)); exit(0);\n");

    ProcessRunner::fakeInput("hello\n");

    expect((new ProcessRunner)->run([PHP_BINARY, $binary]))->toBe(0)
        ->and(file_get_contents($logFile))->toBe("hello\n");
});

test('it propagates the exit code when input is supplied', function () {
    $directory = $this->temporaryDirectory('cpx-process');
    $binary = "{$directory}/stdin-exit";

    writeExecutable($binary, "#!/usr/bin/env php\n<?php stream_get_contents(STDIN); exit(9);\n");

    ProcessRunner::fakeInput("ignored\n");

    expect((new ProcessRunner)->run([PHP_BINARY, $binary]))->toBe(9);
});

test('it completes when the child never reads the supplied input', function () {
    $directory = $this->temporaryDirectory('cpx-process');
    $binary = "{$directory}/no-read";

    writeExecutable($binary, noopBinary(5));

    ProcessRunner::fakeInput("pending data\n");

    expect((new ProcessRunner)->run([PHP_BINARY, $binary]))->toBe(5);
});

test('it executes batch scripts and propagates their exit code', function () {
    $directory = $this->temporaryDirectory('cpx-process');
    $binary = "{$directory}/tool.bat";

    file_put_contents($binary, "@exit /b 21\r\n");

    expect((new ProcessRunner)->run([$binary]))->toBe(21);
})->onlyOnWindows();

test('it reports a missing executable as a could-not-execute exit code', function () {
    $directory = $this->temporaryDirectory('cpx-process');

    expect((new ProcessRunner)->run(["{$directory}/missing"]))->toBe(ProcessRunner::COULD_NOT_EXECUTE);
});

test('it does not allocate a tty for the child when non-interactive', function () {
    ProcessRunner::clearFakeInput();
    Interactivity::fake(false);

    $directory = $this->temporaryDirectory('cpx-process');
    $binary = "{$directory}/tty-probe";
    $logFile = "{$directory}/tty.txt";

    writeExecutable($binary, "#!/usr/bin/env php\n<?php file_put_contents('{$logFile}', stream_isatty(STDOUT) ? 'tty' : 'not-tty'); exit(0);\n");

    expect((new ProcessRunner)->run([PHP_BINARY, $binary]))->toBe(0)
        ->and(file_get_contents($logFile))->toBe('not-tty');
});

test('it allocates a tty for the child when interactive', function () {
    ProcessRunner::clearFakeInput();
    Interactivity::fake(true);

    $directory = $this->temporaryDirectory('cpx-process');
    $binary = "{$directory}/tty-probe";
    $logFile = "{$directory}/tty.txt";

    writeExecutable($binary, "#!/usr/bin/env php\n<?php file_put_contents('{$logFile}', stream_isatty(STDOUT) ? 'tty' : 'not-tty'); exit(0);\n");

    expect((new ProcessRunner)->run([PHP_BINARY, $binary]))->toBe(0)
        ->and(file_get_contents($logFile))->toBe('tty');
})->skip(fn (): bool => ! Process::isTtySupported(), 'TTY is not supported in this environment');

test('it keeps the parent stdio streams usable across sequential runs', function () {
    $directory = $this->temporaryDirectory('cpx-process');
    $binary = "{$directory}/exit-code";

    writeExecutable($binary, noopBinary(11));

    expect((new ProcessRunner)->run([PHP_BINARY, $binary]))->toBe(11)
        ->and((new ProcessRunner)->run([PHP_BINARY, $binary]))->toBe(11);
});

test('it inherits the console for interactive children without tty support', function () {
    ProcessRunner::clearFakeInput();
    Interactivity::fake(true);

    $directory = $this->temporaryDirectory('cpx-process');
    $binary = "{$directory}/argv";
    $logFile = "{$directory}/argv.json";

    writeExecutable($binary, argvLoggingBinary($logFile, 7));

    $arguments = ['two words', 'a&echo injected>injected', 'pipe|value', '%PATH%', '"quoted"', 'trailing\\'];

    expect((new ProcessRunner)->run([PHP_BINARY, $binary, ...$arguments], cwd: $directory))->toBe(7)
        ->and(json_decode((string) file_get_contents($logFile), true))->toBe($arguments)
        ->and(file_exists("{$directory}/injected"))->toBeFalse();
})->onlyOnWindows();

test('it merges custom variables over the inherited environment', function () {
    putenv('CPX_TEST_KEPT=kept');

    try {
        $method = new ReflectionMethod(ProcessRunner::class, 'inheritEnvironment');

        $merged = $method->invoke(new ProcessRunner, ['CPX_TEST_ADDED' => 'added', 'CPX_TEST_KEPT' => false]);

        expect($merged)->toBeArray()
            ->and($merged['CPX_TEST_ADDED'])->toBe('added')
            ->and($merged)->not->toHaveKey('CPX_TEST_KEPT');

        $path = getenv('PATH');

        if (is_string($path)) {
            $found = null;

            foreach ($merged as $name => $value) {
                if (strtolower((string) $name) === 'path') {
                    $found = $value;

                    break;
                }
            }

            expect($found)->toBe($path);
        }
    } finally {
        putenv('CPX_TEST_KEPT');
    }
});

test('it inherits the whole environment when no variables are given', function () {
    $method = new ReflectionMethod(ProcessRunner::class, 'inheritEnvironment');

    expect($method->invoke(new ProcessRunner, []))->toBeNull();
});

test('it leaves the parent stdin blocking after forwarding it to the child', function () {
    ProcessRunner::clearFakeInput();
    Interactivity::fake(false);

    $directory = $this->temporaryDirectory('cpx-process');
    $binary = "{$directory}/exit-code";

    writeExecutable($binary, noopBinary(0));

    expect(stream_get_meta_data(STDIN)['blocked'])->toBeTrue()
        ->and((new ProcessRunner)->run([PHP_BINARY, $binary]))->toBe(0)
        ->and(stream_get_meta_data(STDIN)['blocked'])->toBeTrue();
});
