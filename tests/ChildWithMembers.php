<?php

declare(strict_types=1);

namespace G\Dump\Tests;

class ChildWithMembers extends ParentWithMembers
{
    private int $hidden = 2;
}
