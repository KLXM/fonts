<?php

namespace Klxm\Fonts;

use Attribute;

/**
 * Registers a user of fonts: a class implementing FontUsage, found by the class discovery of the core. It tells which
 * fonts it needs (installed by Fonts::sync(), `console migrate`, fonts:sync) and which installed fonts it uses
 * (kept by the cleanup).
 *
 *     #[AsFontUsage('theme', label: 'My theme')]
 *     final class ThemeFonts implements FontUsage
 *     {
 *         public function fonts(): array
 *         {
 *             return ['inter' => ['styles' => ['normal', 'italic']], 'jetbrains-mono' => ['variable' => false, 'weights' => [400]]];
 *         }
 *     }
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class AsFontUsage
{
    public function __construct(
        /** Key: a-z, 0-9, "_" and "-" */
        public string $name,
        /** Name on the page System › Fonts (default: the key) */
        public string $label = '',
    ) {}
}
