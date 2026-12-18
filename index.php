<?php
/**
 * لوحة تجميع وتوثيق ومتابعة البلاغات — ملف واحد (PHP 7.4+)
 * كل حاجة جوه الملف: تسجيل دخول + إضافة هدف + توليد كل اللينكات والبحث
 * + سجل بلاغات + تصدير CSV + إشعار تيليجرام اختياري.
 */
declare(strict_types=1);
error_reporting(E_ALL);
ini_set('display_errors', '0');

/* ==================== الإعدادات ==================== */
const ADMIN_PASS = 'mxa3607';          // ← غيّرها
const TG_TOKEN   = '';                  // ← سيبها فاضية لو مش عايز إشعارات
const TG_CHAT    = '';                  // ← chat_id بتاعك
define('DATA_DIR', __DIR__ . '/odata');
define('EV_DIR', DATA_DIR . '/evidence');

/* ==================== التخزين ==================== */
function ensure_dir(): void {
    if (!is_dir(DATA_DIR)) { @mkdir(DATA_DIR, 0775, true); }
    if (!is_dir(EV_DIR)) { @mkdir(EV_DIR, 0775, true); }
    if (!file_exists(DATA_DIR . '/.htaccess')) {
        @file_put_contents(DATA_DIR . '/.htaccess', "Require all denied\nDeny from all\n");
    }
    if (!file_exists(DATA_DIR . '/index.html')) { @file_put_contents(DATA_DIR . '/index.html', ''); }
}
function db(): array {
    ensure_dir();
    $f = DATA_DIR . '/targets.json';
    if (!file_exists($f)) { return ['targets' => []]; }
    $j = json_decode((string)@file_get_contents($f), true);
    if (!is_array($j) || !isset($j['targets'])) { return ['targets' => []]; }
    return $j;
}
function db_save(array $d): void {
    ensure_dir();
    @file_put_contents(DATA_DIR . '/targets.json', json_encode($d, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
}
function uid(): string { return substr(bin2hex(random_bytes(6)), 0, 10); }

/* ==================== أدوات ==================== */
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function post(string $k, string $d = ''): string { return trim((string)($_POST[$k] ?? $d)); }
function get(string $k, string $d = ''): string { return trim((string)($_GET[$k] ?? $d)); }

function tg(string $text): void {
    if (TG_TOKEN === '' || TG_CHAT === '') { return; }
    $url = 'https://api.telegram.org/bot' . TG_TOKEN . '/sendMessage';
    $ch = @curl_init($url);
    if (!$ch) { return; }
    @curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_POSTFIELDS => ['chat_id' => TG_CHAT, 'text' => $text, 'disable_web_page_preview' => 'true'],
    ]);
    @curl_exec($ch);
    @curl_close($ch);
}

/* ---------- الرقم ---------- */
function phone_digits(string $raw): string {
    $d = preg_replace('/[^0-9]/', '', $raw);
    if (strlen($d) > 11 && substr($d, 0, 2) === '00') { $d = substr($d, 2); }
    return (string)$d;
}
/** @return array{local:string,intl:string,digits:string,country:string} */
function phone_parts(string $raw): array {
    $d = phone_digits($raw);
    $local = ''; $intl = ''; $country = '';
    if ($d === '') { return ['local' => '', 'intl' => '', 'digits' => '', 'country' => '']; }

    if (strlen($d) === 11 && $d[0] === '0') {                 // 01012345678
        $local = $d; $intl = '20' . substr($d, 1); $country = 'مصر';
    } elseif (strlen($d) === 12 && substr($d, 0, 2) === '20') { // 201012345678
        $intl = $d; $local = '0' . substr($d, 2); $country = 'مصر';
    } elseif (strlen($d) === 10 && $d[0] !== '0') {            // 1012345678
        $local = '0' . $d; $intl = '20' . $d; $country = 'مصر';
    } elseif (strlen($d) === 13 && substr($d, 0, 3) === '966') { // السعودية
        $intl = $d; $local = '0' . substr($d, 3); $country = 'السعودية';
    } elseif (strlen($d) === 12 && substr($d, 0, 3) === '971') { // الإمارات
        $intl = $d; $local = '0' . substr($d, 3); $country = 'الإمارات';
    } elseif (strlen($d) === 12 && substr($d, 0, 3) === '965') {
        $intl = $d; $local = substr($d, 3); $country = 'الكويت';
    } elseif (strlen($d) === 11 && substr($d, 0, 3) === '974') {
        $intl = $d; $local = substr($d, 3); $country = 'قطر';
    } else {
        $intl = $d; $local = $d; $country = 'غير معروف';
    }
    return ['local' => $local, 'intl' => $intl, 'digits' => $d, 'country' => $country];
}
function egypt_operator(string $local): string {
    $p = substr($local, 0, 3);
    $map = ['010' => 'فودافون', '011' => 'اتصالات', '012' => 'أورنج', '015' => 'WE'];
    return $map[$p] ?? '';
}
function landline_area(string $local): string {
    $map = [
        '02' => 'القاهرة والجيزة', '03' => 'الإسكندرية', '040' => 'الغربية', '045' => 'البحيرة',
        '046' => 'كفر الشيخ', '047' => 'الدقهلية', '048' => 'المنوفية', '050' => 'دمياط',
        '055' => 'الشرقية', '057' => 'الإسماعيلية', '064' => 'بورسعيد', '065' => 'السويس',
        '066' => 'شمال سيناء', '068' => 'جنوب سيناء', '069' => 'البحر الأحمر', '082' => 'بني سويف',
        '084' => 'الفيوم', '086' => 'المنيا', '088' => 'أسيوط', '092' => 'الأقصر', '095' => 'قنا',
        '096' => 'سوهاج', '097' => 'أسوان',
    ];
    if ($local === '') { return ''; }
    foreach ([3, 2] as $len) {
        $k = substr($local, 0, $len);
        if (isset($map[$k])) { return $map[$k]; }
    }
    return '';
}
function phone_variants(array $p): array {
    if ($p['digits'] === '') { return []; }
    $out = [];
    if ($p['local'] !== '') { $out['محلي'] = $p['local']; }
    if ($p['intl'] !== '') {
        $out['دولي +'] = '+' . $p['intl'];
        $out['دولي بدون +'] = $p['intl'];
        $out['دولي 00'] = '00' . $p['intl'];
    }
    $out['أرقام فقط'] = $p['digits'];
    return $out;
}

/* ---------- اليوزر ---------- */
function clean_handle(string $v): string {
    $v = trim($v);
    if ($v === '') { return ''; }
    if (preg_match('~^https?://~i', $v)) {
        $parts = @parse_url($v);
        $path = trim((string)($parts['path'] ?? ''), '/');
        $segs = $path === '' ? [] : explode('/', $path);
        $cand = '';
        foreach ($segs as $s) {
            $s = trim($s);
            if ($s === '' || in_array(strtolower($s), ['in', 'user', 'users', 'u', 'add', 'id', 'profile.php', 'channel', 'c', 'pages', 'people'], true)) { continue; }
            $cand = $s;
            break;
        }
        $v = $cand !== '' ? $cand : trim((string)($parts['host'] ?? ''));
    }
    $v = preg_replace('~[?#].*$~', '', $v);
    $v = ltrim($v, '@');
    $v = rtrim($v, '/');
    return $v;
}

/* ---------- قوائم اللينكات ---------- */
function platforms(): array {
    return [
        ['فيسبوك', '📘', 'https://www.facebook.com/{u}'],
        ['انستجرام', '📸', 'https://www.instagram.com/{u}'],
        ['تيك توك', '🎵', 'https://www.tiktok.com/@{u}'],
        ['X / تويتر', '🐦', 'https://x.com/{u}'],
        ['تيليجرام', '✈️', 'https://t.me/{u}'],
        ['سناب شات', '👻', 'https://www.snapchat.com/add/{u}'],
        ['يوتيوب', '▶️', 'https://www.youtube.com/@{u}'],
        ['ثريدز', '🧵', 'https://www.threads.net/@{u}'],
        ['لينكدإن', '💼', 'https://www.linkedin.com/in/{u}'],
        ['بينتريست', '📌', 'https://www.pinterest.com/{u}'],
        ['ريديت', '👽', 'https://www.reddit.com/user/{u}'],
        ['جيت هاب', '💻', 'https://github.com/{u}'],
        ['تويتش', '🎮', 'https://www.twitch.tv/{u}'],
        ['ساوند كلاود', '🎧', 'https://soundcloud.com/{u}'],
        ['سبوتيفاي', '🎼', 'https://open.spotify.com/user/{u}'],
        ['ستيم', '🕹️', 'https://steamcommunity.com/id/{u}'],
        ['VK', '🅥', 'https://vk.com/{u}'],
        ['تليجرام (بحث)', '🔎', 'https://t.me/s/{u}'],
    ];
}
function search_engines(string $q): array {
    $e = rawurlencode($q);
    return [
        ['جوجل', 'https://www.google.com/search?q=' . $e . '&num=30'],
        ['بينج', 'https://www.bing.com/search?q=' . $e],
        ['ياندكس', 'https://yandex.com/search/?text=' . $e],
        ['دك دك جو', 'https://duckduckgo.com/?q=' . $e],
    ];
}
function dorks_phone(array $p): array {
    $v = array_values(phone_variants($p));
    $base = array_unique(array_filter([$p['local'], '+' . $p['intl'], $p['intl']]));
    $sites = ['facebook.com', 'instagram.com', 'linkedin.com', 't.me', 'olx.com.eg', 'twitter.com', 'x.com', 'tiktok.com'];
    $out = [];
    foreach ($base as $b) {
        $out[] = '"' . $b . '"';
    }
    foreach ($base as $b) {
        foreach ($sites as $s) {
            $out[] = '"' . $b . '" site:' . $s;
        }
    }
    if (isset($base[0])) {
        $out[] = '"' . $base[0] . '" (واتساب OR whatsapp OR للبيع OR شقة OR ايجار)';
        $out[] = '"' . $base[0] . '" filetype:pdf';
        $out[] = '"' . $base[0] . '" -site:facebook.com';
    }
    return array_values(array_unique($out));
}
function dorks_user(string $u): array {
    if ($u === '') { return []; }
    $out = [
        'site:facebook.com "' . $u . '"',
        'site:instagram.com "' . $u . '"',
        'site:tiktok.com "' . $u . '"',
        'site:t.me "' . $u . '"',
        'site:linkedin.com "' . $u . '"',
        'site:pastebin.com "' . $u . '"',
        '"' . $u . '" "@gmail.com" OR "@yahoo.com" OR "@hotmail.com"',
        '"' . $u . '" (phone OR mobile OR رقم OR واتس)',
        'intitle:"index of" "' . $u . '"',
    ];
    return $out;
}
function report_channels(): array {
    return [
        ['فيسبوك — انتحال شخصية', 'https://www.facebook.com/help/contact/295309487309948', 'نموذج رسمي، بيروح لفريق بشري مش روبوت'],
        ['فيسبوك — محتوى مخالف/تحرش', 'https://www.facebook.com/help/report_links', 'بلاغ محتوى محدد بلينك'],
        ['انستجرام — انتحال', 'https://help.instagram.com/contact/636276399721841', 'النموذج الرسمي للانتحال'],
        ['انستجرام — بلاغ محتوى', 'https://www.instagram.com/report/', 'من داخل الحساب/البوست'],
        ['تيك توك — انتحال', 'https://www.tiktok.com/legal/report/impersonation', 'نموذج رسمي'],
        ['تيك توك — محتوى', 'https://www.tiktok.com/community-guidelines/report', 'بلاغ فيديو/حساب'],
        ['X (تويتر) — انتحال', 'https://help.x.com/forms/report-impersonation', 'نموذج رسمي'],
        ['يوتيوب — إساءة', 'https://www.youtube.com/reportabuse', 'نموذج رسمي'],
        ['تيليجرام — إيميل', 'mailto:abuse@telegram.org', 'إيميل رسمي + لازم يكون فيه لينكات وأدلة'],
        ['تيليجرام — @notoscam', 'https://t.me/notoscam', 'بوت البلاغات الرسمي'],
        ['سناب شات — دعم', 'https://support.snapchat.com/', 'البلاغ من التطبيق + الدعم'],
        ['واتساب — بلاغ', 'https://faq.whatsapp.com/723616301337239', 'من التطبيق: البروفايل ← بلاغ'],
    ];
}
function tpl_impersonation(array $t): string {
    $link = $t['links'] !== '' ? trim(explode("\n", $t['links'])[0]) : '';
    return "Dear Trust & Safety Team,\n\n"
        . "I am reporting an account that impersonates me and uses my identity to mislead people.\n\n"
        . "Reported account: " . ($link !== '' ? $link : '(ضع اللينك)') . "\n"
        . "Username: @" . ($t['username'] !== '' ? $t['username'] : '(ضع اليوزر)') . "\n"
        . "Display name used by the account: " . $t['label'] . "\n"
        . "Phone number associated: " . ($t['phone'] !== '' ? $t['phone'] : '-') . "\n\n"
        . "Evidence:\n1) (لينك سكرين شوت أو أرشيف)\n2) (لينك بوست فيه انتحال)\n\n"
        . "This account is not affiliated with me in any way. I request removal of the account\n"
        . "and preservation of the relevant records.\n\n"
        . "Date: " . date('Y-m-d') . "\n"
        . "Name: (اسمك الحقيقي)\nContact: (إيميلك)\n";
}
function tpl_harassment(array $t): string {
    return "Dear Trust & Safety Team,\n\n"
        . "I am reporting repeated harassment and threats directed at me from the account below.\n\n"
        . "Account: " . ($t['links'] !== '' ? trim(explode("\n", $t['links'])[0]) : '(ضع اللينك)') . "\n"
        . "Username: @" . ($t['username'] !== '' ? $t['username'] : '(ضع اليوزر)') . "\n"
        . "Phone: " . ($t['phone'] !== '' ? $t['phone'] : '-') . "\n\n"
        . "Summary of the abuse:\n(اكتب هنا إيه اللي حصل، بالتواريخ)\n\n"
        . "Evidence attached:\n1) \n2) \n\n"
        . "I request review of this account under your harassment policy.\n\n"
        . "Date: " . date('Y-m-d') . "\nName: (اسمك)\n";
}
function tpl_dmca(array $t): string {
    return "DMCA Takedown Notice\n\n"
        . "1. Copyrighted work: (وصف العمل الأصلي + لينك النشر الأصلي)\n"
        . "2. Infringing material: (اللينك اللي بينتهك)\n"
        . "   Account: @" . ($t['username'] !== '' ? $t['username'] : '-') . "\n"
        . "3. My contact: (اسمك، إيميلك، تليفونك)\n"
        . "4. Good faith statement: I have a good faith belief that the use of the material\n"
        . "   described above is not authorized by the copyright owner, its agent, or the law.\n"
        . "5. Accuracy statement: The information in this notice is accurate, and under penalty\n"
        . "   of perjury, I am the owner or am authorized to act on behalf of the owner.\n\n"
        . "Signature: (اسمك)\nDate: " . date('Y-m-d') . "\n";
}
function tpl_telegram(array $t): string {
    return "To: abuse@telegram.org\n"
        . "Subject: Report - harassment / impersonation\n\n"
        . "Hello,\n\n"
        . "I would like to report an account on Telegram:\n"
        . "Account: " . ($t['username'] !== '' ? 'https://t.me/' . $t['username'] : '(ضع اللينك)') . "\n"
        . "Display name: " . $t['label'] . "\n"
        . "Phone (if known): " . ($t['phone'] !== '' ? $t['phone'] : '-') . "\n\n"
        . "Description:\n(إيه اللي بيحصل بالظبط + التواريخ)\n\n"
        . "Evidence:\n1) \n2) \n\n"
        . "Thank you,\n(اسمك)\n";
}

/* ==================== الدخول ==================== */
function auth_token(): string { return hash_hmac('sha256', 'zaka-osint-panel', ADMIN_PASS . '|' . __FILE__); }
function is_admin(): bool {
    return isset($_COOKIE['osint_auth']) && hash_equals(auth_token(), (string)$_COOKIE['osint_auth']);
}
function set_auth(bool $on): void {
    if ($on) {
        setcookie('osint_auth', auth_token(), ['expires' => time() + 86400 * 14, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
        $_COOKIE['osint_auth'] = auth_token();
    } else {
        setcookie('osint_auth', '', ['expires' => time() - 3600, 'path' => '/']);
        unset($_COOKIE['osint_auth']);
    }
}

/* ==================== المعالجة ==================== */
$notice = '';
$noticeType = 'ok';

if (($_POST['action'] ?? '') === 'login') {
    if (hash_equals(ADMIN_PASS, post('pass'))) {
        set_auth(true);
        header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?') . '?p=list');
        exit;
    }
    $notice = 'كلمة السر غلط'; $noticeType = 'err';
}
if (get('logout') === '1') { set_auth(false); $notice = 'خرجت'; }
if (get('p') === 'logout') { set_auth(false); header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?')); exit; }

$data = db();

if (is_admin()) {
    $action = post('action');
    if ($action === 'add_target') {
        $t = [
            'id' => uid(),
            'label' => post('label') !== '' ? post('label') : 'هدف بدون اسم',
            'phone' => post('phone'),
            'email' => post('email'),
            'username' => clean_handle(post('username')),
            'links' => post('links'),
            'notes' => post('notes'),
            'created' => date('Y-m-d H:i'),
            'reports' => [],
            'evidence' => [],
            'scan' => [],
        ];
        $data['targets'][] = $t;
        db_save($data);
        tg("🎯 هدف جديد في اللوحة: {$t['label']}\nرقم: " . ($t['phone'] ?: '-') . "\nيوزر: " . ($t['username'] ?: '-'));
        header('Location: ?p=target&id=' . $t['id']);
        exit;
    }
    if ($action === 'save_target') {
        foreach ($data['targets'] as &$t) {
            if ($t['id'] === post('id')) {
                $t['label'] = post('label') ?: $t['label'];
                $t['phone'] = post('phone');
                $t['email'] = post('email');
                $t['username'] = clean_handle(post('username'));
                $t['links'] = post('links');
                $t['notes'] = post('notes');
            }
        }
        unset($t);
        db_save($data);
        $notice = 'تم الحفظ';
        header('Location: ?p=target&id=' . post('id') . '&saved=1');
        exit;
    }
    if ($action === 'del_target') {
        $data['targets'] = array_values(array_filter($data['targets'], fn($t) => $t['id'] !== post('id')));
        db_save($data);
        header('Location: ?p=list&deleted=1');
        exit;
    }
    if ($action === 'add_report') {
        foreach ($data['targets'] as &$t) {
            if ($t['id'] === post('tid')) {
                $t['reports'][] = [
                    'id' => uid(),
                    'platform' => post('platform') ?: 'غير محدد',
                    'type' => post('rtype') ?: 'محتوى',
                    'date' => post('rdate') ?: date('Y-m-d'),
                    'status' => post('status') ?: 'قيد الانتظار',
                    'evidence' => post('evidence'),
                    'notes' => post('rnotes'),
                    'added' => date('Y-m-d H:i'),
                ];
                tg("📮 بلاغ جديد: {$t['label']} — " . post('platform') . ' (' . post('rtype') . ')');
                $rid = $t['id'];
            }
        }
        unset($t);
        db_save($data);
        header('Location: ?p=target&id=' . post('tid') . '#reports');
        exit;
    }
    if ($action === 'del_report') {
        foreach ($data['targets'] as &$t) {
            if ($t['id'] === post('tid')) {
                $t['reports'] = array_values(array_filter($t['reports'], fn($r) => $r['id'] !== post('rid')));
            }
        }
        unset($t);
        db_save($data);
        header('Location: ?p=target&id=' . post('tid') . '#reports');
        exit;
    }
    if ($action === 'upload_evidence') {
        $tid = post('tid');
        if (!empty($_FILES['evfile']) && is_uploaded_file($_FILES['evfile']['tmp_name'])) {
            $f = $_FILES['evfile'];
            $raw = (string)@file_get_contents($f['tmp_name']);
            $sha = hash('sha256', $raw);
            $ext = strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION));
            if (!preg_match('/^[a-z0-9]{0,6}$/', $ext)) { $ext = ''; }
            $eid = uid();
            $stored = $eid . ($ext !== '' ? '.' . $ext : '');
            @move_uploaded_file($f['tmp_name'], EV_DIR . '/' . $stored);
            foreach ($data['targets'] as &$t) {
                if ($t['id'] !== $tid) { continue; }
                if (!isset($t['evidence']) || !is_array($t['evidence'])) { $t['evidence'] = []; }
                $t['evidence'][] = [
                    'id' => $eid,
                    'file' => $stored,
                    'name' => (string)$f['name'],
                    'size' => (int)$f['size'],
                    'sha256' => $sha,
                    'added' => date('Y-m-d H:i:s'),
                ];
            }
            unset($t);
            db_save($data);
            tg("📎 دليل جديد اتأرشف: {$f['name']} (SHA256: " . substr($sha, 0, 16) . '…)');
        }
        header('Location: ?p=target&id=' . $tid . '#evidence');
        exit;
    }
    if (get('p') === 'file' && get('id') !== '') {
        foreach ($data['targets'] as $t) {
            foreach (($t['evidence'] ?? []) as $ev) {
                if ($ev['id'] !== get('id')) { continue; }
                $path = EV_DIR . '/' . $ev['file'];
                if (!is_file($path)) { http_response_code(404); echo 'الملف مش موجود'; exit; }
                header('Content-Type: application/octet-stream');
                header('Content-Disposition: attachment; filename="' . rawurlencode($ev['name']) . '"');
                header('Content-Length: ' . filesize($path));
                readfile($path);
                exit;
            }
        }
        http_response_code(404); echo 'مش موجود'; exit;
    }
    if ($action === 'del_evidence') {
        foreach ($data['targets'] as &$t) {
            if ($t['id'] !== post('tid')) { continue; }
            $keep = [];
            foreach (($t['evidence'] ?? []) as $ev) {
                if ($ev['id'] === post('evid')) {
                    @unlink(EV_DIR . '/' . $ev['file']);
                } else { $keep[] = $ev; }
            }
            $t['evidence'] = $keep;
        }
        unset($t);
        db_save($data);
        header('Location: ?p=target&id=' . post('tid') . '#evidence');
        exit;
    }
    if (get('scan') === '1' && get('id') !== '') {
        $tid = get('id');
        $handle = '';
        $links = '';
        foreach ($data['targets'] as $t) {
            if ($t['id'] === $tid) { $handle = $t['username']; $links = $t['links']; }
        }
        $checks = [];
        if ($handle !== '') {
            foreach (platforms() as $pl) {
                $checks[] = [$pl[1] . ' ' . $pl[0], str_replace('{u}', rawurlencode($handle), $pl[2])];
            }
        }
        foreach (preg_split('/\R/', (string)$links) as $ln) {
            $ln = trim($ln);
            if ($ln === '' || !preg_match('#^https?://#i', $ln)) { continue; }
            $checks[] = ['لينك مباشر', $ln];
        }
        $results = [];
        if (function_exists('curl_multi_init')) {
        foreach (array_chunk($checks, 8) as $batch) {
            $mh = curl_multi_init();
            $hs = [];
            foreach ($batch as $i => $c) {
                $ch = curl_init($c[1]);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_MAXREDIRS => 4,
                    CURLOPT_TIMEOUT => 9,
                    CURLOPT_CONNECTTIMEOUT => 6,
                    CURLOPT_SSL_VERIFYPEER => false,
                    CURLOPT_SSL_VERIFYHOST => 0,
                    CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36',
                    CURLOPT_NOBODY => false,
                ]);
                curl_multi_add_handle($mh, $ch);
                $hs[$i] = $ch;
            }
            $running = null;
            do { curl_multi_exec($mh, $running); curl_multi_select($mh, 1.0); } while ($running > 0);
            foreach ($hs as $i => $ch) {
                $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $final = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
                $verdict = 'مش معروف';
                if ($code === 200) { $verdict = 'موجود (أو جدار دخول)'; }
                elseif ($code === 404) { $verdict = 'غالباً مش موجود'; }
                elseif ($code === 403 || $code === 429) { $verdict = 'مخفي/محدود'; }
                elseif ($code === 0) { $verdict = 'مش راضي يرد'; }
                $results[] = [
                    'site' => $batch[$i][0],
                    'url' => $batch[$i][1],
                    'code' => $code,
                    'final' => $final,
                    'verdict' => $verdict,
                ];
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
            }
            curl_multi_close($mh);
        }
        } else {
            // بديل: من غير إضافة curl (streams)
            $ctx = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'timeout' => 8,
                    'follow_location' => 1,
                    'max_redirects' => 4,
                    'ignore_errors' => true,
                    'header' => "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36\r\n",
                ],
                'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
            ]);
            foreach ($checks as $c) {
                $code = 0;
                $body = @file_get_contents($c[1], false, $ctx, 0, 2048);
                if (isset($http_response_header) && is_array($http_response_header)) {
                    foreach ($http_response_header as $hdr) {
                        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $hdr, $m)) { $code = (int)$m[1]; }
                    }
                }
                if ($body === false && $code === 0) { $code = 0; }
                $verdict = 'مش معروف';
                if ($code === 200) { $verdict = 'موجود (أو جدار دخول)'; }
                elseif ($code === 404) { $verdict = 'غالباً مش موجود'; }
                elseif ($code === 403 || $code === 429) { $verdict = 'مخفي/محدود'; }
                elseif ($code === 0) { $verdict = 'مش راضي يرد'; }
                $results[] = [
                    'site' => $c[0],
                    'url' => $c[1],
                    'code' => $code,
                    'final' => $c[1],
                    'verdict' => $verdict,
                ];
                unset($http_response_header);
            }
        }
        foreach ($data['targets'] as &$t) {
            if ($t['id'] === $tid) { $t['scan'] = $results; $t['scanned'] = date('Y-m-d H:i'); }
        }
        unset($t);
        db_save($data);
        header('Location: ?p=target&id=' . $tid . '#scan');
        exit;
    }
    if (get('export') === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="reports-' . date('Ymd-Hi') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['الهدف', 'الرقم', 'الإيميل', 'اليوزر', 'المنصة', 'نوع البلاغ', 'التاريخ', 'الحالة', 'الأدلة', 'ملاحظات', 'أضيف في']);
        foreach ($data['targets'] as $t) {
            if (empty($t['reports'])) {
                fputcsv($out, [$t['label'], $t['phone'], $t['email'] ?? '', $t['username'], '', '', '', '', '', '', $t['created']]);
                continue;
            }
            foreach ($t['reports'] as $r) {
                fputcsv($out, [$t['label'], $t['phone'], $t['email'] ?? '', $t['username'], $r['platform'], $r['type'], $r['date'], $r['status'], $r['evidence'], $r['notes'], $r['added']]);
            }
        }
        fclose($out);
        exit;
    }
}

/* ==================== الواجهة ==================== */
$p = get('p', 'list');
$cur = null;
if ($p === 'target' && get('id') !== '') {
    foreach ($data['targets'] as $t) { if ($t['id'] === get('id')) { $cur = $t; break; } }
}
if (!is_admin()) { $p = 'login'; }
?><!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>لوحة التجميع والتوثيق</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
:root{--bg:#0e1116;--card:#161b22;--card2:#1c232c;--line:#26303c;--tx:#e6edf3;--mut:#8b98a8;--acc:#3d8bff;--ok:#2ea043;--err:#f85149;--warn:#d29922}
body{background:var(--bg);color:var(--tx);font-family:"Segoe UI",Tahoma,system-ui,sans-serif;line-height:1.7;padding:14px;font-size:15px}
a{color:var(--acc);text-decoration:none}
.wrap{max-width:1080px;margin:0 auto}
.top{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:16px;flex-wrap:wrap}
.brand{font-weight:700;font-size:18px}
.brand small{color:var(--mut);font-weight:400;font-size:12px;display:block}
.card{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:16px;margin-bottom:14px}
.card h2{font-size:16px;margin-bottom:12px;display:flex;align-items:center;gap:8px}
.card h3{font-size:14px;margin:14px 0 8px;color:var(--mut)}
label{display:block;font-size:13px;color:var(--mut);margin:10px 0 5px}
input,textarea,select{width:100%;background:var(--card2);border:1px solid var(--line);color:var(--tx);border-radius:9px;padding:10px 12px;font-family:inherit;font-size:14px;outline:none}
input:focus,textarea:focus,select:focus{border-color:var(--acc)}
textarea{min-height:90px;resize:vertical}
.btn{display:inline-block;background:var(--acc);color:#fff;border:0;border-radius:9px;padding:10px 18px;font-size:14px;font-weight:600;cursor:pointer;font-family:inherit}
.btn:hover{filter:brightness(1.1)}
.btn.sm{padding:6px 12px;font-size:12.5px;border-radius:8px}
.btn.ghost{background:transparent;border:1px solid var(--line);color:var(--tx)}
.btn.red{background:#7d2020}
.btn.green{background:var(--ok)}
.row{display:flex;gap:10px;flex-wrap:wrap}
.row>*{flex:1 1 200px}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:8px}
.chip{display:flex;align-items:center;gap:7px;background:var(--card2);border:1px solid var(--line);border-radius:9px;padding:8px 11px;font-size:13.5px;overflow:hidden}
.chip span{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
table{width:100%;border-collapse:collapse;font-size:13px}
th,td{padding:8px 6px;border-bottom:1px solid var(--line);text-align:right;vertical-align:top}
th{color:var(--mut);font-weight:600;font-size:12px}
.mut{color:var(--mut);font-size:12.5px}
.pill{display:inline-block;padding:2px 9px;border-radius:20px;font-size:11.5px;border:1px solid var(--line);background:var(--card2)}
.pill.ok{color:#7ee787;border-color:#2ea04355;background:#2ea04318}
.pill.err{color:#ffa198;border-color:#f8514955;background:#f8514918}
.pill.warn{color:#e3b341;border-color:#d2992255;background:#d2992218}
.notice{background:#1c2a1f;border:1px solid #2ea04355;color:#7ee787;padding:10px 14px;border-radius:10px;margin-bottom:12px;font-size:13.5px}
.notice.err{background:#2a1c1c;border-color:#f8514955;color:#ffa198}
.mono{font-family:ui-monospace,Consolas,monospace;direction:ltr;text-align:left;font-size:12.5px;background:#0b0f14;border:1px solid var(--line);border-radius:8px;padding:8px 10px;overflow-x:auto;white-space:pre-wrap;word-break:break-all}
.copy{cursor:pointer;background:transparent;border:1px solid var(--line);color:var(--mut);border-radius:7px;padding:2px 8px;font-size:11.5px;font-family:inherit}
.copy:hover{color:var(--tx);border-color:var(--acc)}
.tlist a{display:block;background:var(--card2);border:1px solid var(--line);border-radius:11px;padding:12px 14px;margin-bottom:8px;color:var(--tx)}
.tlist a:hover{border-color:var(--acc)}
.tlist .nm{font-weight:600}
.flex-between{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap}
.login{max-width:400px;margin:9vh auto}
hr{border:0;border-top:1px solid var(--line);margin:14px 0}
</style>
</head>
<body>
<div class="wrap">

<?php if ($p === 'login'): ?>
  <div class="card login">
    <h2>🔐 دخول اللوحة</h2>
    <?php if ($notice): ?><div class="notice <?= $noticeType === 'err' ? 'err' : '' ?>"><?= h($notice) ?></div><?php endif; ?>
    <form method="post">
      <label>كلمة السر</label>
      <input type="password" name="pass" autofocus required>
      <input type="hidden" name="action" value="login">
      <div style="margin-top:14px"><button class="btn" style="width:100%">دخول</button></div>
    </form>
    <p class="mut" style="margin-top:12px">غيّر كلمة السر من أول سطر في الملف (ADMIN_PASS).</p>
  </div>

<?php elseif ($p === 'list'): ?>
  <div class="top">
    <div class="brand">🛰️ لوحة التجميع والتوثيق<small>أهداف • لينكات • بلاغات رسمية • CSV</small></div>
    <div class="row" style="flex:0 0 auto">
      <a class="btn ghost sm" href="?export=csv">⬇️ CSV</a>
      <a class="btn ghost sm" href="?p=logout">خروج</a>
    </div>
  </div>

  <?php if (get('deleted') === '1'): ?><div class="notice">تم حذف الهدف</div><?php endif; ?>

  <div class="card">
    <h2>➕ هدف جديد</h2>
    <form method="post">
      <div class="row">
        <div><label>اسم/وصف (يظهرلك انت بس)</label><input name="label" placeholder="مثال: رقم بيضايقني" required></div>
        <div><label>رقم (اختياري)</label><input name="phone" placeholder="01012345678 أو +201012345678"></div>
      </div>
      <div class="row" style="margin-top:4px">
        <div><label>يوزر/لينك بروفايل (اختياري)</label><input name="username" placeholder="@user أو https://instagram.com/user"></div>
        <div><label>إيميل (اختياري)</label><input name="email" placeholder="user@mail.com"></div>
      </div>
      <label>لينكات تانية (كل لينك في سطر)</label>
      <textarea name="links" placeholder="https://facebook.com/xxxx&#10;https://t.me/xxxx"></textarea>
      <label>ملاحظات</label>
      <textarea name="notes" placeholder="إيه اللي حصل، التواريخ، أسماء الحسابات..."></textarea>
      <input type="hidden" name="action" value="add_target">
      <div style="margin-top:12px"><button class="btn">إضافة وتحليل</button></div>
    </form>
  </div>

  <?php if (empty($data['targets'])): ?>
    <div class="card"><p class="mut">مفيش أهداف لسه. ضيف أول واحد من الفورم فوق.</p></div>
  <?php else: ?>
    <div class="card">
      <h2>📁 الأهداف (<?= count($data['targets']) ?>)</h2>
      <div class="tlist">
        <?php foreach (array_reverse($data['targets']) as $t):
            $open = 0;
            foreach ($t['reports'] as $r) { if ($r['status'] !== 'تم الشيل' && $r['status'] !== 'مرفوض') { $open++; } } ?>
          <a href="?p=target&id=<?= h($t['id']) ?>">
            <div class="flex-between">
              <div>
                <div class="nm"><?= h($t['label']) ?></div>
                <div class="mut">
                  <?= $t['phone'] ? '📱 ' . h($t['phone']) . ' • ' : '' ?>
                  <?= $t['username'] ? '@' . h($t['username']) . ' • ' : '' ?>
                  <?= h($t['created']) ?>
                </div>
              </div>
              <div>
                <span class="pill"><?= count($t['reports']) ?> بلاغ</span>
                <?php if ($open): ?><span class="pill warn"><?= $open ?> متابع</span><?php endif; ?>
              </div>
            </div>
          </a>
        <?php endforeach; ?>
      </div>
    </div>
  <?php endif; ?>

<?php elseif ($p === 'target' && $cur): ?>
<?php
  $pp = phone_parts($cur['phone']);
  $variants = phone_variants($pp);
  $op = egypt_operator($pp['local']);
  $area = ($op === '' ? landline_area($pp['local']) : '');
  $u = $cur['username'];
?>
  <div class="top">
    <div class="brand">🎯 <?= h($cur['label']) ?><small><?= h($cur['created']) ?></small></div>
    <div class="row" style="flex:0 0 auto">
      <a class="btn ghost sm" href="?p=list">← رجوع</a>
      <a class="btn ghost sm" href="?export=csv">CSV</a>
    </div>
  </div>
  <?php if (get('saved') === '1'): ?><div class="notice">تم الحفظ</div><?php endif; ?>

  <?php if ($cur['phone'] !== ''): ?>
  <div class="card">
    <h2>📱 تحليل الرقم</h2>
    <div class="grid" style="margin-bottom:10px">
      <div class="chip">🌍 بلد: <span><?= h($pp['country']) ?></span></div>
      <?php if ($op): ?><div class="chip">📡 مشغل: <span><?= h($op) ?></span></div><?php endif; ?>
      <?php if ($area): ?><div class="chip">☎️ خط أرضي: <span><?= h($area) ?></span></div><?php endif; ?>
      <div class="chip">🔢 عدد الأرقام: <span><?= strlen($pp['digits']) ?></span></div>
    </div>
    <h3>كل صيغ الرقم (اضغط نسخ)</h3>
    <?php foreach ($variants as $k => $v): ?>
      <div class="chip" style="margin-bottom:6px;justify-content:space-between">
        <span style="color:var(--mut)"><?= h($k) ?>: <b style="direction:ltr;unicode-bidi:embed"><?= h($v) ?></b></span>
        <button class="copy" data-c="<?= h($v) ?>">نسخ</button>
      </div>
    <?php endforeach; ?>
    <h3>لينكات مباشرة</h3>
    <div class="grid">
      <a class="chip" target="_blank" href="https://wa.me/<?= h($pp['intl']) ?>">💬 واتساب</a>
      <a class="chip" target="_blank" href="https://t.me/+<?= h($pp['intl']) ?>">✈️ تيليجرام</a>
      <a class="chip" target="_blank" href="https://www.truecaller.com/search/eg/<?= h($pp['local']) ?>">📞 Truecaller</a>
      <a class="chip" target="_blank" href="https://www.google.com/search?q=%22<?= h($pp['intl']) ?>%22+OR+%22<?= h($pp['local']) ?>%22">🔎 جوجل</a>
    </div>
    <h3>بحث جوجل (dorks)</h3>
    <?php foreach (dorks_phone($pp) as $d): ?>
      <div class="chip" style="margin-bottom:5px;justify-content:space-between">
        <a style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap" target="_blank" href="https://www.google.com/search?q=<?= h(rawurlencode($d)) ?>"><?= h($d) ?></a>
        <button class="copy" data-c="<?= h($d) ?>">نسخ</button>
      </div>
    <?php endforeach; ?>
    <p class="mut" style="margin-top:10px">الرقم لوحده مبيديكش رسايل ولا صور ولا اسم مسجل — ده مجرد ربط وتوثيق للمصادر العامة.</p>
  </div>
  <?php endif; ?>

  <?php if ($u !== ''): ?>
  <div class="card">
    <h2>🕵️ اليوزر: @<?= h($u) ?></h2>
    <h3>لينكات البروفايلات</h3>
    <div class="grid">
      <?php foreach (platforms() as $pl): ?>
        <a class="chip" target="_blank" href="<?= h(str_replace('{u}', rawurlencode($u), $pl[2])) ?>"><span><?= $pl[1] ?> <?= h($pl[0]) ?></span></a>
      <?php endforeach; ?>
    </div>
    <h3>محركات البحث عن اليوزر</h3>
    <div class="grid">
      <?php foreach (search_engines('"' . $u . '"') as $se): ?>
        <a class="chip" target="_blank" href="<?= h($se[1]) ?>"><span>🔎 <?= h($se[0]) ?></span></a>
      <?php endforeach; ?>
    </div>
    <h3>dorks (ربط اليوزر بأي أثر مكتوب)</h3>
    <?php foreach (dorks_user($u) as $d): ?>
      <div class="chip" style="margin-bottom:5px;justify-content:space-between">
        <a style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap" target="_blank" href="https://www.google.com/search?q=<?= h(rawurlencode($d)) ?>"><?= h($d) ?></a>
        <button class="copy" data-c="<?= h($d) ?>">نسخ</button>
      </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php $em = strtolower(trim((string)($cur['email'] ?? ''))); ?>
  <?php if ($em !== ''): $gmd5 = md5($em); ?>
  <div class="card">
    <h2>✉️ الإيميل: <?= h($em) ?></h2>
    <h3>جرافاتار (نفس الحساب على مواقع كتير)</h3>
    <div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap">
      <img src="https://www.gravatar.com/avatar/<?= $gmd5 ?>?s=120&d=404" alt="gravatar" style="width:90px;height:90px;border-radius:12px;border:1px solid var(--line);background:#0b0f14" onerror="this.style.opacity=.15">
      <div class="mono" style="flex:1;min-width:220px">https://www.gravatar.com/avatar/<?= $gmd5 ?>?s=200</div>
    </div>
    <h3>فحص التسريبات والحسابات</h3>
    <div class="grid">
      <a class="chip" target="_blank" href="https://haveibeenpwned.com/account/<?= h(rawurlencode($em)) ?>">🩹 Have I Been Pwned</a>
      <a class="chip" target="_blank" href="https://www.google.com/search?q=%22<?= h(rawurlencode($em)) ?>%22">🔎 جوجل عن الإيميل</a>
      <a class="chip" target="_blank" href="https://www.google.com/search?q=%22<?= h(rawurlencode($em)) ?>%22+-site:facebook.com+-site:instagram.com">🔎 من غير السوشيال</a>
      <a class="chip" target="_blank" href="https://epieos.com/?q=<?= h(rawurlencode($em)) ?>&t=email">🧭 Epieos</a>
    </div>
    <p class="mut" style="margin-top:8px">البصمة المرئية (الجرافاتار) أقوى ربط: نفس الصورة على حسابات مختلفة = نفس الشخص بدرجة ثقة عالية.</p>
  </div>
  <?php endif; ?>

  <div class="card" id="scan">
    <h2>🔬 فحص اليوزر/اللينكات آلياً</h2>
    <p class="mut">بيدوس على <?= count(platforms()) ?> منصة + اللينكات اللي كتبتها، ويجيب كود الرد لكل واحدة. النتيجة استرشادية: كود 200 معناه الصفحة موجودة (أو جدار دخول)، مش تأكيد إنها لنفس الشخص.</p>
    <a class="btn sm" href="?p=target&id=<?= h($cur['id']) ?>&scan=1#scan">▶️ ابدأ الفحص</a>
    <?php if (!empty($cur['scanned'])): ?><span class="mut" style="margin-right:10px">آخر فحص: <?= h($cur['scanned']) ?></span><?php endif; ?>
    <?php if (!empty($cur['scan'])): ?>
      <h3>النتائج (<?= count($cur['scan']) ?>)</h3>
      <table>
        <tr><th>الموقع</th><th>الكود</th><th>الحالة</th><th>اللينك</th></tr>
        <?php foreach ($cur['scan'] as $s):
            $cls = $s['code'] === 200 ? 'ok' : ($s['code'] === 404 ? 'err' : 'warn'); ?>
          <tr>
            <td><?= h($s['site']) ?></td>
            <td class="mono"><?= (int)$s['code'] ?></td>
            <td><span class="pill <?= $cls ?>"><?= h($s['verdict']) ?></span></td>
            <td><a target="_blank" href="<?= h($s['url']) ?>">فتح</a></td>
          </tr>
        <?php endforeach; ?>
      </table>
    <?php endif; ?>
  </div>

  <div class="card" id="evidence">
    <h2>📎 الأدلة (أرشفة بهاش)</h2>
    <p class="mut">ارفع السكرين شوت / الصور / التسجيلات هنا. كل ملف بيتخزن ببصمة SHA-256 ووقت — ده اللي يخلّي الدليل مقبول لو رحت بيه لجهة رسمية، لأن أي تعديل بعد كده بيغيّر البصمة.</p>
    <form method="post" enctype="multipart/form-data" style="margin-top:10px">
      <input type="file" name="evfile" required>
      <input type="hidden" name="action" value="upload_evidence">
      <input type="hidden" name="tid" value="<?= h($cur['id']) ?>">
      <div style="margin-top:10px"><button class="btn sm">⬆️ ارفع وأرشف</button></div>
    </form>
    <?php $evs = $cur['evidence'] ?? []; ?>
    <?php if (empty($evs)): ?>
      <p class="mut" style="margin-top:10px">مفيش أدلة مؤرشفة.</p>
    <?php else: ?>
      <table style="margin-top:12px">
        <tr><th>الملف</th><th>الحجم</th><th>SHA-256</th><th>الوقت</th><th></th></tr>
        <?php foreach (array_reverse($evs) as $ev): ?>
          <tr>
            <td><a href="?p=file&id=<?= h($ev['id']) ?>"><?= h($ev['name']) ?></a></td>
            <td class="mut"><?= number_format($ev['size'] / 1024, 1) ?> KB</td>
            <td class="mono" style="max-width:250px"><?= h($ev['sha256']) ?></td>
            <td class="mut"><?= h($ev['added']) ?></td>
            <td>
              <form method="post" onsubmit="return confirm('حذف الدليل نهائياً؟')">
                <input type="hidden" name="action" value="del_evidence">
                <input type="hidden" name="tid" value="<?= h($cur['id']) ?>">
                <input type="hidden" name="evid" value="<?= h($ev['id']) ?>">
                <button class="copy">حذف</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </table>
    <?php endif; ?>
  </div>

  <div class="card">
    <h2>📮 قنوات البلاغ الرسمية</h2>
    <table>
      <tr><th>القناة</th><th>اللينك</th><th>ملاحظة</th></tr>
      <?php foreach (report_channels() as $c): ?>
        <tr>
          <td><?= h($c[0]) ?></td>
          <td><a target="_blank" href="<?= h($c[1]) ?>">فتح</a></td>
          <td class="mut"><?= h($c[2]) ?></td>
        </tr>
      <?php endforeach; ?>
    </table>
    <p class="mut" style="margin-top:8px">اللينكات الرسمية بتتغير أحياناً — لو واحد مش فاتح، دوّر على اسم النموذج في مركز المساعدة.</p>
  </div>

  <div class="card">
    <h2>✍️ نصوص بلاغ جاهزة</h2>
    <h3>انتحال شخصية (impersonation)</h3>
    <textarea id="t1" style="min-height:170px"><?= h(tpl_impersonation($cur)) ?></textarea>
    <button class="btn ghost sm" style="margin-top:6px" data-copy="t1">نسخ النص</button>

    <h3>تحرش/تهديد (harassment)</h3>
    <textarea id="t2" style="min-height:150px"><?= h(tpl_harassment($cur)) ?></textarea>
    <button class="btn ghost sm" style="margin-top:6px" data-copy="t2">نسخ النص</button>

    <h3>حقوق ملكية / DMCA</h3>
    <textarea id="t3" style="min-height:140px"><?= h(tpl_dmca($cur)) ?></textarea>
    <button class="btn ghost sm" style="margin-top:6px" data-copy="t3">نسخ النص</button>

    <h3>إيميل تيليجرام</h3>
    <textarea id="t4" style="min-height:130px"><?= h(tpl_telegram($cur)) ?></textarea>
    <button class="btn ghost sm" style="margin-top:6px" data-copy="t4">نسخ النص</button>
  </div>

  <div class="card" id="reports">
    <h2>📋 سجل البلاغات (<?= count($cur['reports']) ?>)</h2>
    <?php if (empty($cur['reports'])): ?>
      <p class="mut">مفيش بلاغات مسجلة.</p>
    <?php else: ?>
    <table>
      <tr><th>المنصة</th><th>النوع</th><th>التاريخ</th><th>الحالة</th><th>أدلة</th><th></th></tr>
      <?php foreach (array_reverse($cur['reports']) as $r):
        $cls = $r['status'] === 'تم الشيل' ? 'ok' : ($r['status'] === 'مرفوض' ? 'err' : 'warn'); ?>
        <tr>
          <td><?= h($r['platform']) ?></td>
          <td><?= h($r['type']) ?></td>
          <td class="mut"><?= h($r['date']) ?></td>
          <td><span class="pill <?= $cls ?>"><?= h($r['status']) ?></span></td>
          <td class="mono" style="max-width:220px"><?= nl2br(h($r['evidence'])) ?: '-' ?></td>
          <td>
            <form method="post" onsubmit="return confirm('حذف البلاغ؟')">
              <input type="hidden" name="action" value="del_report">
              <input type="hidden" name="tid" value="<?= h($cur['id']) ?>">
              <input type="hidden" name="rid" value="<?= h($r['id']) ?>">
              <button class="copy">حذف</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
    </table>
    <?php endif; ?>

    <hr>
    <h3>➕ تسجيل بلاغ</h3>
    <form method="post">
      <div class="row">
        <div><label>المنصة</label>
          <select name="platform">
            <?php foreach (['فيسبوك','انستجرام','تيك توك','X','يوتيوب','تيليجرام','واتساب','سناب شات','أخرى'] as $o): ?>
              <option><?= $o ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div><label>نوع البلاغ</label>
          <select name="rtype">
            <?php foreach (['انتحال','تحرش','محتوى مخالف','حقوق ملكية','سبام'] as $o): ?>
              <option><?= $o ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div><label>التاريخ</label><input type="date" name="rdate" value="<?= date('Y-m-d') ?>"></div>
        <div><label>الحالة</label>
          <select name="status">
            <?php foreach (['قيد الانتظار','تم الشيل','مرفوض','متابعة'] as $o): ?>
              <option><?= $o ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <label>أدلة (لينكات سكرين شوت / بوستات — كل واحد في سطر)</label>
      <textarea name="evidence" style="min-height:60px"></textarea>
      <label>ملاحظات</label>
      <textarea name="rnotes" style="min-height:50px"></textarea>
      <input type="hidden" name="action" value="add_report">
      <input type="hidden" name="tid" value="<?= h($cur['id']) ?>">
      <div style="margin-top:10px"><button class="btn">تسجيل</button></div>
    </form>
  </div>

  <div class="card">
    <h2>✏️ بيانات الهدف</h2>
    <form method="post">
      <div class="row">
        <div><label>الاسم/الوصف</label><input name="label" value="<?= h($cur['label']) ?>"></div>
        <div><label>الرقم</label><input name="phone" value="<?= h($cur['phone']) ?>"></div>
        <div><label>اليوزر</label><input name="username" value="<?= h($cur['username']) ?>"></div>
        <div><label>الإيميل</label><input name="email" value="<?= h($cur['email'] ?? '') ?>"></div>
      </div>
      <label>لينكات (كل لينك في سطر)</label>
      <textarea name="links"><?= h($cur['links']) ?></textarea>
      <label>ملاحظات</label>
      <textarea name="notes"><?= h($cur['notes']) ?></textarea>
      <input type="hidden" name="action" value="save_target">
      <input type="hidden" name="id" value="<?= h($cur['id']) ?>">
      <div class="row" style="margin-top:10px">
        <button class="btn">حفظ</button>
      </div>
    </form>
    <form method="post" onsubmit="return confirm('حذف الهدف وكل بلاغاته؟')" style="margin-top:8px">
      <input type="hidden" name="action" value="del_target">
      <input type="hidden" name="id" value="<?= h($cur['id']) ?>">
      <button class="btn red sm">حذف الهدف</button>
    </form>
  </div>

<?php else: ?>
  <div class="card"><p>الهدف مش موجود. <a href="?p=list">رجوع للقائمة</a></p></div>
<?php endif; ?>

</div>
<script>
document.querySelectorAll('[data-c]').forEach(function (b) {
  b.addEventListener('click', function () {
    var t = b.getAttribute('data-c');
    navigator.clipboard.writeText(t).then(function () {
      var o = b.textContent; b.textContent = '✓ تم'; setTimeout(function(){ b.textContent = o; }, 1200);
    }).catch(function () {
      var i = document.createElement('textarea'); i.value = t; document.body.appendChild(i); i.select();
      document.execCommand('copy'); document.body.removeChild(i); b.textContent = '✓ تم';
    });
  });
});
document.querySelectorAll('[data-copy]').forEach(function (b) {
  b.addEventListener('click', function () {
    var el = document.getElementById(b.getAttribute('data-copy'));
    navigator.clipboard.writeText(el.value).then(function () {
      var o = b.textContent; b.textContent = '✓ تم النسخ'; setTimeout(function(){ b.textContent = o; }, 1200);
    });
  });
});
</script>
</body>
</html>
