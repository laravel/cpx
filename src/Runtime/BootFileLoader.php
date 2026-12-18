<?php

declare(strict_types=1);

namespace Cpx\Runtime;

use RuntimeException;

class BootFileLoader implements ProjectBooter
{
    public const PATH = '.cpx/boot.php';

    public function supports(Context $context): bool
    {
        return $context->autoloadRoot !== null && is_file(self::path($context->autoloadRoot));
    }

    /** @return array<string, mixed> */
    public function boot(Context $context): array
    {
        $path = self::path((string) $context->autoloadRoot);

        // An isolated scope keeps the boot file's locals from leaking into user code.
        $variables = (static fn (string $__path): mixed => require $__path)($path);

        // A file with no return statement yields 1: it only ran setup code.
        if ($variables === 1 || $variables === null) {
            return [];
        }

        if (! is_array($variables)) {
            throw new RuntimeException(sprintf('%s must return an array of variables, got %s.', $path, get_debug_type($variables)));
        }

        foreach (array_keys($variables) as $name) {
            if (! is_string($name) || preg_match('/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/D', $name) !== 1 || $name === 'this') {
                throw new RuntimeException(sprintf('%s returned [%s], which is not a valid variable name.', $path, $name));
            }
        }

        /** @var array<string, mixed> $variables */
        return $variables;
    }

    public static function path(string $root): string
    {
        return "{$root}/".self::PATH;
    }
}
