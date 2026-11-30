<?php
namespace Taphra\Container;

use Psr\Container\ContainerExceptionInterface;

class ContainerException extends \RuntimeException implements ContainerExceptionInterface, \Taphra\TaphraExceptionInterface
{
}
