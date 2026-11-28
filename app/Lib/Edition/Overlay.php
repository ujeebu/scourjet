<?php
namespace App\Lib\Edition;

/**
 * The entry class of an overlay (extra.scourjet.overlay in the overlay's composer.json): it fills the registry with its
 * implementation of every extension point. Built once a process, and only when the edition is hosted (OverlayLoader).
 */
interface Overlay
{
    public function register(Registry $registry): void;
}
