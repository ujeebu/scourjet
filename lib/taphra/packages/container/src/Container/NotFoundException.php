<?php
namespace Taphra\Container;

use Psr\Container\NotFoundExceptionInterface;

class NotFoundException extends \RuntimeException implements NotFoundExceptionInterface, \Taphra\TaphraExceptionInterface
{
}
