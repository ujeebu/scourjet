<?php
namespace App\Lib\Harvester\Money;

/** A step whose worst cost does not fit what its search's allowance leaves: it is not made, and the pass winds down. */
final class SpendRefused extends \RuntimeException {}
