<?php
declare(strict_types=1);
// git-review.anondns.net — Phase B: Login, PR-Uebersicht, Review-Knopf (GLM/DeepSeek).
// Ergebnis nur im Dashboard. Kein Merge, kein Deploy, kein Kommentar-Posten.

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
    $pdo->exec("CREATE TABLE IF NOT EXISTS jobs (
        id INTEGER PRIMARY KEY AUTOINCREMENT, repo TEXT, number INTEGER,
        head_sha TEXT, model TEXT, status TEXT, created_at TEXT,
        started_at TEXT, finished_at TEXT, error TEXT, result TEXT,
        verdict TEXT, duration_s REAL, tokens_in INTEGER, tokens_out INTEGER,
        cost_usd REAL)");
    $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS jobs_aktiv
        ON jobs(repo, number, head_sha, model)
        WHERE status IN ('wartet','laeuft')");
    return $pdo;
}
function optionenStandard(): array {
    return [
        'max_pro_tag' => 20,
        'max_pro_pr_und_tag' => 3,
        'max_dollar_pro_monat' => 5.00,
        'max_zeichen' => 60000,
    ];
}
function optionenPruefen(array $input): array {
    $optionen = [];
    foreach ([
        'max_pro_tag' => [0, 100],
        'max_pro_pr_und_tag' => [0, 20],
        'max_zeichen' => [1000, 120000],
    ] as $key => [$min, $max]) {
        $value = filter_var($input[$key] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => $min, 'max_range' => $max],
        ]);
        if ($value === false) {
            throw new InvalidArgumentException("Ungültiger Wert für $key.");
        }
        $optionen[$key] = $value;
    }
    $budget = $input['max_dollar_pro_monat'] ?? null;
    if (!is_numeric($budget) || (float)$budget < 0 || (float)$budget > 50) {
        throw new InvalidArgumentException('Ungültiger Wert für max_dollar_pro_monat.');
    }
    $optionen['max_dollar_pro_monat'] = round((float)$budget, 2);
    return $optionen;
}
function optionenLesen(PDO $pdo): array {
    $raw = $pdo->query("SELECT v FROM meta WHERE k='options'")->fetchColumn();
    if ($raw === false) { return optionenStandard(); }
    $saved = json_decode((string)$raw, true);
    if (!is_array($saved)) { return optionenStandard(); }
    try {
        return optionenPruefen(array_merge(optionenStandard(), $saved));
    } catch (InvalidArgumentException $e) {
        return optionenStandard();
    }
}
function optionenSpeichern(PDO $pdo, array $optionen): void {
    $pdo->prepare("INSERT INTO meta(k,v) VALUES('options',?)
        ON CONFLICT(k) DO UPDATE SET v=excluded.v")
        ->execute([json_encode($optionen, JSON_UNESCAPED_UNICODE)]);
}
function syncTokenOk(array $config): bool {
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    $token = str_starts_with($auth, 'Bearer ') ? substr($auth, 7)
        : (string)($_SERVER['HTTP_X_SYNC_TOKEN'] ?? '');
    return !empty($config['sync_hash'])
        && hash_equals($config['sync_hash'], hash('sha256', $token));
}
function berlin(?string $iso): string {
    if (!$iso) { return '—'; }
    return (new DateTime($iso))->setTimezone(new DateTimeZone('Europe/Berlin'))
        ->format('d.m.Y H:i') . ' Uhr';
}
function statusText(string $status): string {
    return ['wartet' => 'wartet', 'laeuft' => 'läuft', 'fertig' => 'fertig',
        'fehlgeschlagen' => 'fehlgeschlagen'][$status] ?? $status;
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
        . 'button:disabled{background:#333;color:#888;cursor:not-allowed}'
        . 'pre{white-space:pre-wrap;word-break:break-word;background:#141414;padding:12px;border-radius:8px}'
        . '</style></head><body>' . $body . '</body></html>';
}

// --- Import-Endpunkt fuer den Sync (Runner), Token-geschuetzt ---
if (($_GET['action'] ?? '') === 'import') {
    header('Content-Type: application/json');
    if (!syncTokenOk($config)) {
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


// --- Runner-Endpunkte: Auftrag abholen / Ergebnis melden, Token-geschuetzt ---
if (in_array($_GET['action'] ?? '', ['claim', 'job-result', 'runner-options'], true)) {
    header('Content-Type: application/json');
    if (!syncTokenOk($config)) {
        http_response_code(403); echo '{"ok":false,"error":"forbidden"}'; exit;
    }
    $pdo = db();
    if ($_GET['action'] === 'runner-options') {
        echo json_encode(['ok' => true, 'options' => optionenLesen($pdo)]);
        exit;
    }
    if ($_GET['action'] === 'claim') {
        $pdo->beginTransaction();
        $job = $pdo->query("SELECT * FROM jobs WHERE status='wartet'
            ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if ($job) {
            $pdo->prepare("UPDATE jobs SET status='laeuft', started_at=?
                WHERE id=? AND status='wartet'")->execute([gmdate('c'), $job['id']]);
            $job['status'] = 'laeuft';
        }
        $pdo->commit();
        echo json_encode(['ok' => true, 'job' => $job ?: null]);
        exit;
    }
    $payload = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($payload) || empty($payload['id'])) {
        http_response_code(400); echo '{"ok":false,"error":"bad payload"}'; exit;
    }
    $okJob = !empty($payload['ok']);
    $st = $pdo->prepare("UPDATE jobs SET status=?, finished_at=?, error=?,
        result=?, verdict=?, duration_s=?, tokens_in=?, tokens_out=?, cost_usd=?
        WHERE id=? AND status='laeuft'");
    $st->execute([$okJob ? 'fertig' : 'fehlgeschlagen', gmdate('c'),
        $okJob ? null : (string)($payload['error'] ?? 'unbekannter Fehler'),
        $okJob ? (string)($payload['result'] ?? '') : null,
        $okJob ? (string)($payload['verdict'] ?? '') : null,
        isset($payload['duration_s']) ? (float)$payload['duration_s'] : null,
        isset($payload['tokens_in']) ? (int)$payload['tokens_in'] : null,
        isset($payload['tokens_out']) ? (int)$payload['tokens_out'] : null,
        isset($payload['cost_usd']) ? (float)$payload['cost_usd'] : null,
        (int)$payload['id']]);
    if ($st->rowCount() !== 1) {
        http_response_code(409); echo '{"ok":false,"error":"job not running"}'; exit;
    }
    echo '{"ok":true}';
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

// --- Auftrag anlegen (Knopf), Login + CSRF ---
$pdo = db();
// Timeout-Recovery: laeuft ein Auftrag seit ueber 20 Minuten ohne
// Rueckmeldung, ist der Runner weg. Ehrlich als fehlgeschlagen markieren,
// statt ewig "laeuft" zu zeigen und den Knopf zu blockieren.
$pdo->prepare("UPDATE jobs SET status='fehlgeschlagen', finished_at=?,
    error='Timeout, Runner hat sich nicht zurückgemeldet'
    WHERE status='laeuft' AND started_at < ?")
    ->execute([gmdate('c'), gmdate('c', time() - 1200)]);
if (($_GET['action'] ?? '') === 'enqueue' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $repo = (string)($_POST['repo'] ?? '');
    $number = (int)($_POST['number'] ?? 0);
    $model = (string)($_POST['model'] ?? '');
    $msg = '';
    if (!csrfOk()) { $msg = 'Formular abgelaufen, bitte neu laden.'; }
    elseif (!in_array($model, ['glm', 'deepseek'], true)) { $msg = 'Unbekanntes Modell.'; }
    elseif ($model === 'deepseek' && $repo === 'zeit') {
        $msg = 'DeepSeek nicht für zeit: Kundencode geht nicht an DeepSeek.';
    } else {
        $st = $pdo->prepare('SELECT head_sha FROM prs WHERE repo=? AND number=?');
        $st->execute([$repo, $number]);
        $headSha = $st->fetchColumn();
        if (!$headSha) { $msg = 'PR nicht im aktuellen Stand.'; }
        else {
            try {
                $pdo->prepare("INSERT INTO jobs(repo, number, head_sha, model,
                    status, created_at) VALUES (?,?,?,?, 'wartet', ?)")
                    ->execute([$repo, $number, $headSha, $model, gmdate('c')]);
                $msg = strtoupper($model) . "-Review für $repo #$number wartet.";
            } catch (PDOException $e) {
                $msg = "Für $repo #$number läuft schon ein "
                    . strtoupper($model) . '-Auftrag für diesen Head.';
            }
        }
    }
    header('Location: ./?msg=' . urlencode($msg)); exit;
}


// --- Optionen: ein Topf fuer Auto-Reviewer und manuellen Knopf ---
if (($_GET['action'] ?? '') === 'options') {
    $fehler = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!csrfOk()) {
            $fehler = 'Formular abgelaufen, bitte neu laden.';
        } else {
            try {
                optionenSpeichern($pdo, optionenPruefen($_POST));
                header('Location: ./?action=options&msg=' . urlencode('Optionen gespeichert.'));
                exit;
            } catch (InvalidArgumentException $e) {
                $fehler = $e->getMessage();
            }
        }
    }
    $optionen = optionenLesen($pdo);
    $msg = (string)($_GET['msg'] ?? '');
    $feld = function (string $name, string $label, string $step = '1') use ($optionen): string {
        return '<p><label>' . h($label) . '<br><input type="number" name="' . h($name)
            . '" step="' . h($step) . '" value="' . h((string)$optionen[$name]) . '" required></label></p>';
    };
    $body = '<p><a href="./">← Übersicht</a></p><h1>Optionen</h1>'
        . '<div class="card"><p class="muted">Ein Topf: Auto-Reviewer und manueller Knopf '
        . 'laden diese Werte bei jedem Lauf. Bei Fehler gelten die Defaults '
        . '20 / 3 / 5 Dollar / 60.000 Zeichen.</p>'
        . ($msg ? '<p>' . h($msg) . '</p>' : '')
        . ($fehler ? '<p class="err">' . h($fehler) . '</p>' : '')
        . '<form method="post"><input type="hidden" name="csrf" value="' . h(csrf()) . '">'
        . $feld('max_pro_tag', 'Läufe pro Tag (0–100)')
        . $feld('max_pro_pr_und_tag', 'Läufe pro PR, Modell und Tag (0–20)')
        . $feld('max_dollar_pro_monat', 'Monatsbudget in Dollar (0–50)', '0.01')
        . $feld('max_zeichen', 'Diff-Länge in Zeichen (1.000–120.000)')
        . '<p><button>Speichern</button></p></form></div>';
    page('Optionen — git-review', $body);
    exit;
}

// --- Ergebnis-Detail ---
if (isset($_GET['job'])) {
    $st = $pdo->prepare('SELECT * FROM jobs WHERE id=?');
    $st->execute([(int)$_GET['job']]);
    $job = $st->fetch(PDO::FETCH_ASSOC);
    if (!$job) { page('Nicht gefunden', '<div class="card">Auftrag nicht gefunden. <a href="./">Zur Übersicht</a></div>'); exit; }
    $body = '<p><a href="./">← Übersicht</a></p><h1>' . h(strtoupper($job['model']))
        . '-Review ' . h($job['repo']) . ' #' . (int)$job['number'] . '</h1>'
        . '<div class="card"><p>Status: <strong>' . h(statusText($job['status'])) . '</strong>'
        . ' · Head ' . h(substr($job['head_sha'], 0, 7))
        . '<br>Angelegt ' . h(berlin($job['created_at']))
        . ' · Start ' . h(berlin($job['started_at']))
        . ' · Ende ' . h(berlin($job['finished_at'])) . '</p>';
    if ($job['status'] === 'fehlgeschlagen') {
        $body .= '<p class="err">Fehlgeschlagen: ' . h($job['error']) . '</p>';
    }
    if ($job['verdict']) { $body .= '<p><strong>' . h($job['verdict']) . '</strong></p>'; }
    $meta = [];
    if ($job['duration_s'] !== null) { $meta[] = 'Dauer ' . number_format((float)$job['duration_s'], 1, ',', '.') . ' s'; }
    if ($job['tokens_in'] !== null) { $meta[] = 'Tokens rein ' . (int)$job['tokens_in'] . ', raus ' . (int)$job['tokens_out']; }
    if ($job['cost_usd'] !== null) { $meta[] = 'Kosten ca. ' . number_format((float)$job['cost_usd'], 4, ',', '.') . ' $'; }
    if ($meta) { $body .= '<p class="muted">' . h(implode(' · ', $meta)) . '</p>'; }
    if ($job['result']) { $body .= '<pre>' . h($job['result']) . '</pre>'; }
    $body .= '</div>';
    page('Review-Ergebnis', $body);
    exit;
}

// --- Uebersicht ---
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
// Letzter Auftrag je PR+Modell
$jobs = [];
foreach ($pdo->query('SELECT * FROM jobs ORDER BY id') as $job) {
    $jobs[$job['repo'] . '#' . $job['number'] . ':' . $job['model']] = $job;
}

$body = '<div class="top"><h1>Offene Pull Requests</h1>'
    . '<form class="inline" method="post" action="?action=logout">'
    . '<input type="hidden" name="csrf" value="' . h(csrf()) . '">'
    . '<button>Abmelden</button></form></div>'
    . '<p><a href="./?action=options">Optionen: Limits für Auto und Knopf</a></p>'
    . '<p class="muted">Phase B: Review per Knopf, Ergebnis nur hier. Stand: '
    . h($synced ? berlin($synced) : 'noch kein Sync')
    . '</p>';
if (!empty($_GET['msg'])) { $body .= '<div class="card">' . h($_GET['msg']) . '</div>'; }
$body .= '<p class="row"><a class="chip" href="./">alle</a>';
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
        . ' · aktualisiert ' . h(berlin($pr['updated_at'])) . '</p>'
        . '<p class="row">';
    if (!$revs) { $body .= '<span class="chip">kein Review</span>'; }
    foreach ($revs as $r) {
        $name = preg_replace('/\[bot\]$/', '', (string)($r['name'] ?? '?'));
        $body .= '<span class="chip ' . (!empty($r['fresh']) ? 'fresh' : 'stale') . '">'
            . h($name) . ': ' . h($r['state'] ?? '') . ' · '
            . (!empty($r['fresh']) ? 'frisch' : 'veraltet') . '</span> ';
    }
    $body .= '</p>';
    // Review-Knoepfe + letzter Auftrag je Modell
    foreach (['glm' => 'GLM', 'deepseek' => 'DeepSeek'] as $model => $label) {
        $job = $jobs[$pr['repo'] . '#' . $pr['number'] . ':' . $model] ?? null;
        $aktiv = $job && in_array($job['status'], ['wartet', 'laeuft'], true)
            && $job['head_sha'] === $pr['head_sha'];
        $grund = '';
        if ($model === 'deepseek' && $pr['repo'] === 'zeit') {
            $grund = 'DeepSeek nicht für zeit (Kundencode)';
        } elseif ($aktiv) {
            $grund = 'Auftrag ' . statusText($job['status']);
        }
        $body .= '<p class="row"><form class="inline" method="post" action="?action=enqueue">'
            . '<input type="hidden" name="csrf" value="' . h(csrf()) . '">'
            . '<input type="hidden" name="repo" value="' . h($pr['repo']) . '">'
            . '<input type="hidden" name="number" value="' . (int)$pr['number'] . '">'
            . '<input type="hidden" name="model" value="' . h($model) . '">'
            . '<button' . ($grund ? ' disabled' : '') . '>' . h($label) . '-Review</button></form>';
        if ($grund) { $body .= ' <span class="muted">' . h($grund) . '</span>'; }
        if ($job) {
            $body .= ' <a href="?job=' . (int)$job['id'] . '">'
                . h($label) . ': ' . h(statusText($job['status']))
                . ($job['head_sha'] !== $pr['head_sha'] ? ' (alter Head)' : '')
                . ($job['verdict'] ? ' · ' . h($job['verdict']) : '')
                . ($job['status'] === 'fehlgeschlagen' ? ' · ' . h($job['error']) : '')
                . ' · ' . h(berlin($job['finished_at'] ?: $job['created_at'])) . '</a>';
        }
        $body .= '</p>';
    }
    $body .= '</div>';
}
page('Übersicht', $body);
