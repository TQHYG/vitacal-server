<?php

declare(strict_types=1);

use PsvCal\Config;
use PsvCal\Controller\GitHubAuthController;
use PsvCal\Controller\GoogleCalDavController;
use PsvCal\Controller\GoogleCalendarController;
use PsvCal\Controller\GoogleOAuthController;
use PsvCal\Controller\WebUiController;
use PsvCal\Database;
use PsvCal\Http\Request;
use PsvCal\Http\Response;
use PsvCal\Http\Router;
use PsvCal\Service\CalDavClient;
use PsvCal\Service\CalendarBridgeService;
use PsvCal\Service\IcsConverter;
use PsvCal\Service\UpstreamSyncService;
use PsvCal\Support\Crypto;
use PsvCal\Support\RequestCaptureLogger;
use PsvCal\Support\UpstreamHttpLogger;

$baseDir = dirname(__DIR__);
require_once $baseDir . '/vendor/autoload.php';

$config = new Config($baseDir);
$request = Request::fromGlobals();

// 1. Capture EVERY incoming request (Method, URI, Query, Headers, Body) before routing
$captureLogger = new RequestCaptureLogger(
    $config->getBool('CAPTURE_LOG_ENABLED', true),
    $config->resolvePath($config->get('CAPTURE_LOG_PATH', 'storage/logs/capture.jsonl'))
);
$captureLogger->logRequest($request);

// 2. Start PHP session for WebUI / GitHub OAuth
if (session_status() === PHP_SESSION_NONE && PHP_SAPI !== 'cli') {
    session_set_cookie_params([
        'lifetime' => 86400 * 7,
        'path' => '/',
        'secure' => $request->scheme() === 'https',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

try {
    $database = new Database($config);
    $db = $database->connection();
    $crypto = new Crypto($config->get('APP_ENC_KEY', ''));

    $upstreamLogger = new UpstreamHttpLogger(
        $config->getBool('UPSTREAM_LOG_ENABLED', false),
        $config->resolvePath($config->get('UPSTREAM_LOG_PATH', 'storage/logs/upstream.jsonl')),
        $captureLogger->requestId()
    );

    $calDavClient = new CalDavClient(null, $upstreamLogger);
    $icsConverter = new IcsConverter();
    $syncService = new UpstreamSyncService($db, $crypto, $calDavClient, $icsConverter);
    $bridgeService = new CalendarBridgeService($db, $crypto, $calDavClient, $icsConverter, $syncService);

    $googleOAuth = new GoogleOAuthController($config, $db);
    $googleCalendar = new GoogleCalendarController($db, $bridgeService);
    $googleCalDav = new GoogleCalDavController($config, $db, $bridgeService, $upstreamLogger);
    $githubAuth = new GitHubAuthController($config, $db);
    $webUi = new WebUiController($db, $crypto, $syncService);

    $router = new Router();

    // --- Health check ---
    $router->get('/health', static fn (): Response => Response::json([
        'status' => 'ok',
        'service' => 'psvcal-server',
        'time' => Database::nowUtc(),
    ]));

    // --- Phone/Desktop WebUI & GitHub OAuth ---
    $router->get('/', [$webUi, 'dashboard']);
    $router->get('/auth/github', [$githubAuth, 'redirect']);
    $router->get('/auth/github/callback', [$githubAuth, 'callback']);
    $router->post('/auth/logout', [$githubAuth, 'logout']);
    $router->get('/pair/{token}', [$webUi, 'pairView']);
    $router->post('/pair/{token}/confirm', [$webUi, 'pairConfirm']);
    $router->post('/upstreams', [$webUi, 'createUpstream']);
    $router->post('/upstreams/discover', [$webUi, 'discoverUpstreams']);
    $router->post('/upstreams/batch', [$webUi, 'createUpstreamsBatch']);
    $router->post('/upstreams/{id}/update', [$webUi, 'updateUpstream']);
    $router->post('/upstreams/{id}/sync', [$webUi, 'syncUpstream']);
    $router->post('/upstreams/{id}/delete', [$webUi, 'deleteUpstream']);
    $router->post('/upstreams/{id}/default', [$webUi, 'setDefaultUpstream']);
    $router->post('/tokens/{id}/revoke', [$webUi, 'revokeToken']);

    // --- Google OAuth 2.0 Emulation (PS Vita Browser + Calendar App) ---
    $router->get('/o/oauth2/auth', [$googleOAuth, 'authorize']);
    $router->get('/o/oauth2/v2/auth', [$googleOAuth, 'authorize']);
    $router->get('/o/oauth2/status', [$googleOAuth, 'pairingStatus']);
    $router->get('/o/oauth2/qr', [$googleOAuth, 'qrImage']);
    $router->post('/o/oauth2/token', [$googleOAuth, 'token']);
    $router->post('/oauth2/v3/token', [$googleOAuth, 'token']);
    $router->post('/oauth2/v4/token', [$googleOAuth, 'token']);
    $router->post('/token', [$googleOAuth, 'token']);
    $router->get('/oauth2/v1/userinfo', [$googleOAuth, 'userinfo']);
    $router->get('/oauth2/v2/userinfo', [$googleOAuth, 'userinfo']);
    $router->get('/oauth2/v3/userinfo', [$googleOAuth, 'userinfo']);
    $router->get('/userinfo/v2/me', [$googleOAuth, 'userinfo']);
    $router->get('/v1/userinfo', [$googleOAuth, 'userinfo']);
    $router->get('/oauth2/v1/tokeninfo', [$googleOAuth, 'tokeninfo']);
    $router->get('/oauth2/v2/tokeninfo', [$googleOAuth, 'tokeninfo']);
    $router->get('/oauth2/v3/tokeninfo', [$googleOAuth, 'tokeninfo']);
    $router->get('/tokeninfo', [$googleOAuth, 'tokeninfo']);
    $router->post('/oauth2/v1/tokeninfo', [$googleOAuth, 'tokeninfo']);
    $router->post('/oauth2/v2/tokeninfo', [$googleOAuth, 'tokeninfo']);
    $router->post('/oauth2/v3/tokeninfo', [$googleOAuth, 'tokeninfo']);
    $router->post('/tokeninfo', [$googleOAuth, 'tokeninfo']);
    $router->post('/o/oauth2/revoke', [$googleOAuth, 'revoke']);
    $router->get('/o/oauth2/revoke', [$googleOAuth, 'revoke']);
    $router->post('/revoke', [$googleOAuth, 'revoke']);
    $router->get('/revoke', [$googleOAuth, 'revoke']);

    // --- Google CalDAV v2 Bridge (PS Vita Native Calendar Sync) ---
    foreach (['/caldav/v2', '/calendar/dav'] as $davPrefix) {
        $router->add('OPTIONS', $davPrefix, [$googleCalDav, 'options']);
        $router->add('OPTIONS', $davPrefix . '/', [$googleCalDav, 'options']);
        $router->add('OPTIONS', $davPrefix . '/{calId}', [$googleCalDav, 'options']);
        $router->add('OPTIONS', $davPrefix . '/{calId}/', [$googleCalDav, 'options']);
        $router->add('OPTIONS', $davPrefix . '/{calId}/user', [$googleCalDav, 'options']);
        $router->add('OPTIONS', $davPrefix . '/{calId}/user/', [$googleCalDav, 'options']);
        $router->add('OPTIONS', $davPrefix . '/{calId}/events', [$googleCalDav, 'options']);
        $router->add('OPTIONS', $davPrefix . '/{calId}/events/', [$googleCalDav, 'options']);
        $router->add('OPTIONS', $davPrefix . '/{calId}/events/{eventFile}', [$googleCalDav, 'options']);

        $router->add('PROPFIND', $davPrefix, [$googleCalDav, 'propfindRoot']);
        $router->add('PROPFIND', $davPrefix . '/', [$googleCalDav, 'propfindRoot']);
        $router->add('PROPFIND', $davPrefix . '/{calId}', [$googleCalDav, 'propfindCalendarHome']);
        $router->add('PROPFIND', $davPrefix . '/{calId}/', [$googleCalDav, 'propfindCalendarHome']);
        $router->add('PROPFIND', $davPrefix . '/{calId}/user', [$googleCalDav, 'propfindPrincipal']);
        $router->add('PROPFIND', $davPrefix . '/{calId}/user/', [$googleCalDav, 'propfindPrincipal']);
        $router->add('PROPFIND', $davPrefix . '/{calId}/events', [$googleCalDav, 'propfindEvents']);
        $router->add('PROPFIND', $davPrefix . '/{calId}/events/', [$googleCalDav, 'propfindEvents']);

        $router->add('REPORT', $davPrefix . '/{calId}', [$googleCalDav, 'reportEvents']);
        $router->add('REPORT', $davPrefix . '/{calId}/', [$googleCalDav, 'reportEvents']);
        $router->add('REPORT', $davPrefix . '/{calId}/events', [$googleCalDav, 'reportEvents']);
        $router->add('REPORT', $davPrefix . '/{calId}/events/', [$googleCalDav, 'reportEvents']);

        $router->add('PROPPATCH', $davPrefix . '/{calId}/events', [$googleCalDav, 'proppatchCalendar']);
        $router->add('PROPPATCH', $davPrefix . '/{calId}/events/', [$googleCalDav, 'proppatchCalendar']);

        $router->get($davPrefix . '/{calId}/events/{eventFile}', [$googleCalDav, 'getEvent']);
        $router->put($davPrefix . '/{calId}/events/{eventFile}', [$googleCalDav, 'putEvent']);
        $router->delete($davPrefix . '/{calId}/events/{eventFile}', [$googleCalDav, 'deleteEvent']);
    }

    // --- Google Calendar API v3 Bridge ---
    $router->get('/calendar/v3/users/me/calendarList', [$googleCalendar, 'calendarList']);
    $router->get('/calendar/v3/users/me/calendarList/{calendarId}', [$googleCalendar, 'calendarListGet']);
    $router->get('/calendar/v3/calendars/{calendarId}', [$googleCalendar, 'calendarGet']);
    $router->get('/calendar/v3/calendars/{calendarId}/events', [$googleCalendar, 'eventsList']);
    $router->get('/calendar/v3/calendars/{calendarId}/events/{eventId}', [$googleCalendar, 'eventGet']);
    $router->post('/calendar/v3/calendars/{calendarId}/events', [$googleCalendar, 'eventInsert']);
    $router->put('/calendar/v3/calendars/{calendarId}/events/{eventId}', [$googleCalendar, 'eventUpdate']);
    $router->patch('/calendar/v3/calendars/{calendarId}/events/{eventId}', [$googleCalendar, 'eventUpdate']);
    $router->delete('/calendar/v3/calendars/{calendarId}/events/{eventId}', [$googleCalendar, 'eventDelete']);
    $router->get('/calendar/v3/colors', [$googleCalendar, 'colors']);
    $router->get('/calendar/v3/users/me/settings', [$googleCalendar, 'settings']);

    $response = $router->dispatch($request);
} catch (\Throwable $e) {
    $message = $config->getBool('APP_DEBUG', false)
        ? $e->getMessage()
        : 'Internal server error.';
    $response = Response::googleError(500, $message, 'backendError');
}

$captureLogger->logResponse($response);
$response->send();
