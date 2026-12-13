<?php

declare(strict_types=1);

/**
 * Ocean View Flats - Administrative Interface Front-Controller
 * Subdomain: admin.oceanviewflats.com
 * Isolation: Dedicated front-controller entry point per ADR 0005
 */

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use OceanViewFlats\Admin\AdminApp;
use OceanViewFlats\Admin\Config\ConfigPathResolver;
use OceanViewFlats\Admin\Db\DatabaseFactory;
use OceanViewFlats\Admin\Http\Request;
use OceanViewFlats\Admin\Http\ServerErrorHandler;
use OceanViewFlats\Admin\Middleware\SessionMiddleware;

$request = null;

try {
    $request = Request::fromGlobals();

    // 1. Initialize Subdomain-Isolated Native Session
    SessionMiddleware::startNativeSession();

    // 2. Load Core Configuration & Establish PDO Connection
    $root = dirname(__DIR__, 2);
    $configPath = ConfigPathResolver::resolveConfigPath($root);
    /** @var array{db: array{host?: string, dbname?: string, user?: string, pass?: string}} $config */
    $config = require $configPath;
    $pdo = DatabaseFactory::createConnection($config['db']);

    // 3. Initialize Authoritative Application Kernel
    $app = AdminApp::createDefault($pdo);

    // 4. Dispatch via Application Kernel
    $response = $app->handle($request, $_SESSION);
    $response->send();
} catch (Throwable $e) {
    ServerErrorHandler::handleBootstrapException($e, $request)->send();
}
