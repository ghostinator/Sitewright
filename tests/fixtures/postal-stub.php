<?php
// A stand-in for Postal's /api/v1/send/raw, used by tests/cases/49_postal_sendmail.php (php -S router). Records each request as one JSON line in $POSTAL_STUB_LOG.
$body = file_get_contents('php://input'); $key = $_SERVER['HTTP_X_SERVER_API_KEY'] ?? '';
$log = getenv('POSTAL_STUB_LOG'); file_put_contents($log, json_encode(['path' => parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), 'method' => $_SERVER['REQUEST_METHOD'], 'key' => $key, 'body' => json_decode($body, true)]) . "\n", FILE_APPEND);
header('Content-Type: application/json');
if ($key !== 'goodkeygoodkeygoodkey1234') { http_response_code(401); echo json_encode(['status' => 'error', 'data' => ['code' => 'InvalidServerAPIKey', 'message' => 'bad ' . $key]]); return; }
$d = json_decode($body, true);
if (str_ends_with((string)($d['mail_from'] ?? ''), '@unverified.example')) { echo json_encode(['status' => 'error', 'data' => ['code' => 'UnauthenticatedFromAddress']]); return; }
if (in_array('boom@example.test', $d['rcpt_to'] ?? [], true)) { http_response_code(500); echo '{"status":"error"}'; return; }
echo json_encode(['status' => 'success', 'data' => ['message_id' => 'x', 'messages' => []]]);
