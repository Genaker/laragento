<?php

namespace App;

/**
 * Laravel looks for the name "App" in "autoload" of composer.json. This application is in
 * "autoload-dev", so that it stays out of the projects where Laragento is installed as a library.
 */
class Application extends \Illuminate\Foundation\Application
{
    protected $namespace = 'App\\';
}
