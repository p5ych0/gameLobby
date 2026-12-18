<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Catalog;

enum Visibility: string
{
    case Public = 'public';
    case Private = 'private';
}
