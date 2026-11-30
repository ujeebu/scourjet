<?php
namespace Taphra;

/** Thrown when `up <id>` or `down <id>` receives a non-numeric identifier. */
class MigrationBadMigrationIdentifierException extends TaphraException {}
