<?php

declare(strict_types=1);

namespace G\Dump\Type;

use G\Dump\DumperInterface;

abstract class AbstractType implements TypeInterface
{
    protected const string ANONYMOUS_CLASS = 'class@anonymous';
    protected const string CUT_LINE = '*TOO MANY ITEMS*';

    public function __construct(
        protected DumperInterface $dumper
    ) { //
    }
}
