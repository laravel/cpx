<?php

declare(strict_types=1);

namespace Cpx\Process;

use Closure;
use Cpx\Support\Interactivity;
use Laravel\Prompts\Support\Logger;
use RuntimeException;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

class ProcessRunner
{
    public const COULD_NOT_EXECUTE = 127;

    protected static ?Logger $logger = null;

    private static ?Closure $fakeRunner = null;

    private static ?string $fakeInput = null;

    private bool $failedToWrite = false;

    public static function withLogger(Logger $logger, callable $callback): mixed
    {
        self::$logger = $logger;

        try {
            return $callback();
        } finally {
            self::$logger = null;
        }
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string|false>  $env
     */
    public function run(array $command, array $env = [], ?string $cwd = null): int
    {
        return $this->execute($command, $env, $cwd, captureOutput: false)->exitCode;
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string|false>  $env
     */
    public function runWithOutput(array $command, array $env = [], ?string $cwd = null): ProcessResult
    {
        return $this->execute($command, $env, $cwd, captureOutput: true);
    }

    /**
     * @param  callable(list<string>, array<string, string|false>, string|null): int  $runner
     */
    public static function fake(callable $runner): void
    {
        self::$fakeRunner = $runner(...);
    }

    public static function clearFake(): void
    {
        self::$fakeRunner = null;
    }

    public static function fakeInput(string $input): void
    {
        self::$fakeInput = $input;
    }

    public static function clearFakeInput(): void
    {
        self::$fakeInput = null;
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string|false>  $env
     */
    private function execute(array $command, array $env, ?string $cwd, bool $captureOutput): ProcessResult
    {
        if (self::$fakeRunner !== null) {
            return new ProcessResult((self::$fakeRunner)($command, $env, $cwd), '');
        }

        if ($this->isMissingExecutable($command[0] ?? null)) {
            return new ProcessResult(self::COULD_NOT_EXECUTE, '');
        }

        try {
            $process = new Process($command, cwd: $cwd, env: $env === [] ? null : $env, timeout: null);

            if (self::$logger !== null) {
                $output = '';
                $exitCode = $process->run(function (string $type, string $buffer) use (&$output, $captureOutput): void {
                    if ($captureOutput) {
                        $output .= $buffer;
                    }

                    $this->logOutput($type, $buffer);
                });

                return new ProcessResult($exitCode, $output);
            }

            if (! $captureOutput && self::$fakeInput === null && Interactivity::isInteractive() && Process::isTtySupported()) {
                $process->setTty(true);

                return new ProcessResult($process->run(), '');
            }

            if (! $captureOutput && self::$fakeInput === null && self::shouldInheritConsole()) {
                return new ProcessResult($this->runWithInheritedConsole($command, $env, $cwd), '');
            }

            $process->setInput(self::$fakeInput ?? STDIN);
            $output = '';
            $exitCode = $process->run(function (string $type, string $buffer) use (&$output, $captureOutput): void {
                if ($captureOutput) {
                    $output .= $buffer;
                }

                $this->writeOutput($type, $buffer);
            });

            return new ProcessResult($exitCode, $output);
        } catch (ExceptionInterface) {
            return new ProcessResult(self::COULD_NOT_EXECUTE, '');
        }
    }

    /**
     * Whether the child should inherit the console instead of piping stdio.
     *
     * Symfony Process has no TTY support on Windows, so the piped fallback
     * pumps console STDIN with blocking reads and child output stalls until
     * the user presses Enter. Inheriting php://stdio handles avoids the pump.
     */
    private static function shouldInheritConsole(): bool
    {
        return PHP_OS_FAMILY === 'Windows'
            && Interactivity::isInteractive()
            && ! Process::isTtySupported();
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string|false>  $env
     */
    private function runWithInheritedConsole(array $command, array $env, ?string $cwd): int
    {
        $descriptors = [
            0 => ['file', 'php://stdin', 'r'],
            1 => ['file', 'php://stdout', 'w'],
            2 => ['file', 'php://stderr', 'w'],
        ];

        $process = proc_open($this->buildCommandLine($command), $descriptors, $pipes, $cwd, $this->inheritEnvironment($env));

        if (! is_resource($process)) {
            return self::COULD_NOT_EXECUTE;
        }

        return proc_close($process);
    }

    /**
     * Merge custom variables over the current environment.
     *
     * Unlike Symfony Process, proc_open() replaces the whole environment
     * instead of merging: passing the given variables through would leave
     * the child without TEMP/SystemRoot/PATH. A false value removes the
     * variable, mirroring Symfony's behavior.
     *
     * @param  array<string, string|false>  $env
     * @return array<string, string>|null
     */
    private function inheritEnvironment(array $env): ?array
    {
        if ($env === []) {
            return null;
        }

        $merged = getenv();

        foreach ($env as $name => $value) {
            if ($value === false) {
                unset($merged[$name]);

                continue;
            }

            $merged[$name] = (string) $value;
        }

        return $merged;
    }

    /**
     * @param  list<string>  $command
     */
    private function buildCommandLine(array $command): string
    {
        return implode(' ', array_map($this->escapeWindowsArgument(...), $command));
    }

    private function escapeWindowsArgument(string $argument): string
    {
        if ($argument === '') {
            return '""';
        }

        $escaped = preg_replace('/(\\\\*)"/', '$1$1\\"', $argument) ?? $argument;
        $escaped = preg_replace('/(\\\\+)$/', '$1$1', $escaped) ?? $escaped;

        if (preg_match('/[\s"]/', $escaped) === 1) {
            return '"'.$escaped.'"';
        }

        return $escaped;
    }

    private function isMissingExecutable(?string $command): bool
    {
        if ($command === null || strpbrk($command, '/\\') === false) {
            return false;
        }

        // Windows is_executable() rejects .bat/.cmd scripts
        if (PHP_OS_FAMILY === 'Windows') {
            return ! is_file($command);
        }

        return ! is_executable($command);
    }

    private function logOutput(string $type, string $buffer): void
    {
        if (self::$logger === null) {
            return;
        }

        $message = rtrim($buffer);

        if ($message !== '') {
            self::$logger->line($message);
        }
    }

    private function writeOutput(string $type, string $buffer): void
    {
        // Process::__destruct drains the pipes again; only the first failed write may throw.
        if ($this->failedToWrite) {
            return;
        }

        if (@fwrite($type === Process::ERR ? STDERR : STDOUT, $buffer) === false) {
            $this->failedToWrite = true;

            throw new RuntimeException('Unable to write the child process output.');
        }
    }
}
