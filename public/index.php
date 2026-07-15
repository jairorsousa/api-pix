<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use PixBb\Application;
use PixBb\Http\Request;

Application::fromEnvironment(dirname(__DIR__))->handle(Request::fromGlobals())->send();
