<?php
/**
 * Coyote Linux REST API
 *
 * Entry point for API requests.
 */

require_once __DIR__ . '/../src/bootstrap.php';

use Coyote\WebAdmin\App;

// Authenticated calls share the WebAdmin session and X-CSRF-Token.
header('Content-Type: application/json');
header('Cache-Control: no-store');

$app = new App(['api_only' => true]);
$app->registerApiRoutes();
$app->run();
