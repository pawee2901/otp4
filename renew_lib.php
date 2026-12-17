<?php
// =========================================================================
// renew_lib.php — ระบบ "ต่อเมล" (ต่อเมลลูกค้าเข้า fam) + แจ้งเตือน/จ่ายเงินผ่าน LINE OA + ตรวจสลิป Slip2Go
//
// ภาพรวม:
//   แอดมินเพิ่มลูกค้าในหลังบ้าน (เมลลูกค้า · เมลร้าน fam · แพ็กเกจ · วันหมดอายุ) → ได้รหัสผูกแชท เช่น R48213
//   ลูกค้าพิมพ์รหัสในแชท LINE ร้าน → ผูกบัญชี LINE กับรายการ
//   ก่อนหมดอายุ N วัน (renew_cron.php) ระบบส่งการ์ดเตือนทาง LINE พร้อมปุ่มแพ็กเกจ
//   ลูกค้ากดแพ็กเกจ → ได้ QR พร้อมเพย์ยอดพอดี → ส่งรูปสลิปในแชท → Slip2Go ตรวจ → ระบบเลื่อนวันหมดอายุให้เอง
//   เลยกำหนดแล้วไม่ต่อ → แจ้งแอดมินให้ลบเมลออกจาก fam
//
// ข้อมูลเก็บในฐานข้อมูลเดียวกับระบบ OTP (MySQL/TiDB) · โหมดทดลองในเครื่อง (OTP_LOCAL=1) ใช้ SQLite แทน
// =========================================================================

require_once __DIR__ . '/config_store.php';

const RENEW_SLIP_WINDOW = 2 * 3600;  // รูปที่ส่งหลังกด "กดต่ออายุ" ไม่เกิน 2 ชม. (รูปแรก) = สลิปค่าต่อเมล · เกินนี้ถือเป็นสลิปทั่วไป
const RENEW_QR_TTL      = 15 * 60;   // QR ใช้ได้ 15 นาที
const RENEW_SLIP_GRACE  = 15 * 60;   // ส่งสลิปได้ถึง 15 นาทีหลัง QR หมดอายุ (โอนทันแต่ส่งช้า)
const RENEW_REMIND_RESET = "reminded_at = 0, remind_try_at = 0, remind_fails = 0, remind_err = '', remind_key = '', remind_note_for = ''"; // เริ่มรอบเตือนใหม่
const RENEW_MAX_ATTEMPT = 5;         // ส่งสลิปผิดได้กี่ครั้งต่อ 1 QR

// ---------------------------------------------------------------- ฐานข้อมูล
function renew_db() {
    static $pdo = null;
    if ($pdo) return $pdo;
    if (OTP_LOCAL_MODE) {
        $pdo = new PDO('sqlite:' . __DIR__ . '/local_test/renew.sqlite', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } else {
        $pdo = db_connect();
    }
    renew_schema($pdo);
    return $pdo;
}

function renew_is_mysql($pdo) {
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
}

function renew_schema($pdo) {
    static $done = false;
    if ($done) return;
    $done = true;
    $tail = renew_is_mysql($pdo) ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
    $tables = [
        "CREATE TABLE IF NOT EXISTS renew_kv (
            k VARCHAR(64) NOT NULL PRIMARY KEY,
            v TEXT NULL
        )",
        "CREATE TABLE IF NOT EXISTS renew_packages (
            id     VARCHAR(32) NOT NULL PRIMARY KEY,
            name   VARCHAR(191) NOT NULL,
            price  DECIMAL(10,2) NOT NULL DEFAULT 0,
            days   INT NOT NULL DEFAULT 30,
            active INT NOT NULL DEFAULT 1,
            sort   INT NOT NULL DEFAULT 0
        )",
        "CREATE TABLE IF NOT EXISTS renewals (
            id             VARCHAR(32) NOT NULL PRIMARY KEY,
            customer_email VARCHAR(191) NOT NULL,
            shop_email     VARCHAR(191) NOT NULL DEFAULT '',
            package_id     VARCHAR(32) NOT NULL DEFAULT '',
            line_user_id   VARCHAR(64) NULL,
            line_name      VARCHAR(191) NOT NULL DEFAULT '',
            link_code      VARCHAR(10) NOT NULL,
            expires_on     VARCHAR(10) NOT NULL,
            note           VARCHAR(500) NOT NULL DEFAULT '',
            status         VARCHAR(16) NOT NULL DEFAULT 'active',
            reminded_for   VARCHAR(10) NULL,
            lapsed_for     VARCHAR(10) NULL,
            removed_at     INT NULL,
            renewed_count  INT NOT NULL DEFAULT 0,
            created_at     INT NOT NULL DEFAULT 0,
            updated_at     INT NOT NULL DEFAULT 0,
            UNIQUE (link_code)
        )",
        "CREATE TABLE IF NOT EXISTS renew_payments (
            id           VARCHAR(32) NOT NULL PRIMARY KEY,
            renewal_id   VARCHAR(32) NOT NULL,
            package_id   VARCHAR(32) NOT NULL,
            line_user_id VARCHAR(64) NOT NULL,
            amount       DECIMAL(10,2) NOT NULL,
            fee          DECIMAL(10,2) NOT NULL DEFAULT 0,
            readd        INT NOT NULL DEFAULT 0,
            status       VARCHAR(16) NOT NULL DEFAULT 'pending',
            attempts     INT NOT NULL DEFAULT 0,
            created_at   INT NOT NULL,
            expires_at   INT NOT NULL,
            paid_at      INT NULL,
            trans_ref    VARCHAR(64) NULL,
            last_error   VARCHAR(500) NULL,
            UNIQUE (trans_ref)
        )",
        "CREATE TABLE IF NOT EXISTS renew_contacts (
            line_user_id VARCHAR(64) NOT NULL PRIMARY KEY,
            display_name VARCHAR(191) NOT NULL DEFAULT '',
            is_admin     INT NOT NULL DEFAULT 0,
            last_seen    INT NOT NULL DEFAULT 0
        )",
        "CREATE TABLE IF NOT EXISTS renew_fams (
            email      VARCHAR(191) NOT NULL PRIMARY KEY,
            created_at INT NOT NULL DEFAULT 0
        )",
        "CREATE TABLE IF NOT EXISTS renew_files (
            k          VARCHAR(64) NOT NULL PRIMARY KEY,
            mime       VARCHAR(40) NOT NULL,
            data       MEDIUMTEXT NOT NULL,
            updated_at INT NOT NULL DEFAULT 0
        )",
        "CREATE TABLE IF NOT EXISTS renew_log (
            id         VARCHAR(32) NOT NULL PRIMARY KEY,
            created_at INT NOT NULL,
            title      VARCHAR(191) NOT NULL,
            body       TEXT NULL
        )",
    ];
    foreach ($tables as $sql) {
        $pdo->exec($sql . $tail);
    }
    // คอลัมน์ที่เพิ่มทีหลัง (ตารางเดิมบนเว็บจริง)
    $cols = renew_is_mysql($pdo)
        ? $pdo->query("SHOW COLUMNS FROM renewals")->fetchAll(PDO::FETCH_COLUMN)
        : array_column($pdo->query("PRAGMA table_info(renewals)")->fetchAll(), 'name');
    if (!in_array('remind_at', $cols, true)) {
        $pdo->exec("ALTER TABLE renewals ADD COLUMN remind_at VARCHAR(16) NULL"); // วัน-เวลาแจ้งเตือนที่แอดมินกำหนดเอง 'YYYY-MM-DD HH:MM' (เวลาไทย)
    }
    // สถานะการส่งเตือนของรอบนี้: ลองล่าสุดเมื่อไหร่ / ไม่ผ่านกี่ครั้ง / เพราะอะไร / เลขกำกับกันส่งซ้ำ / แจ้งแอดมินว่ายังไม่ผูกแล้ว
    foreach (['reminded_at' => 'INT NOT NULL DEFAULT 0', 'remind_try_at' => 'INT NOT NULL DEFAULT 0', 'remind_fails' => 'INT NOT NULL DEFAULT 0', 'remind_err' => "VARCHAR(255) NOT NULL DEFAULT ''",
              'remind_key' => "VARCHAR(40) NOT NULL DEFAULT ''", 'remind_note_for' => "VARCHAR(10) NOT NULL DEFAULT ''"] as $c => $def) {
        if (!in_array($c, $cols, true)) $pdo->exec("ALTER TABLE renewals ADD COLUMN $c $def");
    }
}

function renew_id($prefix = '') {
    return $prefix . bin2hex(random_bytes(8));
}

// ---------------------------------------------------------------- ตั้งค่า (key-value)
function renew_setting_defaults() {
    return [
        'line_token'       => '',
        'line_secret'      => '',
        'line_oa_id'       => '',      // เช่น @monalishop (ใช้ทำลิงก์แอดเพื่อน)
        'forward_webhook'  => '',      // Webhook เดิมของ OA (เช่น Slip2Go) — ส่งต่อเหตุการณ์ที่ระบบนี้ไม่ได้ใช้
        'slip_mode'        => 'chat',  // ตรวจสลิปโดยแอดมินเท่านั้น (เดิม: ให้ Slip2Go ในแชทตรวจ · api = ระบบตรวจผ่าน Slip2Go API แล้วต่อให้เอง
        'slip2go_url'      => '',      // Base URL จากหน้า Slip2Go (API Connect)
        'slip2go_secret'   => '',
        'promptpay_id'     => '',      // เบอร์ 10 หลัก / เลข 13 หลัก / e-Wallet 15 หลัก
        'pay_name'         => '',      // ชื่อบัญชีผู้รับ (แสดงให้ลูกค้าเห็น)
        'receiver_type'    => '',      // Slip2Go checkReceiver (ไม่บังคับ) เช่น 02001 = พร้อมเพย์เบอร์มือถือ
        'receiver_account' => '',      // หลายบัญชีได้: "01004:1848641592, 04000:0813154812" (ประเภท:เลข) — ตรงบัญชีใดบัญชีหนึ่ง = ผ่าน
        'amount_extra'     => '5',     // รับยอดในสลิปเกินได้ไม่เกินกี่บาท (เช่น โอนผ่าน Wallet +5)
        'card_style'       => 'image', // image = การ์ดรูปของร้าน (เติมเมล/วันที่ลงในรูป) · basic = การ์ดข้อความ + ปุ่มแพ็กเกจ
        'pay_before_days'  => '2',
        'pay_text'         => '1',     // 1 = ส่งข้อความบอกยอดตามหลังรูปวิธีชำระเงิน · 0 = ส่งแค่รูป
        'pay_style'        => 'static', // static = ส่งรูปวิธีชำระเงินของร้านตามเดิม (QR/บัญชีในรูป) · image = รูปของร้าน + QR ยอดพอดีวางทับ · qr = รูป QR ยอดพอดีอย่างเดียว
        'remind_days'      => '3',
        'remind_cfg_at'    => '0',     // แก้เวลา/จำนวนวันเตือนล่าสุดเมื่อไหร่
        'remind_time'      => '09:00', // เวลาที่ส่งการ์ดเตือนอัตโนมัติ (เวลาไทย) — ส่งรอบแรกที่ cron ทำงานตั้งแต่เวลานี้ของวันนั้น
        'grace_days'       => '3',
        'late_fee'         => '10',
        'removed_fee'      => '20',
        'fam_size'         => '5',
        'cron_key'         => '',
        'admin_code'       => '',
    ];
}

function renew_settings($fresh = false) {
    static $cache = null;
    if ($cache !== null && !$fresh) return $cache;
    $s = renew_setting_defaults();
    foreach (renew_db()->query("SELECT k, v FROM renew_kv")->fetchAll() as $row) {
        if (array_key_exists($row['k'], $s)) $s[$row['k']] = (string)$row['v'];
    }
    // สร้างรหัสลับครั้งแรกให้อัตโนมัติ
    if ($s['cron_key'] === '')   { $s['cron_key'] = bin2hex(random_bytes(12)); renew_set('cron_key', $s['cron_key']); }
    if ($s['admin_code'] === '') { $s['admin_code'] = 'ADMIN-' . strtoupper(bin2hex(random_bytes(3))); renew_set('admin_code', $s['admin_code']); }
    $cache = $s;
    return $s;
}

function renew_set($k, $v) {
    $db = renew_db();
    $exists = $db->prepare("SELECT 1 FROM renew_kv WHERE k = ?");
    $exists->execute([$k]);
    if ($exists->fetch()) {
        $db->prepare("UPDATE renew_kv SET v = ? WHERE k = ?")->execute([(string)$v, $k]);
    } else {
        $db->prepare("INSERT INTO renew_kv (k, v) VALUES (?, ?)")->execute([$k, (string)$v]);
    }
}

function renew_unset($k) {
    renew_db()->prepare("DELETE FROM renew_kv WHERE k = ?")->execute([$k]);
}

// ---------------------------------------------------------------- ข้อความที่ส่งให้ลูกค้า (แอดมินแก้เองได้ในหน้าแอดมิน)
// {ตัวแปร} ในข้อความจะถูกแทนด้วยข้อมูลจริงตอนส่ง · ว่าง = ใช้ข้อความตั้งต้น
function renew_msg_defs() {
    return [
        'msg_code' => ['label' => 'ข้อความส่งรหัสผูกแชท', 'when' => 'แอดมินคัดลอกไปส่งให้ลูกค้า (ตอนเพิ่มลูกค้า / กด "ส่งรหัส")',
            'vars' => ['code', 'email', 'add_friend'],
            'default' => "พิมพ์รหัส {code} ในแชท LINE ร้าน เพื่อรับแจ้งเตือนและต่อเมล {email} อัตโนมัติก่อนหมดอายุค่ะ{add_friend}"],
        'msg_linked' => ['label' => 'เชื่อมต่อ LINE สำเร็จ', 'when' => 'ลูกค้าพิมพ์รหัสในแชทแล้ว (ส่งข้อความนี้อย่างเดียว ไม่มีการ์ด)',
            'vars' => ['email', 'expiry', 'remind_days'],
            'default' => "เชื่อมต่อสำเร็จค่ะ ✅\nเมล: {email}\nระบบจะแจ้งเตือนการต่ออายุในแชทนี้ก่อนหมดอายุค่ะ"],
        'msg_pay' => ['label' => 'ข้อความบอกยอดโอน', 'when' => 'ลูกค้ากด "กดต่ออายุ" (ส่งต่อจากรูปวิธีชำระเงิน)',
            'vars' => ['email', 'package', 'days', 'amount', 'fee_line', 'expiry', 'pay_hint', 'after_slip'],
            'default' => "💳 ต่ออายุ {email}\nแพ็กเกจ: {package} ({days} วัน)\n{fee_line}ยอดโอน: {amount}\n\n{pay_hint} แล้ว \"ส่งรูปสลิป\" ในแชทนี้ได้เลยค่ะ {after_slip}"],
        'msg_renewed' => ['label' => 'ต่ออายุสำเร็จ', 'when' => 'ตรวจสลิปผ่าน / แอดมินกดยืนยันรับเงิน / แอดมินกดต่อเอง (ติ๊กแจ้งลูกค้า)',
            'vars' => ['email', 'expiry', 'package', 'readd_line'],
            'default' => "✅ ต่ออายุเรียบร้อยค่ะ\nเมล: {email}\nใช้ได้ถึง {expiry}{readd_line}\n\nขอบคุณที่ใช้บริการนะคะ 💖"],
        'msg_slip_rejected' => ['label' => 'แอดมินกด "สลิปไม่ผ่าน"', 'when' => 'แอดมินกดสลิปไม่ผ่านในหลังบ้าน',
            'vars' => ['email', 'amount'],
            'default' => "❌ สลิปค่าต่ออายุยังไม่ผ่านการตรวจค่ะ กรุณาทักแอดมินพร้อมสลิป หรือพิมพ์ \"ต่อเมล\" เพื่อทำรายการใหม่"],
        'msg_stop_confirm' => ['label' => 'ถามยืนยันไม่ต่ออายุ (ไม่เกิน 240 ตัวอักษร)', 'when' => 'ลูกค้ากด "ไม่ต้องการต่ออายุแล้ว" (มีปุ่ม ยืนยันไม่ต่อ / ยกเลิก)',
            'vars' => ['email', 'expiry'],
            'default' => "ยืนยันไม่ต่ออายุ\n{email} ใช่ไหมคะ?"],
        'msg_stopped' => ['label' => 'รับทราบไม่ต่ออายุ', 'when' => 'ลูกค้ากด "ยืนยันไม่ต่อ"',
            'vars' => ['email', 'expiry'],
            'default' => "รับทราบค่ะ ระบบจะไม่แจ้งเตือนต่ออายุ {email} อีก\nใช้งานได้ถึง {expiry}\n\nขอบคุณที่ใช้บริการนะคะ 💖"],
        'msg_follow' => ['label' => 'ทักทายตอนแอดเพื่อน', 'when' => 'ลูกค้าแอด LINE ร้าน (เฉพาะตอนไม่ได้ส่งต่อ Webhook ให้บริการเดิม)',
            'vars' => [],
            'default' => "ขอบคุณที่เพิ่มเพื่อนนะคะ 💖\nลูกค้าต่อเมล: พิมพ์รหัสที่ได้รับจากแอดมิน (เช่น R12345) เพื่อรับแจ้งเตือนก่อนหมดอายุ และต่อเมลในแชทนี้ได้เลยค่ะ"],
        'msg_no_renewal' => ['label' => 'พิมพ์ "ต่อเมล" แต่ยังไม่ผูกบัญชี', 'when' => 'ลูกค้าพิมพ์ ต่อเมล / เช็ควันหมด แต่ยังไม่มีรายการ',
            'vars' => [],
            'default' => "ยังไม่มีรายการต่อเมลที่ผูกกับบัญชีนี้ค่ะ กรุณาพิมพ์รหัสที่ได้รับจากแอดมิน (เช่น R12345)"],
        'msg_wait_approve' => ['label' => 'กด "กดต่ออายุ" ซ้ำ — ส่งสลิปแล้ว', 'when' => 'ลูกค้าส่งสลิปแล้ว รอแอดมินอนุมัติ แต่กดต่ออายุอีก',
            'vars' => ['email', 'amount', 'expiry'],
            'default' => "ได้รับสลิปของ {email} แล้วค่ะ 🙏\nรอแอดมินอนุมัติการต่ออายุอยู่นะคะ"],
        'msg_already_renewed' => ['label' => 'กด "กดต่ออายุ" ซ้ำ — เพิ่งต่อเสร็จ', 'when' => 'ต่ออายุเสร็จไปแล้วภายใน 24 ชม. แต่ลูกค้ากดต่ออายุจากการ์ดเก่า',
            'vars' => ['email', 'expiry'],
            'default' => "รายการ {email} ต่ออายุเรียบร้อยแล้วค่ะ ✅\nใช้ได้ถึง {expiry}"],
    ];
}

function renew_msg_custom() {
    static $custom = null;
    if ($custom === null) {
        $custom = [];
        foreach (renew_db()->query("SELECT k, v FROM renew_kv WHERE k LIKE 'msg_%'")->fetchAll() as $row) $custom[$row['k']] = (string)$row['v'];
    }
    return $custom;
}

function renew_msg($key, $vars = []) {
    $defs = renew_msg_defs();
    $t = trim(renew_msg_custom()[$key] ?? '');
    if ($t === '') $t = $defs[$key]['default'] ?? '';
    $map = [];
    foreach ($vars as $k => $v) $map['{' . $k . '}'] = (string)$v;
    return strtr($t, $map);
}

// ตัวแปรของข้อความเกี่ยวกับรายการต่อเมล
function renew_msg_vars($r, $extra = []) {
    return array_merge([
        'email' => $r['customer_email'] ?? '', 'expiry' => isset($r['expires_on']) ? renew_date_th($r['expires_on']) : '',
        'remind_days' => (int)renew_num('remind_days'), 'readd_line' => '',
    ], $extra);
}

function renew_readd_line($readd) {
    return $readd ? "\n\nแอดมินจะเพิ่มเมลกลับเข้า fam ให้เร็ว ๆ นี้นะคะ" : '';
}

function renew_num($key) {
    $v = (float)(renew_settings()[$key] ?? 0);
    return $v < 0 ? 0 : $v;
}

// ---------------------------------------------------------------- วันที่ (เวลาไทย)
function renew_today($offset_days = 0) {
    $d = new DateTime('now', new DateTimeZone('Asia/Bangkok'));
    if ($offset_days) $d->modify(($offset_days > 0 ? '+' : '') . (int)$offset_days . ' days');
    return $d->format('Y-m-d');
}

function renew_add_days($ymd, $days) {
    $d = new DateTime($ymd, new DateTimeZone('Asia/Bangkok'));
    $d->modify(($days >= 0 ? '+' : '') . (int)$days . ' days');
    return $d->format('Y-m-d');
}

function renew_days_left($ymd) {
    $a = new DateTime(renew_today(), new DateTimeZone('UTC'));
    $b = new DateTime($ymd, new DateTimeZone('UTC'));
    return (int)round(($b->getTimestamp() - $a->getTimestamp()) / 86400);
}

function renew_date_th($ymd, $with_year = true) {
    $m = ['', 'ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
    [$y, $mo, $d] = array_map('intval', explode('-', $ymd) + [0, 0, 0]);
    if (!$y) return $ymd;
    return $d . ' ' . $m[$mo] . ($with_year ? ' ' . ($y + 543) : '');
}

function renew_baht($n) {
    $n = (float)$n;
    return '฿' . (floor($n) == $n ? number_format($n) : number_format($n, 2));
}

// ---------------------------------------------------------------- แพ็กเกจ / รายการ
function renew_packages($only_active = false) {
    $sql = "SELECT * FROM renew_packages" . ($only_active ? " WHERE active = 1" : "") . " ORDER BY sort, name";
    return renew_db()->query($sql)->fetchAll();
}

function renew_package($id) {
    $st = renew_db()->prepare("SELECT * FROM renew_packages WHERE id = ?");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function renew_get($id) {
    $st = renew_db()->prepare("SELECT * FROM renewals WHERE id = ?");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function renew_new_link_code() {
    $db = renew_db();
    for ($i = 0; $i < 20; $i++) {
        $code = 'R' . random_int(10000, 99999);
        $st = $db->prepare("SELECT 1 FROM renewals WHERE link_code = ?");
        $st->execute([$code]);
        if (!$st->fetch()) return $code;
    }
    return 'R' . random_int(100000, 999999);
}

// วันสุดท้ายที่ต่อราคาปกติ = วันหมดอายุ + grace
function renew_deadline($r) {
    return renew_add_days($r['expires_on'], (int)renew_num('grace_days'));
}

// ค่าธรรมเนียมตามสถานะตอนนี้
function renew_fee($r) {
    if (!empty($r['removed_at'])) return ['fee' => renew_num('removed_fee'), 'why' => 'ต่อหลังลบเมล', 'readd' => true];
    if (renew_today() > renew_deadline($r)) return ['fee' => renew_num('late_fee'), 'why' => 'ต่อช้า', 'readd' => false];
    return ['fee' => 0, 'why' => '', 'readd' => false];
}

// แพ็กเกจที่ลูกค้าเลือกต่อได้: แพ็กเดิมก่อน + แพ็กอื่นที่เปิดอยู่ (สูงสุด 4 ปุ่ม)
function renew_choices($r) {
    $all = renew_packages(true);
    $cur = [];
    $others = [];
    foreach ($all as $p) {
        if ($p['id'] === $r['package_id']) $cur[] = $p + ['current' => true];
        else $others[] = $p + ['current' => false];
    }
    return array_slice(array_merge($cur, $others), 0, 4);
}

// เลื่อนวันหมดอายุ (ใช้ทั้งตอนจ่ายผ่าน LINE และแอดมินกด "ต่อเอง")
function renew_extend($renewal_id, $package_id, $days) {
    $db = renew_db();
    $r = renew_get($renewal_id);
    if (!$r) return null;
    $base = max($r['expires_on'], renew_today());
    $new_exp = renew_add_days($base, (int)$days);
    $db->prepare("UPDATE renewals SET expires_on = ?, package_id = ?, renewed_count = renewed_count + 1,
                  reminded_for = NULL, lapsed_for = NULL, removed_at = NULL, remind_at = NULL, status = 'active', " . RENEW_REMIND_RESET . ", updated_at = ? WHERE id = ?")
       ->execute([$new_exp, $package_id ?: $r['package_id'], time(), $renewal_id]);
    return $new_exp;
}

// ---------------------------------------------------------------- บันทึก + แจ้งแอดมิน
function renew_log($title, $lines = []) {
    try {
        renew_db()->prepare("INSERT INTO renew_log (id, created_at, title, body) VALUES (?, ?, ?, ?)")
            ->execute([renew_id(), time(), mb_substr($title, 0, 190), implode("\n", $lines)]);
        // เก็บแค่ 300 รายการล่าสุด
        if (random_int(1, 20) === 1) {
            $cut = renew_db()->query("SELECT created_at FROM renew_log ORDER BY created_at DESC LIMIT 1 OFFSET 300")->fetchColumn();
            if ($cut) renew_db()->prepare("DELETE FROM renew_log WHERE created_at < ?")->execute([$cut]);
        }
    } catch (Throwable $e) {
        error_log('[renew] log failed: ' . $e->getMessage());
    }
}

// แจ้งแอดมิน: บันทึกในหลังบ้าน + ส่ง LINE หาแอดมินทุกคนที่พิมพ์รหัสแอดมินในแชทไว้
function renew_notify_admin($title, $lines = []) {
    renew_log($title, $lines);
    $admins = renew_db()->query("SELECT line_user_id FROM renew_contacts WHERE is_admin = 1")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($admins as $uid) {
        line_push($uid, [['type' => 'text', 'text' => mb_substr("🔔 $title\n" . implode("\n", $lines), 0, 4900)]]);
    }
}

// ---------------------------------------------------------------- LINE Messaging API
function line_api($method, $path, $body = null, $host = 'api.line.me', $extra_headers = []) {
    $token = renew_settings()['line_token'];
    if ($token === '') return [0, null];
    $base = OTP_LOCAL_MODE && getenv('LINE_API_BASE') ? getenv('LINE_API_BASE') : "https://$host"; // เครื่องทดลองใช้ LINE จำลองได้
    $ch = curl_init("$base/v2/bot/$path");
    $headers = array_merge(['Authorization: Bearer ' . $token], $extra_headers);
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
    $res = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($http < 200 || $http >= 300) error_log("[line] $method $path HTTP $http: " . substr((string)$res, 0, 300));
    return [$http, $res];
}

function line_reply($reply_token, $messages) {
    if (!$messages) return false;
    [$http, $res] = line_api('POST', 'message/reply', ['replyToken' => $reply_token, 'messages' => array_slice($messages, 0, 5)]);
    if ($http !== 200) {
        // ตอบลูกค้าไม่สำเร็จ (token ผิด/หมดอายุ ฯลฯ) → บันทึกให้แอดมินเห็น
        renew_log('⚠️ ตอบลูกค้าใน LINE ไม่สำเร็จ', ['HTTP ' . $http . ' ' . mb_substr((string)(json_decode((string)$res, true)['message'] ?? ''), 0, 150),
            $http === 401 ? 'Channel access token ผิดหรือหมดอายุ — ออก token ใหม่ใน LINE Developers แล้ววางในตั้งค่า' : ($http === 0 ? 'ยังไม่ได้ใส่ Channel access token' : '')]);
    }
    return $http === 200;
}

// $retry_key (UUID) = กันส่งซ้ำ: LINE เคยรับเลขนี้ไปแล้วจะตอบ 409 = ถือว่าส่งสำเร็จ
function line_push($to, $messages, $retry_key = '') {
    $GLOBALS['line_last_http'] = 0;
    $GLOBALS['line_last_error'] = '';
    if (!$to || !$messages) return false;
    [$http, $res] = line_api('POST', 'message/push', ['to' => $to, 'messages' => array_slice($messages, 0, 5)], 'api.line.me', $retry_key !== '' ? ['X-Line-Retry-Key: ' . $retry_key] : []);
    $GLOBALS['line_last_http'] = $http;
    if ($retry_key !== '' && $http === 409) return true;
    if ($http !== 200) $GLOBALS['line_last_error'] = 'HTTP ' . $http . ' ' . mb_substr((string)(json_decode((string)$res, true)['message'] ?? ''), 0, 150);
    return $http === 200;
}

// โควตาข้อความของ LINE OA เดือนนี้ → ['limit' => int|null (null = ไม่จำกัด), 'used' => int] · อ่านไม่ได้ = null
function line_quota() {
    [$h1, $r1] = line_api('GET', 'message/quota');
    [$h2, $r2] = line_api('GET', 'message/quota/consumption');
    if ($h1 !== 200 || $h2 !== 200) return null;
    $q = json_decode((string)$r1, true);
    return ['limit' => ($q['type'] ?? '') === 'limited' ? (int)($q['value'] ?? 0) : null, 'used' => (int)(json_decode((string)$r2, true)['totalUsage'] ?? 0)];
}

function line_profile_name($uid) {
    [$http, $res] = line_api('GET', 'profile/' . rawurlencode($uid));
    return $http === 200 ? (string)(json_decode($res, true)['displayName'] ?? '') : '';
}

// ดาวน์โหลดรูปที่ลูกค้าส่งมาในแชท (สลิป)
function line_content($message_id) {
    [$http, $res] = line_api('GET', 'message/' . rawurlencode($message_id) . '/content', null, 'api-data.line.me');
    return ($http === 200 && $res !== false && strlen($res) > 0 && strlen($res) <= 10 * 1024 * 1024) ? $res : null;
}

function line_signature_ok($raw, $sig) {
    $secret = renew_settings()['line_secret'];
    if ($secret === '' || !$sig) return false;
    return hash_equals(base64_encode(hash_hmac('sha256', $raw, $secret, true)), $sig);
}

function line_text($t) {
    return ['type' => 'text', 'text' => mb_substr($t, 0, 4900)];
}

// ---------------------------------------------------------------- การ์ดเตือนต่ออายุ (Flex Message)
function renew_flex($r, $title = null) {
    $st = renew_settings();
    $left = renew_days_left($r['expires_on']);
    $when = $left > 0 ? 'หมดอายุ ' . renew_date_th($r['expires_on']) . " (อีก $left วัน)"
        : ($left === 0 ? 'หมดอายุวันนี้ (' . renew_date_th($r['expires_on']) . ')' : 'หมดอายุแล้วเมื่อ ' . renew_date_th($r['expires_on']));
    $f = renew_fee($r);
    $pkg = renew_package($r['package_id']);
    $product = $pkg['name'] ?? 'บริการ';
    $line = function ($s, $o = []) { return ['type' => 'text', 'text' => $s, 'size' => 'sm', 'wrap' => true] + $o; };
    $deadline = renew_date_th(renew_deadline($r), false);
    $late = renew_num('late_fee');
    $removed = renew_num('removed_fee');

    if (!empty($r['removed_at'])) {
        $terms = [$line("เมลถูกลบออกจาก fam แล้ว ต่อตอนนี้ +" . renew_baht($removed) . " (ร้านเพิ่มเมลกลับให้)", ['color' => '#d14343', 'weight' => 'bold'])];
    } elseif ($f['fee'] > 0) {
        $terms = [$line("เลยกำหนดต่อ ($deadline) แล้ว ต่อตอนนี้ +" . renew_baht($late), ['color' => '#d14343', 'weight' => 'bold'])];
        if ($removed > 0) $terms[] = $line("หากแจ้งหลังจากลบเมลแล้ว +" . renew_baht($removed), ['size' => 'xs', 'color' => '#8a8a8a']);
    } else {
        $terms = [$line("แจ้งต่อภายใน $deadline นี้นะคะ", ['weight' => 'bold', 'color' => '#ec4899'])];
        if ($late > 0)    $terms[] = $line("หากแจ้งต่อหลังจากนี้ +" . renew_baht($late), ['size' => 'xs', 'color' => '#8a8a8a']);
        if ($removed > 0) $terms[] = $line("แจ้งหลังจากลบเมลแล้ว +" . renew_baht($removed), ['size' => 'xs', 'color' => '#8a8a8a']);
    }

    $buttons = [];
    foreach (renew_choices($r) as $c) {
        $total = (float)$c['price'] + $f['fee'];
        $label = ($c['current'] ? 'ต่อ ' : 'เปลี่ยนเป็น ') . $c['name'] . ' ' . renew_baht($total);
        $buttons[] = [
            'type' => 'button', 'height' => 'sm', 'style' => $c['current'] ? 'primary' : 'secondary',
            'color' => $c['current'] ? '#ec4899' : null,
            'action' => [
                'type' => 'postback', 'label' => mb_substr($label, 0, 40),
                'data' => 'a=rn&r=' . $r['id'] . '&p=' . $c['id'],
                'displayText' => 'ต่ออายุ ' . $c['name'] . ' ' . renew_baht($total) . ($f['fee'] ? " (รวม{$f['why']} " . renew_baht($f['fee']) . ')' : ''),
            ],
        ];
    }
    $buttons = array_map(function ($b) { if ($b['color'] === null) unset($b['color']); return $b; }, $buttons);
    if (!$buttons) $buttons[] = ['type' => 'text', 'text' => 'ยังไม่มีแพ็กเกจให้เลือก กรุณาทักแอดมินค่ะ', 'size' => 'sm', 'wrap' => true, 'color' => '#8a8a8a'];

    $body = [
        ['type' => 'text', 'text' => $title ?: ($left < 0 ? "⌛ $product หมดอายุแล้ว" : "⏰ $product ใกล้หมดอายุ"), 'weight' => 'bold', 'size' => 'lg', 'wrap' => true],
    ];
    if ($r['shop_email'] !== '') $body[] = $line('fam: ' . $r['shop_email']);
    $body[] = $line('เมล: ' . $r['customer_email']);
    $body[] = $line($when, ['color' => $left <= (int)$st['remind_days'] ? '#d14343' : '#8a8a8a']);
    $body[] = ['type' => 'separator', 'margin' => 'md'];
    $body[] = ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'xs', 'margin' => 'md', 'contents' => $terms];

    return [
        'type' => 'bubble', 'size' => 'mega',
        'body' => ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm', 'contents' => $body],
        'footer' => ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm', 'contents' => $buttons],
    ];
}

// ---------------------------------------------------------------- การ์ดรูปของร้าน (รูปพื้นหลัง + เติมข้อความลงช่อง)
// รูปที่แอดมินอัปโหลดเอง (เก็บในฐานข้อมูล) หรือรูปตั้งต้น static/renew_card.jpg
// รูปที่แอดมินอัปโหลดเอง: k = card (การ์ดเตือน) / pay (หน้าวิธีชำระเงิน)
const RENEW_IMAGE_DEFAULTS = ['card' => 'static/renew_card.jpg', 'pay' => 'static/renew_pay.jpg'];

function renew_file($k) {
    $st = renew_db()->prepare("SELECT mime, data, updated_at FROM renew_files WHERE k = ?");
    $st->execute([$k]);
    return $st->fetch() ?: null;
}

function renew_card_custom() {
    return renew_file('card');
}

// path สัมพัทธ์ (ใช้ในหน้าแอดมิน) ของรูปที่ใช้อยู่ตอนนี้
function renew_image_path($k) {
    $c = renew_file($k);
    return $c ? 'renew_card.php?k=' . $k . '&v=' . (int)$c['updated_at'] : RENEW_IMAGE_DEFAULTS[$k];
}

function renew_card_image_url() {
    return renew_site_url() . '/' . renew_image_path('card');
}

// วันครบกำหนดชำระ = วันหมดอายุ - N วัน
function renew_pay_due($r) {
    return renew_add_days($r['expires_on'], -(int)renew_num('pay_before_days'));
}

// ตำแหน่งช่องในรูป (เปอร์เซ็นต์ของความกว้าง/สูงรูป 1:1) — ตรงกับรูปตั้งต้นของร้าน
function renew_card_layout() {
    return [
        'email'  => ['top' => '27.3%', 'start' => '23.2%', 'width' => '56%',   'height' => '5.6%'],
        'due'    => ['top' => '37.3%', 'start' => '39.6%', 'width' => '36.8%', 'height' => '5.6%'],
        'expiry' => ['top' => '45.3%', 'start' => '30.9%', 'width' => '40%',   'height' => '5.6%'],
        'stop'   => ['top' => '76%',   'start' => '4%',    'width' => '40%',   'height' => '21%'],
        'renew'  => ['top' => '76%',   'start' => '51%',   'width' => '47%',   'height' => '21%'],
    ];
}

function renew_image_card($r) {
    $L = renew_card_layout();
    $field = function ($pos, $text) {
        return ['type' => 'box', 'layout' => 'vertical', 'position' => 'absolute', 'justifyContent' => 'center',
                'offsetTop' => $pos['top'], 'offsetStart' => $pos['start'], 'width' => $pos['width'], 'height' => $pos['height'],
                'contents' => [['type' => 'text', 'text' => $text, 'align' => 'center', 'weight' => 'bold', 'color' => '#5a2a2a',
                                'size' => 'sm', 'adjustMode' => 'shrink-to-fit']]];
    };
    $tap = function ($pos, $data, $label) {
        return ['type' => 'box', 'layout' => 'vertical', 'position' => 'absolute',
                'offsetTop' => $pos['top'], 'offsetStart' => $pos['start'], 'width' => $pos['width'], 'height' => $pos['height'],
                'contents' => [], 'action' => ['type' => 'postback', 'label' => $label, 'data' => $data, 'displayText' => $label]];
    };
    return [
        'type' => 'bubble', 'size' => 'giga',
        'body' => ['type' => 'box', 'layout' => 'vertical', 'paddingAll' => '0px', 'contents' => [
            ['type' => 'image', 'url' => renew_card_image_url(), 'size' => 'full', 'aspectRatio' => '1:1', 'aspectMode' => 'cover'],
            $field($L['email'], $r['customer_email']),
            $field($L['due'], renew_date_th(renew_pay_due($r))),
            $field($L['expiry'], renew_date_th($r['expires_on'])),
            $tap($L['stop'], 'a=stop&r=' . $r['id'], 'ไม่ต้องการต่ออายุแล้ว'),
            $tap($L['renew'], 'a=pick&r=' . $r['id'], 'ต่ออายุ ' . $r['customer_email']),
        ]],
    ];
}

function renew_flex_message($rows, $title = null, $style = null) {
    $style = $style ?: renew_settings()['card_style'];
    $bubbles = array_map(function ($r) use ($title, $style) { return $style === 'image' ? renew_image_card($r) : renew_flex($r, $title); }, array_slice($rows, 0, 10));
    if (!$bubbles) return null;
    $alt = count($rows) === 1
        ? ($style === 'image' ? 'แจ้งเตือนวันครบกำหนดชำระ ' . $rows[0]['customer_email'] . ' ชำระภายใน ' . renew_date_th(renew_pay_due($rows[0])) : 'ต่ออายุ ' . $rows[0]['customer_email'] . ' หมดอายุ ' . renew_date_th($rows[0]['expires_on']))
        : 'รายการต่อเมลของคุณ';
    return ['type' => 'flex', 'altText' => $alt, 'contents' => count($bubbles) === 1 ? $bubbles[0] : ['type' => 'carousel', 'contents' => $bubbles]];
}

// ---------------------------------------------------------------- QR พร้อมเพย์ (EMVCo)
function promptpay_payload($id, $amount) {
    $target = preg_replace('/\D/', '', (string)$id);
    $f = function ($tag, $v) { return $tag . str_pad((string)strlen($v), 2, '0', STR_PAD_LEFT) . $v; };
    if (strlen($target) === 10)      $acc = $f('01', str_pad('0066' . substr($target, 1), 13, '0', STR_PAD_LEFT));
    elseif (strlen($target) === 13)  $acc = $f('02', $target);
    elseif (strlen($target) === 15)  $acc = $f('03', $target);
    else return null;
    $body = $f('00', '01') . $f('01', '12') . $f('29', $f('00', 'A000000677010111') . $acc)
          . $f('58', 'TH') . $f('53', '764') . $f('54', number_format((float)$amount, 2, '.', '')) . '6304';
    $crc = 0xFFFF;
    for ($i = 0, $n = strlen($body); $i < $n; $i++) {
        $crc ^= ord($body[$i]) << 8;
        for ($b = 0; $b < 8; $b++) $crc = ($crc & 0x8000) ? (($crc << 1) ^ 0x1021) & 0xFFFF : ($crc << 1) & 0xFFFF;
    }
    return $body . strtoupper(str_pad(dechex($crc), 4, '0', STR_PAD_LEFT));
}

function renew_site_url() {
    $proto = (($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'https';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($host !== '') {
        $url = $proto . '://' . $host;
        if (($GLOBALS['__renew_site_saved'] ?? '') !== $url && !OTP_LOCAL_MODE) {
            $GLOBALS['__renew_site_saved'] = $url;
            try { if ((renew_db()->query("SELECT v FROM renew_kv WHERE k = 'site_url'")->fetchColumn() ?: '') !== $url) renew_set('site_url', $url); } catch (Throwable $e) {}
        }
        return $url;
    }
    return (string)(renew_db()->query("SELECT v FROM renew_kv WHERE k = 'site_url'")->fetchColumn() ?: '');
}

function renew_qr_sig($payment_id) {
    return substr(hash_hmac('sha256', 'qr:' . $payment_id, renew_settings()['cron_key'] . '|' . DB_PASS), 0, 24);
}

// ---------------------------------------------------------------- การจ่ายเงิน
// ลูกค้ากดปุ่มแพ็กเกจ → สร้างรายการรอจ่าย (ยกเลิกรายการรอจ่ายเดิมของรายการนี้)
function renew_create_payment($r, $package_id, $line_user_id) {
    $pkg = renew_package($package_id);
    if (!$pkg || !(int)$pkg['active']) return ['ok' => false, 'error' => 'แพ็กเกจนี้ปิดไปแล้ว กรุณาเลือกแพ็กเกจอื่น หรือติดต่อแอดมิน'];
    $static = renew_pay_mode() === 'static';
    $f = renew_fee($r);
    $amount = round((float)$pkg['price'] + $f['fee'], 2);
    $db = renew_db();
    $db->prepare("UPDATE renew_payments SET status = 'cancelled' WHERE renewal_id = ? AND status = 'pending'")->execute([$r['id']]);
    $id = renew_id('p');
    $now = time();
    $db->prepare("INSERT INTO renew_payments (id, renewal_id, package_id, line_user_id, amount, fee, readd, status, attempts, created_at, expires_at)
                  VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', 0, ?, ?)")
       ->execute([$id, $r['id'], $pkg['id'], $line_user_id, $amount, $f['fee'], $f['readd'] ? 1 : 0, $now, $now + ($static ? 86400 : RENEW_QR_TTL)]); // รูปร้าน (ไม่มี QR หมดเวลา) รอสลิปได้ 24 ชม.
    return ['ok' => true, 'id' => $id, 'amount' => $amount, 'package' => $pkg, 'fee' => $f];
}

// วิธีส่งหน้าชำระเงินที่ใช้จริง: static (รูปร้านตามเดิม ไม่ต้องตั้งพร้อมเพย์) / overlay (รูปร้าน + QR ยอดพอดี) / qr
// ถ้าเลือกแบบที่ต้องใช้ QR แต่ยังไม่ได้ใส่พร้อมเพย์ → ส่งรูปร้านตามเดิมแทน
function renew_pay_mode() {
    $st = renew_settings();
    $has_pp = preg_replace('/\D/', '', $st['promptpay_id']) !== '';
    if ($st['pay_style'] === 'qr') return $has_pp ? 'qr' : 'static';
    if ($st['pay_style'] === 'image') return $has_pp ? 'overlay' : 'static';
    return 'static';
}

// หน้าวิธีชำระเงินแบบรูปของร้าน: รูปพื้นหลัง + QR ยอดพอดีวางทับช่อง QR (แตะ QR = เปิดรูปใหญ่ไว้บันทึก/สแกน)
function renew_pay_flex($qr_url, $amount) {
    return ['type' => 'flex', 'altText' => 'ชำระค่าต่ออายุ ' . renew_baht($amount) . ' — สแกน QR เพื่อโอน', 'contents' => [
        'type' => 'bubble', 'size' => 'giga',
        'body' => ['type' => 'box', 'layout' => 'vertical', 'paddingAll' => '0px', 'contents' => [
            ['type' => 'image', 'url' => renew_site_url() . '/' . renew_image_path('pay'), 'size' => 'full', 'aspectRatio' => '1:1', 'aspectMode' => 'cover'],
            ['type' => 'box', 'layout' => 'vertical', 'position' => 'absolute', 'backgroundColor' => '#FFFFFF', 'cornerRadius' => '6px',
             'offsetTop' => '36.3%', 'offsetStart' => '62.3%', 'width' => '31.6%', 'height' => '31.6%',
             'action' => ['type' => 'uri', 'label' => 'เปิด QR', 'uri' => $qr_url],
             'contents' => [['type' => 'image', 'url' => $qr_url, 'size' => 'full', 'aspectRatio' => '1:1', 'aspectMode' => 'fit']]],
        ]],
    ]];
}

function renew_pay_text($pay, $r, $pay_hint) {
    return renew_msg('msg_pay', renew_msg_vars($r, [
        'package' => $pay['package']['name'], 'days' => (int)$pay['package']['days'], 'amount' => renew_baht($pay['amount']),
        'fee_line' => $pay['fee']['fee'] > 0 ? "ค่า{$pay['fee']['why']}: " . renew_baht($pay['fee']['fee']) . "\n" : '',
        'pay_hint' => $pay_hint,
        'after_slip' => 'ตรวจสลิปแล้วแอดมินจะยืนยันการต่ออายุให้ค่ะ',
    ]));
}

function renew_payment_messages($pay, $r) {
    $st = renew_settings();
    $mode = renew_pay_mode();
    if ($mode === 'static') {
        // ส่งรูปวิธีชำระเงินของร้านตามเดิม + บอกยอด (ลูกค้าโอนตามช่องทางในรูป)
        $img = renew_site_url() . '/' . renew_image_path('pay');
        $txt = renew_pay_text($pay, $r, 'โอนยอดนี้ตามช่องทางในรูปด้านบน');
        $img_msg = ['type' => 'image', 'originalContentUrl' => $img, 'previewImageUrl' => $img];
        return $st['pay_text'] === '0' ? [$img_msg] : [$img_msg, line_text($txt)];
    }
    $qr_url = renew_site_url() . '/renew_qr.php?id=' . $pay['id'] . '&t=' . renew_qr_sig($pay['id']);
    $txt = renew_pay_text($pay, $r, 'สแกน QR ด้านบนจ่ายยอดนี้พอดี' . ($st['pay_name'] !== '' ? " (ชื่อบัญชี {$st['pay_name']})" : '')
        . ($mode === 'overlay' ? ' แตะที่ QR เพื่อเปิดรูปใหญ่' : '') . ' · QR ใช้ได้ ' . (RENEW_QR_TTL / 60) . ' นาที');
    return [
        $mode === 'overlay' ? renew_pay_flex($qr_url, $pay['amount'])
            : ['type' => 'image', 'originalContentUrl' => $qr_url, 'previewImageUrl' => $qr_url],
        line_text($txt),
    ];
}

// ลูกค้ากด "กดต่ออายุ" ซ้ำ → ยังไม่ส่งสลิป = ส่งรูปช่องทางชำระเงินให้อีกครั้งเลย (ใช้รายการเดิม ไม่สร้างใหม่)
// ส่งสลิปแล้ว / เพิ่งต่อเสร็จ = ตอบตามสถานะ (กันลูกค้าโอนซ้ำ) · null = ทำรายการใหม่ได้
// $package_id = แพ็กเกจที่กด (เลือกแพ็กเกจอื่น = ทำรายการใหม่ได้)
function renew_busy_reply($r, $package_id = null) {
    $db = renew_db();
    $q = $db->prepare("SELECT * FROM renew_payments WHERE renewal_id = ? AND (status = 'slip' OR (status = 'pending' AND expires_at > ?)) ORDER BY created_at DESC LIMIT 1");
    $q->execute([$r['id'], time() - RENEW_SLIP_GRACE]);
    $p = $q->fetch();
    if ($p && $p['status'] === 'slip') {
        return [line_text(renew_msg('msg_wait_approve', renew_msg_vars($r, ['amount' => renew_baht($p['amount'])])))];
    }
    if ($p && ($package_id === null || $package_id === $p['package_id'])) {
        $again = renew_repay_messages($r);
        if ($again) return $again;
    }
    $q = $db->prepare("SELECT 1 FROM renew_payments WHERE renewal_id = ? AND status = 'paid' AND paid_at > ? LIMIT 1");
    $q->execute([$r['id'], time() - 86400]);
    if ($q->fetch()) {
        return [line_text(renew_msg('msg_already_renewed', renew_msg_vars($r)))];
    }
    return null;
}

// ส่งช่องทางชำระเงินของรายการรอจ่ายเดิมอีกครั้ง (ลูกค้ากดขอเอง · ไม่สร้างรายการใหม่)
function renew_repay_messages($r) {
    $q = renew_db()->prepare("SELECT * FROM renew_payments WHERE renewal_id = ? AND status = 'pending' AND expires_at > ? ORDER BY created_at DESC LIMIT 1");
    $q->execute([$r['id'], time() - RENEW_SLIP_GRACE]);
    $p = $q->fetch();
    if (!$p) return null;
    $fee = (float)$p['fee'];
    $why = $fee > 0 ? (renew_fee($r)['why'] ?: 'ค่าธรรมเนียม') : '';
    return renew_payment_messages(['id' => $p['id'], 'amount' => (float)$p['amount'], 'package' => renew_package($p['package_id']) ?: ['name' => '', 'days' => 0],
                                   'fee' => ['fee' => $fee, 'why' => $why]], $r);
}

// รายการรอจ่ายล่าสุดของลูกค้า (ยังส่งสลิปได้)
function renew_pending_payment($line_user_id) {
    $st = renew_db()->prepare("SELECT * FROM renew_payments WHERE line_user_id = ? AND status = 'pending' AND expires_at > ? ORDER BY created_at DESC LIMIT 1");
    $st->execute([$line_user_id, time() - RENEW_SLIP_GRACE]);
    return $st->fetch() ?: null;
}

// รายการที่รูปจากลูกค้าจะถูกนับเป็น "สลิปค่าต่อเมล": รอจ่ายอยู่ + กดต่ออายุมาไม่เกิน RENEW_SLIP_WINDOW
function renew_slip_target($line_user_id) {
    $st = renew_db()->prepare("SELECT * FROM renew_payments WHERE line_user_id = ? AND status = 'pending' AND expires_at > ? AND created_at > ? ORDER BY created_at DESC LIMIT 1");
    $st->execute([$line_user_id, time() - RENEW_SLIP_GRACE, time() - RENEW_SLIP_WINDOW]);
    return $st->fetch() ?: null;
}

// เก็บรูปสลิปไว้ให้แอดมินดูในหลังบ้าน (ในฐานข้อมูล · ลบเมื่อยืนยัน/ปฏิเสธเกิน 30 วัน)
function renew_save_slip($pay_id, $img) {
    if (strlen($img) > 5 * 1024 * 1024) return;
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($img) ?: 'image/jpeg';
    if (strpos($mime, 'image/') !== 0) return;
    $db = renew_db();
    $db->prepare("DELETE FROM renew_files WHERE k = ?")->execute(['slip_' . $pay_id]);
    $db->prepare("INSERT INTO renew_files (k, mime, data, updated_at) VALUES (?, ?, ?, ?)")->execute(['slip_' . $pay_id, $mime, base64_encode($img), time()]);
}

// ลูกค้าส่งสลิปค่าต่อเมล → รอแอดมินตรวจในหลังบ้านแล้วกดยืนยัน (แจ้งแอดมินครั้งแรกครั้งเดียว)
function renew_mark_slip_received($pay) {
    $st = renew_db()->prepare("UPDATE renew_payments SET status = 'slip', last_error = NULL WHERE id = ? AND status = 'pending'");
    $st->execute([$pay['id']]);
    if ($st->rowCount() !== 1) return false;
    $r = renew_get($pay['renewal_id']);
    $pkg = renew_package($pay['package_id']);
    renew_notify_admin('📩 ลูกค้าส่งสลิปค่าต่อเมล — รอแอดมินตรวจ', [
        'เมลลูกค้า: ' . ($r['customer_email'] ?? '-'), 'fam: ' . (($r['shop_email'] ?? '') !== '' ? $r['shop_email'] : '-'),
        'แพ็กเกจ: ' . ($pkg['name'] ?? '-') . ' · ยอด ' . renew_baht($pay['amount']),
        'หลังบ้าน → ต่อเมล → กด "ดูสลิป" ตรวจแล้วกด "ยืนยันรับเงิน" ระบบจะต่อวันและแจ้งลูกค้าให้เอง',
    ]);
    return true;
}

// แอดมินยืนยันว่าสลิปผ่าน (โหมด chat) → ปิดรายการ + ต่อวัน + แจ้งลูกค้า
function renew_confirm_payment($payment_id) {
    $db = renew_db();
    $q = $db->prepare("SELECT * FROM renew_payments WHERE id = ?");
    $q->execute([$payment_id]);
    $pay = $q->fetch();
    if (!$pay || !in_array($pay['status'], ['slip', 'pending'], true)) return ['ok' => false, 'error' => 'รายการนี้ยืนยันไปแล้ว หรือถูกยกเลิกแล้ว'];
    $st = $db->prepare("UPDATE renew_payments SET status = 'paid', paid_at = ? WHERE id = ? AND status IN ('slip', 'pending')");
    $st->execute([time(), $pay['id']]);
    if ($st->rowCount() !== 1) return ['ok' => false, 'error' => 'รายการนี้ยืนยันไปแล้ว'];
    $pkg = renew_package($pay['package_id']);
    $new_exp = renew_extend($pay['renewal_id'], $pay['package_id'], (int)($pkg['days'] ?? 30));
    $r = renew_get($pay['renewal_id']);
    renew_log('🔁 ยืนยันรับเงินค่าต่อเมลแล้ว', ["เมลลูกค้า: {$r['customer_email']}", 'แพ็กเกจ: ' . ($pkg['name'] ?? '-') . ' · ยอด ' . renew_baht($pay['amount']), 'ใช้ได้ถึง ' . renew_date_th($new_exp)]);
    if ($r['line_user_id']) {
        line_push($r['line_user_id'], [line_text(renew_msg('msg_renewed', renew_msg_vars($r, ['package' => $pkg['name'] ?? '', 'readd_line' => renew_readd_line((int)$pay['readd'])])))]);
    }
    return ['ok' => true, 'until' => $new_exp, 'readd' => (bool)(int)$pay['readd']];
}

// ---------------------------------------------------------------- งานเป็นรอบ (renew_cron.php)
// อยู่ในช่วงเวลาส่งแจ้งเตือนไหม: [เวลาที่ตั้ง, +30 นาที) ตามเวลาไทย (cron เรียกทุก 15 นาที → ทุกช่วงมี cron อย่างน้อย 1 รอบ)
function renew_in_remind_window($now = null) {
    $t = renew_settings()['remind_time'];
    if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $t, $m)) $m = [0, 9, 0];
    $start = (int)$m[1] * 60 + (int)$m[2];
    $d = $now ?: new DateTime('now', new DateTimeZone('Asia/Bangkok'));
    $cur = (int)$d->format('G') * 60 + (int)$d->format('i');
    return (($cur - $start + 1440) % 1440) < 30; // รองรับช่วงข้ามเที่ยงคืน เช่น 23:45–00:14
}

// วัน-เวลาที่ระบบจะส่งการ์ดเตือนรอบนี้ (แสดงในหน้าแอดมิน) · '' = ส่งแล้ว/ไม่เตือน
function renew_next_remind_th($r) {
    if ($r['status'] !== 'active' || !empty($r['removed_at']) || $r['reminded_for'] === $r['expires_on']) return '';
    $tz = new DateTimeZone('Asia/Bangkok');
    $now = new DateTime('now', $tz);
    if (renew_remind_due($r, $now)) return 'รอบ cron ถัดไป';
    if (!empty($r['remind_at']) && $r['remind_at'] > $now->format('Y-m-d H:i')) {
        $at = $r['remind_at'];
        return renew_date_th(substr($at, 0, 10)) . ' ' . substr($at, 11, 5) . ' น.';
    }
    if ($r['expires_on'] < renew_today(-1)) return '';
    $t = renew_settings()['remind_time'];
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)) $t = '09:00';
    $day = (new DateTime($r['expires_on'], $tz))->modify('-' . (int)renew_num('remind_days') . ' day')->format('Y-m-d');
    $today = $now->format('Y-m-d');
    if ($day < $today) $day = $today; // ถึงช่วงเตือนแล้ว → เวลาที่ตั้งของวันนี้ (หรือพรุ่งนี้ถ้าเลยแล้ว)
    if ($day === $today && !renew_in_remind_window($now) && $now->format('H:i') > $t) {
        $day = (new DateTime($today, $tz))->modify('+1 day')->format('Y-m-d');
    }
    if ($day > (new DateTime($r['expires_on'], $tz))->modify('+1 day')->format('Y-m-d')) return ''; // เตือนได้ถึงวันหลังหมดอายุ 1 วัน (เหมือน renew_sweep)
    return renew_date_th($day) . ' ' . $t . ' น.' . ($day === $today && renew_in_remind_window($now) ? ' (รอบ cron ถัดไป)' : '');
}

// ช่วงเวลาอัตโนมัติยังเปิดอยู่ไหมสำหรับรายการนี้
//   ปกติ = [เวลาที่ตั้ง, +30 นาที) · รายการที่พร้อมส่งตั้งแต่ก่อนถึงเวลา แต่ยังส่งไม่ครบ/ส่งไม่ผ่าน/cron มาช้า → ตามส่งได้ถึง 2 ชม.
//   (เพิ่งเพิ่ม/เพิ่งแก้หลังเวลาที่ตั้ง → ไม่ส่งนอกเวลา รอเวลาเดิมของวันถัดไป)
function renew_window_open($r, $now) {
    if (renew_in_remind_window($now)) return true;
    $t = renew_settings()['remind_time'];
    if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $t, $m)) $m = [0, 9, 0];
    $since = ((int)$now->format('G') * 60 + (int)$now->format('i') - (int)$m[1] * 60 - (int)$m[2] + 1440) % 1440;
    if ($since >= 120) return false;
    $start = $now->getTimestamp() - $since * 60 - (int)$now->format('s');
    return (int)$r['updated_at'] < $start && (int)(renew_settings()['remind_cfg_at'] ?? 0) < $start;
}

// ถึงรอบเตือนของรายการนี้หรือยัง (ไม่สนว่าตอนนี้อยู่ในช่วงเวลาส่งไหม) — ใช้บอกแอดมินว่ารายการไหนควรได้รับเตือนแล้ว
function renew_remind_reached($r, $now) {
    if ($r['status'] !== 'active' || !empty($r['removed_at'])) return false;
    $recent = $r['expires_on'] >= renew_today(-1);
    if (!empty($r['remind_at'])) {
        return $r['remind_at'] <= $now->format('Y-m-d H:i')
            && ($recent || $r['remind_at'] >= (clone $now)->modify('-2 day')->format('Y-m-d H:i'));
    }
    return $recent && $r['expires_on'] <= renew_today((int)renew_num('remind_days'));
}

// ส่งตอนนี้ได้เลยไหม
function renew_remind_due($r, $now) {
    if ($r['reminded_for'] === $r['expires_on'] || !renew_remind_reached($r, $now)) return false;
    // ตั้งเวลาเอง → ส่งเมื่อถึงเวลา · แต่ถ้าตอนนั้นยังไม่ผูก LINE แล้วเพิ่งมาผูก → ส่งในช่วงเวลาอัตโนมัติ (ไม่เด้งการ์ดทันทีที่ผูก)
    if (!empty($r['remind_at']) && $r['remind_note_for'] !== $r['expires_on']) return true;
    return renew_window_open($r, $now);
}

// สถานะการเตือนของรอบนี้ (หน้าแอดมิน) → [สถานะ, คำอธิบาย] · ทุกคนที่ควรได้รับแต่ยังไม่ได้ ต้องมีเหตุผลเสมอ
//   sent ส่งแล้ว · unsure ติ๊กว่าเตือนแล้วแต่ไม่พบบันทึกการส่ง · fail ส่งไม่ผ่าน · unlinked ยังไม่ผูก LINE
//   wait รอส่ง · custom ตั้งเวลาเตือนเองไว้วันอื่น · missed เลยรอบไปแล้วไม่ได้ส่ง · '' ยังไม่ถึงรอบ
function renew_remind_state($r, $now, $sent_logs) {
    if ($r['status'] !== 'active' || !empty($r['removed_at'])) return ['', ''];
    $fmt = function ($ts) { return (new DateTime('@' . $ts))->setTimezone(new DateTimeZone('Asia/Bangkok'))->format('d/m H:i'); };
    if ($r['reminded_for'] === $r['expires_on']) {
        $at = (int)$r['reminded_at'];
        if (!$at) {
            foreach ($sent_logs as $l) {
                if (preg_match('/^เมลลูกค้า: ' . preg_quote($r['customer_email'], '/') . '(?: \(LINE|$)/mu', (string)$l['body'])
                    && strpos((string)$l['body'], 'หมดอายุ ' . renew_date_th($r['expires_on'])) !== false) { $at = (int)$l['created_at']; break; }
            }
        }
        if ($at) return ['sent', 'ส่งแล้ว ' . $fmt($at) . ' น.'];
        return ['unsure', 'ระบบเก่าบันทึกว่าเตือนแล้ว แต่ไม่พบหลักฐานว่าส่งถึงลูกค้า — เช็คในแชท'];
    }
    $auto_range = $r['expires_on'] <= renew_today((int)renew_num('remind_days'));
    if (renew_remind_reached($r, $now)) {
        if (!$r['line_user_id']) return ['unlinked', 'ยังไม่ผูก LINE — ให้ลูกค้าพิมพ์รหัส ' . $r['link_code'] . ' ในแชทร้าน'];
        if ((string)$r['remind_err'] !== '') return ['fail', $r['remind_err']];
        $next = renew_next_remind_th($r);
        return ['wait', $next !== '' ? 'รอส่ง ' . $next : 'เลยเวลาส่งของรอบนี้แล้ว'];
    }
    if (!empty($r['remind_at']) && $r['remind_at'] > $now->format('Y-m-d H:i')) {
        return $auto_range ? ['custom', 'ตั้งเวลาเตือนเองไว้ ' . renew_next_remind_th($r)] : ['', ''];
    }
    if ($auto_range && $r['expires_on'] >= renew_today(-14)) {
        return ['missed', 'ยังไม่เคยได้รับเตือนรอบนี้ และเลยช่วงเตือนแล้ว' . (!$r['line_user_id'] ? ' (ยังไม่ผูก LINE)' : '')];
    }
    return ['', ''];
}

// ครั้งเดียวหลังอัปเดต: ระบบเดิมติ๊ก "เตือนแล้ว" ทั้งที่ส่งไม่ถึงลูกค้า → ปลดให้ส่งใหม่ (ดูจากบันทึก 📭 ของรอบนั้น ที่ไม่มี 📨 ตามหลัง)
function renew_fix_old_marks() {
    $db = renew_db();
    if ($db->query("SELECT v FROM renew_kv WHERE k = 'remind_fix_v2'")->fetchColumn()) return;
    $st = $db->prepare("SELECT * FROM renewals WHERE status = 'active' AND removed_at IS NULL AND reminded_for = expires_on AND expires_on >= ?");
    $st->execute([renew_today(-1)]);
    $rows = $st->fetchAll();
    $logs = $rows ? $db->query("SELECT title, body FROM renew_log ORDER BY created_at DESC, id LIMIT 1000")->fetchAll() : [];
    $n = 0;
    foreach ($rows as $r) {
        foreach ($logs as $l) { // ใหม่ → เก่า: เจออันแรกของเมลนี้+วันหมดอายุนี้ = ผลล่าสุด
            $failed = strpos($l['title'], '📭') === 0;
            if (!$failed && strpos($l['title'], '📨') !== 0) continue;
            if (!preg_match('/^เมลลูกค้า: ' . preg_quote($r['customer_email'], '/') . '(?: \(LINE|$)/mu', (string)$l['body'])) continue;
            if (strpos((string)$l['body'], 'หมดอายุ ' . renew_date_th($r['expires_on'])) === false) continue;
            if ($failed) {
                // remind_note_for = ส่งในช่วงเวลาแจ้งเตือนเท่านั้น (รายการที่ตั้งเวลาเองไว้ในอดีตจะได้ไม่เด้งออกทันที)
                $db->prepare("UPDATE renewals SET reminded_for = NULL, remind_note_for = expires_on WHERE id = ?")->execute([$r['id']]);
                $n++;
            }
            break;
        }
    }
    renew_set('remind_fix_v2', (string)time());
    if ($n) renew_log("🛠️ พบรายการที่เคยส่งเตือนไม่ถึงลูกค้า $n รายการ", ['ระบบจะส่งให้ใหม่ในช่วงเวลาแจ้งเตือนรอบถัดไป']);
}

// ส่งการ์ดเตือน 1 รายการ → [สำเร็จไหม, ข้อความผิดพลาด, หยุดส่งรายการอื่นด้วยไหม]
function renew_send_reminder($r) {
    $db = renew_db();
    // เลขกำกับการส่ง: ถ้ารอบก่อนส่งถึงแล้วแต่ระบบดับก่อนบันทึก LINE จะไม่ส่งซ้ำ (ตอบ 409)
    $key = (string)$r['remind_key'];
    if ($key === '') {
        $h = bin2hex(random_bytes(16));
        $key = substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-4' . substr($h, 13, 3) . '-a' . substr($h, 17, 3) . '-' . substr($h, 20, 12);
        $db->prepare("UPDATE renewals SET remind_key = ? WHERE id = ?")->execute([$key, $r['id']]);
    }
    $msg = renew_flex_message([$r]);
    if ($msg && line_push($r['line_user_id'], [$msg], $key)) {
        // LINE ตอบสำเร็จแม้ลูกค้าบล็อกร้าน → เช็คโปรไฟล์ซ้ำ (ไม่กินโควตาข้อความ)
        [$http] = line_api('GET', 'profile/' . rawurlencode($r['line_user_id']));
        $warn = $http === 404 ? 'ลูกค้าอาจบล็อก LINE ร้านหรือลบเพื่อน (LINE หาโปรไฟล์ไม่เจอ)' : '';
        $db->prepare("UPDATE renewals SET reminded_for = ?, reminded_at = ?, remind_fails = 0, remind_err = ?, remind_key = '' WHERE id = ?")->execute([$r['expires_on'], time(), $warn, $r['id']]);
        renew_log('📨 ส่งการ์ดเตือนแล้ว', array_filter(["เมลลูกค้า: {$r['customer_email']}" . ($r['line_name'] !== '' ? " (LINE: {$r['line_name']})" : ''), 'หมดอายุ ' . renew_date_th($r['expires_on']), $warn !== '' ? '⚠️ ' . $warn : '']));
        return [true, $warn, false];
    }
    $http = (int)($GLOBALS['line_last_http'] ?? 0);
    $raw = (string)($GLOBALS['line_last_error'] ?? '');
    $stop = false;
    if (renew_settings()['line_token'] === '') { $err = 'ยังไม่ได้ใส่ Channel access token ในตั้งค่า'; $stop = true; }
    elseif ($http === 401 || $http === 403) { $err = 'Channel access token ผิดหรือหมดอายุ (' . $raw . ')'; $stop = true; }
    elseif ($http === 429 && stripos($raw, 'monthly') !== false) { $err = 'โควตาข้อความ LINE ของเดือนนี้หมดแล้ว'; $stop = true; }
    elseif ($http === 429) { $err = 'LINE ให้ส่งช้าลง (' . $raw . ')'; $stop = true; }
    elseif ($http === 0) $err = 'ติดต่อ LINE ไม่ได้ชั่วคราว';
    else $err = 'LINE ตอบว่า ' . $raw;
    $err = mb_substr($err, 0, 250);
    $db->prepare("UPDATE renewals SET remind_fails = remind_fails + 1, remind_err = ? WHERE id = ?")->execute([$err, $r['id']]);
    return [false, $err, $stop];
}

function renew_sweep() {
    ignore_user_abort(true); // cron-job.org ตัดสายก่อน ก็ทำต่อให้จบ
    @set_time_limit(120);
    $t0 = microtime(true);
    $db = renew_db();
    $out = ['reminded' => 0, 'failed' => 0, 'unlinked' => 0, 'waiting' => 0, 'lapsed' => 0, 'expired_qr' => 0];
    $now = new DateTime('now', new DateTimeZone('Asia/Bangkok'));
    $in_window = renew_in_remind_window($now);
    renew_fix_old_marks();

    // 1) ใกล้หมด → เตือนครั้งเดียวต่อรอบ · ส่งช่วงเวลาที่แอดมินตั้ง หรือวัน-เวลาที่กำหนดเองรายคน
    //    ติ๊ก "เตือนแล้ว" เฉพาะตอนที่ LINE รับข้อความแล้วจริง ๆ · ส่งไม่ผ่าน → ลองใหม่เอง
    $st = $db->query("SELECT * FROM renewals WHERE status = 'active' AND removed_at IS NULL AND (reminded_for IS NULL OR reminded_for <> expires_on) ORDER BY expires_on, id");
    $due = array_values(array_filter($st->fetchAll(), function ($r) use ($now) { return renew_remind_due($r, $now); }));
    $problems = []; // แจ้งแอดมินครั้งเดียวต่อรอบ รวมเป็นข้อความเดียว (ประหยัดโควตา LINE)
    $stop_err = '';
    foreach ($due as $r) {
        if (!$r['line_user_id']) {
            $out['unlinked']++;
            if ($r['remind_note_for'] !== $r['expires_on']) {
                $db->prepare("UPDATE renewals SET remind_note_for = ? WHERE id = ?")->execute([$r['expires_on'], $r['id']]);
                $problems[] = [$r, "ยังไม่ผูกแชท — ส่งรหัส {$r['link_code']} ให้ลูกค้าพิมพ์ในแชท LINE ร้าน"];
            }
            continue;
        }
        if ($stop_err !== '') { // ปัญหาเดียวกันทั้งร้าน (โควตาหมด / token ผิด) → ไม่ต้องยิงต่อ
            $out['failed']++;
            $db->prepare("UPDATE renewals SET remind_err = ? WHERE id = ?")->execute([$stop_err, $r['id']]);
            if ((string)$r['remind_err'] === '') $problems[] = [$r, $stop_err];
            continue;
        }
        $fails = (int)$r['remind_fails'];
        $wait = $fails === 0 ? 120 : ($fails < 4 ? 600 : 6 * 3600);
        if (time() - (int)$r['remind_try_at'] < $wait || microtime(true) - $t0 > 45) { $out['waiting']++; continue; } // ที่เหลือส่งต่อรอบ cron ถัดไป
        $claim = $db->prepare("UPDATE renewals SET remind_try_at = ? WHERE id = ? AND remind_try_at = ?"); // cron ซ้อนกัน → ส่งแค่ตัวเดียว
        $claim->execute([time(), $r['id'], (int)$r['remind_try_at']]);
        if ($claim->rowCount() !== 1) continue;
        try {
            [$ok, $err, $stop] = renew_send_reminder($r);
        } catch (Throwable $e) { // รายการเดียวพัง ต้องไม่ทำให้คนอื่นไม่ได้รับ
            error_log('[renew] remind ' . $r['id'] . ': ' . $e->getMessage());
            [$ok, $err, $stop] = [false, 'ระบบขัดข้อง: ' . mb_substr($e->getMessage(), 0, 150), false];
            $db->prepare("UPDATE renewals SET remind_fails = remind_fails + 1, remind_err = ? WHERE id = ?")->execute([$err, $r['id']]);
        }
        if ($ok) { $out['reminded']++; continue; }
        $out['failed']++;
        if ($stop) $stop_err = $err;
        if ((string)$r['remind_err'] === '') $problems[] = [$r, $err];
    }
    if ($problems) {
        $lines = [];
        foreach (array_slice($problems, 0, 30) as [$r, $why]) {
            $lines[] = "เมลลูกค้า: {$r['customer_email']}\nหมดอายุ " . renew_date_th($r['expires_on']) . ($r['shop_email'] !== '' ? " · fam: {$r['shop_email']}" : '') . "\n$why\n";
        }
        if (count($problems) > 30) $lines[] = 'และอีก ' . (count($problems) - 30) . ' ราย';
        $lines[] = 'ดูทั้งหมด: หลังบ้าน → ต่อเมล → ตัวกรอง "เตือนไม่ได้"';
        renew_notify_admin('📭 เตือนต่อเมลทาง LINE ไม่ได้ ' . count($problems) . ' ราย', $lines);
    }

    // 2) เลยกำหนดต่อแล้ว ยังไม่ต่อ → บอกแอดมินให้ลบเมลออกจาก fam (ครั้งเดียวต่อรอบ · ส่งช่วงเวลาเดียวกับการเตือน)
    $lapsed = [];
    if ($in_window) { // นอกช่วงเวลา → ไม่แจ้ง (รอช่วงเวลาถัดไป)
        $st = $db->prepare("SELECT * FROM renewals WHERE status = 'active' AND removed_at IS NULL AND expires_on < ? AND (lapsed_for IS NULL OR lapsed_for <> expires_on) ORDER BY expires_on, id LIMIT 30");
        $st->execute([renew_today(-(int)renew_num('grace_days'))]);
        foreach ($st->fetchAll() as $r) {
            $claim = $db->prepare("UPDATE renewals SET lapsed_for = ? WHERE id = ? AND (lapsed_for IS NULL OR lapsed_for <> ?)");
            $claim->execute([$r['expires_on'], $r['id'], $r['expires_on']]);
            if ($claim->rowCount() === 1) $lapsed[] = $r;
        }
    }
    if ($lapsed) {
        $out['lapsed'] = count($lapsed);
        $lines = array_map(function ($r) {
            return "เมลลูกค้า: {$r['customer_email']}\n" . ($r['shop_email'] !== '' ? "fam: {$r['shop_email']}" : 'fam: -')
                . "\nหมดเมื่อ " . renew_date_th($r['expires_on']) . ' · กำหนดต่อ ' . renew_date_th(renew_deadline($r)) . "\n";
        }, $lapsed);
        $lines[] = 'ลบเมลลูกค้าออกจาก fam แล้วกด "ลบเมลแล้ว" ในหลังบ้าน (ถ้ามาต่อทีหลังคิด +' . renew_baht(renew_num('removed_fee')) . ')';
        renew_notify_admin('⌛ เลยกำหนดต่อแล้ว ลูกค้ายังไม่ต่อ — ลบเมลออกได้ ' . count($lapsed) . ' ราย', $lines);
    }

    // 3) รูปสลิปเก่า (เกิน 30 วัน) ลบออกจากฐานข้อมูล
    $db->prepare("DELETE FROM renew_files WHERE k LIKE 'slip\_%' AND updated_at < ?")->execute([time() - 30 * 86400]);

    // 4) QR ที่หมดเวลาแล้ว
    $st = $db->prepare("UPDATE renew_payments SET status = 'expired' WHERE status = 'pending' AND expires_at < ?");
    $st->execute([time() - RENEW_SLIP_GRACE]);
    $out['expired_qr'] = $st->rowCount();
    renew_set('last_cron', (string)time());
    return $out;
}
