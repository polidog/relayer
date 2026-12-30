<?php

declare(strict_types=1);

namespace Polidog\Relayer\Tests\Router;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Polidog\Relayer\Auth\Authenticator;
use Polidog\Relayer\Auth\AuthenticatorInterface;
use Polidog\Relayer\Auth\Identity;
use Polidog\Relayer\I18n\LocaleResolver;
use Polidog\Relayer\I18n\Translator;
use Polidog\Relayer\InjectorContainer;
use Polidog\Relayer\Router\AppRouter;
use Polidog\Relayer\Tests\Auth\ArraySessionStorage;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * `#[Auth]` outside a `PageComponent`: it guards any class-style page, and is
 * an error where nothing would evaluate it. Never a silently public page.
 *
 * Separate processes: the router skips the auth response once PHPUnit's own
 * output counts as sent headers.
 */
#[RunTestsInSeparateProcesses]
final class MisplacedAuthDispatchTest extends TestCase
{
    private const string SECRET = 'the secret';

    private string $workDir;

    private string $errorLog;

    protected function setUp(): void
    {
        $this->workDir = \sys_get_temp_dir() . '/misplaced-auth-' . \bin2hex(\random_bytes(6));
        \mkdir($this->workDir . '/p', 0o777, true);
        $this->errorLog = (string) \ini_set('error_log', $this->workDir . '/error.log');
        \http_response_code(200);
        $_GET = [];
        $_POST = [];
    }

    protected function tearDown(): void
    {
        \ini_set('error_log', $this->errorLog);
        foreach (['p/page.php', 'p/route.php', 'layout.php', 'error.log'] as $file) {
            @\unlink($this->workDir . '/' . $file);
        }
        @\rmdir($this->workDir . '/p');
        @\rmdir($this->workDir);
        unset($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']);
    }

    public function testRenderableOnlyPageIsGuarded(): void
    {
        $this->writeRenderablePage();

        self::assertStringNotContainsString(self::SECRET, $this->dispatch(null));
        self::assertSame(401, \http_response_code());
    }

    public function testRenderableOnlyPageIsServedToAUser(): void
    {
        $this->writeRenderablePage();

        self::assertStringContainsString(self::SECRET, $this->dispatch(new Identity(1, 'Alice')));
        self::assertSame(200, \http_response_code());
    }

    public function testPageComponentIsGuardedWithoutAContainer(): void
    {
        $this->write('p/page.php', \sprintf(<<<'PHP'
            <?php
            namespace App\Misplaced%s;
            #[\Polidog\Relayer\Auth\Auth]
            final class Page extends \Polidog\Relayer\Router\Component\PageComponent
            {
                public function render(): \Polidog\Rosanna\Runtime\Element
                {
                    return new \Polidog\Rosanna\Runtime\Element('p', [], ['the secret']);
                }
            }
            PHP, \bin2hex(\random_bytes(4))));

        self::assertStringNotContainsString(self::SECRET, $this->runRouter(AppRouter::create($this->workDir)));
        self::assertSame(500, \http_response_code());
        self::assertStringContainsString('no authenticator is configured', $this->log());
    }

    #[DataProvider('provideAuthOnAFunctionIsAnErrorCases')]
    public function testAuthOnAFunctionIsAnError(string $file, string $code): void
    {
        $this->write($file, $code);

        self::assertStringNotContainsString(self::SECRET, $this->dispatch(null));
        self::assertSame(500, \http_response_code());
        self::assertStringContainsString('#[Auth] on a function has no effect', $this->log());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideAuthOnAFunctionIsAnErrorCases(): iterable
    {
        $element = "new Polidog\\Rosanna\\Runtime\\Element('p', [], ['the secret'])";

        yield 'page factory' => ['p/page.php', "<?php return #[Polidog\\Relayer\\Auth\\Auth] static fn () => {$element};"];

        yield 'render closure' => ['p/page.php', "<?php return static fn () => #[Polidog\\Relayer\\Auth\\Auth] static fn () => {$element};"];

        yield 'route handler' => ['p/route.php', "<?php return ['GET' => #[Polidog\\Relayer\\Auth\\Auth] static fn () => Polidog\\Relayer\\Http\\Response::text('the secret')];"];
    }

    public function testAuthOnALayoutIsAnError(): void
    {
        $this->write('p/page.php', "<?php return static fn () => new Polidog\\Rosanna\\Runtime\\Element('p', [], ['the secret']);");
        $this->write('layout.php', \sprintf(<<<'PHP'
            <?php
            namespace App\Misplaced%s;
            #[\Polidog\Relayer\Auth\Auth]
            final class Layout extends \Polidog\Relayer\Router\Layout\LayoutComponent
            {
                public function render(): \Polidog\Rosanna\Runtime\Element
                {
                    return new \Polidog\Rosanna\Runtime\Element('main', [], [$this->getChildren()]);
                }
            }
            PHP, \bin2hex(\random_bytes(4))));

        self::assertStringNotContainsString(self::SECRET, $this->dispatch(null));
        self::assertSame(500, \http_response_code());
        self::assertStringContainsString('has no effect', $this->log());
    }

    private function writeRenderablePage(): void
    {
        $this->write('p/page.php', \sprintf(<<<'PHP'
            <?php
            namespace App\Misplaced%s;
            #[\Polidog\Relayer\Auth\Auth(redirectTo: '')]
            final class Page implements \Polidog\Rosanna\Runtime\Renderable
            {
                public function render(): \Polidog\Rosanna\Runtime\Element
                {
                    return new \Polidog\Rosanna\Runtime\Element('p', [], ['the secret']);
                }
            }
            PHP, \bin2hex(\random_bytes(4))));
    }

    private function write(string $file, string $code): void
    {
        \file_put_contents($this->workDir . '/' . $file, $code);
    }

    private function log(): string
    {
        return (string) @\file_get_contents($this->workDir . '/error.log');
    }

    private function dispatch(?Identity $user): string
    {
        $auth = new Authenticator(new ArraySessionStorage());
        if (null !== $user) {
            $auth->login($user);
        }
        $builder = new ContainerBuilder();
        $builder->set(AuthenticatorInterface::class, $auth);
        $builder->set(LocaleResolver::class, new LocaleResolver(['en'], 'en', pathPrefix: false));
        $builder->set(Translator::class, new Translator(['en' => []], 'en'));

        return $this->runRouter(AppRouter::create($this->workDir)->setContainer(new InjectorContainer($builder)));
    }

    private function runRouter(AppRouter $router): string
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/p';
        \ob_start();

        try {
            $router->run();
        } finally {
            $output = (string) \ob_get_clean();
        }

        return $output;
    }
}
