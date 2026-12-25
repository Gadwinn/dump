<?php

declare(strict_types=1);

// PHP 8.4 syntax: loaded only by the test that needs it.
return new class {
    public string $name = 'raw' {
        get => throw new LogicException($this->name);
    }

    public string $virtual {
        get => throw new LogicException('hook run');
    }

    public string $writeOnly {
        set {
        }
    }
};
