<?php

declare(strict_types=1);

namespace Roots\WPConfig\Exceptions;

class CircularConfigException extends \LogicException implements WPConfigException {}
