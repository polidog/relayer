<?php

declare(strict_types=1);

namespace Polidog\Relayer\Tests\Auth;

use LogicException;
use PHPUnit\Framework\TestCase;
use Polidog\Relayer\Auth\Authenticator;
use Polidog\Relayer\Auth\Credentials;
use Polidog\Relayer\Auth\Identity;
use Polidog\Relayer\Auth\NativePasswordHasher;
use Polidog\Relayer\Auth\PasswordHasher;
use Polidog\Relayer\Auth\UserProvider;

final class AuthenticatorTest extends TestCase
{
    public function testAttemptStoresIdentityOnSuccess(): void
    {
        $session = new ArraySessionStorage();
        $auth = $this->makeAuthenticator($session);

        $identity = $auth->attempt('alice@example.com', 'secret123');

        self::assertNotNull($identity);
        self::assertSame('Alice', $identity->displayName);
        self::assertTrue($auth->check());
        self::assertSame(1, $session->regenerateCount, 'login() must rotate the session id');
        self::assertArrayHasKey('relayer.auth.identity', $session->data);
    }

    public function testAttemptReturnsNullForWrongPassword(): void
    {
        $session = new ArraySessionStorage();
        $auth = $this->makeAuthenticator($session);

        self::assertNull($auth->attempt('alice@example.com', 'WRONG'));
        self::assertFalse($auth->check());
        self::assertSame(0, $session->regenerateCount);
    }

    public function testAttemptReturnsNullForUnknownUser(): void
    {
        $session = new ArraySessionStorage();
        $auth = $this->makeAuthenticator($session);

        self::assertNull($auth->attempt('nobody@example.com', 'anything'));
        self::assertFalse($auth->check());
    }

    public function testUnknownUserCostsAsManyHashOperationsAsAWrongPassword(): void
    {
        // Each operation takes the full bcrypt time, so an extra one tells an
        // attacker which identifiers exist.
        $hasher = new class implements PasswordHasher {
            public int $operations = 0;

            public function hash(string $plain): string
            {
                ++$this->operations;

                return 'hash:' . $plain;
            }

            public function verify(string $plain, string $hash): bool
            {
                ++$this->operations;

                return 'hash:' . $plain === $hash;
            }

            public function needsRehash(string $hash): bool
            {
                return false;
            }
        };
        $provider = new class implements UserProvider {
            public function findByIdentifier(string $identifier): ?Credentials
            {
                return 'alice' === $identifier ? new Credentials(new Identity(1, 'Alice'), 'hash:secret') : null;
            }
        };

        $operations = [];
        foreach (['alice', 'nobody', 'nobody'] as $identifier) {
            $hasher->operations = 0;
            // A new instance each time, as in a new PHP-FPM request.
            self::assertNull((new Authenticator(new ArraySessionStorage(), $provider, $hasher))->attempt($identifier, 'WRONG'));
            $operations[] = $hasher->operations;
        }

        self::assertSame([1, 1, 1], $operations);
    }

    public function testUnknownUserWithANullByteInThePasswordIsAnOrdinaryFailure(): void
    {
        self::assertNull($this->makeAuthenticator(new ArraySessionStorage())->attempt('nobody@example.com', "a\0b"));
    }

    public function testLogoutClearsSessionAndRotatesId(): void
    {
        $session = new ArraySessionStorage();
        $auth = $this->makeAuthenticator($session);

        $auth->attempt('alice@example.com', 'secret123');
        self::assertTrue($auth->check());

        $auth->logout();

        self::assertFalse($auth->check());
        self::assertSame(2, $session->regenerateCount, 'login and logout each rotate');
        self::assertArrayNotHasKey('relayer.auth.identity', $session->data);
    }

    public function testUserHydratesFromSessionAcrossInstances(): void
    {
        // Simulates the second request: a fresh Authenticator backed by
        // session storage that already contains the identity from a
        // previous login.
        $session = new ArraySessionStorage();
        $first = $this->makeAuthenticator($session);
        $first->attempt('alice@example.com', 'secret123');

        $second = $this->makeAuthenticator($session);
        $user = $second->user();

        self::assertNotNull($user);
        self::assertSame('Alice', $user->displayName);
        self::assertSame(['user'], $user->roles);
    }

    public function testHasAnyRole(): void
    {
        $session = new ArraySessionStorage();
        $auth = $this->makeAuthenticator($session);

        self::assertFalse($auth->hasAnyRole(['user']));

        $auth->attempt('alice@example.com', 'secret123');

        self::assertTrue($auth->hasAnyRole(['user']));
        self::assertTrue($auth->hasAnyRole(['admin', 'user']));
        self::assertFalse($auth->hasAnyRole(['admin']));
        self::assertTrue($auth->hasAnyRole([]), 'empty role list means "any authenticated user"');
    }

    public function testLoginAcceptsArbitraryIdentity(): void
    {
        $session = new ArraySessionStorage();
        $auth = $this->makeAuthenticator($session);

        $auth->login(new Identity(id: 'sso-42', displayName: 'OAuth User', roles: ['user']));

        self::assertTrue($auth->check());
        self::assertSame('sso-42', $auth->user()?->id);
    }

    public function testWorksWithoutAUserProviderForTokenOrSocialLogin(): void
    {
        // A Firebase/Cognito app has no local password store: it verifies
        // a token elsewhere then promotes the resulting Identity. The
        // session paths must work with neither UserProvider nor hasher.
        $session = new ArraySessionStorage();
        $auth = new Authenticator($session);

        $auth->login(new Identity(id: 'firebase-uid', displayName: 'Token User', roles: ['user']));

        self::assertTrue($auth->check());
        self::assertSame('firebase-uid', $auth->user()?->id);
        self::assertSame(1, $session->regenerateCount);

        $auth->logout();

        self::assertFalse($auth->check());
        self::assertSame(2, $session->regenerateCount);
    }

    public function testAttemptWithoutAUserProviderFailsLoudly(): void
    {
        // Misconfiguration (calling the password path on a token-only
        // Authenticator) must not masquerade as a failed login.
        $auth = new Authenticator(new ArraySessionStorage());

        $this->expectException(LogicException::class);
        $auth->attempt('alice@example.com', 'secret123');
    }

    private function makeAuthenticator(ArraySessionStorage $session): Authenticator
    {
        $hasher = new NativePasswordHasher();
        $provider = new class($hasher) implements UserProvider {
            private readonly string $aliceHash;

            public function __construct(NativePasswordHasher $hasher)
            {
                $this->aliceHash = $hasher->hash('secret123');
            }

            public function findByIdentifier(string $identifier): ?Credentials
            {
                if ('alice@example.com' !== $identifier) {
                    return null;
                }

                return new Credentials(
                    identity: new Identity(id: 1, displayName: 'Alice', roles: ['user']),
                    passwordHash: $this->aliceHash,
                );
            }
        };

        return new Authenticator($session, $provider, $hasher);
    }
}
