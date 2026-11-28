<?php
namespace App\Lib\Harvester\Knowledge;

/** What Ujeebu knows about one site: how well it scrapes and which recipes exist for it. */
final class SiteGuide
{
    /**
     * @param array<string,mixed> $settings settings shared by the site's recipes (taken from the first recipe)
     * @param list<Recipe> $recipes
     * @param array<string,mixed>|null $reveal
     */
    public function __construct(
        public readonly string $domain,
        public readonly string $name,
        public readonly string $category,
        public readonly string $status,
        public readonly array $settings,
        public readonly array $recipes,
        /** The site's published reveal recipe (Reveal\RevealRecipe as data), when the guide has one. */
        public readonly ?array $reveal = null,
        /** Credits a page of the site costs with the settings that work (the guide's price), when it states one. */
        public readonly ?float $creditsPerPage = null,
    ) {}

    public function isBlocked(): bool
    {
        return $this->status === 'blocked';
    }

    /** Blocked or behind a login wall: never planned, read or walked. */
    public function isOffLimits(): bool
    {
        return $this->status === 'blocked' || $this->status === 'login_wall';
    }

    /**
     * Extra request settings its status calls for: partial and limited sites go through Ujeebu's
     * auto proxy, with captcha solving when the guide's settings ask for it.
     * @return array<string,int>
     */
    public function accessSettings(): array
    {
        if ($this->status !== 'partial' && $this->status !== 'limited') {
            return [];
        }
        $out = ['auto_proxy' => 1];
        if (!empty($this->settings['auto_captcha_solve'])) {
            $out['auto_captcha_solve'] = 1;
        }
        return $out;
    }
}
