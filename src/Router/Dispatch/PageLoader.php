<?php

declare(strict_types=1);

namespace Polidog\Relayer\Router\Dispatch;

use Closure;
use Polidog\Relayer\Auth\AuthenticatorInterface;
use Polidog\Relayer\Auth\AuthGuard;
use Polidog\Relayer\Auth\AuthorizationException;
use Polidog\Relayer\Auth\Identity;
use Polidog\Relayer\Di\RouteFileClasses;
use Polidog\Relayer\Http\Request;
use Polidog\Relayer\InjectorContainer;
use Polidog\Relayer\Profiler\Profiler;
use Polidog\Relayer\Psx\PsxCache;
use Polidog\Relayer\Router\Component\ErrorPageComponent;
use Polidog\Relayer\Router\Component\FunctionErrorPage;
use Polidog\Relayer\Router\Component\FunctionPage;
use Polidog\Relayer\Router\Component\PageComponent;
use Polidog\Relayer\Router\Component\PageContext;
use Polidog\Relayer\Router\Layout\LayoutComponent;
use Polidog\Relayer\Router\Layout\LayoutInterface;
use Polidog\Relayer\Router\Layout\LayoutStack;
use Polidog\Rosanna\Runtime\Element;
use Polidog\Rosanna\Runtime\Renderable;
use Psr\Container\ContainerInterface;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionObject;
use RuntimeException;

/**
 * Turns the files a route points at into page and layout objects, autowiring
 * their arguments. Holds no request state, so it can live as long as the router.
 *
 * @internal
 */
final class PageLoader
{
    /**
     * Function-style page factories keyed by the (compiled) file path —
     * see {@see loadPageInternal()} for why `require_once` alone is not
     * enough once the process outlives a single request. Static because what
     * `require_once` remembers is per process: a loader built later (the
     * router rebuilds it when its container or profiler changes) gets `true`
     * for a file an earlier one already included.
     *
     * @var array<string, Closure>
     */
    private static array $pageFactories = [];

    /**
     * Function-style error page factories keyed by the (compiled) file path,
     * for the same reason as {@see $pageFactories}.
     *
     * @var array<string, Closure>
     */
    private static array $errorPageFactories = [];

    public function __construct(
        private readonly string $appDirectory,
        private readonly ?ContainerInterface $container,
        private readonly PsxCache $psxCache,
        private readonly ?Profiler $profiler,
    ) {}

    /**
     * @param array<string>         $layoutPaths
     * @param array<string, string> $params
     */
    public function loadLayouts(array $layoutPaths, array $params): LayoutStack
    {
        $stack = new LayoutStack();

        foreach ($layoutPaths as $layoutPath) {
            $layout = $this->loadLayoutFromFile($layoutPath, $params);
            if (null !== $layout) {
                $stack->push($layout);
            }
        }

        return $stack;
    }

    /**
     * @param array<string, string> $params
     */
    public function loadPage(string $pagePath, array $params, Request $request): FunctionPage|Renderable|null
    {
        $result = $this->loadPageInternal($pagePath, $params, $request);

        if (null !== $this->profiler) {
            $kind = match (true) {
                $result instanceof FunctionPage => 'function',
                $result instanceof Renderable => 'class',
                default => 'null',
            };
            $this->profiler->collect('page', 'load', [
                'pagePath' => $pagePath,
                'kind' => $kind,
            ]);
        }

        return $result;
    }

    /**
     * @param array<string, string> $params
     */
    public function loadLayoutFromFile(string $filePath, array $params): ?LayoutInterface
    {
        $layout = $this->loadLayoutFromFileInternal($filePath, $params);
        $this->profiler?->collect('layout', 'load', [
            'filePath' => $filePath,
            'loaded' => null !== $layout,
        ]);

        return $layout;
    }

    /**
     * The project's error page, ready to render with the given status and
     * message, or null when `$errorPath` does not exist.
     *
     * The file is either function-style — it returns a closure, autowired
     * like a page factory, that receives the status and message (see
     * {@see resolveErrorPageArguments()}) — or declares a `Renderable` class,
     * which receives them through {@see ErrorPageComponent::setError()}.
     *
     * @throws InvalidErrorPage when the file exists but is neither
     */
    public function loadErrorPage(string $errorPath, int $statusCode, string $message, ?Request $request = null): ?Renderable
    {
        if (!\file_exists($errorPath)) {
            return null;
        }

        $sourcePath = $errorPath;

        // .psx is the source; the runtime requires the compiled .psx.php sibling.
        if (\str_ends_with($errorPath, '.psx')) {
            $errorPath = $this->psxCache->compiledPath($errorPath, $this->profiler);
        }

        // Same reason as for pages: `require_once` hands back the closure
        // only on the first include, so keep it for the later requests of a
        // long-running worker.
        $factory = self::$errorPageFactories[$errorPath] ?? null;

        if (null === $factory) {
            $result = require_once $errorPath;

            if ($result instanceof Closure) {
                $factory = self::$errorPageFactories[$errorPath] = $result;
            }
        }

        if (null !== $factory) {
            return $this->buildFunctionErrorPage($factory, $sourcePath, $statusCode, $message, $request);
        }

        $className = $this->getClassFromFile($errorPath);

        if (null === $className || !\class_exists($className)) {
            throw new InvalidErrorPage(\sprintf(
                'The error page %s neither returns a closure nor declares a class. Return `fn (array $props): Element => ...` (the props carry `status` and `message`), or declare a class extending %s.',
                $sourcePath,
                ErrorPageComponent::class,
            ));
        }

        $instance = $this->resolveInstance($className);

        if (!$instance instanceof Renderable) {
            throw new InvalidErrorPage(\sprintf(
                'The error page class %s (%s) must extend %s or implement %s.',
                $className,
                $sourcePath,
                ErrorPageComponent::class,
                Renderable::class,
            ));
        }

        if ($instance instanceof ErrorPageComponent) {
            $instance->setError($statusCode, $message);
        }

        return $instance;
    }

    public function findRootLayoutPath(): ?string
    {
        foreach (['layout.psx', 'layout.php'] as $name) {
            $candidate = $this->appDirectory . '/' . $name;
            if (\file_exists($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Reflection-based autowiring for a function-style page's factory closure.
     * `PageContext` parameters receive the per-request context; every other
     * typed parameter is resolved from the container, matching the constructor
     * injection class-style pages already get.
     *
     * @return array<int, mixed>
     */
    public function resolveFactoryArguments(Closure $factory, PageContext $context, string $pagePath, Request $request): array
    {
        $reflection = new ReflectionFunction($factory);
        AuthGuard::rejectOnFunction($reflection, $pagePath);
        $args = [];

        foreach ($reflection->getParameters() as $parameter) {
            $type = $parameter->getType();

            if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                $typeName = $type->getName();

                if (PageContext::class === $typeName
                    || \is_subclass_of($typeName, PageContext::class)
                ) {
                    $args[] = $context;

                    continue;
                }

                if (Request::class === $typeName) {
                    $args[] = $request;

                    continue;
                }

                if (Identity::class === $typeName) {
                    // Inject the current principal (or null when no one is
                    // logged in). A non-nullable `Identity` parameter on a
                    // page implies the page is auth-required — surface the
                    // misuse as an AuthorizationException so the router
                    // turns it into a redirect / 401, mirroring the
                    // class-style #[Auth] attribute.
                    $identity = $this->resolveAuthenticator()?->user();
                    if (null === $identity && !$parameter->allowsNull()) {
                        throw new AuthorizationException(
                            AuthGuard::DECISION_REDIRECT,
                        );
                    }
                    $args[] = $identity;

                    continue;
                }

                if (null !== $this->container && $this->container->has($typeName)) {
                    $args[] = $this->container->get($typeName);

                    continue;
                }
            }

            if ($parameter->isDefaultValueAvailable()) {
                $args[] = $parameter->getDefaultValue();

                continue;
            }

            if ($parameter->allowsNull()) {
                $args[] = null;

                continue;
            }

            throw new RuntimeException(\sprintf(
                'Cannot autowire parameter $%s of function-style page %s: no type, default, or container binding.',
                $parameter->getName(),
                $pagePath,
            ));
        }

        return $args;
    }

    public function computePageId(string $pagePath): string
    {
        $relative = \str_replace($this->appDirectory, '', $pagePath);
        $relative = (string) \preg_replace('#/(?:page|route)\.(psx\.php|psx|php)$#', '', $relative);

        if ('' === $relative || '/' === $relative) {
            return '/';
        }

        return $relative;
    }

    public function resolveAuthenticator(): ?AuthenticatorInterface
    {
        // The AuthenticatorInterface binding itself is the "auth configured"
        // gate, as in InjectorContainer: ContainerFactory only aliases it when
        // a UserProvider (session) or a TokenVerifier (stateless) is bound.
        // It is an interface, so `has()` is true only for an explicit binding
        // and apps without auth pay nothing. Gating on UserProvider would
        // leave a token-only app's bearer principal unseen.
        if (null === $this->container || !$this->container->has(AuthenticatorInterface::class)) {
            return null;
        }

        $auth = $this->container->get(AuthenticatorInterface::class);

        return $auth instanceof AuthenticatorInterface ? $auth : null;
    }

    /**
     * The unwrapped loader; {@see loadPage()} is the profiler-aware
     * facade. Split so the profile event fires once per attempted load
     * with the final result (function / class / null), not at every
     * intermediate return.
     *
     * @param array<string, string> $params
     */
    private function loadPageInternal(string $pagePath, array $params, Request $request): FunctionPage|Renderable|null
    {
        if (!\file_exists($pagePath)) {
            return null;
        }

        // The route-derived page id must be computed from the original
        // src/Pages/.../page.psx path — the compiled cache filename is an
        // opaque hash and would leak into action tokens / component state keys.
        $originalPagePath = $pagePath;

        // .psx is the source; the runtime requires the compiled .psx.php sibling.
        if (\str_ends_with($pagePath, '.psx')) {
            $pagePath = $this->psxCache->compiledPath($pagePath, $this->profiler);
        }

        // Function-style pages return their factory Closure from the file.
        // `require_once` yields that Closure only on the FIRST include; on
        // every later include of the same file it returns `true`, so under
        // a long-running runtime (FrankenPHP worker, RoadRunner) the second
        // request for the same page would fall through to the class lookup,
        // find nothing, and 404. Keep the factory per compiled path — it is
        // invoked afresh for every request, so caching it carries no
        // per-request state.
        if (isset(self::$pageFactories[$pagePath])) {
            return $this->buildFunctionPage(self::$pageFactories[$pagePath], $originalPagePath, $params, $request);
        }

        $result = require_once $pagePath;

        // Closure return: function-based page
        if ($result instanceof Closure) {
            self::$pageFactories[$pagePath] = $result;

            return $this->buildFunctionPage($result, $originalPagePath, $params, $request);
        }

        // Class-based page (fallback)
        $className = $this->getClassFromFile($pagePath);

        if (null !== $className && \class_exists($className)) {
            // InjectorContainer guards a PageComponent itself, ahead of its
            // #[Cache]. Any other page class, or any other container, is
            // guarded here.
            if (!$this->container instanceof InjectorContainer || !\is_subclass_of($className, PageComponent::class)) {
                AuthGuard::authorize($className, $this->resolveAuthenticator());
            }

            $instance = $this->resolveInstance($className);

            if ($instance instanceof Renderable) {
                if ($instance instanceof PageComponent) {
                    $instance->setParams($params);
                    $instance->setRequest($request);
                }

                return $instance;
            }
        }

        return null;
    }

    /**
     * The unwrapped loader; {@see loadLayoutFromFile()} is the
     * profiler-aware facade. Same split as
     * {@see loadPage()}/{@see loadPageInternal()}.
     *
     * @param array<string, string> $params
     */
    private function loadLayoutFromFileInternal(string $filePath, array $params): ?LayoutInterface
    {
        if (!\file_exists($filePath)) {
            return null;
        }

        // .psx is the source; the runtime requires the compiled .psx.php sibling.
        if (\str_ends_with($filePath, '.psx')) {
            $filePath = $this->psxCache->compiledPath($filePath, $this->profiler);
        }

        require_once $filePath;

        $className = $this->getClassFromFile($filePath);

        if (null === $className) {
            return null;
        }

        if (!\class_exists($className)) {
            return null;
        }

        AuthGuard::rejectOnLayout($className);

        $instance = $this->resolveInstance($className);

        if (!$instance instanceof LayoutInterface) {
            return null;
        }

        if ($instance instanceof LayoutComponent) {
            $instance->setParams($params);
        }

        return $instance;
    }

    /**
     * @param array<string, string> $params
     */
    private function buildFunctionPage(Closure $factory, string $pagePath, array $params, Request $request): FunctionPage
    {
        $pageId = $this->computePageId($pagePath);
        $context = new PageContext($params, $pageId);
        PageContext::setCurrent($context);
        $context->setAuthenticator($this->resolveAuthenticator());
        $args = $this->resolveFactoryArguments($factory, $context, $pagePath, $request);
        $result = $factory(...$args);

        // Two-level form: factory returns the render closure. Standard pattern
        // used when the page needs to declare cache policy / metadata / etc.
        // before the render body executes.
        if ($result instanceof Closure) {
            AuthGuard::rejectOnFunction(new ReflectionFunction($result), $pagePath);
            $renderFn = $result;
        // Single-level shorthand: factory IS the render — it returned an
        // Element directly. Re-wrap in a no-op closure so the same FunctionPage
        // contract works downstream.
        } elseif ($result instanceof Element) {
            $renderFn = static fn (): Element => $result;
        } else {
            throw new RuntimeException("Page factory must return a Closure or Element: {$pagePath}");
        }

        return new FunctionPage($renderFn, $context, $pageId, $request);
    }

    private function buildFunctionErrorPage(Closure $factory, string $errorPath, int $statusCode, string $message, ?Request $request): FunctionErrorPage
    {
        $result = $factory(...$this->resolveErrorPageArguments($factory, $errorPath, $statusCode, $message, $request));

        // Like a page: the factory returns the Element itself, or a render
        // closure (the two-level form).
        if ($result instanceof Element) {
            return new FunctionErrorPage(static fn (): Element => $result, $errorPath);
        }

        if ($result instanceof Closure) {
            return new FunctionErrorPage($result, $errorPath);
        }

        throw new InvalidErrorPage(\sprintf(
            'The function-style error page %s must return an Element or a render closure, got %s.',
            $errorPath,
            \get_debug_type($result),
        ));
    }

    /**
     * Arguments for a function-style error page. The error comes in by type:
     * an `array` parameter receives the props `['status' => int, 'message'
     * => string]`, an `int` one the status and a `string` one the message —
     * the two values a class-style page reads through `getStatusCode()` /
     * `getMessage()`. An untyped parameter named `props`, `status` (or
     * `statusCode`) or `message` is filled the same way. A `Request`
     * parameter receives the request, and any other class type is resolved
     * from the container, as for a page factory.
     *
     * @return array<int, mixed>
     */
    private function resolveErrorPageArguments(Closure $factory, string $errorPath, int $statusCode, string $message, ?Request $request): array
    {
        $props = ['status' => $statusCode, 'message' => $message];
        $args = [];

        foreach ((new ReflectionFunction($factory))->getParameters() as $parameter) {
            $type = $parameter->getType();
            $typeName = $type instanceof ReflectionNamedType ? $type->getName() : null;
            $isClass = $type instanceof ReflectionNamedType && !$type->isBuiltin();

            $value = match (true) {
                'array' === $typeName => $props,
                'int' === $typeName => $statusCode,
                'string' === $typeName => $message,
                null === $type => match ($parameter->getName()) {
                    'props' => $props,
                    'status', 'statusCode' => $statusCode,
                    'message' => $message,
                    default => null,
                },
                Request::class === $typeName => $request ?? Request::fromGlobals(),
                $isClass && null !== $this->container && $this->container->has($typeName) => $this->container->get($typeName),
                default => null,
            };

            if (null !== $value) {
                $args[] = $value;

                continue;
            }

            if ($parameter->isDefaultValueAvailable()) {
                $args[] = $parameter->getDefaultValue();

                continue;
            }

            if ($parameter->allowsNull()) {
                $args[] = null;

                continue;
            }

            throw new InvalidErrorPage(\sprintf(
                'Cannot autowire parameter $%s of the function-style error page %s. It takes `array $props` (status and message), `int $status`, `string $message`, a Request, or a container service.',
                $parameter->getName(),
                $errorPath,
            ));
        }

        return $args;
    }

    /**
     * Resolve a class instance using the container or direct instantiation.
     *
     * A page, layout or error page is written to by the render (params,
     * request, scripts, metadata, children, a form action's state), so the
     * object a request renders must be its own. Usually it already is:
     * the container built by ContainerFactory makes every page class a
     * non-shared service (NonSharedPagesPass), so `get()` runs the
     * constructor again and what it builds for itself (a form, a DTO) is
     * fresh, and an unregistered class is autowired anew by
     * InjectorContainer. Such an object is used as it is.
     *
     * Only an object the container may return to every request — a shared
     * service of a container that did not go through ContainerFactory, an
     * object put in with `set()`, anything from a container other than
     * InjectorContainer — is cloned, so the render's writes never reach the
     * container's object. The clone is shallow, so in that case alone an
     * object the page built in its constructor is shared between requests.
     * A class that cannot be cloned cannot be protected that way, which is a
     * configuration error rather than something to render anyway.
     *
     * @param class-string $className
     */
    private function resolveInstance(string $className): object
    {
        if (null === $this->container || !$this->container->has($className)) {
            return new $className();
        }

        $instance = $this->container->get($className);
        \assert(\is_object($instance));

        if (!$instance instanceof Renderable && !$instance instanceof LayoutInterface) {
            return $instance;
        }

        if ($this->container instanceof InjectorContainer && $this->container->buildsNewInstance($className)) {
            return $instance;
        }

        if (!(new ReflectionObject($instance))->isCloneable()) {
            throw new RuntimeException(\sprintf(
                '%s comes from the container as an object that may be shared between requests, and it cannot be cloned to keep one request\'s state from the next. Register it as a non-shared service (not an instance passed to set()), or make it cloneable.',
                $instance::class,
            ));
        }

        return clone $instance;
    }

    private function getClassFromFile(string $filePath): ?string
    {
        return RouteFileClasses::declaredIn($filePath);
    }
}
