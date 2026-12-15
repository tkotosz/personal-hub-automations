<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Presentation\Cli\Cli;
use App\Presentation\Http\Api;
use Behat\Config\Config;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The service's conventions, checked: where a context, an endpoint and a command are named.
 * Nothing is found by scanning when the service runs (`Api` and `Cli` list their classes by hand,
 * `behat.php` its contexts), so a file written and not named is easy to miss; these tests name it.
 * Each failure says the line to write. The service owns them: one that drops a convention deletes
 * its test.
 */
final class ConventionsTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';

    public function testEveryContextIsListedInBehat(): void
    {
        $listed = self::contextsInBehat();
        $missing = [];
        foreach (self::files('tests/Application', 'Context.php') as $file) {
            $context = self::classOf($file);
            if (!in_array($context, $listed, true)) {
                $missing[] = "{$file} is not run: add " . self::shortName($context) . '::class to withContexts(...)'
                    . ' in behat.php';
            }
        }

        self::assertSame([], $missing);
    }

    public function testEveryEndpointIsNamedInApi(): void
    {
        $named = new Api()->pipeline()->unresolved();
        $missing = [];
        foreach (self::files('src/Presentation/Http', 'Endpoint.php') as $file) {
            $endpoint = self::classOf($file);
            if (!in_array($endpoint, $named, true)) {
                $missing[] = "{$file} answers no request: add " . self::shortName($endpoint) . '::class to'
                    . ' Pipeline::choose(...) in src/Presentation/Http/Api.php';
            }
        }

        self::assertSame([], $missing);
    }

    public function testEveryCommandIsListedInCli(): void
    {
        $listed = new Cli()->commands();
        $missing = [];
        foreach (self::files('src/Presentation/Cli', 'Command.php') as $file) {
            $command = self::classOf($file);
            if (!in_array($command, $listed, true)) {
                $missing[] = "{$file} is not a command yet: add " . self::shortName($command) . '::class to'
                    . ' commands() in src/Presentation/Cli/Cli.php';
            }
        }

        self::assertSame([], $missing);
    }

    /** @return list<string> the contexts of every suite in behat.php */
    private static function contextsInBehat(): array
    {
        $config = require self::ROOT . '/behat.php';
        self::assertInstanceOf(Config::class, $config);

        $contexts = [];
        foreach ($config->toArray() as $profile) {
            self::assertIsArray($profile);
            $suites = $profile['suites'] ?? [];
            self::assertIsArray($suites);
            foreach ($suites as $suite) {
                self::assertIsArray($suite);
                $listed = $suite['contexts'] ?? [];
                self::assertIsArray($listed);
                foreach ($listed as $context) {
                    self::assertIsString($context);
                    $contexts[] = $context;
                }
            }
        }

        return $contexts;
    }

    /**
     * The files under `$folder` (relative to the service, subfolders included) whose name ends in
     * `$suffix`, as paths relative to the service, sorted.
     *
     * @return list<string>
     */
    private static function files(string $folder, string $suffix): array
    {
        $files = [];
        $found = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(self::ROOT . '/' . $folder, RecursiveDirectoryIterator::SKIP_DOTS),
        );
        foreach ($found as $file) {
            self::assertInstanceOf(SplFileInfo::class, $file);
            if (str_ends_with($file->getFilename(), $suffix)) {
                $files[] = $folder . substr($file->getPathname(), strlen(self::ROOT . '/' . $folder));
            }
        }
        sort($files);

        return $files;
    }

    /** The class a file holds, by composer.json's autoloading: `src/` is `App\`, `tests/` `App\Tests\`. */
    private static function classOf(string $file): string
    {
        $class = str_starts_with($file, 'tests/')
            ? 'App\\Tests\\' . substr($file, strlen('tests/'))
            : 'App\\' . substr($file, strlen('src/'));

        return str_replace('/', '\\', substr($class, 0, -strlen('.php')));
    }

    private static function shortName(string $class): string
    {
        $separator = strrpos($class, '\\');

        return $separator === false ? $class : substr($class, $separator + 1);
    }
}
