<?php

declare(strict_types=1);

namespace Polidog\Relayer\Tests\Fixtures;

use Polidog\Relayer\Auth\Auth;

#[Auth(roles: ['editor'])]
final class OverriddenAuthPage extends AdminBasePage {}
