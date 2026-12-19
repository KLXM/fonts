<?php

namespace Klxm\Fonts;

use Redaxo\Core\ClassDiscovery;
use Throwable;

use function array_key_exists;

/**
 * Registered users of fonts (#[AsFontUsage], class discovery of the core).
 *
 * @internal
 */
final class Usages
{
    /** @var array<string, FontUsage>|null */
    private static ?array $usages = null;

    /** @var array<string, string> */
    private static array $labels = [];

    /** @return array<string, FontUsage> */
    public static function all(): array
    {
        if (null !== self::$usages) {
            return self::$usages;
        }
        self::$usages = [];
        foreach (ClassDiscovery::getInstance()->discoverByAttribute(AsFontUsage::class, FontUsage::class) as $class => $attribute) {
            try {
                self::$usages[$attribute->name] = new $class();
                self::$labels[$attribute->name] = '' !== $attribute->label ? $attribute->label : $attribute->name;
            } catch (Throwable) {
            }
        }
        ksort(self::$usages);

        return self::$usages;
    }

    public static function label(string $name): string
    {
        self::all();

        return self::$labels[$name] ?? $name;
    }

    /**
     * Which users use a font (names).
     *
     * @return list<string>
     */
    public static function of(string $id): array
    {
        $out = [];
        foreach (self::all() as $name => $usage) {
            try {
                if (array_key_exists($id, $usage->fonts())) {
                    $out[] = self::label($name);
                }
            } catch (Throwable) {
            }
        }

        return $out;
    }

    /** @internal tests */
    public static function register(string $name, FontUsage $usage, string $label = ''): void
    {
        self::all();
        self::$usages[$name] = $usage;
        self::$labels[$name] = '' !== $label ? $label : $name;
    }

    /** @internal tests */
    public static function reset(): void
    {
        self::$usages = null;
        self::$labels = [];
    }
}
