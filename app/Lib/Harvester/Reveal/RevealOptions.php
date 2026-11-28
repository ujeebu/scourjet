<?php
namespace App\Lib\Harvester\Reveal;

/** How one reveal runs: the kinds auto-detection looks for, the host's access settings, the script's limits. */
final class RevealOptions
{
    /**
     * @param list<string> $kinds the kinds auto-detection looks for (a recipe names its own)
     * @param array<string,scalar> $settings extra scrape settings for the host (its access policy: auto_proxy...)
     * @param array<string,int> $limits overrides of RevealScript::LIMITS
     * @param int $timeout seconds the whole request may take
     */
    public function __construct(
        public readonly array $kinds = ['contact'],
        public readonly array $settings = [],
        public readonly array $limits = [],
        public readonly int $timeout = 90,
    ) {}

    /** The recipe to run: $recipe, else one that auto-detects these kinds. */
    public function recipe(?RevealRecipe $recipe): RevealRecipe
    {
        return $recipe ?? RevealRecipe::auto($this->kinds);
    }
}
