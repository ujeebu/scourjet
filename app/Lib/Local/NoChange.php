<?php
namespace App\Lib\Local;

/** @internal Thrown inside a locked PrivateFile::update to leave the file as it was. */
final class NoChange extends \RuntimeException {}
