<?php

declare(strict_types=1);

namespace G\Dump\Tests;

use G\Dump\DumperInterface;
use G\Dump\Type\TypeInterface;

/**
 * A custom type that indents, then fails.
 */
final class FailingType implements TypeInterface
{
    public function __construct(public ?DumperInterface $dumper = null)
    {
    }

    public function getPriority(): int
    {
        return 0;
    }

    public function supports(mixed $var): bool
    {
        return true;
    }

    public function dump(mixed $var): string
    {
        $this->dumper?->increaseIndent();

        throw new \LogicException('failed');
    }
}
