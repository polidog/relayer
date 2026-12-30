<?php

declare(strict_types=1);

namespace Polidog\Relayer\Tests\Fixtures;

use Polidog\Relayer\Auth\Auth;
use Polidog\Relayer\Router\Component\PageComponent;
use Polidog\Rosanna\Runtime\Element;

#[Auth]
final class AuthPage extends PageComponent
{
    public function render(): Element
    {
        return new Element('p');
    }
}
