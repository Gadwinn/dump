<?php

declare(strict_types=1);

namespace G\Dump\Type;

use Closure;
use ReflectionClassConstant;
use ReflectionMethod;
use ReflectionObject;
use ReflectionParameter;
use ReflectionProperty;
use SensitiveParameterValue;
use Throwable;
use UnitEnum;

class ObjectType extends AbstractType
{
    private const string VISIBILITY_PUBLIC = 'public';
    private const string VISIBILITY_PROTECTED = 'protected';
    private const string VISIBILITY_PRIVATE = 'private';
    private const string METHODS_TITLE = 'METHODS';
    private const string UNKNOWN_DEFAULT = '...';
    private const string LAZY = '*LAZY, NOT INITIALIZED*';
    private const int LAZY_OBJECTS_VERSION = 80400;
    private const string DEBUG_METHOD = '__debugInfo';

    public function getPriority(): int
    {
        return 0;
    }

    public function supports(mixed $var): bool
    {
        return is_object($var);
    }

    /**
     * @param object $var
     */
    public function dump(mixed $var): string
    {
        $dumper = $this->dumper;
        $theme = $dumper->getTheme();
        $reflection = new ReflectionObject($var);
        $head = $theme->output(
            type: 'object',
            complement: $theme->escape(
                $this->className($reflection) . ($var instanceof UnitEnum ? '' : ' #' . spl_object_id($var))
                    . rtrim(' ' . trim($this->getInheritanceInfo($reflection)))
            )
        );

        // PHP itself hides what this object holds: the argument of a #[SensitiveParameter]
        if ($var instanceof SensitiveParameterValue) {
            return $head;
        }

        // Reading a lazy object would initialize it, with a query for instance
        if (PHP_VERSION_ID >= self::LAZY_OBJECTS_VERSION && $reflection->isUninitializedLazyObject($var)) {
            return $head . ' ' . self::LAZY;
        }

        $children = [];
        $dumper->increaseIndent();

        foreach ($reflection->getReflectionConstants() as $constant) {
            $children[] = $this->constantLine($constant);
        }

        foreach ($reflection->getProperties(ReflectionProperty::IS_STATIC) as $property) {
            if ($property->isInitialized()) {
                $children[] = $this->propertyLine(
                    $this->getVisibility($property) . ' static',
                    '$' . $property->getName(),
                    $property->getValue()
                );
            }
        }

        $content = $this->content($var, $reflection);
        foreach ($content as $key => $value) {
            if ($dumper->isFull()) {
                $children[] = $dumper->getIndent() . self::CUT_LINE;
                break;
            }
            $children[] = $this->propertyLine(...[...$this->parseKey((string) $key, $reflection), $value]);
        }

        if (!$reflection->hasMethod(self::DEBUG_METHOD)) {
            array_push($children, ...$this->nativePropertyLines($var, $reflection, $content));
        }

        if ($dumper->showsMethods() && $reflection->getMethods() !== []) {
            $children[] = $this->methodsGroup($reflection);
        }

        $dumper->decreaseIndent();

        return $theme->nest($head, $children);
    }

    /**
     * What the object holds: what it declares in __debugInfo(), as var_dump()
     * does, or its properties. The array cast gives them all, private ones of
     * the parent classes included, without running any property hook.
     *
     * @return array<mixed>
     */
    private function content(object $var, ReflectionObject $reflection): array
    {
        if ($reflection->hasMethod(self::DEBUG_METHOD)) {
            try {
                return (array) $reflection->getMethod(self::DEBUG_METHOD)->invoke($var);
            } catch (Throwable) {
                // Fall back to the properties
            }
        }

        // The cast of a closure only gives the closure itself
        return $var instanceof Closure ? [] : (array) $var;
    }

    /**
     * Properties that the native classes (DOMDocument, mysqli...) compute when they are read: the
     * array cast ignores them. Objects are only named: every node of a document leads to all the others.
     *
     * @param array<mixed> $known
     *
     * @return list<string>
     */
    private function nativePropertyLines(object $var, ReflectionObject $reflection, array $known): array
    {
        $lines = [];
        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            $name = $property->getName();
            if (
                $property->isStatic()
                || array_key_exists($name, $known)
                || !$property->getDeclaringClass()->isInternal()
            ) {
                continue;
            }

            try {
                $value = @$property->getValue($var);
            } catch (Throwable) {
                // Not readable in the current state of the object (closed connection...)
                continue;
            }
            $lines[] = $this->line(self::VISIBILITY_PUBLIC, '$' . $name, $this->withoutExpansion($value));
        }

        return $lines;
    }

    private function withoutExpansion(mixed $value): string
    {
        $theme = $this->dumper->getTheme();

        return is_object($value)
            ? $theme->output(type: 'object', complement: $theme->escape(get_debug_type($value)))
            : $this->dumper->dump($value);
    }

    /**
     * Visibility and name of a property from its key in an array cast:
     * "name", "\0*\0name" (protected) or "\0Class\0name" (private).
     *
     * @return array{string, string}
     */
    private function parseKey(string $key, ReflectionObject $reflection): array
    {
        $end = str_starts_with($key, "\0") ? (int) strrpos($key, "\0") : 0;
        if ($end === 0) {
            return [self::VISIBILITY_PUBLIC, '$' . $key];
        }

        $class = substr($key, 1, $end - 1);
        $name = '$' . substr($key, $end + 1);

        return match ($class) {
            '*' => [self::VISIBILITY_PROTECTED, $name],
            $reflection->getName() => [self::VISIBILITY_PRIVATE, $name],
            default => [self::VISIBILITY_PRIVATE, $class . '::' . $name],
        };
    }

    private function propertyLine(string $visibility, string $name, mixed $value): string
    {
        return $this->line($visibility, $name, $this->dumper->dump($value));
    }

    private function line(string $visibility, string $name, string $text): string
    {
        $theme = $this->dumper->getTheme();

        return sprintf(
            '%s%s %s = %s',
            $this->dumper->getIndent(),
            $theme->output(type: 'visibility', value: $visibility),
            $theme->output(type: 'key', value: $theme->escape($name)),
            $text
        );
    }

    private function constantLine(ReflectionClassConstant $constant): string
    {
        $theme = $this->dumper->getTheme();
        try {
            // An object constant (enum case...) is named, not expanded: its class lists the same constants again
            $text = $this->withoutExpansion($constant->getValue());
        } catch (Throwable) {
            // The expression of the constant refers to something missing
            $text = self::UNKNOWN_DEFAULT;
        }

        return sprintf(
            '%s%s %s %s = %s',
            $this->dumper->getIndent(),
            $theme->output(type: 'visibility', value: $this->getVisibility($constant)),
            $theme->output(type: 'visibility', value: $constant->isEnumCase() ? 'case' : 'const'),
            $theme->output(type: 'key', value: $theme->escape($constant->getName())),
            $text
        );
    }

    /**
     * The signatures of the methods, as one group that themes may fold.
     */
    private function methodsGroup(ReflectionObject $reflection): string
    {
        $dumper = $this->dumper;
        $theme = $dumper->getTheme();
        $head = $dumper->getIndent() . $theme->output(type: 'key', value: self::METHODS_TITLE);

        $lines = [];
        $dumper->increaseIndent();
        foreach ($reflection->getMethods() as $method) {
            $lines[] = $dumper->getIndent() . $this->methodSignature($method);
        }
        $dumper->decreaseIndent();

        return $theme->nest($head, $lines, true);
    }

    private function methodSignature(ReflectionMethod $method): string
    {
        $theme = $this->dumper->getTheme();

        $modifiers = array_filter([
            $method->isAbstract() ? 'abstract' : ($method->isFinal() ? 'final' : ''),
            $this->getVisibility($method),
            $method->isStatic() ? 'static' : '',
            'function',
        ]);

        $parameters = array_map($this->parameterSignature(...), $method->getParameters());
        $returnType = $method->getReturnType();

        return sprintf(
            '%s %s(%s)%s',
            $theme->output(type: 'visibility', value: implode(' ', $modifiers)),
            $theme->output(type: 'key', value: $theme->escape($method->getName())),
            $theme->escape(implode(', ', $parameters)),
            $returnType !== null ? ': ' . $theme->escape((string) $returnType) : ''
        );
    }

    private function parameterSignature(ReflectionParameter $parameter): string
    {
        $signature = ($parameter->getType() !== null ? $parameter->getType() . ' ' : '')
            . ($parameter->isPassedByReference() ? '&' : '')
            . ($parameter->isVariadic() ? '...' : '')
            . '$' . $parameter->getName();

        if ($parameter->isDefaultValueAvailable()) {
            $signature .= ' = ' . $this->defaultValue($parameter);
        }

        return $signature;
    }

    private function defaultValue(ReflectionParameter $parameter): string
    {
        try {
            $default = $parameter->getDefaultValue();
        } catch (Throwable) {
            return self::UNKNOWN_DEFAULT;
        }

        return match (true) {
            $default === null => 'null',
            is_bool($default) => $default ? 'true' : 'false',
            is_int($default), is_float($default) => var_export($default, true),
            is_string($default) => "'" . $default . "'",
            $default === [] => '[]',
            default => self::UNKNOWN_DEFAULT,
        };
    }

    /**
     * The real name of an anonymous class holds a null byte and a file path.
     */
    private function className(ReflectionObject $reflection): string
    {
        return $reflection->isAnonymous() ? self::ANONYMOUS_CLASS : $reflection->getName();
    }

    private function getVisibility(ReflectionProperty|ReflectionClassConstant|ReflectionMethod $member): string
    {
        return match (true) {
            $member->isPrivate() => self::VISIBILITY_PRIVATE,
            $member->isProtected() => self::VISIBILITY_PROTECTED,
            default => self::VISIBILITY_PUBLIC,
        };
    }

    private function getInheritanceInfo(ReflectionObject $reflection): string
    {
        $info = [];

        if ($parent = $reflection->getParentClass()) {
            $info[] = sprintf(' extends %s', $parent->getName());
        }

        if ($interfaces = $reflection->getInterfaceNames()) {
            $info[] = sprintf(' implements %s', implode(', ', $interfaces));
        }

        return implode('', $info);
    }
}
