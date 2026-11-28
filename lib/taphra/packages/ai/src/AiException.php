<?php
namespace Taphra\Ai;

class AiException extends \RuntimeException {}
class AiRateLimitException extends AiException {}
class AiToolNotFoundException extends AiException {}
class AiMaxIterationsException extends AiException {}
