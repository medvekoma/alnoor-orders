<?php
require_once __DIR__ . '/config.php';
define('DATA_DIR', __DIR__ . '/data');
define('ORDERS_DIR', DATA_DIR . '/orders');
define('FAVORITES_DIR', DATA_DIR . '/favorites');

session_start();

$action = $_GET['action'] ?? null;

// API routing
if ($action !== null) {
    header('Content-Type: application/json');
    if (!isset($_SESSION['authenticated'])) {
        http_response_code(401);
        echo json_encode(['error' => 'Unauthenticated']);
        exit;
    }
    switch ($action) {
        case 'my_order':    handleMyOrder();    break;
        case 'today_summary': handleTodaySummary(); break;
        case 'save_order':  handleSaveOrder();  break;
        case 'get_favorites': handleGetFavorites(); break;
        case 'save_favorite': handleSaveFavorite(); break;
        default:
            http_response_code(404);
            echo json_encode(['error' => 'Unknown action']);
    }
    exit;
}

// Login POST handler
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_SESSION['authenticated'])) {
    $password = $_POST['password'] ?? '';
    $nickname = sanitizeNickname($_POST['nickname'] ?? '');
    $error = '';
    if ($nickname === '') {
        $error = 'Nickname is required.';
    } elseif (!hash_equals(SHARED_PASSWORD, $password)) {
        $error = 'Wrong password.';
    } else {
        $_SESSION['authenticated'] = true;
        $_SESSION['nickname'] = $nickname;
        header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
        exit;
    }
    renderLogin($error);
    exit;
}

// Logout route
if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
    exit;
}

// UI routing
if (!isset($_SESSION['authenticated'])) {
    renderLogin();
} else {
    renderApp();
}

// --- Helpers ---

function todayFile(): string {
    return ORDERS_DIR . '/order-' . date('Y-m-d') . '.json';
}

function readOrders(): array {
    $file = todayFile();
    if (!file_exists($file)) return [];
    $data = file_get_contents($file);
    $decoded = json_decode($data, true);
    return is_array($decoded) ? $decoded : [];
}

// Creates data/, its subfolders and the blanket data/.htaccess if missing.
function ensureDataDirs(): void {
    foreach ([DATA_DIR, ORDERS_DIR, FAVORITES_DIR] as $dir) {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create data directory');
        }
    }
    $htaccess = DATA_DIR . '/.htaccess';
    if (!file_exists($htaccess)) {
        @file_put_contents($htaccess, "Deny from all\n", LOCK_EX);
    }
}

function writeOrders(array $orders): void {
    ensureDataDirs();
    $file = todayFile();
    $fp = fopen($file, 'c');
    if ($fp === false) {
        throw new RuntimeException('Could not open order file for writing');
    }
    flock($fp, LOCK_EX);
    ftruncate($fp, 0);
    fwrite($fp, json_encode($orders, JSON_PRETTY_PRINT));
    flock($fp, LOCK_UN);
    fclose($fp);
}

function sanitizeNickname(string $nick): string {
    return substr(strip_tags(trim($nick)), 0, 32);
}

// Favorites are stored under a hash of the nickname, never the raw nickname,
// so odd characters or "../" in a nickname cannot affect the file path.
function favoritesFile(): string {
    return FAVORITES_DIR . '/' . substr(hash('sha256', $_SESSION['nickname']), 0, 16) . '.json';
}

function ensureFavoritesDir(): void {
    ensureDataDirs();
}

// Returns the items array (possibly empty), or null if the user has no favorites file.
function readFavorites(): ?array {
    $file = favoritesFile();
    if (!file_exists($file)) return null;
    $fp = @fopen($file, 'r');
    if ($fp === false) return null;
    flock($fp, LOCK_SH);
    $data = stream_get_contents($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    $decoded = json_decode($data, true);
    if (!is_array($decoded) || !isset($decoded['items']) || !is_array($decoded['items'])) return null;
    return $decoded['items'];
}

function writeFavorites(array $items): void {
    ensureFavoritesDir();
    $fp = fopen(favoritesFile(), 'c');
    if ($fp === false) {
        throw new RuntimeException('Could not open favorites file for writing');
    }
    flock($fp, LOCK_EX);
    ftruncate($fp, 0);
    fwrite($fp, json_encode([
        'nickname' => $_SESSION['nickname'],
        'updated'  => date('c'),
        'items'    => $items,
    ], JSON_PRETTY_PRINT));
    flock($fp, LOCK_UN);
    fclose($fp);
}

// --- API Handlers ---
function handleMyOrder(): void {
    $nickname = $_SESSION['nickname'];
    $orders = readOrders();
    foreach ($orders as $entry) {
        if ($entry['nickname'] === $nickname) {
            $total = array_sum(array_map(fn($i) => $i['price'] * $i['qty'], $entry['items']));
            echo json_encode(['nickname' => $nickname, 'items' => $entry['items'], 'total' => $total]);
            return;
        }
    }
    echo json_encode(['nickname' => $nickname, 'items' => null]);
}

function handleSaveOrder(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['error' => 'POST required']);
        return;
    }
    $body = json_decode(file_get_contents('php://input'), true);
    if (!isset($body['items']) || !is_array($body['items'])) {
        http_response_code(400);
        echo json_encode(['error' => 'items array required']);
        return;
    }
    // Validate and sanitize items
    $clean = [];
    foreach ($body['items'] as $item) {
        if (!isset($item['dish'], $item['price'], $item['qty'])) continue;
        $qty = (int)$item['qty'];
        if ($qty < 1 || $qty > 9) continue;
        $clean[] = [
            'dish'  => substr(strip_tags((string)$item['dish']), 0, 128),
            'price' => (int)$item['price'],
            'qty'   => $qty,
        ];
    }
    $nickname = $_SESSION['nickname'];
    $orders = readOrders();
    if (empty($clean)) {
        // Remove the user's order entry
        $orders = array_values(array_filter($orders, fn($e) => $e['nickname'] !== $nickname));
    } else {
        $found = false;
        foreach ($orders as &$entry) {
            if ($entry['nickname'] === $nickname) {
                $entry['items'] = $clean;
                $entry['timestamp'] = date('c');
                $found = true;
                break;
            }
        }
        unset($entry);
        if (!$found) {
            $orders[] = ['nickname' => $nickname, 'timestamp' => date('c'), 'items' => $clean];
        }
    }
    try {
        writeOrders($orders);
    } catch (RuntimeException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to save order. Please try again.']);
        return;
    }
    echo json_encode(['ok' => true]);
}

function handleGetFavorites(): void {
    echo json_encode(['items' => readFavorites()]);
}

// Set of dish names on the menu (dish => true), or null if menu.json is unreadable.
function menuDishNames(): ?array {
    $json = @file_get_contents(__DIR__ . '/menu.json');
    $menu = $json === false ? null : json_decode($json, true);
    if (!is_array($menu)) return null;
    $names = [];
    foreach ($menu as $dishes) {
        if (!is_array($dishes)) continue;
        foreach (array_keys($dishes) as $dish) $names[(string)$dish] = true;
    }
    return $names;
}

// Saves the posted selection ({items:[{dish,qty}], overwrite?}) as the user's favorites.
// Dishes are checked against menu.json, quantities are clamped to 1-9, duplicates are dropped.
// No prices are stored. An empty list is allowed (it clears the favorites); a non-empty
// list with no valid dishes is rejected.
function handleSaveFavorite(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['error' => 'POST required']);
        return;
    }
    $body = json_decode(file_get_contents('php://input'), true);
    if (!is_array($body) || !isset($body['items']) || !is_array($body['items'])) {
        http_response_code(400);
        echo json_encode(['error' => 'items array required']);
        return;
    }
    $known = menuDishNames();
    if ($known === null) {
        http_response_code(500);
        echo json_encode(['error' => 'Menu unavailable. Please try again.']);
        return;
    }
    $items = [];
    $seen = [];
    foreach ($body['items'] as $item) {
        if (!is_array($item) || !isset($item['dish'], $item['qty']) || !is_string($item['dish'])) continue;
        $dish = $item['dish'];
        $qty = (int)$item['qty'];
        if ($qty < 1 || $qty > 9 || !isset($known[$dish]) || isset($seen[$dish])) continue;
        $seen[$dish] = true;
        $items[] = ['dish' => $dish, 'qty' => $qty];
    }
    if (empty($items) && !empty($body['items'])) {
        http_response_code(400);
        echo json_encode(['error' => 'No valid dishes to save.']);
        return;
    }
    $overwrite = !empty($body['overwrite']);
    if (!$overwrite && file_exists(favoritesFile())) {
        http_response_code(409);
        echo json_encode(['exists' => true]);
        return;
    }
    try {
        writeFavorites($items);
    } catch (RuntimeException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to save favorites. Please try again.']);
        return;
    }
    echo json_encode(['ok' => true, 'items' => $items]);
}

function handleTodaySummary(): void {
    $orders = readOrders();
    $aggregate = [];
    foreach ($orders as $entry) {
        foreach ($entry['items'] as $item) {
            $key = $item['dish'];
            if (!isset($aggregate[$key])) {
                $aggregate[$key] = ['dish' => $item['dish'], 'price' => $item['price'], 'qty' => 0];
            }
            $aggregate[$key]['qty'] += $item['qty'];
        }
    }
    $dishes = array_values($aggregate);
    $total = array_sum(array_map(fn($d) => $d['price'] * $d['qty'], $dishes));
    $users = array_map(fn($e) => [
        'nickname' => $e['nickname'],
        'items'    => $e['items'],
        'total'    => array_sum(array_map(fn($i) => $i['price'] * $i['qty'], $e['items'])),
    ], $orders);
    echo json_encode(['dishes' => $dishes, 'total' => $total, 'users' => $users]);
}
function renderLogin(string $error = ''): void {
    $errorHtml = $error ? '<p class="error">' . htmlspecialchars($error) . '</p>' : '';
    echo <<<HTML
    <!DOCTYPE html>
    <html lang="en">
    <head>
      <meta charset="UTF-8">
      <meta name="viewport" content="width=device-width, initial-scale=1">
      <meta name="color-scheme" content="light dark">
      <meta name="theme-color" content="#faf7f2" media="(prefers-color-scheme: light)">
      <meta name="theme-color" content="#171412" media="(prefers-color-scheme: dark)">
      <script>
      (function () {
        var COLORS = { light: '#faf7f2', dark: '#171412' };
        window.setThemeMeta = function (t) {
          document.querySelectorAll('meta[name="theme-color"]').forEach(function (m) {
            m.setAttribute('content', COLORS[t]);
            m.removeAttribute('media');
          });
        };
        try {
          var t = localStorage.getItem('theme');
          if (t === 'light' || t === 'dark') {
            document.documentElement.setAttribute('data-theme', t);
            window.setThemeMeta(t);
          }
        } catch (e) {}
      })();
      </script>
      <title>Al Noor — Login</title>
      <style>
        :root {
          --bg: #faf7f2; --surface: #ffffff; --text: #2a2420; --muted: #6f655d; --border: #e8e0d6;
          --accent: #b4452a; --on-accent: #ffffff; --err: #c0392b;
          --shadow: 0 1px 2px rgba(42, 36, 32, .08), 0 4px 12px rgba(42, 36, 32, .06);
          --radius: 12px; --radius-sm: 8px;
          --font: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
        }
        @media (prefers-color-scheme: dark) {
          :root:not([data-theme="light"]) {
            --bg: #171412; --surface: #211d1a; --text: #f1ebe4; --muted: #a89d93; --border: #3a332d;
            --accent: #e8896b; --on-accent: #1a0f0b; --err: #ff8a7a;
            --shadow: 0 1px 2px rgba(0, 0, 0, .4), 0 4px 12px rgba(0, 0, 0, .3);
          }
        }
        :root[data-theme="dark"] {
          --bg: #171412; --surface: #211d1a; --text: #f1ebe4; --muted: #a89d93; --border: #3a332d;
          --accent: #e8896b; --on-accent: #1a0f0b; --err: #ff8a7a;
          --shadow: 0 1px 2px rgba(0, 0, 0, .4), 0 4px 12px rgba(0, 0, 0, .3);
        }
        :root[data-theme="light"] { color-scheme: light; }
        :root[data-theme="dark"] { color-scheme: dark; }
        body { font-family: var(--font); background: var(--bg); color: var(--text); max-width: 400px; margin: 80px auto; padding: 0 1rem; }
        h1 { margin-bottom: 1.5rem; }
        form { background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius); box-shadow: var(--shadow); padding: 1.25rem; }
        label { display: block; margin-top: 1rem; font-weight: bold; }
        label:first-child { margin-top: 0; }
        input { width: 100%; padding: .6rem; margin-top: .25rem; box-sizing: border-box; font-size: 1rem; font-family: inherit; background: var(--bg); color: var(--text); border: 1px solid var(--border); border-radius: var(--radius-sm); }
        input:focus-visible { outline: 2px solid var(--accent); outline-offset: 1px; }
        button { margin-top: 1.5rem; width: 100%; padding: .75rem; font-size: 1rem; font-family: inherit; cursor: pointer; background: var(--accent); color: var(--on-accent); border: none; border-radius: var(--radius-sm); }
        .error { color: var(--err); margin-top: 1rem; }
      </style>
    </head>
    <body>
      <h1>Al Noor Order</h1>
      <form method="post">
        <label>Nickname (make sure it's unique)
          <input type="text" name="nickname" maxlength="32" required autofocus>
        </label>
        <label>Password
          <input type="password" name="password" required>
        </label>
        $errorHtml
        <button type="submit">Enter</button>
      </form>
    </body>
    </html>
    HTML;
}
function renderApp(): void {
    $menuJson = file_get_contents(__DIR__ . '/menu.json');
    if ($menuJson === false) {
        echo '<h1>Menu unavailable. Please contact the administrator.</h1>';
        return;
    }
    $menu = json_decode($menuJson, true);
    $nickname = htmlspecialchars($_SESSION['nickname']);
    $menuJs = json_encode($menu); // safe to embed in <script>
    $waNumberJs = json_encode(defined('RESTAURANT_WHATSAPP') ? preg_replace('/\D/', '', RESTAURANT_WHATSAPP) : '');
    echo <<<HTML
    <!DOCTYPE html>
    <html lang="en">
    <head>
      <meta charset="UTF-8">
      <meta name="viewport" content="width=device-width, initial-scale=1">
      <meta name="color-scheme" content="light dark">
      <meta name="theme-color" content="#faf7f2" media="(prefers-color-scheme: light)">
      <meta name="theme-color" content="#171412" media="(prefers-color-scheme: dark)">
      <script>
      (function () {
        var COLORS = { light: '#faf7f2', dark: '#171412' };
        window.setThemeMeta = function (t) {
          document.querySelectorAll('meta[name="theme-color"]').forEach(function (m) {
            m.setAttribute('content', COLORS[t]);
            m.removeAttribute('media');
          });
        };
        try {
          var t = localStorage.getItem('theme');
          if (t === 'light' || t === 'dark') {
            document.documentElement.setAttribute('data-theme', t);
            window.setThemeMeta(t);
          }
        } catch (e) {}
      })();
      </script>
      <title>Al Noor Order</title>
      <style>
        :root {
          --bg: #faf7f2;
          --surface: #ffffff;
          --surface-2: #f4eee6;
          --text: #2a2420;
          --muted: #6f655d;
          --border: #e8e0d6;
          --accent: #b4452a;
          --on-accent: #ffffff;
          --accent-soft: #fbeee8;
          --accent-border: #efcfc3;
          --ok: #1e7a3c;
          --err: #c0392b;
          --warn: #a85a12;
          --code-bg: #1f1b18;
          --code-text: #f3ece4;
          --shadow: 0 1px 2px rgba(42, 36, 32, .08), 0 4px 12px rgba(42, 36, 32, .06);
          --radius: 12px;
          --radius-sm: 8px;
          --font: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
        }
        @media (prefers-color-scheme: dark) {
          :root:not([data-theme="light"]) {
            --bg: #171412;
            --surface: #211d1a;
            --surface-2: #2a2521;
            --text: #f1ebe4;
            --muted: #a89d93;
            --border: #3a332d;
            --accent: #e8896b;
            --on-accent: #1a0f0b;
            --accent-soft: #2c1f1a;
            --accent-border: #4a3128;
            --ok: #5fcf80;
            --err: #ff8a7a;
            --warn: #e8a15a;
            --code-bg: #0f0d0c;
            --code-text: #f3ece4;
            --shadow: 0 1px 2px rgba(0, 0, 0, .4), 0 4px 12px rgba(0, 0, 0, .3);
          }
        }
        :root[data-theme="dark"] {
          --bg: #171412;
          --surface: #211d1a;
          --surface-2: #2a2521;
          --text: #f1ebe4;
          --muted: #a89d93;
          --border: #3a332d;
          --accent: #e8896b;
          --on-accent: #1a0f0b;
          --accent-soft: #2c1f1a;
          --accent-border: #4a3128;
          --ok: #5fcf80;
          --err: #ff8a7a;
          --warn: #e8a15a;
          --code-bg: #0f0d0c;
          --code-text: #f3ece4;
          --shadow: 0 1px 2px rgba(0, 0, 0, .4), 0 4px 12px rgba(0, 0, 0, .3);
        }
        :root[data-theme="light"] { color-scheme: light; }
        :root[data-theme="dark"] { color-scheme: dark; }
        *, *::before, *::after { box-sizing: border-box; }
        body { font-family: var(--font); background: var(--bg); color: var(--text); max-width: 600px; margin: 0 auto; padding: 1rem; line-height: 1.4; }
        button { font-family: inherit; }
        header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem; }
        header h1 { margin: 0; font-size: 1.3rem; }
        nav { display: flex; gap: .5rem; margin-bottom: 1.5rem; }
        nav button { flex: 1; padding: .6rem; cursor: pointer; border: 1px solid var(--border); background: var(--surface); color: var(--text); border-radius: var(--radius-sm); font-size: .95rem; }
        nav button.active { border-color: var(--accent); background: var(--accent); color: var(--on-accent); }
        .view { display: none; }
        .view.active { display: block; }
        .category { margin-bottom: 1.5rem; background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius); box-shadow: var(--shadow); overflow: hidden; }
        .category h2 { font-size: 1.05rem; font-weight: 700; padding: .6rem .75rem; margin: 0 0 .25rem 0; background: var(--surface-2); color: var(--text); border-left: 4px solid var(--accent); letter-spacing: .03em; }
        .menu-list { padding-bottom: 5.5rem; }
        .dish-row { display: flex; align-items: center; gap: .75rem; padding: .6rem .75rem; border-top: 1px solid var(--border); }
        .dish-row.has-qty { background: var(--accent-soft); }
        .dish-info { flex: 1; min-width: 0; }
        .dish-name { font-size: 1.02rem; }
        .dish-price { display: block; color: var(--muted); font-size: .9rem; }
        button:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
        .add-btn { min-width: 76px; min-height: 44px; padding: 0 1rem; font-size: .95rem; font-weight: 600; cursor: pointer; background: transparent; color: var(--accent); border: 1px solid var(--accent); border-radius: 999px; }
        .stepper { display: none; align-items: center; gap: .25rem; }
        .stepper button { width: 44px; height: 44px; font-size: 1.25rem; line-height: 1; cursor: pointer; border: 1px solid var(--border); background: var(--surface); color: var(--text); border-radius: 999px; }
        .stepper button:disabled { opacity: .4; cursor: default; }
        .qty-val { min-width: 1.5rem; text-align: center; font-weight: 700; font-variant-numeric: tabular-nums; }
        .dish-row.has-qty .add-btn { display: none; }
        .dish-row.has-qty .stepper { display: flex; }
        .cart-bar { position: fixed; left: 0; right: 0; bottom: 0; z-index: 20; padding: .75rem 1rem calc(.75rem + env(safe-area-inset-bottom)); background: var(--bg); border-top: 1px solid var(--border); }
        .cart-bar-inner { max-width: 600px; margin: 0 auto; }
        #cartOpen { width: 100%; display: flex; justify-content: space-between; align-items: center; gap: .75rem; min-height: 48px; padding: 0 1rem; font-size: 1rem; cursor: pointer; background: var(--accent); color: var(--on-accent); border: none; border-radius: var(--radius); }
        #cartOpen .cart-bar-cta { font-weight: 700; }
        .cart-backdrop { position: fixed; top: 0; right: 0; bottom: 0; left: 0; z-index: 30; background: rgba(0, 0, 0, .45); display: none; }
        .cart-backdrop.open { display: block; }
        .cart { position: fixed; left: 0; right: 0; bottom: 0; z-index: 40; max-width: 600px; margin: 0 auto; max-height: 85vh; overflow-y: auto; background: var(--surface); border-radius: var(--radius) var(--radius) 0 0; box-shadow: 0 -8px 24px rgba(0, 0, 0, .25); padding: 1rem 1rem calc(1rem + env(safe-area-inset-bottom)); transform: translateY(105%); visibility: hidden; transition: transform .2s ease, visibility 0s linear .2s; }
        .cart.open { transform: none; visibility: visible; transition: transform .2s ease, visibility 0s; }
        @media (prefers-reduced-motion: reduce) { .cart { transition: none; } }
        .cart:focus { outline: none; }
        .sr-only { position: absolute; width: 1px; height: 1px; margin: -1px; padding: 0; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }
        .cart-head { display: flex; justify-content: space-between; align-items: center; margin-bottom: .5rem; }
        .cart-head h2 { margin: 0; font-size: 1.1rem; }
        .cart-close { width: 36px; height: 36px; font-size: 1.25rem; line-height: 1; cursor: pointer; background: transparent; color: var(--text); border: 1px solid var(--border); border-radius: var(--radius-sm); }
        .cart-line { display: flex; align-items: center; gap: .5rem; padding: .5rem 0; border-top: 1px solid var(--border); }
        .cart-line-name { flex: 1; min-width: 0; }
        .cart-line-sub { color: var(--muted); font-size: .85rem; }
        .cart-line .stepper { display: flex; }
        .cart-line .stepper button { width: 40px; height: 40px; }
        .cart-empty { color: var(--muted); margin: .5rem 0 1rem; }
        .cart-total { display: flex; justify-content: space-between; align-items: center; padding: .75rem 0; border-top: 2px solid var(--border); font-size: 1.1rem; }
        .footer-actions { display: flex; gap: .5rem; }
        #submitBtn { flex: 1; min-height: 44px; padding: .6rem 1.5rem; font-size: 1rem; cursor: pointer; background: var(--accent); color: var(--on-accent); border: none; border-radius: var(--radius-sm); }
        #submitBtn:disabled { background: var(--border); color: var(--muted); cursor: default; }
        #submitMsg { color: var(--ok); margin-top: .5rem; }
        #favMsg { font-size: .9rem; margin: -.5rem 0 1rem; }
        #favMsg:empty { display: none; }
        @media (min-width: 900px) {
          body { max-width: 1000px; }
          nav { max-width: 600px; }
          #view-group-order { max-width: 640px; }
          .menu-layout { display: grid; grid-template-columns: minmax(0, 1fr) 340px; gap: 1.5rem; align-items: start; }
          .menu-list { padding-bottom: 0; }
          .cart { position: sticky; top: 1rem; bottom: auto; left: auto; right: auto; z-index: auto; max-width: none; margin: 0; max-height: calc(100vh - 2rem); transform: none; visibility: visible; border: 1px solid var(--border); border-radius: var(--radius); box-shadow: var(--shadow); padding: 1rem; }
          .cart-bar, .cart-backdrop, .cart-close { display: none !important; }
        }
        table { width: 100%; border-collapse: collapse; background: var(--surface); }
        table th, table td { text-align: left; padding: .4rem .5rem; border-bottom: 1px solid var(--border); }
        table th { background: var(--surface-2); }
        .total-row td { font-weight: bold; border-top: 2px solid var(--border); }
        .empty-msg { color: var(--muted); margin: 1rem 0; }
        #favorites-box { display: none; align-items: center; gap: .75rem; background: var(--accent-soft); border: 1px solid var(--accent-border); border-radius: var(--radius-sm); padding: .6rem .75rem; margin-bottom: 1rem; }
        #favorites-box.visible { display: flex; }
        @keyframes favGlow {
          0% { box-shadow: 0 0 0 0 var(--accent); }
          35% { box-shadow: 0 0 0 4px var(--accent-border), 0 0 18px var(--accent); }
          100% { box-shadow: 0 0 0 0 transparent; }
        }
        #favorites-box.flash { animation: favGlow 1.2s ease-out; }
        @media (prefers-reduced-motion: reduce) {
          #favorites-box.flash { animation: none; outline: 2px solid var(--accent); }
          #saveFavBtn, #submitBtn, #favorites-box button, #copy-btn { transition: none; }
        }
        #favorites-text { flex: 1; font-size: .95rem; white-space: pre-line; }
        #favorites-box button, #copy-btn, #wa-btn { padding: .45rem .9rem; cursor: pointer; background: var(--accent); color: var(--on-accent); border: none; border-radius: var(--radius-sm); font-size: .9rem; white-space: nowrap; }
        #saveFavBtn { width: 100%; min-height: 44px; margin-top: .75rem; font-size: .95rem; cursor: pointer; background: transparent; color: var(--accent); border: 1px solid var(--accent); border-radius: var(--radius-sm); }
        #saveFavBtn, #submitBtn, #favorites-box button, #copy-btn { transition: background-color .2s, color .2s, border-color .2s; }
        #saveFavBtn.saved, #submitBtn.saved { background: var(--ok); color: var(--on-accent); border: 1px solid var(--ok); }
        #favorites-box button.saved, #copy-btn.saved { background: var(--ok); color: var(--on-accent); }
        #saveFavMsg { margin-top: .5rem; }
        .header-actions { display: flex; align-items: center; gap: .75rem; }
        .theme-btn { width: 36px; height: 36px; cursor: pointer; font-size: 1rem; line-height: 1; background: transparent; color: var(--text); border: 1px solid var(--border); border-radius: var(--radius-sm); }
        a.logout { font-size: .85rem; color: var(--muted); text-decoration: none; }
        a.logout:hover { text-decoration: underline; }
        #groupOrderDate { color: var(--muted); font-size: .85rem; margin-bottom: 1rem; }
        #order-text { background: var(--code-bg); color: var(--code-text); border: 1px solid var(--border); border-radius: var(--radius-sm); padding: 1rem; white-space: pre-wrap; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; margin-bottom: 1rem; cursor: pointer; }
        .tip-icon { cursor: help; color: var(--muted); font-size: .8rem; margin-left: .25rem; line-height: 1; user-select: none; }
        #tooltip { display: none; position: fixed; background: var(--code-bg); color: var(--code-text); font-size: .8rem;
          padding: .4rem .6rem; border-radius: var(--radius-sm); width: 240px; white-space: normal; line-height: 1.4;
          z-index: 9999; pointer-events: none; }
        #tooltip::before { content: ''; position: absolute; bottom: 100%; left: 16px;
          border: 5px solid transparent; border-bottom-color: var(--code-bg); }
      </style>
    </head>
    <body>
      <div id="tooltip"></div>
      <div id="liveMsg" class="sr-only" role="status" aria-live="polite"></div>
      <header>
        <h1>Al Noor — Hi, $nickname</h1>
        <div class="header-actions">
          <button id="themeBtn" class="theme-btn" type="button"></button>
          <a class="logout" href="?logout=1">Logout</a>
        </div>
      </header>
      <nav>
        <button class="active" data-tab="menu" onclick="showTab('menu')">Menu</button>
        <button data-tab="group-order" onclick="showTab('group-order')">Group order</button>
      </nav>

      <!-- ORDER VIEW -->
      <div id="view-menu" class="view active">
        <div class="menu-layout">
          <div class="menu-list">
            <div id="favorites-box">
              <span id="favorites-text"></span>
              <button onclick="applyFavorites(this)">Select my favorites</button>
            </div>
            <div id="favMsg"></div>
            <div id="menu-container"></div>
          </div>
          <aside id="cart" class="cart" tabindex="-1" aria-label="Your cart">
            <div class="cart-head">
              <h2>Your cart</h2>
              <button type="button" id="cartClose" class="cart-close" aria-label="Close cart">×</button>
            </div>
            <div id="cart-items"></div>
            <div class="cart-total"><span>Total</span><strong><span id="totalPrice">0</span> HUF</strong></div>
            <div class="footer-actions">
              <button id="submitBtn" onclick="submitOrder()">Submit Order</button>
            </div>
            <div id="submitMsg"></div>
            <button type="button" id="saveFavBtn" onclick="saveFavorite()">☆ Save as favorite</button>
            <div id="saveFavMsg"></div>
          </aside>
        </div>
        <div id="cartBackdrop" class="cart-backdrop"></div>
        <div class="cart-bar">
          <div class="cart-bar-inner">
            <button type="button" id="cartOpen">
              <span><span id="cartCount">No items yet</span> · <span id="cartBarTotal">0 HUF</span></span>
              <span class="cart-bar-cta">View cart</span>
            </button>
          </div>
        </div>
      </div>

      <!-- SUMMARY VIEW -->
      <div id="view-group-order" class="view">
        <div id="groupOrderDate"></div>
        <div id="group-order-container"></div>
      </div>

      <script>
      const MENU_RAW = $menuJs;
      const RESTAURANT_WHATSAPP = $waNumberJs;

      // Normalize: values may be plain int or {price, description}
      // description may be a string or {en, hu}
      const MENU = {};
      for (const [cat, dishes] of Object.entries(MENU_RAW)) {
        MENU[cat] = {};
        for (const [dish, val] of Object.entries(dishes)) {
          MENU[cat][dish] = typeof val === 'object' ? val : { price: val };
        }
      }

      function tipContent(desc) {
        if (!desc) return null;
        if (typeof desc === 'string') return desc;
        const lines = [];
        if (desc.en) lines.push('🇬🇧 ' + desc.en);
        if (desc.hu) lines.push('🇭🇺 ' + desc.hu);
        return lines.join('||');
      }

      function escHtml(s) {
        const d = document.createElement('div');
        d.textContent = String(s);
        return d.innerHTML;
      }

      // qty map: dish name -> qty
      const qty = {};

      function showTab(name) {
        document.querySelectorAll('.view').forEach(v => v.classList.remove('active'));
        document.querySelectorAll('nav button').forEach(b => b.classList.remove('active'));
        document.getElementById('view-' + name).classList.add('active');
        document.querySelector('nav button[data-tab="' + name + '"]').classList.add('active');
        if (name === 'group-order') loadGroupOrder();
      }

      const MAX_QTY = 9;
      const rows = {};   // dish -> { row, val, add, inc }

      function stepperHtml(q) {
        return '<button type="button" data-act="dec">−</button>' +
          '<span class="qty-val">' + q + '</span>' +
          '<button type="button" data-act="inc">+</button>';
      }

      function buildMenu() {
        const container = document.getElementById('menu-container');
        container.innerHTML = '';
        for (const [cat, dishes] of Object.entries(MENU)) {
          const sec = document.createElement('div');
          sec.className = 'category';
          const h2 = document.createElement('h2');
          h2.textContent = cat;
          sec.appendChild(h2);
          for (const [dish, info] of Object.entries(dishes)) {
            if (!qty[dish]) qty[dish] = 0;
            const row = document.createElement('div');
            row.className = 'dish-row';
            row.dataset.dish = dish;
            const tc = tipContent(info.description);
            const tipHtml = tc
              ? '<span class="tip-icon" tabindex="0" data-tip="' + escHtml(tc) + '">ⓘ</span>'
              : '';
            row.innerHTML =
              '<div class="dish-info"><span class="dish-name">' + escHtml(dish) + tipHtml + '</span>' +
              '<span class="dish-price">' + info.price.toLocaleString('hu-HU') + ' HUF</span></div>' +
              '<button type="button" class="add-btn" data-act="inc">Add</button>' +
              '<div class="stepper">' + stepperHtml(0) + '</div>';
            const add = row.querySelector('.add-btn');
            const inc = row.querySelector('.stepper [data-act="inc"]');
            const dec = row.querySelector('.stepper [data-act="dec"]');
            add.setAttribute('aria-label', 'Add ' + dish);
            inc.setAttribute('aria-label', 'One more ' + dish);
            dec.setAttribute('aria-label', 'One less ' + dish);
            rows[dish] = { row, val: row.querySelector('.qty-val'), add, inc };
            sec.appendChild(row);
          }
          container.appendChild(sec);
        }
        syncUI();
      }

      function changeQty(dish, delta) {
        const before = qty[dish] || 0;
        qty[dish] = Math.max(0, Math.min(MAX_QTY, before + delta));
        if (qty[dish] !== before) {
          document.getElementById('submitMsg').textContent = '';
          document.getElementById('saveFavMsg').textContent = '';
          syncUI();
        }
      }

      // Single place that pushes the qty map into the menu rows, cart bar and cart panel.
      function syncUI() {
        let total = 0, count = 0;
        for (const dishes of Object.values(MENU)) {
          for (const [dish, info] of Object.entries(dishes)) {
            const q = qty[dish] || 0;
            total += q * info.price;
            count += q;
            const r = rows[dish];
            if (r) {
              r.val.textContent = q;
              r.row.classList.toggle('has-qty', q > 0);
              r.inc.disabled = q >= MAX_QTY;
            }
          }
        }
        const totalText = total.toLocaleString('hu-HU');
        document.getElementById('totalPrice').textContent = totalText;
        document.getElementById('cartBarTotal').textContent = totalText + ' HUF';
        document.getElementById('cartCount').textContent =
          count === 0 ? 'No items yet' : count + (count === 1 ? ' item' : ' items');
        document.getElementById('saveFavBtn').title =
          count === 0 ? 'The cart is empty: this saves an empty list and clears your favorites' : '';
        renderCart();
      }

      function renderCart() {
        const cart = document.getElementById('cart');
        const list = document.getElementById('cart-items');
        const active = document.activeElement;
        const line = active && active.closest ? active.closest('.cart-line') : null;
        const keep = line && list.contains(line) ? { dish: line.dataset.dish, act: active.dataset.act } : null;
        list.textContent = '';
        let n = 0;
        for (const dishes of Object.values(MENU)) {
          for (const [dish, info] of Object.entries(dishes)) {
            const q = qty[dish] || 0;
            if (q <= 0) continue;
            n++;
            const el = document.createElement('div');
            el.className = 'cart-line';
            el.dataset.dish = dish;
            el.innerHTML =
              '<div class="cart-line-name">' + escHtml(dish) +
                '<div class="cart-line-sub">' + (q * info.price).toLocaleString('hu-HU') + ' HUF</div></div>' +
              '<div class="stepper">' + stepperHtml(q) + '</div>';
            const inc = el.querySelector('[data-act="inc"]');
            el.querySelector('[data-act="dec"]').setAttribute('aria-label', 'One less ' + dish);
            inc.setAttribute('aria-label', 'One more ' + dish);
            inc.disabled = q >= MAX_QTY;
            list.appendChild(el);
          }
        }
        if (n === 0) {
          const p = document.createElement('p');
          p.className = 'cart-empty';
          p.textContent = 'Nothing selected yet. Submitting now clears any order you saved earlier.';
          list.appendChild(p);
        }
        if (keep) {
          let target = null;
          list.querySelectorAll('.cart-line').forEach(l => {
            if (l.dataset.dish === keep.dish) target = l.querySelector('[data-act="' + keep.act + '"]');
          });
          (target && !target.disabled ? target : cart).focus();
        }
      }

      // One delegated handler for the menu rows and the cart lines
      document.getElementById('view-menu').addEventListener('click', e => {
        const btn = e.target.closest ? e.target.closest('button[data-act]') : null;
        if (!btn) return;
        const holder = btn.closest('[data-dish]');
        if (!holder) return;
        const dish = holder.dataset.dish;
        changeQty(dish, btn.dataset.act === 'inc' ? 1 : -1);
        // If the clicked button just got hidden (Add <-> stepper), keep keyboard focus on the visible one
        // (a cart line that was re-rendered is detached; renderCart() already restored its focus)
        if (btn.isConnected && btn.offsetParent === null && rows[dish]) (qty[dish] > 0 ? rows[dish].inc : rows[dish].add).focus();
      });

      const cartEl = document.getElementById('cart');
      const cartBackdrop = document.getElementById('cartBackdrop');
      function openCart() {
        cartEl.classList.add('open');
        cartBackdrop.classList.add('open');
        document.getElementById('cartClose').focus();
      }
      function closeCart() {
        cartEl.classList.remove('open');
        cartBackdrop.classList.remove('open');
        document.getElementById('cartOpen').focus();
      }
      function announce(text) { document.getElementById('liveMsg').textContent = text; }
      document.getElementById('cartOpen').addEventListener('click', openCart);
      document.getElementById('cartClose').addEventListener('click', closeCart);
      cartBackdrop.addEventListener('click', closeCart);
      document.addEventListener('keydown', e => {
        if (e.key === 'Escape' && cartEl.classList.contains('open')) closeCart();
      });

      async function apiFetch(url, opts) {
        const res = await fetch(url, opts);
        if (res.status === 401) { location.href = location.pathname; return null; }
        return res;
      }

      async function loadExistingOrder() {
        const res = await apiFetch('?action=my_order');
        if (!res) return;
        const data = await res.json();
        if (data.items) {
          data.items.forEach(item => { qty[item.dish] = item.qty; });
          syncUI();
        }
      }

      // Current selection as [{dish, price, qty}], in menu order
      function selectedItems() {
        const items = [];
        for (const dishes of Object.values(MENU)) {
          for (const [dish, info] of Object.entries(dishes)) {
            if ((qty[dish] || 0) > 0) items.push({ dish, price: info.price, qty: qty[dish] });
          }
        }
        return items;
      }

      async function submitOrder() {
        const btn = document.getElementById('submitBtn');
        const msg = document.getElementById('submitMsg');
        const items = selectedItems();
        btn.disabled = true;
        msg.textContent = '';
        try {
          const res = await apiFetch('?action=save_order', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ items })
          });
          if (!res) return; // 401: apiFetch is redirecting to login
          const data = await res.json();
          if (data.ok) {
            confirmOnButton(btn, items.length === 0 ? '✓ Order cleared' : '✓ Submitted');
            announce(items.length === 0 ? 'Order cleared' : 'Order submitted');
          } else {
            msg.style.color = 'var(--err)';
            msg.textContent = data.error || 'Error saving order.';
          }
        } catch (e) {
          msg.style.color = 'var(--err)';
          msg.textContent = 'Could not reach the server. Please try again.';
        } finally {
          btn.disabled = false;
        }
      }

      // Favorites: array of {dish, qty}, or null when the user has none
      let favItems = null;

      let flashTimer = null;
      function renderFavorites(flash) {
        const box = document.getElementById('favorites-box');
        if (!favItems || favItems.length === 0) {
          box.classList.remove('visible');
          return;
        }
        document.getElementById('favorites-text').textContent =
          'My favorites:\\n' + favItems.map(i => '- ' + i.qty + 'x ' + i.dish).join('\\n');
        box.classList.add('visible');
        if (flash) {
          box.classList.remove('flash');
          void box.offsetWidth; // restart the animation if it is already running
          box.classList.add('flash');
          clearTimeout(flashTimer);
          flashTimer = setTimeout(() => box.classList.remove('flash'), 1300);
        }
      }

      async function loadFavorites() {
        const res = await apiFetch('?action=get_favorites');
        if (!res) return;
        const data = await res.json();
        favItems = data.items || null;
        renderFavorites();
      }

      function refreshQuantities() {
        syncUI();
      }

      function applyFavorites(btn) {
        if (!favItems) return;
        const known = new Set();
        for (const dishes of Object.values(MENU)) {
          for (const dish of Object.keys(dishes)) known.add(dish);
        }
        for (const dish of Object.keys(qty)) qty[dish] = 0;
        let skipped = 0;
        favItems.forEach(item => {
          if (known.has(item.dish)) qty[item.dish] = Math.max(0, Math.min(9, item.qty));
          else skipped++;
        });
        refreshQuantities();
        // Success is just the checkmark; only the skipped-dishes warning needs text
        const msg = document.getElementById('favMsg');
        msg.style.color = 'var(--warn)';
        msg.textContent = skipped ? skipped + ' favorite dish(es) no longer on the menu were skipped.' : '';
        if (btn) confirmOnButton(btn, '✓ Selected');
        announce('Favorites selected');
      }

      // Brief green confirmation on a button (e.g. "✓ Saved"), then back to its normal label
      function confirmOnButton(btn, text) {
        if (btn.dataset.label === undefined) btn.dataset.label = btn.textContent;
        btn.classList.add('saved');
        btn.textContent = text;
        clearTimeout(btn.confirmTimer);
        btn.confirmTimer = setTimeout(() => {
          btn.classList.remove('saved');
          btn.textContent = btn.dataset.label;
        }, 1500);
      }

      async function saveFavorite(overwrite) {
        const btn = document.getElementById('saveFavBtn');
        const msg = document.getElementById('saveFavMsg');
        btn.disabled = true;
        msg.textContent = '';
        try {
          const res = await apiFetch('?action=save_favorite', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
              items: selectedItems().map(i => ({ dish: i.dish, qty: i.qty })),
              overwrite: overwrite === true
            })
          });
          if (!res) return; // 401: apiFetch is redirecting to login
          const data = await res.json();
          if (res.status === 409) {
            if (confirm('You already have saved favorites. Overwrite them?')) await saveFavorite(true);
            return;
          }
          if (data.ok) {
            favItems = data.items;
            renderFavorites(true);
            confirmOnButton(btn, '✓ Saved');
            announce(data.items.length ? 'Favorites saved' : 'Favorites cleared');
          } else {
            msg.style.color = 'var(--err)';
            msg.textContent = data.error || 'Error saving favorites.';
          }
        } catch (e) {
          msg.style.color = 'var(--err)';
          msg.textContent = 'Could not reach the server. Please try again.';
        } finally {
          btn.disabled = false;
        }
      }

      async function loadGroupOrder() {
        const container = document.getElementById('group-order-container');
        const dateEl = document.getElementById('groupOrderDate');
        container.innerHTML = 'Loading...';
        dateEl.textContent = 'Date: ' + new Date().toLocaleDateString('hu-HU');
        const res = await apiFetch('?action=today_summary');
        if (!res) return;
        const data = await res.json();
        if (!data.dishes || data.dishes.length === 0) {
          container.innerHTML = '<p class="empty-msg">No orders placed yet today.</p>';
          return;
        }
        const NL = String.fromCharCode(10);
        const GROUP_OF_CAT = {
          'Sides': 'sides', 'Chapati': 'sides', 'Raita, Salad': 'sides',
          'Soups': 'others', 'Starters': 'others', 'Tea': 'others', 'Dessert': 'others', 'Drinks': 'others'
        };
        const dishGroup = {};
        for (const [cat, dishes] of Object.entries(MENU)) {
          for (const dish of Object.keys(dishes)) dishGroup[dish] = GROUP_OF_CAT[cat] || 'dishes';
        }
        const buckets = { dishes: [], sides: [], others: [] };
        for (const d of data.dishes) {
          buckets[dishGroup[d.dish] || 'others'].push(d.qty + 'x ' + d.dish);
        }
        const orderText = [...buckets.dishes, ...buckets.sides, ...buckets.others].join(NL);
        let html =
          '<pre id="order-text" title="Click to copy">' + escHtml(orderText) + '</pre>' +
          '<div style="display:flex;gap:.5rem;flex-wrap:wrap;margin-bottom:1.5rem">' +
          '<button id="copy-btn" onclick="copyOrder()">Copy order</button>' +
          '<button id="wa-btn" onclick="sendWhatsApp()">Send via WhatsApp</button></div>';
        for (const user of data.users) {
          const rows = user.items.map(i =>
            '<tr><td>' + escHtml(i.dish) + '</td><td>' + i.qty + '</td><td>' + (i.price * i.qty).toLocaleString('hu-HU') + ' HUF</td></tr>'
          ).join('');
          html +=
            '<h3 style="margin:1.25rem 0 .4rem">' + escHtml(user.nickname) + '</h3>' +
            '<table>' +
            '<thead><tr><th>Dish</th><th>Qty</th><th>Subtotal</th></tr></thead>' +
            '<tbody>' + rows + '</tbody>' +
            '<tfoot><tr class="total-row"><td colspan="2">Total</td><td>' + user.total.toLocaleString('hu-HU') + ' HUF</td></tr></tfoot>' +
            '</table>';
        }
        container.innerHTML = html;
        document.getElementById('order-text').addEventListener('click', copyOrder);
      }

      function copyOrder() {
        const el = document.getElementById('order-text');
        if (!el) return;
        navigator.clipboard.writeText(el.textContent).then(() => {
          const btn = document.getElementById('copy-btn');
          if (btn) confirmOnButton(btn, '✓ Copied');
          announce('Order copied');
        });
      }

      function sendWhatsApp() {
        const el = document.getElementById('order-text');
        if (!el) return;
        const NL = String.fromCharCode(10);
        const text = 'Dear Al Noor,' + NL + NL + "We'd like to order the following dishes for take away:" + NL + NL + el.textContent;
        window.open('https://wa.me/' + RESTAURANT_WHATSAPP + '?text=' + encodeURIComponent(text), '_blank', 'noopener');
      }

      // Tooltip
      const tooltip = document.getElementById('tooltip');
      let activeIcon = null;

      function showTip(el) {
        activeIcon = el;
        tooltip.innerHTML = el.dataset.tip.split('||').map(escHtml).join('<br>');
        tooltip.style.display = 'block';
        const r = el.getBoundingClientRect();
        const tw = tooltip.offsetWidth;
        let left = r.left + r.width / 2 - 16;
        if (left + tw > window.innerWidth - 8) left = window.innerWidth - tw - 8;
        if (left < 8) left = 8;
        tooltip.style.left = left + 'px';
        tooltip.style.top = (r.bottom + 8) + 'px';
      }

      function hideTip() {
        tooltip.style.display = 'none';
        activeIcon = null;
      }

      // e.target can be a document/window/text node, which has no closest()
      function tipEl(t) {
        return t && typeof t.closest === 'function' ? t.closest('[data-tip]') : null;
      }

      // Mouse
      document.addEventListener('mouseover', e => {
        const el = tipEl(e.target);
        if (el) showTip(el); else if (!tooltip.contains(e.target)) hideTip();
      });
      document.addEventListener('mouseout', e => {
        if (tipEl(e.target) && !tipEl(e.relatedTarget)) hideTip();
      });

      // Keyboard
      document.addEventListener('focus', e => {
        const el = tipEl(e.target);
        if (el) showTip(el);
      }, true);
      document.addEventListener('blur', e => {
        if (tipEl(e.target)) hideTip();
      }, true);

      // Touch: tap icon to toggle, tap anywhere else to dismiss
      document.addEventListener('touchstart', e => {
        const el = tipEl(e.target);
        if (el) {
          if (activeIcon === el) { hideTip(); }
          else { showTip(el); }
          e.preventDefault();
        } else {
          hideTip();
        }
      }, { passive: false });

      // Theme toggle: follows the OS until the user forces light or dark
      const themeBtn = document.getElementById('themeBtn');
      const darkQuery = window.matchMedia('(prefers-color-scheme: dark)');
      function currentTheme() {
        const forced = document.documentElement.getAttribute('data-theme');
        return forced || (darkQuery.matches ? 'dark' : 'light');
      }
      function updateThemeBtn() {
        const goingTo = currentTheme() === 'dark' ? 'light' : 'dark';
        themeBtn.textContent = goingTo === 'light' ? '\u2600\uFE0F' : '\uD83C\uDF19';
        themeBtn.setAttribute('aria-label', 'Switch to ' + goingTo + ' mode');
        themeBtn.title = 'Switch to ' + goingTo + ' mode';
      }
      themeBtn.addEventListener('click', () => {
        const next = currentTheme() === 'dark' ? 'light' : 'dark';
        document.documentElement.setAttribute('data-theme', next);
        try { localStorage.setItem('theme', next); } catch (e) {}
        setThemeMeta(next);
        updateThemeBtn();
      });
      darkQuery.addEventListener('change', updateThemeBtn);
      updateThemeBtn();

      // Init
      buildMenu();
      loadExistingOrder();
      loadFavorites();
      </script>
    </body>
    </html>
    HTML;
}
