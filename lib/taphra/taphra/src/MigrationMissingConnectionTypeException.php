<?php
namespace Taphra;

/** Thrown when a migration file declares a connection type we cannot load. */
class MigrationMissingConnectionTypeException extends TaphraException {}
