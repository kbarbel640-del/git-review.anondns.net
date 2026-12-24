<?php
declare(strict_types=1);
// git-review.anondns.net — Phase A: Login + PR-Uebersicht, nur lesend.
// Kein Merge, kein Deploy, kein Kommentar-Posten. Stand 24.12.2026.

$base = __DIR__;
$dataDir = $base . '/data';
if (!is_dir($dataDir)) { mkdir($dataDir, 0700, true); }
if (!is_dir($dataDir . '/sessions')) { mkdir($dataDir . '/sessions', 0700, true); }
session_save_path($dataDir . '/sessions');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax',
    'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')]);
session_start();
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

$configFile = $base . '/config.php';
$config = is_file($configFile) ? require $configFile : [];
$adminFile = $dataDir . '/admin.json';
$admin = is_file($adminFile) ? json_decode((string)file_get_contents($adminFile), true) : null;

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function csrf(): string {
    if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(16)); }
    return $_SESSION['csrf'];
}
function csrfOk(): bool {
    return isset($_POST['csrf'], $_SESSION['csrf'])
        && hash_equals($_SESSION['csrf'], (string)$_POST['csrf']);
}
function db(): PDO {
    global $dataDir;
    $pdo = new PDO('sqlite:' . $dataDir . '/dashboard.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("CREATE TABLE IF NOT EXISTS prs (
        repo TEXT, number INTEGER, title TEXT, url TEXT, draft INTEGER,
        head_sha TEXT, head_ref TEXT, base_ref TEXT, author TEXT,
        created_at TEXT, updated_at TEXT, reviewers TEXT,
        PRIMARY KEY (repo, number))");
    $pdo->exec("CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT)");
    return $pdo;
}
function page(string $title, string $body): void {
    echo '<!doctype html><html lang="de"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . h($title) . ' — git-review</title><style>'
        . 'body{font-family:system-ui,sans-serif;background:#111;color:#eee;margin:0;padding:16px}'
        . 'a{color:#7cc4ff}input,button{font-size:16px;padding:10px;border-radius:8px;border:1px solid #444;background:#1c1c1c;color:#eee}'
        . 'button{background:#24507a;cursor:pointer}.card{background:#1a1a1a;border:1px solid #333;border-radius:12px;padding:16px;margin:12px 0}'
        . '.row{display:flex;flex-wrap:wrap;gap:8px;align-items:baseline}.muted{color:#999;font-size:14px}'
        . '.chip{border:1px solid #444;border-radius:999px;padding:2px 10px;font-size:13px}'
        . '.fresh{border-color:#2e7d32;color:#9be29b}.stale{border-color:#b58900;color:#ffd76a}'
        . '.err{color:#ff9b9b}.top{display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap}'
        . 'form.inline{display:inline}label{display:block;margin:12px 0 4px}'
        . '</style></head><body>' . $body . '</body></html>';
}

// --- Import-Endpunkt fuer den Sync (Runner), Token-geschuetzt ---
if (($_GET['action'] ?? '') === 'import') {
    header('Content-Type: application/json');
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    $token = str_starts_with($auth, 'Bearer ') ? substr($auth, 7)
        : (string)($_SERVER['HTTP_X_SYNC_TOKEN'] ?? '');
    if (empty($config['sync_hash']) || !hash_equals($config['sync_hash'], hash('sha256', $token))) {
        http_response_code(403); echo '{"ok":false,"error":"forbidden"}'; exit;
    }
    $payload = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($payload) || !isset($payload['prs']) || !is_array($payload['prs'])) {
        http_response_code(400); echo '{"ok":false,"error":"bad payload"}'; exit;
    }
    $pdo = db();
    $pdo->beginTransaction();
    $pdo->exec('DELETE FROM prs');
    $st = $pdo->prepare('INSERT INTO prs VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
    foreach ($payload['prs'] as $pr) {
        $st->execute([(string)($pr['repo'] ?? ''), (int)($pr['number'] ?? 0),
            (string)($pr['title'] ?? ''), (string)($pr['url'] ?? ''),
            !empty($pr['draft']) ? 1 : 0, (string)($pr['head_sha'] ?? ''),
            (string)($pr['head_ref'] ?? ''), (string)($pr['base_ref'] ?? ''),
            (string)($pr['author'] ?? ''), (string)($pr['created_at'] ?? ''),
            (string)($pr['updated_at'] ?? ''),
            json_encode($pr['reviewers'] ?? [], JSON_UNESCAPED_UNICODE)]);
    }
    $pdo->prepare("INSERT INTO meta(k,v) VALUES('synced_at',?)
        ON CONFLICT(k) DO UPDATE SET v=excluded.v")->execute([gmdate('c')]);
    $pdo->commit();
    echo json_encode(['ok' => true, 'count' => count($payload['prs'])]);
    exit;
}

// --- Ersteinrichtung: einmaliger Setup-Code, danach gesperrt ---
if (!$admin) {
    $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $code = (string)($_POST['code'] ?? '');
        $pw = (string)($_POST['password'] ?? '');
        $pw2 = (string)($_POST['password2'] ?? '');
        if (!csrfOk()) { $err = 'Formular abgelaufen, bitte neu laden.'; }
        elseif (empty($config['setup_hash']) || time() > (int)($config['setup_expires'] ?? 0)
            || !hash_equals($config['setup_hash'], hash('sha256', $code))) {
            $err = 'Setup-Code falsch oder abgelaufen.';
        } elseif (strlen($pw) < 10) { $err = 'Passwort mindestens 10 Zeichen.'; }
        elseif ($pw !== $pw2) { $err = 'Passwörter stimmen nicht überein.'; }
        else {
            file_put_contents($adminFile, json_encode(
                ['hash' => password_hash($pw, PASSWORD_DEFAULT), 'created' => gmdate('c')]),
                LOCK_EX);
            $_SESSION['admin'] = true;
            header('Location: ./'); exit;
        }
    }
    page('Einrichtung', '<h1>git-review einrichten</h1><div class="card">'
        . ($err ? '<p class="err">' . h($err) . '</p>' : '')
        . '<p>Einmaliger Setup-Code eingeben und eigenes Passwort setzen. '
        . 'Danach ist die Einrichtung gesperrt.</p>'
        . '<form method="post"><input type="hidden" name="csrf" value="' . h(csrf()) . '">'
        . '<label>Setup-Code</label><input name="code" autocomplete="one-time-code" required>'
        . '<label>Neues Passwort (mind. 10 Zeichen)</label>'
        . '<input type="password" name="password" autocomplete="new-password" required>'
        . '<label>Passwort wiederholen</label>'
        . '<input type="password" name="password2" autocomplete="new-password" required>'
        . '<p><button>Passwort setzen und einloggen</button></p></form></div>');
    exit;
}

// --- Login / Logout ---
if (($_GET['action'] ?? '') === 'logout' && $_SERVER['REQUEST_METHOD'] === 'POST' && csrfOk()) {
    session_destroy(); header('Location: ./'); exit;
}
if (empty($_SESSION['admin'])) {
    $err = '';
    $lockFile = $dataDir . '/login-' . hash('sha256', $_SERVER['REMOTE_ADDR'] ?? '') . '.json';
    $lock = is_file($lockFile) ? json_decode((string)file_get_contents($lockFile), true) : ['n' => 0, 'until' => 0];
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!csrfOk()) { $err = 'Formular abgelaufen, bitte neu laden.'; }
        elseif (time() < (int)($lock['until'] ?? 0)) { $err = 'Zu viele Fehlversuche, kurz warten.'; }
        elseif (password_verify((string)($_POST['password'] ?? ''), $admin['hash'])) {
            @unlink($lockFile);
            session_regenerate_id(true);
            $_SESSION['admin'] = true;
            header('Location: ./'); exit;
        } else {
            $lock['n'] = (int)($lock['n'] ?? 0) + 1;
            if ($lock['n'] >= 8) { $lock['until'] = time() + 900; $lock['n'] = 0; }
            file_put_contents($lockFile, json_encode($lock), LOCK_EX);
            $err = 'Passwort falsch.';
        }
    }
    page('Login', '<h1>git-review</h1><div class="card">'
        . ($err ? '<p class="err">' . h($err) . '</p>' : '')
        . '<form method="post"><input type="hidden" name="csrf" value="' . h(csrf()) . '">'
        . '<label>Passwort</label><input type="password" name="password" '
        . 'autocomplete="current-password" required autofocus>'
        . '<p><button>Einloggen</button></p></form></div>');
    exit;
}

// --- Uebersicht, nur lesend ---
$pdo = db();
$repoFilter = (string)($_GET['repo'] ?? '');
$q = trim((string)($_GET['q'] ?? ''));
$sql = 'SELECT * FROM prs WHERE 1=1';
$args = [];
if ($repoFilter !== '') { $sql .= ' AND repo = ?'; $args[] = $repoFilter; }
if ($q !== '') { $sql .= ' AND (title LIKE ? OR repo LIKE ?)'; $args[] = "%$q%"; $args[] = "%$q%"; }
$sql .= ' ORDER BY repo, number DESC';
$st = $pdo->prepare($sql); $st->execute($args);
$prs = $st->fetchAll(PDO::FETCH_ASSOC);
$counts = $pdo->query('SELECT repo, COUNT(*) c FROM prs GROUP BY repo ORDER BY repo')
    ->fetchAll(PDO::FETCH_ASSOC);
$synced = $pdo->query("SELECT v FROM meta WHERE k='synced_at'")->fetchColumn();

$body = '<div class="top"><h1>Offene Pull Requests</h1>'
    . '<form class="inline" method="post" action="?action=logout">'
    . '<input type="hidden" name="csrf" value="' . h(csrf()) . '">'
    . '<button>Abmelden</button></form></div>'
    . '<p class="muted">Nur lesend, Phase A. Stand: '
    . h($synced ? (new DateTime($synced))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('d.m.Y H:i') . ' Uhr' : 'noch kein Sync')
    . '</p><p class="row"><a class="chip" href="./">alle</a>';
foreach ($counts as $c) {
    $body .= ' <a class="chip" href="?repo=' . h(urlencode($c['repo'])) . '">'
        . h($c['repo']) . ' · ' . (int)$c['c'] . '</a>';
}
$body .= '</p><form method="get"><input name="q" placeholder="Suchen" value="' . h($q) . '"> '
    . '<button>Suchen</button></form>';

if (!$prs) { $body .= '<div class="card">Keine offenen PRs im aktuellen Stand.</div>'; }
foreach ($prs as $pr) {
    $revs = json_decode($pr['reviewers'], true) ?: [];
    $body .= '<div class="card"><div class="row"><strong>' . h($pr['repo'])
        . ' #' . (int)$pr['number'] . '</strong>'
        . ($pr['draft'] ? ' <span class="chip">Entwurf</span>' : '')
        . ' <a href="' . h($pr['url']) . '" target="_blank" rel="noopener">'
        . h($pr['title']) . '</a></div>'
        . '<p class="muted">Head ' . h(substr($pr['head_sha'], 0, 7)) . ' · '
        . h($pr['head_ref']) . ' → ' . h($pr['base_ref']) . ' · von ' . h($pr['author'])
        . ' · aktualisiert ' . h((new DateTime($pr['updated_at']))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('d.m.Y H:i')) . '</p>'
        . '<p class="row">';
    if (!$revs) { $body .= '<span class="chip">kein Review</span>'; }
    foreach ($revs as $r) {
        $name = preg_replace('/\[bot\]$/', '', (string)($r['name'] ?? '?'));
        $body .= '<span class="chip ' . (!empty($r['fresh']) ? 'fresh' : 'stale') . '">'
            . h($name) . ': ' . h($r['state'] ?? '') . ' · '
            . (!empty($r['fresh']) ? 'frisch' : 'veraltet') . '</span> ';
    }
    $body .= '</p></div>';
}
page('Übersicht', $body);
