<?php

declare(strict_types=1);

namespace Cpx\Runtime;

class CakeLoader implements ProjectBooter
{
    public function supports(Context $context): bool
    {
        if ($context->autoloadRoot === null) {
            return false;
        }

        if (ComposerManifest::requires($context->autoloadRoot, 'cakephp/cakephp')) {
            return true;
        }

        return is_file("{$context->autoloadRoot}/config/paths.php")
            && is_file("{$context->autoloadRoot}/config/bootstrap.php");
    }

    /** @return array<string, object> */
    public function boot(Context $context): array
    {
        $root = (string) $context->autoloadRoot;

        $applicationClass = $this->applicationClass($root);

        if ($applicationClass === null) {
            return [];
        }

        $app = new $applicationClass("{$root}/config");

        if (! method_exists($app, 'bootstrap')) {
            return [];
        }

        $app->bootstrap();

        $variables = ['app' => $app];

        if (method_exists($app, 'getContainer')) {
            $container = $app->getContainer();

            if (is_object($container)) {
                $variables['container'] = $container;
            }
        }

        return $variables;
    }

    private function applicationClass(string $root): ?string
    {
        if (class_exists('App\Application')) {
            return 'App\Application';
        }

        $decoded = json_decode((string) @file_get_contents("{$root}/composer.json"), true);

        if (! is_array($decoded)) {
            return null;
        }

        $psr4 = $decoded['autoload']['psr-4'] ?? [];

        if (! is_array($psr4)) {
            return null;
        }

        foreach (array_keys($psr4) as $namespace) {
            if (! is_string($namespace)) {
                continue;
            }

            $applicationClass = rtrim($namespace, '\\').'\\Application';

            if (class_exists($applicationClass)) {
                return $applicationClass;
            }
        }

        return null;
    }
}
