<?php

namespace VoltTest;

use VoltTest\Exceptions\ConfigException;

/**
 * Creates the classes users pass by name, names them in messages and finds their folder.
 *
 * @internal
 */
final class UserClass
{
    private const ENDING = 'Scenario';

    /**
     * An object of $class, which takes no constructor argument. An exception from its constructor
     * is not caught.
     *
     * @template T of object
     *
     * @param class-string<T> $parent the class it must extend, or the interface it must implement
     * @param string $where how the message starts: "scenarios()"
     * @param string $instead what to do when the constructor can't be called, with %s for the short class name
     * @param string $example the short name of a class that fits
     *
     * @return T
     *
     * @throws ConfigException when there is no such class, or it can't be created from its name
     */
    public static function create(
        string $class,
        string $parent,
        string $where,
        string $instead = 'pass an object, such as new %s(...)',
        string $example = 'BuyerScenario',
    ): object {
        if (! class_exists($class)) {
            throw new ConfigException(sprintf(
                "%s: class '%s' was not found; pass a class name such as %s::class, and check that Composer can load it",
                $where,
                self::label($class),
                $example
            ));
        }
        $reflection = new \ReflectionClass($class);
        // The declared name: $class can have a leading backslash or another case.
        $name = $reflection->getName();
        $interface = interface_exists($parent);
        $fits = is_subclass_of($name, $parent);
        // Extending an abstract class that lacks the interface would not help.
        if ($reflection->isAbstract() && ($fits || ! $interface)) {
            throw new ConfigException(sprintf('%s: %s is abstract; pass a class that extends it', $where, self::label($name)));
        }
        if (! $fits) {
            throw new ConfigException(sprintf('%s: %s must %s %s', $where, self::label($name), $interface ? 'implement' : 'extend', $parent));
        }
        $constructor = $reflection->getConstructor();
        $problem = match (true) {
            $constructor === null => null,
            ! $constructor->isPublic() => 'is not public',
            // Required parameters come first: PHP makes one with a default required when a later one has none.
            $constructor->getNumberOfRequiredParameters() > 0 => 'needs $' . $constructor->getParameters()[0]->getName(),
            default => null,
        };
        if ($problem !== null) {
            throw new ConfigException(sprintf(
                "%s: %s can't be created from its name, because its constructor %s; %s",
                $where,
                self::label($name),
                $problem,
                sprintf($instead, self::withoutNamespace($name))
            ));
        }
        if (! $reflection->isInstantiable()) {
            throw new ConfigException(sprintf(
                "%s: %s can't be created from its name; pass a class with a public constructor, or an object",
                $where,
                self::label($name)
            ));
        }

        return new $name();
    }

    /**
     * The class name without its namespace and without the ending 'Scenario'. A class called just
     * 'Scenario' keeps its name.
     */
    public static function shortName(string $class): string
    {
        $short = self::withoutNamespace($class);

        return $short !== self::ENDING && str_ends_with($short, self::ENDING)
            ? substr($short, 0, -strlen(self::ENDING))
            : $short;
    }

    /**
     * The class name for a message. PHP puts a NUL byte and a file path in the name of an anonymous
     * class; this is the part before them, such as VoltTest\Scenario@anonymous.
     */
    public static function label(string $class): string
    {
        return explode("\0", $class, 2)[0];
    }

    /**
     * The class name to keep and to look up: the declared one for an alias or another spelling of a
     * loaded class. Loads no class. A hash replaces the file path in the name of an anonymous class,
     * so the key can be shown. Compare keys ignoring case: PHP can't correct the spelling of a class
     * that is not loaded.
     */
    public static function key(string $class): string
    {
        $name = class_exists($class, false) ? (new \ReflectionClass($class))->getName() : ltrim($class, '\\');
        $label = self::label($name);

        return $label === $name ? $name : $label . "\0" . hash('sha256', strtolower($name));
    }

    /**
     * The folder of the file that declares the object's own class, not a parent or a trait of it.
     * Null for a class without a file, such as one from eval().
     */
    public static function folder(#[\SensitiveParameter] object $object): ?string
    {
        $file = (new \ReflectionObject($object))->getFileName();

        // For a class from eval(), PHP gives "<file>(<line>) : eval()'d code".
        return $file !== false && is_file($file) ? dirname($file) : null;
    }

    private static function withoutNamespace(string $class): string
    {
        $parts = explode('\\', self::label($class));

        return $parts[count($parts) - 1];
    }
}
