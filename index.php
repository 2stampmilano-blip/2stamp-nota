<?php
/*
 * BLOCCO NOTE ONLINE - mini app in un solo file PHP
 *
 * COME SI USA
 * 1. Carica questo file sul tuo server Hetzner (es. in /var/www/html/note/ come index.php).
 * 2. Crea accanto una cartella "data" scrivibile dal web server:
 *        mkdir /var/www/html/note/data
 *        chown www-data:www-data /var/www/html/note/data
 *    (oppure lascia che lo script la crei da solo al primo avvio)
 * 3. Apri https://tuodominio/note/?setup=1 per generare il TUO link segreto
 *    e, se vuoi, impostare una password.
 * 4. Salva il link segreto: da PC e cellulare aprirai sempre quello.
 * 5. Ogni 5 ore l'app salva da sola una copia di sicurezza della nota
 *    (in data/snapshots, ultime 36 copie). Puoi vederle e ripristinarle
 *    dal link "cronologia" in alto nella pagina del blocco note.
 *
 * SICUREZZA
 * - Accesso solo tramite link con token lungo (indovinabile solo per caso).
 * - Password opzionale: senza password, non si entra nemmeno col token.
 * - I dati restano sul TUO server, nessun servizio di terze parti.
 */

/* ------------------------ CONFIGURAZIONE ------------------------ */
const DATA_DIR   = __DIR__ . '/data';
const CONFIG_FILE = DATA_DIR . '/config.json';
const NOTE_FILE   = DATA_DIR . '/nota.txt';
const SETUP_KEY_FILE = DATA_DIR . '/setup.key'; // chiave di bootstrap per la prima configurazione
const MIN_TOKEN_LEN = 32;

/* COPIE DI SICUREZZA AUTOMATICHE */
const SNAPSHOTS_DIR  = DATA_DIR . '/snapshots';
const SNAP_INTERVAL  = 5 * 3600; // una copia ogni 5 ore
const MAX_SNAPSHOTS  = 36;       // tiene le ultime 36 copie (~7,5 giorni di copertina)

mb_internal_encoding('UTF-8');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');

/* ------------------------ UTILITY ------------------------ */
function fail(string $msg, int $code = 400): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

function jread(string $file, array $default = []): array {
    if (!is_file($file)) return $default;
    $raw = file_get_contents($file);
    $d = json_decode($raw, true);
    return is_array($d) ? $d : $default;
}

function jwrite(string $file, array $data): void {
    file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
}

function rand_token(int $bytes = 32): string {
    return rtrim(strtr(bin2hex(random_bytes($bytes)), '+/', '-_'), '=');
}

function ensure_data_dir(): void {
    if (!is_dir(DATA_DIR) && !mkdir(DATA_DIR, 0700, true)) {
        fail('Non riesco a creare la cartella dati. Verifica i permessi del server.', 500);
    }
}

/* Crea una copia di sicurezza della nota se è passata l'ora programmata. */
function maybe_snapshot(): void {
    if (!is_file(NOTE_FILE)) return;
    ensure_data_dir();
    if (!is_dir(SNAPSHOTS_DIR) && !mkdir(SNAPSHOTS_DIR, 0700, true)) return;

    $snaps = glob(SNAPSHOTS_DIR . '/nota-*.txt') ?: [];
    if (!empty($snaps)) {
        $latest = max(array_map('filemtime', $snaps));
        if (time() - $latest < SNAP_INTERVAL) return; // non è ancora ora
    }
    $dest = SNAPSHOTS_DIR . '/nota-' . date('Ymd-His') . '.txt';
    copy(NOTE_FILE, $dest);
    touch($dest);

    // Tieni solo le ultime MAX_SNAPSHOTS copie
    $snaps = glob(SNAPSHOTS_DIR . '/nota-*.txt') ?: [];
    if (count($snaps) > MAX_SNAPSHOTS) {
        usort($snaps, fn($a, $b) => filemtime($a) <=> filemtime($b));
        foreach (array_slice($snaps, 0, count($snaps) - MAX_SNAPSHOTS) as $old) {
            @unlink($old);
        }
    }
}

function get_config(): array {
    return jread(CONFIG_FILE, []);
}

function current_token(): ?string {
    if (isset($_GET['t']) && is_string($_GET['t']) && $_GET['t'] !== '') return $_GET['t'];
    // App installata (PWA): l'accesso riparte dal cookie salvato al primo ingresso col link segreto.
    if (isset($_COOKIE['note_token']) && is_string($_COOKIE['note_token']) && $_COOKIE['note_token'] !== '') return $_COOKIE['note_token'];
    return null;
}

/* ------------------------ FASE 1: SETUP INIZIALE ------------------------ */
if (isset($_GET['setup'])) {
    ensure_data_dir();
    $cfg = get_config();

    if (!empty($cfg['token'])) {
        // Già configurato: mostra solo un promemoria generico, senza dati sensibili.
        header('Content-Type: text/plain; charset=utf-8');
        echo "Blocco note già configurato.\n\nPer sicurezza il link segreto non viene mostrato di nuovo.\nSe l'hai perso: elimina i file dentro la cartella data/ e ricomincia.";
        exit;
    }

    // Prima esecuzione: chiede una password opzionale via POST, poi genera token e link.
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $password = (string)($_POST['password'] ?? '');

        $setupKeyFile = SETUP_KEY_FILE;
        // Chiave di bootstrap valida solo 30 minuti dalla prima apertura di ?setup=1
        if (!is_file($setupKeyFile) || (time() - filemtime($setupKeyFile)) > 1800) {
            file_put_contents($setupKeyFile, rand_token(32), LOCK_EX);
        }
        $postedKey = (string)($_POST['setup_key'] ?? '');
        $realKey = file_get_contents($setupKeyFile);
        if (!hash_equals($realKey, $postedKey)) {
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Chiave di configurazione non valida o scaduta. Ricarica questa pagina e riprova.';
            exit;
        }

        $token = rand_token(32);
        $newCfg = ['token' => $token, 'created' => time()];
        if ($password !== '') {
            $newCfg['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        }
        jwrite(CONFIG_FILE, $newCfg);
        @unlink($setupKeyFile);

        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $base = $scheme . '://' . $_SERVER['HTTP_HOST'] . strtok($_SERVER['REQUEST_URI'], '?');
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Blocco note</title></head><body style="font-family:system-ui;max-width:36rem;margin:3rem auto;padding:0 1rem"><h1>Blocco note pronto 🎉</h1><p>Questo è il tuo <strong>link segreto</strong>. Salvalo ora: non verrà mostrato di nuovo.</p><p><input readonly style="width:100%;font-size:1rem;padding:.6rem" value="' . htmlspecialchars($base . '?t=' . $token) . '" onclick="this.select()"></p><p>' . ($password !== '' ? 'Accesso protetto anche da password.' : 'Nessuna password impostata: l\'accesso avviene solo con questo link.') . '</p><p><a href="?t=' . $token . '">Apri il blocco note →</a></p></body></html>';
        exit;
    }

    // Pagina di setup: genera (o riusa) la chiave di bootstrap e mostra il form.
    if (!is_file(SETUP_KEY_FILE) || (time() - filemtime(SETUP_KEY_FILE)) > 1800) {
        file_put_contents(SETUP_KEY_FILE, rand_token(32), LOCK_EX);
    }
    $key = file_get_contents(SETUP_KEY_FILE);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Configurazione blocco note</title></head><body style="font-family:system-ui;max-width:36rem;margin:3rem auto;padding:0 1rem"><h1>Prima configurazione</h1><p>Scegli una password (opzionale ma consigliata). Il link segreto verrà generato al termine.</p><form method="post" action=""><input type="hidden" name="setup_key" value="' . htmlspecialchars($key) . '"><label>Password (lascia vuoto per non usarla)<br><input type="password" name="password" style="width:100%;padding:.6rem;margin:.4rem 0 1rem"></label><br><button type="submit" style="padding:.7rem 1.4rem;font-size:1rem">Genera il mio link segreto</button></form></body></html>';
    exit;
}

/* ------------------------ FASE 2: ACCESSO ------------------------ */
$cfg = get_config();
$token = current_token();

if (empty($cfg['token']) || $token === null || !hash_equals($cfg['token'], $token)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not Found';
    exit;
}

if (!isset($_GET['t'])) {
    // Accesso dal cookie (icona dell'app installata): riporta il token nell'URL,
    // così il JavaScript di autosave continua a funzionare senza modifiche.
    $q = $_GET;
    $q['t'] = $token;
    header('Location: ?' . http_build_query($q));
    exit;
}

// Ricorda l'accesso per un anno: serve all'app installata per riaprire la nota.
setcookie('note_token', $token, [
    'expires'  => time() + 31536000,
    'path'     => '/',
    'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_name('note_' . substr(hash('sha256', $token), 0, 12));
session_start();

$hasPassword = !empty($cfg['password_hash']);
$loginCookieOk = isset($_COOKIE['note_login']) && is_string($_COOKIE['note_login'])
    && !empty($cfg['login_key']) && hash_equals($cfg['login_key'], $_COOKIE['note_login']);
$loggedIn = !$hasPassword || !empty($_SESSION['ok']) || $loginCookieOk;

if ($hasPassword && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['login'] ?? '') === '1') {
    if (password_verify((string)($_POST['password'] ?? ''), $cfg['password_hash'])) {
        session_regenerate_id(true);
        $_SESSION['ok'] = true;
        $loggedIn = true;
        // "Ricordami" per un anno: chiave segreta in config + cookie dedicato.
        if (empty($cfg['login_key'])) {
            $cfg['login_key'] = rand_token(32);
            jwrite(CONFIG_FILE, $cfg);
        }
        setcookie('note_login', $cfg['login_key'], [
            'expires'  => time() + 31536000,
            'path'     => '/',
            'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    } else {
        $loginError = true;
    }
}

/* ------------------------ FASE 3: SALVATAGGIO (API) ------------------------ */
if (isset($_GET['api'])) {
    if (!$loggedIn) fail('Non autorizzato.', 403);
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Metodo non consentito.', 405);

    $payload = json_decode(file_get_contents('php://input'), true);
    if (!is_array($payload)) fail('Payload non valido.');

    /* Ripristino di una copia di sicurezza */
    if (($_GET['api'] ?? '') === 'restore') {
        $name = (string)($payload['snapshot'] ?? '');
        if (!preg_match('/^nota-\d{8}-\d{6}\.txt$/', $name)) fail('Nome copia non valido.');
        $path = SNAPSHOTS_DIR . '/' . $name;
        if (!is_file($path)) fail('Copia non trovata.', 404);
        ensure_data_dir();
        // Prima di ripristinare, salva lo stato attuale come copia
        if (is_file(NOTE_FILE)) copy(NOTE_FILE, SNAPSHOTS_DIR . '/nota-' . date('Ymd-His') . '.txt');
        file_put_contents(NOTE_FILE, file_get_contents($path), LOCK_EX);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true]);
        exit;
    }

    if (!isset($payload['content']) || !is_string($payload['content'])) {
        fail('Payload non valido.');
    }
    if (mb_strlen($payload['content']) > 200000) fail('Testo troppo lungo (massimo 200.000 caratteri).', 413);

    ensure_data_dir();
    file_put_contents(NOTE_FILE, $payload['content'], LOCK_EX);
    maybe_snapshot();
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true, 'saved_at' => date('c')]);
    exit;
}

/* ------------------------ FASE 4: LOGIN HTML ------------------------ */
if (!$loggedIn) {
    header('Content-Type: text/html; charset=utf-8');
    $err = isset($loginError) ? '<p style="color:#b00">Password errata, riprova.</p>' : '';
    echo '<!doctype html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Blocco note - accesso</title></head><body style="font-family:system-ui;max-width:22rem;margin:5rem auto;padding:0 1rem"><h1>Blocco note 🔒</h1>' . $err . '<form method="post" action=""><input type="hidden" name="login" value="1"><input type="password" name="password" placeholder="Password" autofocus style="width:100%;padding:.7rem;font-size:1rem;margin:.5rem 0"><button type="submit" style="width:100%;padding:.7rem;font-size:1rem">Entra</button></form></body></html>';
    exit;
}

/* ------------------------ FASE 4-bis: CRONOLOGIA COPIE ------------------------ */
if (isset($_GET['history'])) {
    if (!$loggedIn) { http_response_code(404); exit('Not Found'); }
    $snaps = is_dir(SNAPSHOTS_DIR) ? (glob(SNAPSHOTS_DIR . '/nota-*.txt') ?: []) : [];
    usort($snaps, fn($a, $b) => filemtime($b) <=> filemtime($a));

    // Visualizzazione di una copia: ?history=1&view=nota-....txt
    if (isset($_GET['view']) && is_string($_GET['view'])) {
        $vname = (string)$_GET['view'];
        if (preg_match('/^nota-\d{8}-\d{6}\.txt$/', $vname) && is_file(SNAPSHOTS_DIR . '/' . $vname)) {
            $vtxt = (string)file_get_contents(SNAPSHOTS_DIR . '/' . $vname);
            $vdt = date('d/m/Y H:i', filemtime(SNAPSHOTS_DIR . '/' . $vname));
            $vsize = max(1, (int)round(strlen($vtxt) / 1024 * 10) / 10);
            header('Content-Type: text/html; charset=utf-8');
            echo '<!doctype html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Copia del ' . htmlspecialchars($vdt) . '</title></head><body style="font-family:system-ui;max-width:36rem;margin:2rem auto;padding:0 1rem;background:#1e1f22;color:#e6e6e6"><h1 style="font-size:1.2rem">Copia del ' . htmlspecialchars($vdt) . ' <small style="color:#8a8f98;font-weight:normal">(' . $vsize . ' KB)</small></h1><p><form method="post" action="?history=1&amp;t=' . urlencode($token) . '" style="margin:0 0 1rem"><input type="hidden" name="restore" value="' . htmlspecialchars($vname) . '"><button style="padding:.3rem .8rem;font-size:.85rem" onclick="return confirm(\'Ripristinare questa copia? Lo stato attuale verrà comunque salvato come nuova copia.\')">Ripristina questa copia</button></form></p><pre style="white-space:pre-wrap;word-wrap:break-word;background:#26272b;border:1px solid #2c2e33;border-radius:.5rem;padding:1rem;max-height:65vh;overflow:auto;font:.85rem/1.5 ui-monospace,Menlo,Consolas,monospace">' . htmlspecialchars($vtxt) . '</pre><p style="margin-top:1rem"><a style="color:#7aa2f7" href="?history=1&amp;t=' . urlencode($token) . '">← Torna alla cronologia</a> &nbsp; <a style="color:#7aa2f7" href="?t=' . urlencode($token) . '">Blocco note</a></p></body></html>';
            exit;
        }
        http_response_code(404);
        exit('Not Found');
    }

    $rows = '';
    foreach ($snaps as $s) {
        $name = basename($s);
        $dt = date('d/m/Y H:i', filemtime($s));
        $size = max(1, (int)round(filesize($s) / 1024 * 10) / 10);
        $viewUrl = '?history=1&amp;t=' . urlencode($token) . '&amp;view=' . urlencode($name);
        $rows .= '<li style="display:flex;justify-content:space-between;align-items:center;gap:1rem;padding:.5rem 0;border-bottom:1px solid #2c2e33"><span><a style="color:#e6e6e6;text-decoration:none" href="' . htmlspecialchars($viewUrl) . '">' . htmlspecialchars($dt) . '</a> <small style="color:#8a8f98">(' . $size . ' KB)</small></span><span style="display:flex;gap:.5rem;align-items:center"><a style="color:#7aa2f7;font-size:.85rem;text-decoration:none" href="' . htmlspecialchars($viewUrl) . '">vedi</a><form method="post" action="" style="margin:0"><input type="hidden" name="restore" value="' . htmlspecialchars($name) . '"><button style="padding:.3rem .8rem;font-size:.85rem" onclick="return confirm(\'Ripristinare questa copia? Lo stato attuale verrà comunque salvato come nuova copia.\')">Ripristina</button></form></span></li>';
    }
    if ($rows === '') $rows = '<li style="padding:.5rem 0;list-style:none">Nessuna copia ancora. La prima viene creata entro 5 ore dal primo salvataggio.</li>';

    $restored = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['restore'])) {
        $name = (string)$_POST['restore'];
        if (preg_match('/^nota-\d{8}-\d{6}\.txt$/', $name) && is_file(SNAPSHOTS_DIR . '/' . $name)) {
            if (is_file(NOTE_FILE)) copy(NOTE_FILE, SNAPSHOTS_DIR . '/nota-' . date('Ymd-His') . '.txt');
            file_put_contents(NOTE_FILE, file_get_contents(SNAPSHOTS_DIR . '/' . $name), LOCK_EX);
            $restored = '<p style="color:#9ece6a">Copia ripristinata. <a style="color:#7aa2f7" href="?t=' . urlencode($token) . '">Torna al blocco note</a> (aggiorna per vedere il testo).</p>';
        }
    }

    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Cronologia copie</title></head><body style="font-family:system-ui;max-width:36rem;margin:2rem auto;padding:0 1rem;background:#1e1f22;color:#e6e6e6"><h1>Cronologia copie</h1>' . $restored . '<ul style="padding:0">' . $rows . '</ul><p><a style="color:#7aa2f7" href="?t=' . urlencode($token) . '">← Torna al blocco note</a></p></body></html>';
    exit;
}

/* ------------------------ FASE 5: APP ------------------------ */
$note = is_file(NOTE_FILE) ? file_get_contents(NOTE_FILE) : '';
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="it">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow, noarchive">
<title>Blocco note</title>
<meta name="theme-color" content="#1e1f22">
<link rel="manifest" href="/manifest.json">
<link rel="icon" type="image/jpeg" href="/icon.jpg">
<link rel="apple-touch-icon" href="/icon.jpg">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="apple-mobile-web-app-title" content="Note">
<script>if ('serviceWorker' in navigator) { window.addEventListener('load', function () { navigator.serviceWorker.register('/sw.js').catch(function () {}); }); }</script>
<style>
  :root { --bg:#1e1f22; --fg:#e6e6e6; --accent:#7aa2f7; --muted:#8a8f98; }
  * { box-sizing: border-box; }
  html, body { height: 100%; }
  body {
    margin: 0; background: var(--bg); color: var(--fg);
    font-family: system-ui, -apple-system, sans-serif;
    display: flex; flex-direction: column;
  }
  header {
    display: flex; align-items: center; justify-content: space-between;
    padding: .6rem 1rem; border-bottom: 1px solid #2c2e33;
  }
  header h1 { font-size: 1rem; margin: 0; font-weight: 600; }
  #status { font-size: .8rem; color: var(--muted); }
  #status.saving { color: var(--accent); }
  #status.error { color: #f7768e; }
  textarea {
    flex: 1; width: 100%; resize: none; border: none; outline: none;
    background: transparent; color: var(--fg);
    font: 1rem/1.6 ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
    padding: 1rem; min-height: 60vh;
  }
  textarea::placeholder { color: #565a63; }
</style>
</head>
<body>
<header>
  <h1>Blocco note</h1>
  <span id="status">pronto</span>
  <a href="?history=1&t=<?= urlencode($token) ?>" style="color:#7aa2f7;font-size:.85rem;text-decoration:none">cronologia</a>
</header>
<textarea id="note" placeholder="Scrivi qui..." autocomplete="off" spellcheck="false"><?= htmlspecialchars($note, ENT_QUOTES, 'UTF-8') ?></textarea>
<script>
(function () {
  const API = location.origin + location.pathname + '?api=1&t=' +
              new URLSearchParams(location.search).get('t');
  const ta = document.getElementById('note');
  const status = document.getElementById('status');
  let timer = null, lastSaved = ta.value, saving = false;

  function setStatus(txt, cls) {
    status.textContent = txt;
    status.className = cls || '';
  }

  async function save() {
    if (saving || ta.value === lastSaved) return;
    saving = true;
    setStatus('salvataggio...', 'saving');
    try {
      const res = await fetch(API, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ content: ta.value })
      });
      const data = await res.json();
      if (data.ok) {
        lastSaved = ta.value;
        const t = new Date(data.saved_at);
        setStatus('salvato ' + t.toLocaleTimeString('it-IT'));
      } else {
        setStatus('errore: ' + (data.error || '?'), 'error');
      }
    } catch (e) {
      setStatus('errore di rete', 'error');
    } finally {
      saving = false;
    }
  }

  ta.addEventListener('input', () => {
    setStatus('modificato...', 'saving');
    clearTimeout(timer);
    timer = setTimeout(save, 800); // autosave dopo 0,8 s di pausa
  });
  ta.addEventListener('blur', save);
  document.addEventListener('visibilitychange', () => { if (document.hidden) save(); });
  window.addEventListener('beforeunload', () => { if (ta.value !== lastSaved) navigator.sendBeacon && navigator.sendBeacon(API, JSON.stringify({ content: ta.value })); });
})();
</script>
</body>
</html>
