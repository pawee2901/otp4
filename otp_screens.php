<?php
// =========================================================================
// otp_screens.php — แยกจอ: 1 อีเมลขายหลายคน แต่ละจอมีรหัส 4 หลัก + จำนวนครั้งของตัวเอง (แบบเดียวกับเว็บเช่า)
//   - มีจอแล้ว รหัสหลักของอีเมลใช้ขอ OTP ไม่ได้ · ลบจอหมด = กลับไปใช้รหัสหลักเหมือนเดิม
//   - จำนวนครั้งใช้ระบบเดียวกับ otp_quota.php โดยนับแยกด้วย key "scr:<id>" แทนอีเมล
// =========================================================================
require_once __DIR__ . '/otp_quota.php';

const OTP_MAX_SCREENS = 30;

function otp_screens_db() {
    static $pdo = null;
    if ($pdo) return $pdo;
    $db = otp_quota_db();
    try {
        $db->query("SELECT 1 FROM otp_screens LIMIT 1")->fetchAll();
    } catch (Throwable $e) { // ใช้งานครั้งแรก → สร้างตารางให้เอง
        $db->exec("CREATE TABLE IF NOT EXISTS otp_screens (
            id         VARCHAR(32) NOT NULL PRIMARY KEY,
            email      VARCHAR(191) NOT NULL,
            label      VARCHAR(80) NOT NULL DEFAULT '',
            pin        VARCHAR(10) NOT NULL,
            active     INT NOT NULL DEFAULT 1,
            created_at INT NOT NULL DEFAULT 0,
            sort       INT NOT NULL DEFAULT 0,
            UNIQUE (email, pin)
        )" . (OTP_LOCAL_MODE ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'));
    }
    return $pdo = $db;
}

function otp_screen_key($id) { return 'scr:' . $id; }

function otp_screens_of($email) {
    $st = otp_screens_db()->prepare("SELECT * FROM otp_screens WHERE email = ? ORDER BY sort, created_at, id");
    $st->execute([strtolower($email)]);
    return $st->fetchAll();
}

function otp_screen_get($email, $id) {
    foreach (otp_screens_of($email) as $s) if ($s['id'] === $id) return $s;
    return null;
}

// รูปแบบที่ส่งให้หน้าแอดมิน
function otp_screen_out($s, $q) {
    return ['id' => $s['id'], 'label' => $s['label'], 'pin' => $s['pin'], 'active' => (bool)(int)$s['active'],
            'used' => $q['used'] ?? 0, 'limit' => $q['limit'] ?? 0, 'period' => $q['period'] ?? 'total'];
}

// จอของทุกอีเมล (อีเมล => [จอ, ...]) · $quotas = ผลของ otp_quota_all()
function otp_screens_all($quotas) {
    $out = [];
    foreach (otp_screens_db()->query("SELECT * FROM otp_screens ORDER BY sort, created_at, id")->fetchAll() as $s) {
        $out[$s['email']][] = otp_screen_out($s, $quotas[otp_screen_key($s['id'])] ?? null);
    }
    return $out;
}

function otp_screens_list($email) {
    return array_map(function ($s) { return otp_screen_out($s, otp_quota_get(otp_screen_key($s['id']))); }, otp_screens_of($email));
}

// เพิ่ม/แก้จอ ($id ว่าง = เพิ่ม) · คืนข้อความผิดพลาด หรือ '' = สำเร็จ
function otp_screen_save($email, $id, $label, $pin, $max, $period, $main_pin) {
    $email = strtolower($email);
    $db = otp_screens_db();
    $all = otp_screens_of($email);
    $cur = null;
    $sort = 0;
    foreach ($all as $s) {
        $sort = max($sort, (int)$s['sort']);
        if ($s['id'] === $id) $cur = $s;
        elseif ($s['pin'] === $pin) return 'รหัสนี้ "' . $s['label'] . '" ใช้อยู่แล้ว กรุณาตั้งรหัสไม่ให้ซ้ำกันค่ะ';
    }
    if ($id !== '' && !$cur) return 'ไม่พบจอนี้ (อาจถูกลบไปแล้ว)';
    if (!$cur && count($all) >= OTP_MAX_SCREENS) return 'อีเมลเดียวแยกได้สูงสุด ' . OTP_MAX_SCREENS . ' จอค่ะ';
    if ($label === '') $label = $cur ? $cur['label'] : 'จอ ' . ($sort + 1);
    $db->beginTransaction();
    try {
        if ($cur) {
            $db->prepare("UPDATE otp_screens SET label = ?, pin = ? WHERE id = ?")->execute([$label, $pin, $id]);
        } else {
            $id = bin2hex(random_bytes(8));
            $db->prepare("INSERT INTO otp_screens (id, email, label, pin, active, created_at, sort) VALUES (?, ?, ?, ?, 1, ?, ?)")
               ->execute([$id, $email, $label, $pin, time(), $sort + 1]);
        }
        otp_quota_set(otp_screen_key($id), $max, $period);
        // จอแรกใช้รหัสหลักเดิม = ลูกค้าคนเดิม → นับต่อจากที่ใช้ไปแล้ว
        if (!$cur && !$all && $max > 0 && $main_pin !== '' && $pin === $main_pin) {
            $db->prepare("INSERT INTO otp_uses (email, mail_key, used_at, counted) SELECT ?, mail_key, used_at, counted FROM otp_uses WHERE email = ?")
               ->execute([otp_screen_key($id), $email]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ((string)$e->getCode() === '23000') return 'รหัสนี้มีจออื่นใช้อยู่แล้ว กรุณาตั้งรหัสไม่ให้ซ้ำกันค่ะ';
        throw $e;
    }
    return '';
}

function otp_screen_active($id, $active) {
    otp_screens_db()->prepare("UPDATE otp_screens SET active = ? WHERE id = ?")->execute([$active ? 1 : 0, $id]);
}

// รีของจอ: นับใหม่จาก 0 · $new_pin = สุ่มรหัสใหม่ที่ไม่ซ้ำจออื่นด้วย · คืนรหัสที่ใช้ได้ตอนนี้
function otp_screen_reset($email, $id, $new_pin) {
    $pins = array_column(otp_screens_of($email), 'pin', 'id');
    $pin = $pins[$id];
    if ($new_pin) {
        do { $pin = str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT); } while (in_array($pin, $pins, true));
        otp_screens_db()->prepare("UPDATE otp_screens SET pin = ? WHERE id = ?")->execute([$pin, $id]);
    }
    otp_quota_reset(otp_screen_key($id));
    return $pin;
}

function otp_screen_delete($id) {
    otp_screens_db()->prepare("DELETE FROM otp_screens WHERE id = ?")->execute([$id]);
    otp_quota_delete(otp_screen_key($id));
}

function otp_screens_delete_all($email) {
    foreach (otp_screens_of($email) as $s) otp_screen_delete($s['id']);
}

// ---- ใช้ในคำสั่งแบบเลือกหลายอีเมลของหน้าแอดมิน ----
function email_is_split($email) { return count(otp_screens_of($email)) > 0; }

function split_email_count($config, $ids) {
    $n = 0;
    foreach (($config['imap_emails'] ?? []) as $item) {
        if (in_array((string)($item['id'] ?? ''), $ids, true) && email_is_split($item['email'])) $n++;
    }
    return $n;
}
