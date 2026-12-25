<?php
/*
 * Meta Conversions API relay for agencylaunchpartners.com
 *
 * The pages send each event here. This script adds the visitor's IP address and browser,
 * then forwards the event to Meta from the server, using the access token.
 *
 * The access token is NOT in this file. It is read from capi-config.php, a private file
 * that is created by hand on the hosting and never goes to GitHub. See GHL-SETUP.md.
 */

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$ALLOWED_HOSTS  = array('agencylaunchpartners.com', 'www.agencylaunchpartners.com');
$ALLOWED_EVENTS = array('PageView', 'Lead', 'Schedule', 'Purchase', 'Contact', 'ApplicationSubmitted', 'ApplicationNurture');

/* Private settings: looked for one folder above the website first, then beside this file. */
$config = null;
foreach (array(__DIR__ . '/../capi-config.php', __DIR__ . '/capi-config.php') as $path) {
    /* A real settings file is tiny. Anything large is not it (for example a copy of this script), so skip it. */
    if (is_file($path) && filesize($path) < 2000) {
        $loaded = include $path;
        if (is_array($loaded)) { $config = $loaded; break; }
    }
}
$configured = is_array($config) && !empty($config['pixel_id']) && !empty($config['access_token']);

/* Status check: /capi.php?status=1 shows whether the server part is ready. It never shows the token. */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    header('Content-Type: application/json');
    echo json_encode(array(
        'server'     => true,
        'configured' => $configured,
        'curl'       => function_exists('curl_init'),
        'test_mode'  => $configured && !empty($config['test_event_code']),
    ));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }

/* Only accept events sent by this website's own pages. */
function host_of($url) {
    $h = parse_url((string)$url, PHP_URL_HOST);
    return $h ? strtolower($h) : '';
}
$from = '';
if (!empty($_SERVER['HTTP_ORIGIN']))       { $from = host_of($_SERVER['HTTP_ORIGIN']); }
elseif (!empty($_SERVER['HTTP_REFERER'])) { $from = host_of($_SERVER['HTTP_REFERER']); }
if (!in_array($from, $ALLOWED_HOSTS, true)) { http_response_code(403); exit; }

$raw = file_get_contents('php://input', false, null, 0, 4096);
$in  = json_decode((string)$raw, true);
if (!is_array($in)) { http_response_code(400); exit; }

$name = isset($in['event_name']) ? (string)$in['event_name'] : '';
$id   = isset($in['event_id'])   ? (string)$in['event_id']   : '';
$url  = isset($in['event_source_url']) ? (string)$in['event_source_url'] : '';
if (!in_array($name, $ALLOWED_EVENTS, true))             { http_response_code(400); exit; }
if (!preg_match('/^[A-Za-z0-9._-]{8,80}$/', $id))        { http_response_code(400); exit; }
if (!in_array(host_of($url), $ALLOWED_HOSTS, true))      { http_response_code(400); exit; }
$url = substr($url, 0, 500);

/* Nothing more to do until the private settings file exists. */
if (!$configured || !function_exists('curl_init')) { http_response_code(204); exit; }

/* Visitor details that only a server can add. */
$ip = '';
foreach (array('HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR') as $key) {
    if (!empty($_SERVER[$key])) {
        $parts = explode(',', $_SERVER[$key]);
        $candidate = trim($parts[0]);
        if (filter_var($candidate, FILTER_VALIDATE_IP)) { $ip = $candidate; break; }
    }
}
$user = array(
    'client_user_agent' => substr(isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '', 0, 500),
);
if ($ip !== '') { $user['client_ip_address'] = $ip; }
if (!empty($in['fbp']) && preg_match('/^fb\.[0-9]\.[0-9]+\.[0-9]+$/', (string)$in['fbp']))            { $user['fbp'] = (string)$in['fbp']; }
if (!empty($in['fbc']) && preg_match('/^fb\.[0-9]\.[0-9]+\.[A-Za-z0-9_-]{1,500}$/', (string)$in['fbc'])) { $user['fbc'] = (string)$in['fbc']; }

$event = array(
    'event_name'       => $name,
    'event_time'       => time(),
    'event_id'         => $id,
    'event_source_url' => $url,
    'action_source'    => 'website',
    'user_data'        => $user,
);
/* The purchase amount is fixed here, so a visitor's browser cannot change it. */
if ($name === 'Purchase') {
    $event['custom_data'] = array('value' => 21900, 'currency' => 'MYR');
}

$payload = array('data' => array($event));
if (!empty($config['test_event_code'])) { $payload['test_event_code'] = (string)$config['test_event_code']; }

$ch = curl_init('https://graph.facebook.com/v21.0/' . rawurlencode((string)$config['pixel_id']) . '/events?access_token=' . rawurlencode((string)$config['access_token']));
curl_setopt_array($ch, array(
    CURLOPT_POST           => true,
    CURLOPT_HTTPHEADER     => array('Content-Type: application/json'),
    CURLOPT_POSTFIELDS     => json_encode($payload),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 3,
    CURLOPT_TIMEOUT        => 5,
));
$response = curl_exec($ch);
$status   = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

/* Tell the page only whether Meta accepted it. Meta's reply is not passed on. */
header('X-Capi-Result: ' . ($status === 200 ? 'sent' : 'failed'));
http_response_code(204);
