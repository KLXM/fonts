<?php

namespace Klxm\Fonts;

/** A user of fonts, registered with #[AsFontUsage] */
interface FontUsage
{
    /**
     * Fonts this user needs or uses: [id => requirement] installs the font (styles, weights, variable, axis, subsets –
     * see Fonts::spec()), [id => true] only keeps an installed font (e.g. one chosen by an editor).
     *
     * @return array<string, array<string, mixed>|true>
     */
    public function fonts(): array;
}
