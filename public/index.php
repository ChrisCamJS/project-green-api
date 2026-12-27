<?php
// public/index.php
// Suppress raw PHP error output in HTTP responses to prevent path/stack trace leaks
ini_set('display_errors', '0');

register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        error_log(sprintf('Fatal error: %s in %s:%d', $err['message'], $err['file'], $err['line']));
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json');
        }
        echo json_encode([
            'success' => false,
            'message' => 'Server fatal error: ' . $err['message'] . ' (' . basename($err['file']) . ':' . $err['line'] . ')',
        ]);
    }
});

// ==============================================================================
// 1. ORIGIN VALIDATION (THE BOUNCER)
// ==============================================================================
// Define the definitive list of VIP domains allowed to access this API.
// We only want the headless React frontend talking to this server.
$allowedOrigins = [
    'https://theveggievault.com',
    'https://www.theveggievault.com',
    'https://veggievault.chrisandemmashow.com',
    'https://www.veggievault.chrisandemmashow.com',
    'https://vault.chrisandemmashow.com',
    'http://localhost:5173'
];

// Safely grab the incoming origin, or default to an empty string if it doesn't exist
$origin = isset($_SERVER['HTTP_ORIGIN']) ? $_SERVER['HTTP_ORIGIN'] : '';

// Check if the incoming request's origin is on our exclusive guest list
if (in_array($origin, $allowedOrigins)) {
    // If they are on the list, echo their specific origin back to allow CORS
    header("Access-Control-Allow-Origin: $origin");
} else {
    // Clean fallback to the primary domain without markdown syntax!
    header("Access-Control-Allow-Origin: https://theveggievault.com");
}

// ==============================================================================
// 2. STANDARD CORS & CONTENT PROTOCOLS
// ==============================================================================
// Allow cookies and authorization headers to be passed securely
header("Access-Control-Allow-Credentials: true");

// Set the content type to strictly JSON with UTF-8 encoding
header("Content-Type: application/json; charset=UTF-8");

// Define exactly which HTTP methods are permitted. 
// (If you don't actually need PUT or DELETE, remove them to tighten security further!)
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");

// Restrict allowed headers to only those we explicitly expect
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With, Stripe-Signature");

// Cache CORS preflight responses for 24 hours to halve cross-origin request bursts
header("Access-Control-Max-Age: 86400");

// ==============================================================================
// 3. EMMA'S EXTRA ARMOUR (SECURITY HEADERS)
// ==============================================================================

// Prevent MIME-sniffing: Forces browsers to respect the Content-Type we set above
header("X-Content-Type-Options: nosniff");

// Stop Clickjacking: Refuses to let this API/site be loaded within an iframe
header("X-Frame-Options: DENY");

// Enable Cross-Site Scripting (XSS) filters built into modern browsers
header("X-XSS-Protection: 1; mode=block");

// Enforce strict HTTPS connections for the next year (max-age is in seconds)
// This ensures the browser will flat out refuse an unencrypted HTTP connection.
header("Strict-Transport-Security: max-age=31536000; includeSubDomains; preload");

// --- Handle Preflight Requests (OPTIONS) ---
// If the browser is just sending a preflight check, exit early so the script 
// doesn't bother querying the MySQL database needlessly.
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

spl_autoload_register(function ($class) {
    $prefix = 'App\\';
    $base_dir = __DIR__ . '/../src/';
    $len = strlen($prefix);
    if (strncmp($prefix, $class, $len) !== 0) return;
    $relative_class = substr($class, $len);
    $file = $base_dir . str_replace('\\', '/', $relative_class) . '.php';
    if (file_exists($file)) require $file;
});

// Load Config & Router
require_once __DIR__ . '/../src/Database.php';
$router = require_once __DIR__ . '/../config/routes.php';

// Dispatch
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

// Dynamically strip the base subdirectory path from the URI
$scriptName = dirname($_SERVER['SCRIPT_NAME']); 
if (strpos($uri, $scriptName) === 0) {
    $uri = substr($uri, strlen($scriptName));
}

// Ensure the resulting URI always starts with a forward slash
if (empty($uri) || $uri[0] !== '/') {
    $uri = '/' . $uri;
}

// Configure session cookie params so HTTPS cross-subdomain/cross-origin sessions persist reliably
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https')
    || ((int)($_SERVER['SERVER_PORT'] ?? 80) === 443);

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 604800,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => $isHttps ? 'None' : 'Lax',
    ]);
}

\App\Services\SecurityGuardService::inspectIncomingRequest($uri, $_SERVER['REQUEST_METHOD']);

// Enable PHP gzip output compression for JSON responses when zlib is available
// and compression isn't already enabled at the server/ini layer.
$isBinaryEndpoint = in_array(rtrim($uri, '/'), [
    '/stories/og-image',
    '/recipes/variant-og-image',
    '/users/profile-og-image',
], true);
if (
    !$isBinaryEndpoint
    && extension_loaded('zlib')
    && !ini_get('zlib.output_compression')
    && function_exists('ob_gzhandler')
    && !headers_sent()
    && !in_array('ob_gzhandler', ob_list_handlers(), true)
    && strpos(strtolower((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '')), 'gzip') !== false
) {
    ob_start('ob_gzhandler');
}

$router->dispatch($uri, $_SERVER['REQUEST_METHOD']);