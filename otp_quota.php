<?php
// =========================================================================
// otp_quota.php — จำกัดจำนวนครั้งที่ลูกค้ารับรหัส OTP ได้ ต่ออีเมล (แบบเดียวกับเว็บเช่า)
//   - นับเฉพาะตอนที่ได้ "รหัสใหม่" จริง · กดค้นแล้วไม่เจอ หรือเจอรหัสเดิมที่เคยได้แล้ว ไม่นับเพิ่ม
//   - ครบแล้วล็อกการค้นหา จนกว่าจะเริ่มรอบใหม่ หรือแอดมินกด "รี OTP"
//   - อีเมลที่แอดมินไม่ได้ตั้งจำนวน = ไม่จำกัด
// =========================================================================
require_once __DIR__ . '/config_store.php';

const OTP_PERIODS = ['total' => 'ทั้งหมด', 'day' => 'วันนี้', 'month' => 'เดือนนี้'];

function otp_quota_db() {
    static $pdo = null;
    if ($pdo) return $pdo;
    if (OTP_LOCAL_MODE) {
        $db = new PDO('sqlite:' . __DIR__ . '/local_test/renew.sqlite', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } else {
        $db = db_connect();
    }
    try {
        $db->query("SELECT 1 FROM otp_uses LIMIT 1")->fetchAll();
        $db->query("SELECT 1 FROM otp_limits LIMIT 1")->fetchAll();
    } catch (Throwable $e) { // ใช้งานครั้งแรก → สร้างตารางให้เอง
        $tail = OTP_LOCAL_MODE ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $db->exec("CREATE TABLE IF NOT EXISTS otp_limits (
            email      VARCHAR(191) NOT NULL PRIMARY KEY,
            max_count  INT NOT NULL DEFAULT 0,
            period     VARCHAR(8) NOT NULL DEFAULT 'total',
            updated_at INT NOT NULL DEFAULT 0
        )" . $tail);
        $db->exec("CREATE TABLE IF NOT EXISTS otp_uses (
            email    VARCHAR(191) NOT NULL,
            mail_key VARCHAR(40) NOT NULL,
            used_at  INT NOT NULL,
            counted  INT NOT NULL DEFAULT 1,
            PRIMARY KEY (email, mail_key)
        )" . $tail);
    }
    return $pdo = $db;
}

// เวลาเริ่มรอบ (เที่ยงคืนวันนี้ / วันที่ 1 ของเดือน ตามเวลาไทย) · total = นับทั้งหมด
function otp_period_start($period) {
    if ($period !== 'day' && $period !== 'month') return 0;
    $d = new DateTime('now', new DateTimeZone('Asia/Bangkok'));
    if ($period === 'month') $d->modify('first day of this month');
    return $d->setTime(0, 0)->getTimestamp();
}

// โควตาปัจจุบันของอีเมล · null = ไม่จำกัด
function otp_quota_get($email) {
    $db = otp_quota_db();
    $st = $db->prepare("SELECT max_count, period FROM otp_limits WHERE email = ?");
    $st->execute([strtolower($email)]);
    $l = $st->fetch();
    if (!$l || (int)$l['max_count'] <= 0) return null;
    $st = $db->prepare("SELECT COUNT(*) FROM otp_uses WHERE email = ? AND counted = 1 AND used_at >= ?");
    $st->execute([strtolower($email), otp_period_start($l['period'])]);
    return ['used' => (int)$st->fetchColumn(), 'limit' => (int)$l['max_count'], 'period' => $l['period']];
}

// โควตาของทุกอีเมลที่ตั้งจำกัดไว้ (หน้าแอดมิน)
function otp_quota_all() {
    $db = otp_quota_db();
    $out = [];
    foreach ($db->query("SELECT email, max_count, period FROM otp_limits WHERE max_count > 0")->fetchAll() as $l) {
        $out[$l['email']] = ['used' => 0, 'limit' => (int)$l['max_count'], 'period' => $l['period']];
    }
    if (!$out) return $out;
    $st = $db->prepare("SELECT u.email AS email, COUNT(*) AS n FROM otp_uses u JOIN otp_limits l ON l.email = u.email
                        WHERE u.counted = 1 AND l.max_count > 0
                          AND (l.period = 'total' OR (l.period = 'day' AND u.used_at >= ?) OR (l.period = 'month' AND u.used_at >= ?))
                        GROUP BY u.email");
    $st->bindValue(1, otp_period_start('day'), PDO::PARAM_INT);
    $st->bindValue(2, otp_period_start('month'), PDO::PARAM_INT);
    $st->execute();
    foreach ($st->fetchAll() as $r) if (isset($out[$r['email']])) $out[$r['email']]['used'] = (int)$r['n'];
    return $out;
}

function otp_quota_full_msg($q) {
    $who = $q['screen'] ?? 'อีเมลนี้'; // แยกจอ = บอกชื่อจอ
    if ($q['period'] === 'day')   return "🔒 {$who} รับ OTP ครบ {$q['limit']} ครั้งของวันนี้แล้ว (เริ่มนับใหม่เที่ยงคืน) — หากต้องการเพิ่ม กรุณาติดต่อแอดมินร้านค่ะ";
    if ($q['period'] === 'month') return "🔒 {$who} รับ OTP ครบ {$q['limit']} ครั้งของเดือนนี้แล้ว (เริ่มนับใหม่วันที่ 1 ของเดือนหน้า) — หากต้องการเพิ่ม กรุณาติดต่อแอดมินร้านค่ะ";
    return "🔒 {$who} รับ OTP ครบ {$q['limit']} ครั้งแล้ว — กรุณาติดต่อแอดมินร้านเพื่อขอเพิ่มสิทธิ์รับรหัสค่ะ";
}

// ใช้โควตากับเมลที่เจอ → ['quota' => ..|null, 'full' => bool]
function otp_quota_use($email, $app_name, $mail) {
    $email = strtolower($email);
    // เมลฉบับเดิมต้องได้ key เดิมเสมอ (ไม่ใช้เวลา เพราะบางช่องทางอ่านเวลาไม่ได้แล้วใส่เวลาปัจจุบันแทน)
    $body = (string)($mail['otp'] ?? '') !== '' ? $mail['otp'] : md5((string)($mail['html_body'] ?? ''));
    $key = substr(hash('sha256', $app_name . '|' . ($mail['subject'] ?? '') . '|' . $body), 0, 40);
    $db = otp_quota_db();
    $lock = OTP_LOCAL_MODE ? '' : ' FOR UPDATE'; // กดพร้อมกันหลายเครื่อง → ทำทีละคำขอ กันได้รหัสเกินจำนวน
    $db->beginTransaction();
    try {
        $st = $db->prepare("SELECT max_count, period FROM otp_limits WHERE email = ?" . $lock);
        $st->execute([$email]);
        $l = $st->fetch();
        $st->closeCursor();
        if (!$l || (int)$l['max_count'] <= 0) { $db->commit(); return ['quota' => null, 'full' => false]; }
        $since = otp_period_start($l['period']);
        $st = $db->prepare("SELECT mail_key, used_at, counted FROM otp_uses WHERE email = ?" . $lock);
        $st->execute([$email]);
        $used = 0;
        $seen = false;
        foreach ($st->fetchAll() as $u) {
            if ($u['mail_key'] === $key) $seen = true;
            if ((int)$u['counted'] === 1 && (int)$u['used_at'] >= $since) $used++;
        }
        $q = ['used' => $used, 'limit' => (int)$l['max_count'], 'period' => $l['period']];
        if ($seen) { $db->commit(); return ['quota' => $q, 'full' => false]; }
        if ($used >= $q['limit']) { $db->commit(); return ['quota' => $q, 'full' => true]; }
        $db->prepare("INSERT INTO otp_uses (email, mail_key, used_at, counted) VALUES (?, ?, ?, 1)")->execute([$email, $key, time()]);
        $db->commit();
        $q['used']++;
        return ['quota' => $q, 'full' => false];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

// ตั้งจำนวน (0 = ไม่จำกัด) · จากไม่จำกัด → จำกัด เริ่มนับจาก 0
function otp_quota_set($email, $max, $period) {
    $email = strtolower($email);
    $db = otp_quota_db();
    $st = $db->prepare("SELECT max_count FROM otp_limits WHERE email = ?");
    $st->execute([$email]);
    $old = $st->fetchColumn();
    $st->closeCursor();
    if ($old === false) {
        $db->prepare("INSERT INTO otp_limits (email, max_count, period, updated_at) VALUES (?, ?, ?, ?)")->execute([$email, $max, $period, time()]);
    } else {
        $db->prepare("UPDATE otp_limits SET max_count = ?, period = ?, updated_at = ? WHERE email = ?")->execute([$max, $period, time(), $email]);
    }
    if ((int)$old <= 0 && $max > 0) otp_quota_reset($email);
}

// นับใหม่จาก 0 (ยังจำฉบับที่เคยได้แล้วไว้ → เปิดรหัสเก่าซ้ำไม่กินสิทธิ์ใหม่)
function otp_quota_reset($email) {
    otp_quota_db()->prepare("UPDATE otp_uses SET counted = 0 WHERE email = ?")->execute([strtolower($email)]);
}

function otp_quota_delete($email) {
    $db = otp_quota_db();
    $db->prepare("DELETE FROM otp_uses WHERE email = ?")->execute([strtolower($email)]);
    $db->prepare("DELETE FROM otp_limits WHERE email = ?")->execute([strtolower($email)]);
}
