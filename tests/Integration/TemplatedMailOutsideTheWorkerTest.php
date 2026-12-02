<?php

declare(strict_types=1);

namespace Semitexa\Mail\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Support\ProjectRoot;

/**
 * tk-mail-template-cannot-render-in-the-scheduler-worker: a templated mail sent
 * from a job run by scheduler:work failed on every retry with render_failed
 * ("ModuleTemplateCatalog requires ModuleRegistry instance"), because the SSR
 * facades that render a template are wired by the HTTP worker's start-up and a
 * scheduler process is not that worker.
 *
 * A FRESH php process, as the scheduler is: no HTTP worker, none of the
 * facades wired by anyone but the renderer. A template that exists nowhere is
 * enough: what matters is how far the renderer gets. Unwired it stops at the
 * facade ("requires ModuleRegistry"); wired it reaches the real Twig loader and
 * says the template's module is unknown.
 */
final class TemplatedMailOutsideTheWorkerTest extends TestCase
{
    private const SCRIPT = <<<'PHP'
        require $argv[1];
        use Semitexa\Core\Container\ContainerFactory;
        use Semitexa\Core\Container\PropertyInjector;
        use Semitexa\Mail\Application\Service\TwigMailTemplateRenderer;

        $renderer = new TwigMailTemplateRenderer();
        PropertyInjector::inject($renderer, ContainerFactory::get());
        try {
            $renderer->render('@NoSuchModule/welcome', ['name' => 'x']);
            echo json_encode(['error' => null]);
        } catch (\Throwable $e) {
            echo json_encode(['error' => get_class($e) . ': ' . $e->getMessage()]);
        }
        PHP;

    #[Test]
    public function a_process_that_is_not_the_http_worker_gets_as_far_as_the_template_loader(): void
    {
        $autoload = dirname((string) (new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName(), 2) . '/autoload.php';
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-r', self::SCRIPT, '--', $autoload],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            ProjectRoot::get(),
        );
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        proc_close($process);
        $report = json_decode($out, true);
        self::assertIsArray($report, "the fresh process printed no report. stdout: {$out} stderr: {$err}");

        $error = (string) $report['error'];
        self::assertStringNotContainsString('requires ModuleRegistry instance', $error, 'the facade was never wired: this is the failure of the scheduled mail');
        self::assertStringStartsWith('RuntimeException: Failed to render required mail template \'@NoSuchModule/mail/welcome.subject.txt.twig\'', $error);
        self::assertStringContainsString('no registered paths for namespace "NoSuchModule"', $error);
    }
}
