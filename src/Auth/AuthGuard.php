<?php

declare(strict_types=1);

namespace Polidog\Relayer\Auth;

use Polidog\Relayer\Http\CachePolicy;
use Polidog\Relayer\Http\Request;
use Polidog\Relayer\I18n\LocaleResolver;
use ReflectionClass;
use ReflectionFunction;
use RuntimeException;

/**
 * Policy that reads {@see Auth} from a class and decides whether to allow
 * the request, redirect to a login page, or short-circuit with 401/403.
 *
 * Pure-ish: the redirect's header write happens here (mirroring {@see CachePolicy}),
 * but the decision logic itself — {@see decide()} — is testable in
 * isolation. AppRouter / InjectorContainer call {@see enforce()} which
 * combines decision + side effect.
 */
final class AuthGuard
{
    public const DECISION_ALLOW = 'allow';
    public const DECISION_REDIRECT = 'redirect';
    public const DECISION_UNAUTHORIZED = 'unauthorized';
    public const DECISION_FORBIDDEN = 'forbidden';

    /**
     * Read `#[Auth]` from $class and, if present, enforce it against the
     * current authenticator state. Returns true when the request is
     * allowed to proceed; false when headers have been written for a
     * redirect and the caller must terminate the request.
     *
     * A null $auth means the app configured no authentication. A page without
     * `#[Auth]` does not care; one that has it cannot be checked, so it fails
     * instead of being served to everyone.
     *
     * @throws RuntimeException       when $class carries `#[Auth]` and $auth is null
     * @throws AuthorizationException on a 401 / 403, so AppRouter renders the
     *                                error page exactly as for `requireAuth()`
     */
    public static function enforce(string $class, ?AuthenticatorInterface $auth, ?Request $request = null, ?LocaleResolver $locales = null): bool
    {
        try {
            self::authorize($class, $auth);
        } catch (AuthorizationException $exception) {
            if (self::DECISION_REDIRECT !== $exception->decision) {
                throw $exception;
            }
            self::sendRedirect(self::redirectLocation($exception->redirectTo, $request, $locales));

            return false;
        }

        return true;
    }

    /**
     * {@see enforce()} without the header write: returns when $class may be
     * served, and throws otherwise, the login redirect included.
     *
     * @throws RuntimeException       when $class carries `#[Auth]` and $auth is null
     * @throws AuthorizationException when the current user may not see $class
     */
    public static function authorize(string $class, ?AuthenticatorInterface $auth): void
    {
        $attribute = self::extract($class);
        if (null === $attribute) {
            return;
        }

        if (null === $auth) {
            throw new RuntimeException(\sprintf(
                '%s declares #[Auth], but no authenticator is configured. '
                . 'Register a Polidog\Relayer\Auth\UserProvider (session login) or a Polidog\Relayer\Auth\Token\TokenVerifier (bearer tokens) in your AppConfigurator.',
                $class,
            ));
        }

        $decision = self::decide($attribute, $auth);
        if (self::DECISION_ALLOW !== $decision) {
            throw new AuthorizationException($decision, $attribute->redirectTo);
        }
    }

    /**
     * Refuse `#[Auth]` on a function (a page factory, a render closure, a
     * `route.php` handler, a PSX component). It is a class attribute and nothing evaluates it
     * there, so the page would look guarded and be public.
     *
     * @throws RuntimeException when $function carries `#[Auth]`
     */
    public static function rejectOnFunction(ReflectionFunction $function, string $file): void
    {
        if ([] !== $function->getAttributes(Auth::class)) {
            throw new RuntimeException(\sprintf(
                '#[Auth] on a function has no effect (%s). Call $ctx->requireAuth() inside it instead, or check the Authenticator in a component.',
                $file,
            ));
        }
    }

    /**
     * Refuse `#[Auth]` on a layout, which is not guarded either.
     *
     * @throws RuntimeException when $class carries `#[Auth]`
     */
    public static function rejectOnLayout(string $class): void
    {
        if (null !== self::extract($class)) {
            throw new RuntimeException(\sprintf(
                '#[Auth] on the layout %s has no effect. Put it on each page, or on a page class they extend.',
                $class,
            ));
        }
    }

    /**
     * The `#[Auth]` that applies to $class: its own, or else the one on its
     * nearest ancestor. PHP does not inherit attributes, so a guard declared
     * on a base page is looked up here; the nearest one replaces those above.
     */
    public static function extract(string $class): ?Auth
    {
        if (!\class_exists($class)) {
            return null;
        }

        for ($reflection = new ReflectionClass($class); false !== $reflection; $reflection = $reflection->getParentClass()) {
            $attributes = $reflection->getAttributes(Auth::class);
            if ([] !== $attributes) {
                return $attributes[0]->newInstance();
            }
        }

        return null;
    }

    /**
     * Pure decision function — returns one of the DECISION_* constants
     * without touching headers. Used by enforce() and exposed for tests.
     */
    public static function decide(Auth $attribute, AuthenticatorInterface $auth): string
    {
        if (!$auth->check()) {
            return '' === $attribute->redirectTo
                ? self::DECISION_UNAUTHORIZED
                : self::DECISION_REDIRECT;
        }

        if ([] !== $attribute->roles && !$auth->hasAnyRole($attribute->roles)) {
            return self::DECISION_FORBIDDEN;
        }

        return self::DECISION_ALLOW;
    }

    /**
     * Build the `Location` for an anonymous request sent to the login page.
     *
     * The original URL (path + query, locale prefix included) travels in
     * `?next=` so the login page can bounce the user back, unless $target
     * already carries a query string the caller chose deliberately. A request
     * that arrived under a `/{locale}` prefix also keeps it on the login page
     * itself: a same-origin $target gains the prefix, while an absolute one, or
     * one already under a locale prefix, is left as written.
     */
    public static function redirectLocation(string $target, ?Request $request, ?LocaleResolver $locales = null): string
    {
        $next = null === $request ? null : self::originalLocation($request);
        if (null === $next) {
            return $target;
        }

        $locale = self::pathLocale($next, $locales);
        $location = null !== $locale && self::isSameOrigin($target) && null === self::pathLocale($target, $locales)
            ? '/' . $locale . $target
            : $target;

        return \str_contains($target, '?') ? $location : $location . '?next=' . \rawurlencode($next);
    }

    /**
     * Validate a `?next=` value before redirecting to it: returns $next when
     * it is a same-origin path (query string allowed), $default otherwise.
     * Login pages must pass the value through this — it comes from the URL,
     * so anyone can craft it.
     */
    public static function safeNext(?string $next, string $default = '/'): string
    {
        return null !== $next && self::isSameOrigin($next) ? $next : $default;
    }

    /**
     * True for a path a browser is guaranteed to resolve against the current
     * origin. Browsers treat `\` as `/` and strip tabs / newlines from a URL
     * before parsing it, so `/\evil.com` and `/<TAB>/evil.com` are both
     * `//evil.com` — a different host.
     */
    private static function isSameOrigin(string $location): bool
    {
        return 1 === \preg_match('#^/(?![/\\\])[^\x00-\x1F\x7F]*$#D', $location);
    }

    /**
     * What the browser asked for, as a same-origin path + query. `uri()` still
     * holds the locale prefix routing stripped from `path`. A request line like
     * `GET //evil.com/x` routes on `/x`, so an unusable URI falls back to the
     * routed path instead of being echoed into `next`.
     */
    private static function originalLocation(Request $request): ?string
    {
        $uri = \explode('#', $request->uri(), 2)[0];
        if (self::isSameOrigin($uri)) {
            return $uri;
        }

        return self::isSameOrigin($request->path) ? $request->path : null;
    }

    /**
     * The canonical locale of a `/{locale}` prefix on $location, if any.
     */
    private static function pathLocale(string $location, ?LocaleResolver $locales): ?string
    {
        if (null === $locales) {
            return null;
        }

        $path = \strtok($location, '?#');
        $resolved = $locales->resolve(new Request('GET', false === $path ? $location : $path));

        return 'path' === $resolved->source ? $resolved->locale : null;
    }

    private static function sendRedirect(string $location): void
    {
        if (\headers_sent()) {
            return;
        }

        \header('Location: ' . $location, true, 302);
    }
}
