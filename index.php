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
function kurz(?string $text, int $max = 90): string {
    $text = (string)$text;
    // Markdown-Reste aus Modellantworten entfernen, Auszug bleibt lesbar.
    $text = preg_replace('/\[([^\]]+)\]\([^)]*\)/', '$1', $text);
    $text = str_replace(['`', '**', '__'], '', $text);
    $text = preg_replace('/(^|\s)#{1,6}\s+/', '$1', $text);
    $text = preg_replace('/(^|\s)[>*-]\s+/', '$1', $text);
    $text = trim(preg_replace('/\s+/', ' ', $text));
    if (mb_strlen($text) <= $max) { return $text; }
    $teil = mb_substr($text, 0, $max);
    $grenze = mb_strrpos($teil, ' ');
    if ($grenze !== false && $grenze > 30) { $teil = mb_substr($teil, 0, $grenze); }
    return rtrim($teil, " ,.;:") . ' …';
}
function fehlerKurz(?string $text): string {
    $text = kurz($text, 160);
    // Sperr-Grund: technische Kette mit zweiter Zeitangabe auf den Kern bringen.
    if (str_contains($text, 'gesperrt')) {
        $grund = '';
        if (preg_match('/: ([^:]{3,40})\s*…?$/', $text, $m)) { $grund = trim($m[1]); }
        return 'Modell gesperrt' . ($grund !== '' ? ' (' . $grund . ')' : '');
    }
    // Zeitangaben und Repo-Pfade aus der Kurzform nehmen, Details stehen
    // vollstaendig auf der Ergebnis-Seite.
    $text = preg_replace('/\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}( Uhr)?/', '', $text);
    $text = preg_replace('/Fehler bei \S+:\s*/', '', $text);
    $text = trim(preg_replace('/\s+/', ' ', $text), " :·");
    return kurz($text, 70);
}
function centText(float $usd): string {
    $cent = $usd * 100;
    $stellen = $cent > 0 && $cent < 1 ? 2 : 0;
    return 'ca. ' . number_format($cent, $stellen, ',', '.') . ' Cent';
}
function reviewStatusText(string $state): string {
    return ['APPROVED' => 'freigegeben', 'CHANGES_REQUESTED' => 'Änderungen gewünscht',
        'COMMENTED' => 'kommentiert', 'DISMISSED' => 'verworfen',
        'PENDING' => 'offen'][$state] ?? $state;
}
function page(string $title, string $body): void {
    $hud = <<<'HUD'

*{box-sizing:border-box}body{--c:#66f6ff;--a:#ffbf65;--mut:#9baec1;--line:#253848;background:#060c14;color:#eaf6ff;margin:0;font:16px/1.5 system-ui,sans-serif;color-scheme:dark}body.v{--c:#c7a0ff}header,nav,.row,.spread{display:flex;align-items:center;gap:14px}.spread,header{justify-content:space-between}header{height:74px;border-bottom:1px solid var(--line);padding:0 4vw;background:#09121d}strong{letter-spacing:.13em}svg{vertical-align:middle}small,.tag,code,button,select{font:14px/1.5 monospace}small,code,.mut{color:var(--mut)}button,select,input{font-size:14px;background:#0d1b28;color:inherit;border:1px solid #304658;border-radius:4px;padding:10px 14px;cursor:pointer;min-height:44px}button:hover,select:hover,:focus-visible{outline:1px solid var(--c)}button:disabled{opacity:.62;cursor:default;outline:none}main{max-width:1510px;width:92%;margin:auto;padding-bottom:50px}.cyan,.tag{color:var(--c)}.amber{color:var(--a)}.red{color:#ff8790}.green{color:#70edbd}.tag{letter-spacing:.12em;font-size:13px;text-transform:uppercase}.hero{padding:36px 0 26px;display:flex;justify-content:space-between;align-items:end;gap:14px;flex-wrap:wrap}h1,h2,h3,p{margin:0}h1{font-size:clamp(32px,3vw,48px);letter-spacing:-.05em;line-height:1.3}.totals{display:flex;gap:28px}.totals b{font:26px monospace;display:block}.workspace{display:grid;grid-template-columns:34% 1fr;gap:20px;align-items:start}.review,aside,dialog{background:#0b1521;border:1px solid var(--line);border-radius:6px;min-width:0}aside{overflow:hidden}.pad{padding:22px}.controls{padding:16px;display:grid;gap:12px}input[type=search]{width:100%;background:#070f18;cursor:text}nav{gap:4px}nav button{flex:1;padding:6px;border:0;background:transparent;color:var(--mut)}nav button[aria-pressed=true]{background:#163041;color:var(--c)}.pr{display:block;width:100%;border:0;border-top:1px solid var(--line);border-radius:0;text-align:left;background:transparent;padding:17px 20px;font-family:inherit}.pr[aria-current=true]{background:linear-gradient(95deg,color-mix(in srgb,var(--c) 12%,#09121e),#0b1722);box-shadow:inset 3px 0 var(--c)}.pr b{display:block;margin-top:7px;font-size:16px;font-weight:550}.pr:hover{background:#122535;outline-offset:-2px}.pr small{font-size:13px}.spread{flex-wrap:wrap}.feature{background:radial-gradient(ellipse at 68% 80%,#10304588,transparent 65%),linear-gradient(90deg,#17293b55 1px,transparent 1px),linear-gradient(#17293b55 1px,transparent 1px);background-size:auto,28px 28px,28px 28px;border-top:2px solid var(--c);border-radius:5px 5px 0 0}.feature h2{font-size:clamp(23px,2vw,34px);letter-spacing:-.035em;margin:10px 0}.diagram{width:100%;display:block;margin:18px auto 0;max-height:184px}.models{display:grid;grid-template-columns:1fr 1fr;border-block:1px solid var(--line)}.models>div+div{border-left:1px solid var(--line)}.models button{width:100%;margin-top:12px}.models p{font-size:15px;min-height:50px;margin:12px 0 0;color:#bdcddd}.action{color:var(--c);border-color:color-mix(in srgb,var(--c) 48%,#101924);background:color-mix(in srgb,var(--c) 7%,#07111b)}summary{cursor:pointer;padding:12px 0}details{border-top:1px solid var(--line)}details p{padding:0 0 16px;color:#c3d3de}h3{font-size:18px}.logs h3{margin-bottom:14px}dialog{width:min(460px,94%);color:inherit;padding:26px}dialog::backdrop{background:#030912cc}dialog p{margin:16px 0}dialog button{width:100%}#msg{padding:12px 18px;background:#221d18;color:#ffd392;border-left:3px solid var(--a);margin:0 0 20px;font-size:15px}.demo{border:1px dashed #536779;padding:4px 9px}.logo{color:var(--c);filter:drop-shadow(0 0 7px #49ddef55)}.toplink{border:0;background:none;color:var(--mut)}.path{stroke-dasharray:6 17;animation:flow 3s linear infinite}@keyframes flow{to{stroke-dashoffset:-92}}@media(prefers-reduced-motion:reduce){.path{animation:none}}@media(max-width:1000px){.workspace{grid-template-columns:38% 1fr}.pad{padding:16px}.totals{gap:16px}.models{grid-template-columns:1fr}.models>div+div{border:0;border-top:1px solid var(--line)}}@media(max-width:760px){.workspace{display:flex;flex-direction:column}.workspace>*{width:100%}#list{max-height:212px;overflow:auto}.hero{padding:20px 0}.totals{justify-content:space-between;width:100%}header{height:auto;flex-wrap:wrap;padding:12px 4vw;gap:8px}header .row{gap:8px}header strong{font-size:14px}.tag,small,code{font-size:12px}.diagram{margin-top:8px}.pr{padding:12px 16px}select{max-width:145px}.models p{min-height:0}main{width:94%}.controls{padding:10px}.totals b{font-size:21px}}

[hidden]{display:none!important}body{padding:0}.wrap{max-width:1510px;margin:26px auto 0}a,a.optionslink{color:var(--c)}.top,.row{flex-wrap:wrap}.top{margin:0 0 16px}.card,.savebar,pre{background:var(--panel,#0b1521);border-color:var(--line);border-radius:5px}.card{max-width:100%;overflow-wrap:anywhere}.review{padding:0;margin:0;overflow:hidden}.feature>.row:first-child{justify-content:space-between}.feature strong{font:15px monospace;color:var(--c)}.feature a{width:100%;color:#eaf6ff;font-size:clamp(22px,2vw,32px);font-weight:bold;line-height:1.24;letter-spacing:-.03em}.chip{background:#101f2c;border:1px solid #304658;border-radius:4px;padding:6px 10px}.chip.aktiv{color:var(--c);background:#173243;border-color:var(--c)}.chip.fresh{color:#70edbd}.chip.stale{color:var(--a)}.meta,.legend,.muted,label{color:#adbed1}.models{margin:0;gap:0}.model{padding:20px}.models button:not(:disabled),button.secondary{color:var(--c);background:#112635;border-color:#376374}.models button:disabled{background:#16222b;color:#b6c8d6}.status,.keep{white-space:normal}.banner,.banner.warn{background:#142733;border:0;border-left:3px solid var(--c);border-radius:0}.banner.warn{background:#271e14;border-color:var(--a)}.workspace{margin-top:20px}#detail{min-width:0}#list{max-height:65vh;overflow:auto}aside{position:sticky;top:10px}.totals{display:flex;gap:18px}.totals b{font-size:20px}.totals small{font-size:13px}.top .row{gap:10px}input{max-width:100%}input[type=password]{width:min(380px,100%)}.feature .row{gap:8px}.wrap:not(:has(.top)){max-width:980px}.wrap:has(input[type=password]){max-width:460px;margin-top:10vh}.wrap h1{overflow-wrap:anywhere}.wrap .row{overflow-wrap:anywhere}.controls nav{flex-wrap:wrap}.controls input{min-width:0}.controls{grid-template-columns:minmax(0,1fr)}@media(max-width:760px){aside{position:static}#list{max-height:210px}.top a.optionslink{white-space:normal}.totals{gap:16px}.feature,.model{padding:14px}.top .row{flex-wrap:wrap}.wrap{margin-top:16px}}
.controls nav{display:grid;grid-template-columns:1fr 1fr 1.65fr;gap:2px}.controls nav button{min-width:0;padding:6px 2px;font-size:13px}.headmeta+.row,.banner+.row{margin:14px 0 10px}.feature .meta{margin:6px 0 10px}.model strong,.feature strong{letter-spacing:normal}.model button{margin:10px 0}.model form:after{content:"Neuer Lauf kann Kosten auslösen";font-size:13px;color:var(--mut)}.model form:has(button:disabled):after{display:none}.wrap .top .optionslink{border-radius:4px;padding:8px 12px}.wrap .top .optionslink:hover{background:#193046}.controls input::placeholder{color:#99abbc}.workspace aside{max-height:calc(100vh - 20px);display:flex;flex-direction:column}.workspace aside #list{min-height:0}.wrap .chip{overflow-wrap:anywhere;white-space:normal}.wrap .top button{min-width:0}.review .feature a{overflow-wrap:anywhere}.review .model button{min-width:0}.wrap .totals{gap:22px}
HUD;
    $script = <<<'SCRIPT'

const $=id=>document.getElementById(id);
const theme=$('theme');
function applyTheme(){document.body.classList.toggle('v',theme.selectedIndex===1)}
try{theme.selectedIndex=localStorage.getItem('git-review-theme')==='v'?1:0}catch{}
applyTheme();
theme.onchange=()=>{applyTheme();try{localStorage.setItem('git-review-theme',theme.selectedIndex?'v':'i')}catch{}};
const active=s=>['Wartet','Läuft'].includes(s),tone=s=>s==='Fertig'?'green':s==='Fehler'?'red':s==='Läuft'?'cyan':s==='Wartet'||s==='Veraltet'?'amber':'mut';
function graph(d){return '<svg class=diagram viewBox="0 0 640 158" role=img aria-label="Commit verzweigt zu GLM und DeepSeek"><defs><filter id=g x="-100%" y="-100%" width="300%" height="300%"><feGaussianBlur stdDeviation="5"/></filter></defs><g stroke="var(--c)" fill="none"><path d="M40 79H220" stroke-width="2"/>'+[0,1].map(i=>{let y=i?125:33,s=d[5+i],p='M220 79 H258 L304 '+y+' H465';return '<g class="'+tone(s)+'" stroke="currentColor"><path d="'+p+'" opacity=".5" stroke-width="2"/>'+(active(s)?'<path class=path d="'+p+'" stroke-width="3"/>':'')+'<circle cx="465" cy="'+y+'" r="11" fill="currentColor" filter="url(#g)" opacity=".55"/><circle cx="465" cy="'+y+'" r="6" fill="currentColor"/><text x="487" y="'+(y+6)+'" fill="currentColor" stroke="none" font-family="monospace" font-size="18">'+(i?'DeepSeek':'GLM')+'</text></g>'}).join('')+'<circle cx="40" cy="79" r="6" fill="#091525"/><circle cx="130" cy="79" r="6" fill="#091525"/><circle cx="220" cy="79" r="24" opacity=".3"/><circle cx="220" cy="79" r="15" fill="var(--c)" filter="url(#g)"/><circle cx="220" cy="79" r="8" fill="#edffff"/><text x="198" y="126" font-family="monospace" font-size="17" stroke="none" fill="var(--c)">HEAD</text></g></svg>'}

const cards=[...document.querySelectorAll('.review')];
if(cards.length){
 const shell=document.createElement('div');
 shell.className='workspace';
 shell.innerHTML='<aside><div class="controls"><input type="search" aria-label="PR-Liste filtern" placeholder="Repository, Titel oder #Nummer"><nav><button>Alle</button><button>Aktiv</button><button>Prüfbedarf</button></nav></div><div id="list"></div></aside><div id="detail"></div>';
 const totals=document.createElement('div');totals.className='totals';
 const entries=cards.map((card,i)=>{
  const key=card.querySelector('strong').textContent,title=card.querySelector('a').textContent;
  const states=[...card.querySelectorAll('.model')].map(m=>m.dataset.state);
  const state=states.find(active)||states.find(s=>['Fehler','Veraltet'].includes(s))||states.find(s=>s==='Offen')||'Fertig';
  const btn=document.createElement('button');btn.className='pr';btn.innerHTML='<span class="spread"><code></code><small></small></span><b></b>';
  btn.querySelector('code').textContent=key;btn.querySelector('b').textContent=title;
  const label=btn.querySelector('small');label.textContent=state;label.className=tone(state);
  btn.onclick=()=>{chosen=i;render();if(innerWidth<=760)card.scrollIntoView({block:'start'})};
  card.querySelector('.feature').insertAdjacentHTML('beforeend',graph({5:states[0],6:states[1]}));
  shell.querySelector('#list').append(btn);
  return {key,card,btn,search:(key+' '+title).toLowerCase(),state,i};
 });
 cards[0].before(shell);
 const msg=new URLSearchParams(location.search).get('msg')||'';
 let chosen=entries.find(e=>msg.includes(' '+e.key+' '))?.i??0,mode=0;
 const input=shell.querySelector('input'),filters=[...shell.querySelectorAll('nav button')];
 const empty=document.createElement('p');empty.className='pad';empty.textContent='Keine Treffer. Suche oder Filter ändern.';shell.querySelector('#detail').append(empty,...cards);
 function render(){
  const visible=entries.filter(e=>e.search.includes(input.value.trim().toLowerCase())&&(!mode||(mode===1?active(e.state):['Fehler','Veraltet','Offen'].includes(e.state))));
  if(!visible.some(e=>e.i===chosen))chosen=visible[0]?.i;
  empty.hidden=visible.length>0;
  entries.forEach(e=>{e.btn.hidden=!visible.includes(e);e.btn.setAttribute('aria-current',String(e.i===chosen));e.card.hidden=e.i!==chosen});
  filters.forEach((b,i)=>b.setAttribute('aria-pressed',String(mode===i)));
 }
 filters.forEach((b,i)=>b.onclick=()=>{mode=i;render()});input.oninput=render;
 totals.innerHTML=[['PRs',entries.length],['Aktiv',entries.filter(e=>active(e.state)).length],['Geprüft',entries.filter(e=>e.state==='Fertig').length]].map(([k,n])=>'<div><b>'+n+'</b><small>'+k+'</small></div>').join('');
 document.querySelector('.top h1').after(totals);
 if(!new URLSearchParams(location.search).has('q'))document.querySelector('.serversearch').hidden=true;
 render();if(chosen>0){const list=shell.querySelector('#list');list.scrollTop=entries[chosen].btn.offsetTop-entries[0].btn.offsetTop;}
}

SCRIPT;
    echo '<!doctype html><html lang="de"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . h($title) . ' — git-review</title><style>'
        . '*{box-sizing:border-box}'
        . 'body{font-family:system-ui,sans-serif;background:#111;color:#eee;margin:0;padding:20px 16px 32px;line-height:1.45}'
        . '.wrap{max-width:980px;margin:0 auto}'
        . 'h1{font-size:22px;margin:0 0 6px}h2{font-size:16px;margin:0 0 8px}'
        . 'a{color:#7cc4ff;text-decoration:none}a:hover{text-decoration:underline}'
        . 'a.quiet{color:#a8c8e8;font-size:14px;white-space:nowrap}'
        . 'input,button{font-size:15px;padding:8px 12px;border-radius:8px;border:1px solid #444;background:#1c1c1c;color:#eee}'
        . 'button{background:#24507a;cursor:pointer;min-width:148px}'
        . 'button:hover:not(:disabled){background:#2d639a}'
        . 'button.secondary{background:#222;color:#c9c9c9;border-color:#3a3a3a;min-width:0}'
        . 'button.secondary:hover{background:#2b2b2b}'
        . 'button:disabled{background:#2c2c2c;color:#888;cursor:not-allowed}'
        . '.card{background:#1a1a1a;border:1px solid #333;border-radius:12px;padding:14px 16px;margin:10px 0}'
        . '.row{display:flex;flex-wrap:wrap;gap:8px;align-items:center}'
        . '.muted{color:#b5b5b5;font-size:14px}.meta{color:#bdbdbd;font-size:14px;margin:4px 0 8px}'
        . '.chip{border:1px solid #4a4a4a;border-radius:999px;padding:3px 11px;font-size:13.5px;color:#ddd}'
        . 'a.chip:hover{border-color:#7cc4ff;text-decoration:none}'
        . '.chip.aktiv{background:#24507a;border-color:#24507a;color:#fff}'
        . '.fresh{border-color:#2e7d32;color:#9be29b}.stale{border-color:#b58900;color:#ffd76a}'
        . '.legend{color:#9a9a9a;font-size:13px;margin:2px 0 0}'
        . '.err{color:#ff9b9b}.top{display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap}'
        . '.top button{min-width:0}'
        . 'form.inline{display:inline}label{display:block;margin:0 0 4px;color:#ddd}'
        . '.banner{background:#17301c;border:1px solid #2e7d32;border-radius:10px;padding:10px 14px;margin:10px 0}'
        . '.banner.warn{background:#33270f;border-color:#b58900}'
        . '.models{display:grid;grid-template-columns:1fr 1fr;gap:10px 20px;margin-top:10px}'
        . '@media (max-width:640px){.models{grid-template-columns:1fr}}'
        . '.model{min-width:0}.model form{display:block}.model button{width:100%}'
        . '.model .grund{display:block;margin-top:5px;font-size:13.5px}'
        . '.status{display:block;font-size:14px;color:#ccc;border-left:3px solid #555;padding-left:10px;margin-top:7px;overflow-wrap:break-word}'
        . '.keep{white-space:nowrap}'
        . '.headmeta{margin:2px 0 0}.headmeta .zeile{display:block;margin-top:3px}'
        . 'a.optionslink{border:1px solid #2d639a;border-radius:999px;padding:4px 13px;color:#a8d4ff;white-space:nowrap}'
        . 'a.optionslink:hover{background:#24507a;color:#fff;text-decoration:none}'
        . '.status strong{color:#eee}.status.ok{border-left-color:#2e7d32}'
        . '.status.bad{border-left-color:#c0392b}.status.bad strong{color:#ffb3b3}'
        . '.status.aktiv{border-left-color:#b58900}'
        . '.grid{display:grid;grid-template-columns:repeat(4,1fr);gap:12px 20px;align-items:stretch}'
        . '@media (max-width:760px){.grid{grid-template-columns:repeat(2,1fr)}}'
        . '@media (max-width:460px){.grid{grid-template-columns:1fr}}'
        . '.feld{display:flex;flex-direction:column}.feld label{flex:1}'
        . '.grid input[type=number]{width:100%}'
        . '.stats{display:flex;flex-wrap:wrap;gap:8px 22px;margin:0 0 4px}'
        . '.stats b{font-size:17px;color:#fff}.stats span{color:#b5b5b5;font-size:13.5px;display:block}'
        . '.savebar{position:sticky;bottom:0;background:#1a1a1a;padding:12px 0 4px;margin-top:14px;border-top:1px solid #333}'
        . 'pre{white-space:pre-wrap;word-break:break-word;background:#141414;padding:12px;border-radius:8px}'
        . $hud . '</style></head><body><header><div class=row><svg class=logo width=36 height=38 viewBox="0 0 36 38" fill=none stroke=currentColor stroke-width=2.7><path d="M3 10 18 2 33 10V28L18 36 3 28Z M13 11V27M13 21Q24 21 24 11"/><circle cx=13 cy=11 r=2/><circle cx=24 cy=11 r=2/><circle cx=13 cy=27 r=2/></svg><strong>GIT REVIEW</strong></div><div class=row><select aria-label=Design id=theme><option>Ion Command</option><option>Neural Flux</option></select></div></header><main class="wrap">' . $body . '</main><script>' . $script . '</script></body></html>';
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
    // Verbrauch aus den vorhandenen Auftraegen, keine neuen Endpunkte.
    $heute = (new DateTime('now', new DateTimeZone('Europe/Berlin')))->format('Y-m-d');
    $monat = substr($heute, 0, 7);
    $laeufeHeute = 0; $kostenMonat = 0.0; $offen = 0;
    foreach ($pdo->query('SELECT created_at, finished_at, status, cost_usd FROM jobs') as $j) {
        $tag = (new DateTime($j['created_at']))
            ->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d');
        if ($tag === $heute) { $laeufeHeute++; }
        if (substr($tag, 0, 7) === $monat && $j['cost_usd'] !== null) {
            $kostenMonat += (float)$j['cost_usd'];
        }
        if (in_array($j['status'], ['wartet', 'laeuft'], true)) { $offen++; }
    }
    $feld = function (string $name, string $label, string $step = '1') use ($optionen): string {
        return '<div class="feld"><label for="f-' . h($name) . '">' . h($label) . '</label>'
            . '<input type="number" id="f-' . h($name) . '" name="' . h($name)
            . '" step="' . h($step) . '" value="' . h((string)$optionen[$name]) . '" required></div>';
    };
    $body = '<p><a href="./">← Übersicht</a></p><h1>Optionen</h1>'
        . '<p class="muted">Ein Topf: Auto-Reviewer und manueller Knopf laden diese Werte '
        . 'bei jedem Lauf. Bei Fehler gelten die Defaults 20 / 3 / 5 Dollar / 60.000 Zeichen.</p>'
        . ($msg ? '<div class="banner">' . h($msg) . '</div>' : '')
        . ($fehler ? '<div class="banner warn">' . h($fehler) . '</div>' : '')
        . '<div class="card"><h2>Aktueller Verbrauch</h2><div class="stats">'
        . '<div><b>' . $laeufeHeute . ' / ' . (int)$optionen['max_pro_tag'] . '</b>'
        . '<span>Knopf-Läufe heute</span></div>'
        . '<div><b>' . h(centText($kostenMonat)) . '</b>'
        . '<span>Knopf-Kosten diesen Monat, Budget '
        . number_format((float)$optionen['max_dollar_pro_monat'], 2, ',', '.')
        . ' $</span></div>'
        . '<div><b>' . $offen . '</b><span>wartend / laufend</span></div>'
        . '</div><p class="legend">Nur Knopf-Aufträge aus diesem Dashboard. '
        . 'Auto-Läufe zählen im selben Topf, stehen hier aber nicht. '
        . 'Tages-Topf zählt ab 0 Uhr Berliner Zeit neu, '
        . 'Monats-Topf ab dem 1. des Monats.</p></div>'
        . '<div class="card"><h2>Limits</h2>'
        . '<form method="post"><input type="hidden" name="csrf" value="' . h(csrf()) . '">'
        . '<div class="grid">'
        . $feld('max_pro_tag', 'Läufe pro Tag (0–100)')
        . $feld('max_pro_pr_und_tag', 'Läufe pro PR, Modell und Tag (0–20)')
        . $feld('max_dollar_pro_monat', 'Monatsbudget in Dollar (0–50)', '0.01')
        . $feld('max_zeichen', 'Diff-Länge in Zeichen (1.000–120.000)')
        . '</div><div class="savebar"><button>Speichern</button></div></form></div>';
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
        $body .= '<p class="status bad"><strong>Fehlgeschlagen:</strong> ' . h($job['error']) . '</p>';
    }
    if ($job['verdict']) {
        $body .= '<p class="status ok"><strong>' . h($job['verdict']) . '</strong></p>';
    }
    $meta = [];
    if ($job['duration_s'] !== null) { $meta[] = 'Dauer ' . number_format((float)$job['duration_s'], 1, ',', '.') . ' s'; }
    if ($job['tokens_in'] !== null) { $meta[] = 'Tokens rein ' . (int)$job['tokens_in'] . ', raus ' . (int)$job['tokens_out']; }
    if ($job['cost_usd'] !== null) { $meta[] = 'Kosten ' . centText((float)$job['cost_usd']); }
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

$aktivGesamt = 0;
foreach ($jobs as $job) {
    if (in_array($job['status'], ['wartet', 'laeuft'], true)) { $aktivGesamt++; }
}
$geladen = (new DateTime('now', new DateTimeZone('Europe/Berlin')))->format('d.m.Y H:i') . ' Uhr';

$body = '<div class="top"><h1>Offene Pull Requests</h1>'
    . '<span class="row"><a class="optionslink" href="./?action=options">'
    . 'Optionen und Limits</a>'
    . '<form class="inline" method="post" action="?action=logout">'
    . '<input type="hidden" name="csrf" value="' . h(csrf()) . '">'
    . '<button class="secondary">Abmelden</button></form></span></div>'
    . '<p class="meta headmeta"><span class="zeile">Review per Knopf, Ergebnis nur hier. '
    . 'Erneuter Klick startet einen neuen Lauf und kann Kosten auslösen.</span>'
    . '<span class="zeile">PR-Stand (Sync): '
    . h($synced ? berlin($synced) : 'noch kein Sync')
    . ' · Seite geladen: ' . h($geladen) . '</span></p>';
// Banner ehrlich: "wartet" nur zeigen, solange wirklich etwas wartet/laeuft.
// Nach Neuladen mit fertigem Auftrag darf kein altes Banner stehen bleiben.
$msg = trim((string)($_GET['msg'] ?? ''));
if ($msg !== '') {
    if (str_contains($msg, 'wartet') && $aktivGesamt === 0) {
        $body .= '<div class="banner">Auftrag ist nicht mehr in der Warteschlange, '
            . 'Status und Ergebnis stehen beim jeweiligen PR.</div>';
    } else {
        $warn = str_contains($msg, 'abgelaufen') || str_contains($msg, 'läuft schon')
            || str_contains($msg, 'nicht für zeit') || str_contains($msg, 'nicht im aktuellen');
        $body .= '<div class="banner' . ($warn ? ' warn' : '') . '">' . h($msg) . '</div>';
    }
}
$body .= '<p class="row"><a class="chip' . ($repoFilter === '' ? ' aktiv' : '')
    . '" href="./">alle</a>';
foreach ($counts as $c) {
    $body .= ' <a class="chip' . ($repoFilter === $c['repo'] ? ' aktiv' : '')
        . '" href="?repo=' . h(urlencode($c['repo'])) . '">'
        . h($c['repo']) . ' · ' . (int)$c['c'] . '</a>';
}
$body .= '</p><form method="get" class="row serversearch"><input name="q" placeholder="Suchen" value="'
    . h($q) . '"><button class="secondary">Suchen</button></form>'
    . '<p class="legend">Review-Chips: grün = Review zum aktuellen Head, '
    . 'gelb = Review zu einem älteren Head, '
    . 'grau = kein externes Review.</p>';

if (!$prs) { $body .= '<div class="card">Keine offenen PRs im aktuellen Stand.</div>'; }
foreach ($prs as $pr) {
    $revs = json_decode($pr['reviewers'], true) ?: [];
    $body .= '<div class="card review"><div class="feature pad"><div class="row"><strong>' . h($pr['repo'])
        . ' #' . (int)$pr['number'] . '</strong>'
        . ($pr['draft'] ? ' <span class="chip">Entwurf</span>' : '')
        . ' <a href="' . h($pr['url']) . '" target="_blank" rel="noopener">'
        . h($pr['title']) . '</a></div>'
        . '<p class="meta">Head ' . h(substr($pr['head_sha'], 0, 7)) . ' · '
        . h($pr['head_ref']) . ' → ' . h($pr['base_ref']) . ' · von ' . h($pr['author'])
        . ' · aktualisiert ' . h(berlin($pr['updated_at'])) . '</p>'
        . '<p class="row">';
    if (!$revs) {
        $body .= '<span class="chip" title="Kein Review auf GitHub, '
            . 'Knopf-Ergebnisse stehen unten">kein externes Review</span>';
    }
    foreach ($revs as $r) {
        $name = preg_replace('/\[bot\]$/', '', (string)($r['name'] ?? '?'));
        $frisch = !empty($r['fresh']);
        $body .= '<span class="chip ' . ($frisch ? 'fresh' : 'stale') . '" title="'
            . ($frisch ? 'Review zum aktuellen Head' : 'Review zu einem älteren Head') . '">'
            . h($name) . ': ' . h(reviewStatusText((string)($r['state'] ?? ''))) . ' · '
            . ($frisch ? 'frisch' : 'veraltet') . '</span> ';
    }
    $body .= '</p></div><div class="models">';
    // Review-Knoepfe + letzter Auftrag je Modell, GLM links, DeepSeek rechts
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
        $state = ($model === 'deepseek' && $pr['repo'] === 'zeit') ? 'Gesperrt'
            : (!$job ? 'Offen' : ($job['head_sha'] !== $pr['head_sha'] ? 'Veraltet'
            : (['fertig'=>'Fertig','laeuft'=>'Läuft','wartet'=>'Wartet','fehlgeschlagen'=>'Fehler'][$job['status']] ?? 'Offen')));
        $body .= '<div class="model" data-state="' . h($state) . '"><div class="spread"><h2>' . h($label) . '</h2><small>' . h($state) . '</small></div><form method="post" action="?action=enqueue">'
            . '<input type="hidden" name="csrf" value="' . h(csrf()) . '">'
            . '<input type="hidden" name="repo" value="' . h($pr['repo']) . '">'
            . '<input type="hidden" name="number" value="' . (int)$pr['number'] . '">'
            . '<input type="hidden" name="model" value="' . h($model) . '">'
            . '<button' . ($grund ? ' disabled' : '')
            . ' title="Startet einen neuen ' . h($label)
            . '-Lauf, kann Kosten auslösen">' . h($label) . '-Review</button></form>';
        if ($grund) { $body .= '<span class="muted grund">' . h($grund) . '</span>'; }
        if ($job) {
            $klasse = $job['status'] === 'fertig' ? 'ok'
                : ($job['status'] === 'fehlgeschlagen' ? 'bad' : 'aktiv');
            $detail = '';
            if ($job['status'] === 'fertig' && $job['verdict']) {
                $detail = kurz(preg_replace('/^Verdikt:\s*/', '', (string)$job['verdict']), 70);
            } elseif ($job['status'] === 'fehlgeschlagen') {
                $detail = fehlerKurz((string)$job['error']);
            }
            $zeitWort = $job['status'] === 'fertig' ? 'fertig am'
                : ($job['status'] === 'fehlgeschlagen' ? 'fehlgeschlagen am' : 'angelegt am');
            $body .= '<span class="status ' . $klasse . '"><strong>'
                . h($label) . ': ' . h(statusText($job['status'])) . '</strong>'
                . ($job['head_sha'] !== $pr['head_sha'] ? ' (alter Head)' : '')
                . ($detail !== '' ? ' · ' . h($detail) : '')
                . ' <span class="keep">· ' . $zeitWort . ' '
                . h(berlin($job['finished_at'] ?: $job['created_at']))
                . ' · <a class="quiet" href="?job=' . (int)$job['id'] . '">'
                . ($job['status'] === 'fehlgeschlagen' ? 'Details' : 'Ergebnis ansehen')
                . '</a></span></span>';
        }
        $body .= '</div>';
    }
    $body .= '</div></div>';
}
page('Übersicht', $body);
