<?php
namespace App\Lib\Harvester;

/** Common source field names → the canonical field name they usually mean. Generic, not per site. */
final class FieldAliases
{
    public const MAP = ['contact' => 'address', 'website' => 'url', 'tel' => 'phone', 'telephone' => 'phone', 'title' => 'name'];
}
