<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

function respond(int $status, array $payload): void {
  http_response_code($status);
  echo json_encode($payload, JSON_UNESCAPED_UNICODE);
  exit;
}

$configPath = __DIR__ . '/config.local.php';
if (!is_file($configPath)) {
  respond(500, ['error' => 'Database configuration is missing. Copy config.local.php.example to config.local.php and set the database settings.']);
}

$dbConfig = require $configPath;
if (
  !is_array($dbConfig) ||
  !is_string($dbConfig['host'] ?? null) || $dbConfig['host'] === '' ||
  !is_string($dbConfig['name'] ?? null) || $dbConfig['name'] === '' ||
  !is_string($dbConfig['user'] ?? null) || $dbConfig['user'] === '' ||
  !array_key_exists('password', $dbConfig) || !is_string($dbConfig['password'])
) {
  respond(500, ['error' => 'Database configuration is invalid. Check config.local.php.']);
}

$DB_HOST = $dbConfig['host'];
$DB_NAME = $dbConfig['name'];
$DB_USER = $dbConfig['user'];
$DB_PASS = $dbConfig['password'];

try {
  $pdo = new PDO(
    "mysql:host={$DB_HOST};dbname={$DB_NAME};charset=utf8mb4",
    $DB_USER,
    $DB_PASS,
    [
      PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
      PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
      PDO::ATTR_EMULATE_PREPARES => false,
    ]
  );
} catch (Throwable $e) {
  respond(500, ['error' => 'Database connection failed. Check the settings in config.local.php.']);
}

function nowIso(): string {
  return gmdate('Y-m-d\TH:i:s\Z');
}

function nowMysql(): string {
  return gmdate('Y-m-d H:i:s');
}

function toMysqlDt(string $iso): string {
  $ts = strtotime($iso);
  return $ts ? gmdate('Y-m-d H:i:s', $ts) : nowMysql();
}

function toIso(?string $mysqlDt): ?string {
  if (!$mysqlDt) return null;
  $ts = strtotime($mysqlDt . ' UTC');
  return $ts ? gmdate('Y-m-d\TH:i:s\Z', $ts) : $mysqlDt;
}

function newId(string $prefix): string {
  return $prefix . '_' . bin2hex(random_bytes(6));
}

function jsonBody(): array {
  $raw = file_get_contents('php://input');
  if (!$raw) return [];
  $decoded = json_decode($raw, true);
  return is_array($decoded) ? $decoded : [];
}

function cleanStr($v, int $max = 500): string {
  if (!is_string($v)) return '';
  return mb_substr(trim($v), 0, $max);
}

function sanitizeUser(array $u, bool $includePassword = false): array {
  $out = [
    'id' => $u['id'],
    'name' => $u['name'],
    'username' => $u['username'],
    'avatar' => $u['avatar'],
    'role' => $u['role'],
    'bio' => $u['bio'] ?? '',
    'createdAt' => toIso($u['created_at']),
  ];
  if ($includePassword) {
    $out['password'] = $u['password'];
  }
  return $out;
}

function bearerToken(): string {
  $hdr = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
  if (str_starts_with($hdr, 'Bearer ')) {
    return trim(substr($hdr, 7));
  }
  $xToken = $_SERVER['HTTP_X_AUTH_TOKEN'] ?? '';
  return is_string($xToken) ? trim($xToken) : '';
}

function requireAuth(PDO $pdo): array {
  $token = bearerToken();
  if (!$token) respond(401, ['error' => 'Authentication required.']);
  $stmt = $pdo->prepare('SELECT u.* FROM sessions s JOIN users u ON s.user_id = u.id WHERE s.token = ?');
  $stmt->execute([$token]);
  $user = $stmt->fetch();
  if (!$user) respond(401, ['error' => 'Session expired. Please sign in again.']);
  return ['user' => $user, 'token' => $token];
}

function requireAdmin(array $user): void {
  if (!in_array($user['role'], ['main_admin', 'admin'], true)) {
    respond(403, ['error' => 'Admin permission required.']);
  }
}

function requireMainAdmin(array $user): void {
  if ($user['role'] !== 'main_admin') {
    respond(403, ['error' => 'Only the Main Admin has access to this action.']);
  }
}

function addLog(PDO $pdo, array $actor, string $action, string $details, string $targetType): void {
  $stmt = $pdo->prepare(
    'INSERT INTO activity_logs (id, actor_id, actor_name, actor_username, actor_role, actor_avatar, action, details, target_type, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
  );
  $stmt->execute([
    newId('log'),
    $actor['id'],
    $actor['name'],
    $actor['username'],
    $actor['role'],
    $actor['avatar'],
    $action,
    $details,
    $targetType,
    nowMysql(),
  ]);
}

function addNotification(PDO $pdo, string $userId, string $title, string $message, string $type, ?string $eventId = null): void {
  $stmt = $pdo->prepare(
    'INSERT INTO notifications (id, user_id, title, message, type, event_id, is_read, created_at) VALUES (?, ?, ?, ?, ?, ?, 0, ?)'
  );
  $stmt->execute([newId('ntf'), $userId, $title, $message, $type, $eventId, nowMysql()]);
}

$route = trim((string)($_GET['route'] ?? ''), '/');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$body = jsonBody();

// 1. Bootstrap
if ($route === 'bootstrap' && $method === 'GET') {
  $hasMain = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'main_admin'")->fetchColumn() > 0;
  $members = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
  $events = (int)$pdo->query('SELECT COUNT(*) FROM events')->fetchColumn();
  respond(200, ['hasMainAdmin' => $hasMain, 'memberCount' => $members, 'eventCount' => $events]);
}

// 2. Setup Main Admin
if ($route === 'auth/setup-main-admin' && $method === 'POST') {
  $hasMain = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'main_admin'")->fetchColumn() > 0;
  if ($hasMain) respond(409, ['error' => 'Main Admin is already configured.']);

  $name = cleanStr($body['name'] ?? '', 80);
  $username = preg_replace('/[^a-z0-9_.-]/', '', strtolower(cleanStr($body['username'] ?? '', 40)));
  $password = is_string($body['password'] ?? null) ? $body['password'] : '';
  $avatar = cleanStr($body['avatar'] ?? 'avatar:cobalt', 1500000) ?: 'avatar:cobalt';

  if (!$name || !$username || strlen($password) < 4) {
    respond(400, ['error' => 'Name, valid username, and password (4+ chars) are required.']);
  }

  $id = newId('usr');
  $stmt = $pdo->prepare('INSERT INTO users (id, name, username, avatar, role, bio, password, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
  $stmt->execute([$id, $name, $username, $avatar, 'main_admin', 'Founder & Main Admin of BuddyNest', $password, nowMysql()]);

  $token = bin2hex(random_bytes(32));
  $pdo->prepare('INSERT INTO sessions (token, user_id, created_at) VALUES (?, ?, ?)')->execute([$token, $id, nowMysql()]);

  $userStmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
  $userStmt->execute([$id]);
  $user = $userStmt->fetch();

  addLog($pdo, $user, 'Initialized BuddyNest', "{$name} claimed the Main Admin account.", 'user');
  respond(201, ['token' => $token, 'user' => sanitizeUser($user)]);
}

// 3. Register
if ($route === 'auth/register' && $method === 'POST') {
  $name = cleanStr($body['name'] ?? '', 80);
  $username = preg_replace('/[^a-z0-9_.-]/', '', strtolower(cleanStr($body['username'] ?? '', 40)));
  $password = is_string($body['password'] ?? null) ? $body['password'] : '';
  $avatar = cleanStr($body['avatar'] ?? 'avatar:emerald', 1500000) ?: 'avatar:emerald';

  if (!$name || !$username || strlen($password) < 4) {
    respond(400, ['error' => 'Picture, name, username, and password (4+ chars) are required.']);
  }

  $dup = $pdo->prepare('SELECT COUNT(*) FROM users WHERE LOWER(username) = ?');
  $dup->execute([$username]);
  if ((int)$dup->fetchColumn() > 0) respond(409, ['error' => 'That username is already taken.']);

  $id = newId('usr');
  $pdo->prepare('INSERT INTO users (id, name, username, avatar, role, bio, password, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute([$id, $name, $username, $avatar, 'user', '', $password, nowMysql()]);

  addNotification($pdo, $id, 'Welcome to BuddyNest', 'Your account is ready. Explore upcoming events in the Feed.', 'event');
  respond(201, ['message' => 'Registration successful! Please sign in with your username and password.', 'username' => $username]);
}

// 4. Login
if ($route === 'auth/login' && $method === 'POST') {
  $username = strtolower(cleanStr($body['username'] ?? '', 40));
  $password = is_string($body['password'] ?? null) ? $body['password'] : '';

  $stmt = $pdo->prepare('SELECT * FROM users WHERE LOWER(username) = ?');
  $stmt->execute([$username]);
  $user = $stmt->fetch();

  if (!$user || $user['password'] !== $password) {
    respond(401, ['error' => 'Invalid username or password.']);
  }

  $token = bin2hex(random_bytes(32));
  $pdo->prepare('INSERT INTO sessions (token, user_id, created_at) VALUES (?, ?, ?)')->execute([$token, $user['id'], nowMysql()]);
  respond(200, ['token' => $token, 'user' => sanitizeUser($user)]);
}

// 5. Forgot Password Appeal
if ($route === 'auth/forgot-password' && $method === 'POST') {
  $username = strtolower(cleanStr($body['username'] ?? '', 40));
  $oldPass = cleanStr($body['rememberedOldPassword'] ?? '', 120) ?: '(Not remembered)';
  $newPass = is_string($body['requestedNewPassword'] ?? null) ? $body['requestedNewPassword'] : '';
  $msg = cleanStr($body['appealMessage'] ?? '', 400);

  if (!$username || strlen($newPass) < 4 || !$msg) {
    respond(400, ['error' => 'Username, new password (4+ chars), and an appeal message are required.']);
  }

  $stmt = $pdo->prepare('SELECT * FROM users WHERE LOWER(username) = ?');
  $stmt->execute([$username]);
  $user = $stmt->fetch();
  if (!$user) respond(404, ['error' => 'No account found with that username.']);

  $pdo->prepare(
    'INSERT INTO password_appeals (id, user_id, username, user_name, user_avatar, remembered_old_password, requested_new_password, appeal_message, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
  )->execute([newId('apl'), $user['id'], $user['username'], $user['name'], $user['avatar'], $oldPass, $newPass, $msg, 'pending', nowMysql()]);

  $admins = $pdo->query("SELECT id FROM users WHERE role IN ('main_admin', 'admin')")->fetchAll();
  foreach ($admins as $adm) {
    addNotification($pdo, $adm['id'], 'Password Reset Appeal', "{$user['name']} (@{$user['username']}) submitted a password reset appeal.", 'password');
  }
  respond(201, ['message' => 'Appeal submitted! Once an admin approves it, you can sign in with your new password.']);
}

// 6. Logout
if ($route === 'auth/logout' && $method === 'POST') {
  $token = bearerToken();
  if ($token) {
    $pdo->prepare('DELETE FROM sessions WHERE token = ?')->execute([$token]);
  }
  respond(200, ['ok' => true]);
}

// 7. Update Profile
if ($route === 'me' && $method === 'GET') {
  $auth = requireAuth($pdo);
  respond(200, ['user' => sanitizeUser($auth['user'])]);
}

if ($route === 'me' && $method === 'PATCH') {
  $auth = requireAuth($pdo);
  $user = $auth['user'];
  $name = cleanStr($body['name'] ?? '', 80) ?: $user['name'];
  $bio = cleanStr($body['bio'] ?? '', 240);
  $avatar = !empty($body['avatar']) ? cleanStr($body['avatar'], 1500000) : $user['avatar'];

  $pdo->prepare('UPDATE users SET name = ?, bio = ?, avatar = ? WHERE id = ?')->execute([$name, $bio, $avatar, $user['id']]);
  $pdo->prepare('UPDATE submissions SET user_name = ?, user_avatar = ? WHERE user_id = ?')->execute([$name, $avatar, $user['id']]);
  $pdo->prepare('UPDATE wall_comments SET user_name = ?, user_avatar = ? WHERE user_id = ?')->execute([$name, $avatar, $user['id']]);

  $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
  $stmt->execute([$user['id']]);
  respond(200, ['user' => sanitizeUser($stmt->fetch())]);
}

// 8. Request Admin
if ($route === 'me/request-admin' && $method === 'POST') {
  $auth = requireAuth($pdo);
  $user = $auth['user'];
  if ($user['role'] !== 'user') respond(400, ['error' => 'You already have admin privileges.']);

  $reason = cleanStr($body['reason'] ?? '', 300) ?: 'Would like to help organize events.';
  $pdo->prepare('INSERT INTO admin_requests (id, user_id, username, user_name, user_avatar, reason, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute([newId('admreq'), $user['id'], $user['username'], $user['name'], $user['avatar'], $reason, 'pending', nowMysql()]);

  $mains = $pdo->query("SELECT id FROM users WHERE role = 'main_admin'")->fetchAll();
  foreach ($mains as $m) {
    addNotification($pdo, $m['id'], 'Admin Access Request', "{$user['name']} (@{$user['username']}) requested Admin privileges.", 'admin');
  }
  respond(201, ['ok' => true]);
}

// 9. Feed Events
if ($route === 'events' && $method === 'GET') {
  $auth = requireAuth($pdo);
  $userId = $auth['user']['id'];
  $evts = $pdo->query('SELECT * FROM events ORDER BY created_at DESC')->fetchAll();
  $out = [];
  foreach ($evts as $evt) {
    $subStmt = $pdo->prepare('SELECT * FROM submissions WHERE event_id = ? ORDER BY submitted_at DESC');
    $subStmt->execute([$evt['id']]);
    $subs = $subStmt->fetchAll();

    $participants = [];
    $mySub = null;
    foreach ($subs as $s) {
      $mapped = [
        'id' => $s['id'],
        'eventId' => $s['event_id'],
        'userId' => $s['user_id'],
        'userName' => $s['user_name'],
        'username' => $s['username'],
        'userAvatar' => $s['user_avatar'],
        'answers' => json_decode($s['answers_json'], true) ?: [],
        'comment' => $s['comment'],
        'transactionId' => $s['transaction_id'],
        'status' => $s['status'],
        'canEdit' => (bool)$s['can_edit'],
        'adminNote' => $s['admin_note'],
        'reviewedBy' => $s['reviewed_by'],
        'reviewedByName' => $s['reviewed_by_name'],
        'submittedAt' => toIso($s['submitted_at']),
        'updatedAt' => toIso($s['updated_at']),
      ];
      if ($s['user_id'] === $userId) $mySub = $mapped;
      if ($s['status'] !== 'rejected') {
        $participants[] = [
          'id' => $s['id'],
          'userId' => $s['user_id'],
          'userName' => $s['user_name'],
          'username' => $s['username'],
          'userAvatar' => $s['user_avatar'],
          'comment' => $s['comment'],
          'status' => $s['status'],
          'submittedAt' => toIso($s['submitted_at']),
        ];
      }
    }

    $cmtStmt = $pdo->prepare('SELECT * FROM wall_comments WHERE event_id = ? ORDER BY created_at ASC');
    $cmtStmt->execute([$evt['id']]);
    $comments = array_map(fn($c) => [
      'id' => $c['id'],
      'eventId' => $c['event_id'],
      'userId' => $c['user_id'],
      'userName' => $c['user_name'],
      'userAvatar' => $c['user_avatar'],
      'text' => $c['text'],
      'createdAt' => toIso($c['created_at']),
    ], $cmtStmt->fetchAll());

    $out[] = [
      'id' => $evt['id'],
      'title' => $evt['title'],
      'description' => $evt['description'],
      'location' => $evt['location'],
      'eventDate' => toIso($evt['event_date']),
      'expiresAt' => toIso($evt['expires_at']),
      'coverImage' => $evt['cover_image'],
      'createdBy' => $evt['created_by'],
      'createdByName' => $evt['created_by_name'],
      'createdByAvatar' => $evt['created_by_avatar'],
      'createdAt' => toIso($evt['created_at']),
      'fields' => json_decode($evt['fields_json'], true) ?: [],
      'paymentEnabled' => (bool)$evt['payment_enabled'],
      'paymentAmount' => $evt['payment_amount'],
      'paymentCurrency' => $evt['payment_currency'],
      'paymentDescription' => $evt['payment_description'],
      'paymentProofRequired' => (bool)$evt['payment_proof_required'],
      'participants' => $participants,
      'mySubmission' => $mySub,
      'wallComments' => $comments,
    ];
  }
  respond(200, ['events' => $out]);
}

// 10. Submit / Update Event Form
if (preg_match('#^events/([^/]+)/submit$#', $route, $m) && $method === 'POST') {
  $auth = requireAuth($pdo);
  $user = $auth['user'];
  $eventId = $m[1];

  $evtStmt = $pdo->prepare('SELECT * FROM events WHERE id = ?');
  $evtStmt->execute([$eventId]);
  $evt = $evtStmt->fetch();
  if (!$evt) respond(404, ['error' => 'Event not found.']);
  if (strtotime($evt['expires_at'] . ' UTC') <= time()) {
    respond(400, ['error' => 'This event form has expired.']);
  }

  $exStmt = $pdo->prepare('SELECT * FROM submissions WHERE event_id = ? AND user_id = ?');
  $exStmt->execute([$eventId, $user['id']]);
  $existing = $exStmt->fetch();
  if ($existing && !(int)$existing['can_edit']) {
    respond(403, ['error' => 'Your submission is locked until an admin unlocks editing.']);
  }

  $fields = json_decode($evt['fields_json'], true) ?: [];
  $rawAnswers = is_array($body['answers'] ?? null) ? $body['answers'] : [];
  $answers = [];
  $comment = '';
  foreach ($fields as $f) {
    $val = cleanStr($rawAnswers[$f['id']] ?? '', 600);
    if (!empty($f['required']) && $val === '') {
      respond(400, ['error' => '"' . $f['label'] . '" is required.']);
    }
    $answers[$f['id']] = $val;
    if (stripos($f['label'], 'comment') !== false || stripos($f['label'], 'note') !== false) {
      $comment = $val;
    }
  }
  $txn = cleanStr($body['transactionId'] ?? '', 120);
  if ((int)$evt['payment_enabled'] && (int)$evt['payment_proof_required'] && $txn === '') {
    respond(400, ['error' => 'Proof of payment (Transaction ID) is required.']);
  }

  if ($existing) {
    $pdo->prepare('UPDATE submissions SET answers_json = ?, comment = ?, transaction_id = ?, status = ?, can_edit = 0, updated_at = ? WHERE id = ?')
      ->execute([json_encode($answers), $comment, $txn, 'pending', nowMysql(), $existing['id']]);
    addNotification($pdo, $user['id'], 'Updated Submission Locked', "Your updated response for \"{$evt['title']}\" is awaiting verification.", 'event', $eventId);
    respond(200, ['ok' => true]);
  }

  $pdo->prepare(
    'INSERT INTO submissions (id, event_id, user_id, user_name, username, user_avatar, answers_json, comment, transaction_id, status, can_edit, submitted_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?)'
  )->execute([newId('sub'), $eventId, $user['id'], $user['name'], $user['username'], $user['avatar'], json_encode($answers), $comment, $txn, 'pending', nowMysql(), nowMysql()]);
  addNotification($pdo, $user['id'], 'Submission Received', "Your registration for \"{$evt['title']}\" is locked while an admin reviews it.", 'event', $eventId);
  respond(201, ['ok' => true]);
}

// 11. Wall Comment
if (preg_match('#^events/([^/]+)/comments$#', $route, $m) && $method === 'POST') {
  $auth = requireAuth($pdo);
  $user = $auth['user'];
  $text = cleanStr($body['text'] ?? '', 350);
  if (!$text) respond(400, ['error' => 'Comment cannot be empty.']);
  $id = newId('cmt');
  $pdo->prepare('INSERT INTO wall_comments (id, event_id, user_id, user_name, user_avatar, text, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
    ->execute([$id, $m[1], $user['id'], $user['name'], $user['avatar'], $text, nowMysql()]);
  respond(201, ['comment' => ['id' => $id, 'eventId' => $m[1], 'userId' => $user['id'], 'userName' => $user['name'], 'userAvatar' => $user['avatar'], 'text' => $text, 'createdAt' => nowIso()]]);
}

// 12. Notifications
if ($route === 'notifications' && $method === 'GET') {
  $auth = requireAuth($pdo);
  $stmt = $pdo->prepare('SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC');
  $stmt->execute([$auth['user']['id']]);
  $list = array_map(fn($n) => [
    'id' => $n['id'],
    'userId' => $n['user_id'],
    'title' => $n['title'],
    'message' => $n['message'],
    'type' => $n['type'],
    'eventId' => $n['event_id'],
    'read' => (bool)$n['is_read'],
    'createdAt' => toIso($n['created_at']),
  ], $stmt->fetchAll());
  respond(200, ['notifications' => $list]);
}

if ($route === 'notifications/mark-read' && $method === 'POST') {
  $auth = requireAuth($pdo);
  $id = cleanStr($body['id'] ?? '', 60);
  if ($id) {
    $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND id = ?')->execute([$auth['user']['id'], $id]);
  } else {
    $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ?')->execute([$auth['user']['id']]);
  }
  respond(200, ['ok' => true]);
}

// 13. Admin: Create / Update / Delete Event
if ($route === 'admin/events' && $method === 'POST') {
  $auth = requireAuth($pdo);
  $actor = $auth['user'];
  requireAdmin($actor);
  $id = newId('evt');
  $title = cleanStr($body['title'] ?? '', 120);
  $desc = cleanStr($body['description'] ?? '', 1500);
  $loc = cleanStr($body['location'] ?? '', 160) ?: 'TBA';
  $evtDate = toMysqlDt((string)($body['eventDate'] ?? nowIso()));
  $expAt = toMysqlDt((string)($body['expiresAt'] ?? nowIso()));
  $cover = cleanStr($body['coverImage'] ?? 'picnic', 2000000) ?: 'picnic';
  $fields = json_encode($body['fields'] ?? []);
  $payOn = !empty($body['paymentEnabled']) ? 1 : 0;

  $pdo->prepare(
    'INSERT INTO events (id, title, description, location, event_date, expires_at, cover_image, created_by, created_by_name, created_by_avatar, created_at, fields_json, payment_enabled, payment_amount, payment_currency, payment_description, payment_proof_required) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
  )->execute([
    $id, $title, $desc, $loc, $evtDate, $expAt, $cover, $actor['id'], $actor['name'], $actor['avatar'], nowMysql(),
    $fields, $payOn, $payOn ? cleanStr($body['paymentAmount'] ?? '', 40) : null,
    $payOn ? cleanStr($body['paymentCurrency'] ?? 'BDT', 12) : null,
    $payOn ? cleanStr($body['paymentDescription'] ?? '', 400) : null,
    $payOn && !empty($body['paymentProofRequired']) ? 1 : 0,
  ]);
  addLog($pdo, $actor, 'Created Event', "Published \"{$title}\".", 'event');
  respond(201, ['ok' => true]);
}

if (preg_match('#^admin/events/([^/]+)$#', $route, $m) && $method === 'PATCH') {
  $auth = requireAuth($pdo);
  $actor = $auth['user'];
  requireAdmin($actor);
  $payOn = !empty($body['paymentEnabled']) ? 1 : 0;
  $pdo->prepare(
    'UPDATE events SET title = ?, description = ?, location = ?, event_date = ?, expires_at = ?, cover_image = ?, fields_json = ?, payment_enabled = ?, payment_amount = ?, payment_currency = ?, payment_description = ?, payment_proof_required = ? WHERE id = ?'
  )->execute([
    cleanStr($body['title'] ?? '', 120),
    cleanStr($body['description'] ?? '', 1500),
    cleanStr($body['location'] ?? '', 160),
    toMysqlDt((string)($body['eventDate'] ?? nowIso())),
    toMysqlDt((string)($body['expiresAt'] ?? nowIso())),
    cleanStr($body['coverImage'] ?? 'picnic', 2000000),
    json_encode($body['fields'] ?? []),
    $payOn,
    $payOn ? cleanStr($body['paymentAmount'] ?? '', 40) : null,
    $payOn ? cleanStr($body['paymentCurrency'] ?? 'BDT', 12) : null,
    $payOn ? cleanStr($body['paymentDescription'] ?? '', 400) : null,
    $payOn && !empty($body['paymentProofRequired']) ? 1 : 0,
    $m[1],
  ]);
  addLog($pdo, $actor, 'Updated Event', 'Updated event details/expiry.', 'event');
  respond(200, ['ok' => true]);
}

if (preg_match('#^admin/events/([^/]+)$#', $route, $m) && $method === 'DELETE') {
  $auth = requireAuth($pdo);
  $actor = $auth['user'];
  requireAdmin($actor);
  $pdo->prepare('DELETE FROM events WHERE id = ?')->execute([$m[1]]);
  addLog($pdo, $actor, 'Deleted Event', "Deleted event {$m[1]}.", 'event');
  respond(200, ['ok' => true]);
}

// 14. Admin: Submissions & Review
if ($route === 'admin/submissions' && $method === 'GET') {
  $auth = requireAuth($pdo);
  requireAdmin($auth['user']);
  $rows = $pdo->query('SELECT * FROM submissions ORDER BY submitted_at DESC')->fetchAll();
  $out = array_map(fn($s) => [
    'id' => $s['id'],
    'eventId' => $s['event_id'],
    'userId' => $s['user_id'],
    'userName' => $s['user_name'],
    'username' => $s['username'],
    'userAvatar' => $s['user_avatar'],
    'answers' => json_decode($s['answers_json'], true) ?: [],
    'comment' => $s['comment'],
    'transactionId' => $s['transaction_id'],
    'status' => $s['status'],
    'canEdit' => (bool)$s['can_edit'],
    'adminNote' => $s['admin_note'],
    'reviewedBy' => $s['reviewed_by'],
    'reviewedByName' => $s['reviewed_by_name'],
    'submittedAt' => toIso($s['submitted_at']),
    'updatedAt' => toIso($s['updated_at']),
  ], $rows);
  respond(200, ['submissions' => $out]);
}

if (preg_match('#^admin/submissions/([^/]+)/review$#', $route, $m) && $method === 'POST') {
  $auth = requireAuth($pdo);
  $actor = $auth['user'];
  requireAdmin($actor);
  $decision = cleanStr($body['decision'] ?? '', 30);
  $note = cleanStr($body['note'] ?? '', 400);

  $stmt = $pdo->prepare('SELECT * FROM submissions WHERE id = ?');
  $stmt->execute([$m[1]]);
  $sub = $stmt->fetch();
  if (!$sub) respond(404, ['error' => 'Submission not found.']);

  if ($decision === 'approve') {
    $pdo->prepare('UPDATE submissions SET status = ?, can_edit = 0, admin_note = ?, reviewed_by = ?, reviewed_by_name = ?, updated_at = ? WHERE id = ?')
      ->execute(['approved', $note ?: 'Payment & registration verified.', $actor['id'], $actor['name'], nowMysql(), $sub['id']]);
    addNotification($pdo, $sub['user_id'], 'Registration Approved', "Your registration was approved by {$actor['name']}.", 'approval', $sub['event_id']);
    addLog($pdo, $actor, 'Approved Application', "Approved {$sub['user_name']} (@{$sub['username']}).", 'submission');
  } elseif ($decision === 'request_changes') {
    $pdo->prepare('UPDATE submissions SET status = ?, can_edit = 1, admin_note = ?, reviewed_by = ?, reviewed_by_name = ?, updated_at = ? WHERE id = ?')
      ->execute(['changes_requested', $note, $actor['id'], $actor['name'], nowMysql(), $sub['id']]);
    addNotification($pdo, $sub['user_id'], 'Changes Requested — Edit Unlocked', "{$actor['name']} noted: \"{$note}\"", 'change_request', $sub['event_id']);
    addLog($pdo, $actor, 'Requested Changes', "Unlocked edit for {$sub['user_name']} (@{$sub['username']}).", 'submission');
  } else {
    $pdo->prepare('UPDATE submissions SET status = ?, can_edit = 0, admin_note = ?, reviewed_by = ?, reviewed_by_name = ?, updated_at = ? WHERE id = ?')
      ->execute(['rejected', $note ?: 'Declined by admin.', $actor['id'], $actor['name'], nowMysql(), $sub['id']]);
    addNotification($pdo, $sub['user_id'], 'Registration Declined', "Your submission was declined by {$actor['name']}.", 'rejection', $sub['event_id']);
    addLog($pdo, $actor, 'Declined Application', "Declined {$sub['user_name']} (@{$sub['username']}).", 'submission');
  }
  respond(200, ['ok' => true]);
}

// 15. Admin: Users & Main-Admin Role/Password Access
if ($route === 'admin/users' && $method === 'GET') {
  $auth = requireAuth($pdo);
  $actor = $auth['user'];
  requireAdmin($actor);
  $isMain = $actor['role'] === 'main_admin';
  $rows = $pdo->query('SELECT * FROM users ORDER BY created_at ASC')->fetchAll();
  $reqs = $pdo->query('SELECT * FROM admin_requests ORDER BY created_at DESC')->fetchAll();
  respond(200, [
    'users' => array_map(fn($u) => sanitizeUser($u, $isMain), $rows),
    'adminRequests' => array_map(fn($r) => [
      'id' => $r['id'],
      'userId' => $r['user_id'],
      'username' => $r['username'],
      'userName' => $r['user_name'],
      'userAvatar' => $r['user_avatar'],
      'reason' => $r['reason'],
      'status' => $r['status'],
      'reviewedByName' => $r['reviewed_by_name'],
      'createdAt' => toIso($r['created_at']),
      'reviewedAt' => toIso($r['reviewed_at']),
    ], $reqs),
  ]);
}

if (preg_match('#^admin/users/([^/]+)/role$#', $route, $m) && $method === 'POST') {
  $auth = requireAuth($pdo);
  $actor = $auth['user'];
  requireMainAdmin($actor);
  $role = ($body['role'] ?? '') === 'admin' ? 'admin' : 'user';
  $pdo->prepare("UPDATE users SET role = ? WHERE id = ? AND role != 'main_admin'")->execute([$role, $m[1]]);
  $reqStatus = $role === 'admin' ? 'approved' : 'rejected';
  $pdo->prepare("UPDATE admin_requests SET status = ?, reviewed_by_name = ?, reviewed_at = ? WHERE user_id = ? AND status = 'pending'")
    ->execute([$reqStatus, $actor['name'], nowMysql(), $m[1]]);
  addLog($pdo, $actor, $role === 'admin' ? 'Approved Admin Role' : 'Revoked Admin Role', "Updated user {$m[1]} to {$role}.", 'user');
  respond(200, ['ok' => true]);
}

if (preg_match('#^admin/requests/([^/]+)/reject$#', $route, $m) && $method === 'POST') {
  $auth = requireAuth($pdo);
  $actor = $auth['user'];
  requireMainAdmin($actor);
  $pdo->prepare('UPDATE admin_requests SET status = ?, reviewed_by_name = ?, reviewed_at = ? WHERE id = ?')
    ->execute(['rejected', $actor['name'], nowMysql(), $m[1]]);
  addLog($pdo, $actor, 'Declined Admin Request', "Declined request {$m[1]}.", 'admin_request');
  respond(200, ['ok' => true]);
}

// 16. Admin: Password Appeals
if ($route === 'admin/appeals' && $method === 'GET') {
  $auth = requireAuth($pdo);
  $actor = $auth['user'];
  requireAdmin($actor);
  $isMain = $actor['role'] === 'main_admin';
  $rows = $pdo->query('SELECT * FROM password_appeals ORDER BY created_at DESC')->fetchAll();
  respond(200, [
    'appeals' => array_map(fn($a) => [
      'id' => $a['id'],
      'userId' => $a['user_id'],
      'username' => $a['username'],
      'userName' => $a['user_name'],
      'userAvatar' => $a['user_avatar'],
      'rememberedOldPassword' => $a['remembered_old_password'],
      'requestedNewPassword' => $isMain ? $a['requested_new_password'] : '••••••••',
      'appealMessage' => $a['appeal_message'],
      'status' => $a['status'],
      'reviewedBy' => $a['reviewed_by'],
      'reviewedByName' => $a['reviewed_by_name'],
      'reviewNote' => $a['review_note'],
      'createdAt' => toIso($a['created_at']),
      'reviewedAt' => toIso($a['reviewed_at']),
    ], $rows),
  ]);
}

if (preg_match('#^admin/appeals/([^/]+)/resolve$#', $route, $m) && $method === 'POST') {
  $auth = requireAuth($pdo);
  $actor = $auth['user'];
  requireAdmin($actor);
  $decision = ($body['decision'] ?? '') === 'approve' ? 'approved' : 'rejected';
  $stmt = $pdo->prepare('SELECT * FROM password_appeals WHERE id = ?');
  $stmt->execute([$m[1]]);
  $apl = $stmt->fetch();
  if (!$apl) respond(404, ['error' => 'Appeal not found.']);

  $pdo->prepare('UPDATE password_appeals SET status = ?, reviewed_by = ?, reviewed_by_name = ?, reviewed_at = ? WHERE id = ?')
    ->execute([$decision, $actor['id'], $actor['name'], nowMysql(), $apl['id']]);
  if ($decision === 'approved') {
    $pdo->prepare('UPDATE users SET password = ? WHERE id = ?')->execute([$apl['requested_new_password'], $apl['user_id']]);
    addLog($pdo, $actor, 'Approved Password Appeal', "Reset password for {$apl['user_name']} (@{$apl['username']}).", 'appeal');
  } else {
    addLog($pdo, $actor, 'Rejected Password Appeal', "Rejected password appeal for {$apl['user_name']} (@{$apl['username']}).", 'appeal');
  }
  respond(200, ['ok' => true]);
}

// 17. Admin: Activity Log
if ($route === 'admin/logs' && $method === 'GET') {
  $auth = requireAuth($pdo);
  requireAdmin($auth['user']);
  $rows = $pdo->query('SELECT * FROM activity_logs ORDER BY created_at DESC LIMIT 300')->fetchAll();
  respond(200, [
    'logs' => array_map(fn($l) => [
      'id' => $l['id'],
      'actorId' => $l['actor_id'],
      'actorName' => $l['actor_name'],
      'actorUsername' => $l['actor_username'],
      'actorRole' => $l['actor_role'],
      'actorAvatar' => $l['actor_avatar'],
      'action' => $l['action'],
      'details' => $l['details'],
      'targetType' => $l['target_type'],
      'createdAt' => toIso($l['created_at']),
    ], $rows),
  ]);
}

respond(404, ['error' => 'Endpoint not found.']);
