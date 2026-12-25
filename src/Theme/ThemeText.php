<?php

declare(strict_types=1);

namespace G\Dump\Theme;

class ThemeText implements ThemeInterface
{
    private const TYPES = [
        'boolean',
        'integer',
        'double',
        'string',
        'json',
        'json slashed',
        'serialized',
        'array',
        'object',
        'exception',
        'resource',
        'resource (closed)',
        'NULL',
        'unknown type',
    ];

    public function header(): string
    {
        return '';
    }

    public function output(
        string $type,
        ?string $complement = null,
        ?string $value = null
    ): string {
        $output = '';

        if (in_array($type, self::TYPES)) {
            $output .= $this->getType($type);
        }

        if ($complement !== null) {
            $output .= '(' . $this->getComplement($complement) . ')';
        }

        if ($value !== null) {
            $output .= ' ' . $this->getValue($value);
        }

        return trim($output);
    }

    public function footer(): string
    {
        return '';
    }

    public function nest(string $head, array $children, bool $collapsed = false): string
    {
        return implode("\n", [$head, ...$children]);
    }

    public function indent(int $depth): string
    {
        return $depth < 1 ? '' : str_repeat('|  ', $depth - 1) . '|- ';
    }

    /**
     * Shows the control characters instead of sending them to the terminal,
     * where they could clear the screen or rewrite what is displayed.
     */
    public function escape(string $text): string
    {
        return (string) preg_replace_callback(
            '/[\x00-\x08\x0B-\x1F\x7F]|\xC2[\x80-\x9F]/',
            static fn (array $match): string => '\x' . strtoupper(bin2hex($match[0])),
            $text
        );
    }
    /* --- */

    private function getType(string $type): string
    {
        return match ($type) {
            'integer' => 'int',
            'double' => 'float',
            default => $type
        };
    }

    private function getComplement(string $complement): string
    {
        return $complement;
    }

    private function getValue(string $value): string
    {
        return $value;
    }
}
