<?php
// =========================================================================
// renew_admin_actions.php — คำขอ AJAX ของแท็บ "ต่อเมล" ในหน้าแอดมิน
// ถูก include จาก admin.php หลังตรวจสิทธิ์ล็อกอินแล้วเท่านั้น ($action ขึ้นต้นด้วย renew_)
// =========================================================================
require_once __DIR__ . '/renew_lib.php';
header('Content-Type: application/json; charset=utf-8');

function renew_out($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
function renew_kv_get($k) {
    $st = renew_db()->prepare("SELECT v FROM renew_kv WHERE k = ?");
    $st->execute([$k]);
    return (string)($st->fetchColumn() ?: '');
}
function renew_kv_time($k) {
    $t = (int)renew_kv_get($k);
    return $t ? (new DateTime('@' . $t))->setTimezone(new DateTimeZone('Asia/Bangkok'))->format('d/m H:i') : '';
}
function renew_fail($msg, $code = 400) { renew_out(['success' => false, 'message' => $msg], $code); }
function renew_post($k, $default = '') { return isset($_POST[$k]) ? trim((string)$_POST[$k]) : $default; }
function renew_valid_date($d) { return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false; }

try {
    $db = renew_db();

    // ---------- โหลดข้อมูลทั้งหมดของแท็บ ----------
    if ($action === 'renew_data') {
        $st = renew_settings();
        $packages = renew_packages();
        $pk = [];
        foreach ($packages as $p) $pk[$p['id']] = $p;
        $rows = $db->query("SELECT * FROM renewals ORDER BY status = 'active' DESC, expires_on ASC")->fetchAll();
        $pending = [];
        foreach ($db->query("SELECT id, renewal_id, amount, status, created_at FROM renew_payments WHERE status = 'slip' OR (status = 'pending' AND expires_at > " . (time() - RENEW_SLIP_GRACE) . ") ORDER BY created_at")->fetchAll() as $p) {
            if (isset($pending[$p['renewal_id']]) && $pending[$p['renewal_id']]['status'] === 'slip' && $p['status'] !== 'slip') continue;
            $pending[$p['renewal_id']] = $p;
        }
        $list = [];
        $fams = [];
        foreach ($db->query("SELECT email FROM renew_fams")->fetchAll(PDO::FETCH_COLUMN) as $fe) {
            $fams[strtolower($fe)] = ['email' => $fe, 'members' => [], 'saved' => true];
        }
        renew_fix_old_marks(); // ไม่ต้องรอ cron: ปลดรายการที่ระบบเดิมติ๊กผิดให้เห็นทันที
        $rows = $db->query("SELECT * FROM renewals ORDER BY status = 'active' DESC, expires_on ASC")->fetchAll();
        $now_th = new DateTime('now', new DateTimeZone('Asia/Bangkok'));
        $sent_logs = $db->query("SELECT created_at, body FROM renew_log WHERE title LIKE '📨%' ORDER BY created_at DESC LIMIT 400")->fetchAll();
        foreach ($rows as $r) {
            $fee = renew_fee($r);
            [$rstate, $rwhy] = renew_remind_state($r, $now_th, $sent_logs);
            $list[] = [
                'remind_state' => $rstate, 'remind_why' => $rwhy,
                'id' => $r['id'], 'customer_email' => $r['customer_email'], 'shop_email' => $r['shop_email'],
                'package_id' => $r['package_id'], 'package' => $pk[$r['package_id']]['name'] ?? '-',
                'line_linked' => (bool)$r['line_user_id'], 'line_user_id' => (string)($r['line_user_id'] ?? ''), 'line_name' => $r['line_name'], 'link_code' => $r['link_code'],
                'expires_on' => $r['expires_on'], 'expires_th' => renew_date_th($r['expires_on']), 'left' => renew_days_left($r['expires_on']),
                'deadline_th' => renew_date_th(renew_deadline($r)), 'fee' => $fee['fee'],
                'note' => $r['note'], 'status' => $r['status'], 'removed' => !empty($r['removed_at']),
                'reminded' => $r['reminded_for'] === $r['expires_on'], 'remind_at' => (string)($r['remind_at'] ?? ''),
                'next_remind_th' => renew_next_remind_th($r),
                // ถึงรอบเตือนแล้วแต่ลูกค้ายังไม่ได้รับ + เหตุผล (แสดงในรายการ / ตัวกรอง "เตือนไม่ได้")
                'remind_fails' => (int)$r['remind_fails'], 'remind_err' => (string)$r['remind_err'],
                'remind_at_th' => !empty($r['remind_at']) ? renew_date_th(substr($r['remind_at'], 0, 10)) . ' ' . substr($r['remind_at'], 11, 5) . ' น.' : '', 'renewed' => (int)$r['renewed_count'],
                'pending' => isset($pending[$r['id']]) ? (float)$pending[$r['id']]['amount'] : null,
                'pay_id' => $pending[$r['id']]['id'] ?? null,
                'slip_sent' => ($pending[$r['id']]['status'] ?? '') === 'slip',
                'slip_img' => isset($pending[$r['id']]) && renew_file('slip_' . $pending[$r['id']]['id']) ? 1 : 0,
            ];
            if ($r['status'] === 'active' && empty($r['removed_at']) && $r['shop_email'] !== '') {
                $k = strtolower($r['shop_email']);
                $fams[$k] = $fams[$k] ?? ['email' => $r['shop_email'], 'members' => [], 'saved' => false];
                $fams[$k]['members'][] = $r['customer_email'];
            }
        }
        ksort($fams);
        $site = renew_site_url();
        $log = $db->query("SELECT created_at, title, body FROM renew_log ORDER BY created_at DESC LIMIT 40")->fetchAll();
        foreach ($log as &$l) $l['time'] = (new DateTime('@' . $l['created_at']))->setTimezone(new DateTimeZone('Asia/Bangkok'))->format('d/m H:i');
        unset($l);
        $admins = $db->query("SELECT display_name FROM renew_contacts WHERE is_admin = 1")->fetchAll(PDO::FETCH_COLUMN);
        // คนที่เคยทักแชท LINE ร้าน (ใช้ค้นชื่อ LINE แล้วผูกให้ลูกค้าเลย ไม่ต้องส่งรหัส)
        $contacts = array_map(function ($c) { return ['id' => $c['line_user_id'], 'name' => $c['display_name'] !== '' ? $c['display_name'] : 'ลูกค้า LINE']; },
            $db->query("SELECT line_user_id, display_name FROM renew_contacts WHERE is_admin = 0 ORDER BY last_seen DESC LIMIT 2000")->fetchAll());
        $last_cron = (int)($db->query("SELECT v FROM renew_kv WHERE k = 'last_cron'")->fetchColumn() ?: 0);
        renew_out([
            'success' => true,
            'today' => renew_today(),
            'renewals' => $list,
            'packages' => array_map(function ($p) { return ['id' => $p['id'], 'name' => $p['name'], 'price' => (float)$p['price'], 'days' => (int)$p['days'], 'active' => (bool)$p['active']]; }, $packages),
            'fams' => array_values($fams),
            'contacts' => $contacts,
            'settings' => [
                'line_token_set' => $st['line_token'] !== '', 'line_secret_set' => $st['line_secret'] !== '',
                'slip2go_secret_set' => $st['slip2go_secret'] !== '',
                'card_style' => $st['card_style'], 'pay_before_days' => (int)$st['pay_before_days'],
                'card_url' => renew_image_path('card'), 'card_custom' => (bool)renew_file('card'),
                'pay_style' => $st['pay_style'], 'pay_text' => $st['pay_text'] !== '0', 'pay_mode' => renew_pay_mode(), 'pay_url' => renew_image_path('pay'), 'pay_custom' => (bool)renew_file('pay'),
                'slip_mode' => $st['slip_mode'], 'line_oa_id' => $st['line_oa_id'], 'forward_webhook' => $st['forward_webhook'], 'slip2go_url' => $st['slip2go_url'],
                'promptpay_id' => $st['promptpay_id'], 'pay_name' => $st['pay_name'],
                'receiver_type' => $st['receiver_type'], 'receiver_account' => $st['receiver_account'],
                'amount_extra' => (float)$st['amount_extra'], 'slip2go_ready' => $st['slip2go_url'] !== '' && $st['slip2go_secret'] !== '',
                'remind_days' => (int)$st['remind_days'], 'remind_time' => $st['remind_time'], 'grace_days' => (int)$st['grace_days'],
                'late_fee' => (float)$st['late_fee'], 'removed_fee' => (float)$st['removed_fee'], 'fam_size' => max(1, (int)$st['fam_size']),
                'admin_code' => $st['admin_code'],
                'webhook_url' => $site . '/line_webhook.php',
                'cron_url' => $site . '/renew_cron.php?key=' . $st['cron_key'],
                'last_webhook_ok' => renew_kv_time('last_webhook_ok'), 'last_webhook_bad' => renew_kv_time('last_webhook_bad'),
                'webhook_bad_newer' => (int)renew_kv_get('last_webhook_bad') > (int)renew_kv_get('last_webhook_ok'),
                'last_cron' => $last_cron ? (new DateTime('@' . $last_cron))->setTimezone(new DateTimeZone('Asia/Bangkok'))->format('d/m H:i') : '',
                'admins' => $admins,
            ],
            'log' => $log,
            'msgs' => array_map(function ($k, $d) {
                return ['key' => $k, 'label' => $d['label'], 'when' => $d['when'], 'vars' => $d['vars'], 'default' => $d['default'], 'value' => renew_msg_custom()[$k] ?? ''];
            }, array_keys(renew_msg_defs()), renew_msg_defs()),
        ]);
    }

    // ---------- ส่งเตือนให้คนที่ตกหล่นตอนนี้เลย (แอดมินติ๊กเลือก) ----------
    if ($action === 'renew_remind_many') {
        @set_time_limit(120);
        $ids = array_slice(array_filter(array_map('trim', explode(',', renew_post('ids')))), 0, 200);
        if (!$ids) renew_fail('กรุณาติ๊กเลือกลูกค้าที่จะส่ง');
        if (renew_settings()['line_token'] === '') renew_fail('ยังไม่ได้ใส่ Channel access token ของ LINE');
        $t0 = microtime(true);
        $sent = 0; $bad = []; $left = 0;
        foreach ($ids as $i => $one) {
            if (microtime(true) - $t0 > 25) { $left = count($ids) - $i; break; }
            $r = renew_get($one);
            if (!$r || !$r['line_user_id'] || $r['status'] !== 'active') { $bad[] = ($r['customer_email'] ?? $one) . ': ยังไม่ผูก LINE หรือหยุดแล้ว'; continue; }
            if (time() - (int)$r['remind_try_at'] < 20) { $bad[] = $r['customer_email'] . ': เพิ่งส่งไปเมื่อครู่'; continue; } // กดซ้ำ / cron กำลังส่งอยู่
            $claim = $db->prepare("UPDATE renewals SET remind_try_at = ? WHERE id = ? AND remind_try_at = ?");
            $claim->execute([time(), $r['id'], (int)$r['remind_try_at']]);
            if ($claim->rowCount() !== 1) continue;
            try { [$ok, $why, $stop] = renew_send_reminder($r); }
            catch (Throwable $e) { error_log('[renew] ' . $e->getMessage()); [$ok, $why, $stop] = [false, 'ระบบขัดข้อง', false]; }
            if ($ok) $sent++; else $bad[] = $r['customer_email'] . ': ' . $why;
            if ($stop) { $left = count($ids) - $i - 1; break; }
        }
        renew_out(['success' => true, 'sent' => $sent, 'failed' => $bad, 'left' => $left,
            'message' => "ส่งแล้ว $sent คน" . ($bad ? ' · ไม่สำเร็จ ' . count($bad) . ' คน' : '') . ($left ? " · ยังไม่ได้ส่ง $left คน" : '')]);
    }

    // ---------- โควตาข้อความ LINE ของเดือนนี้ (ถาม LINE ตรง ๆ) ----------
    if ($action === 'renew_line_quota') {
        renew_out(['success' => true, 'quota' => renew_settings()['line_token'] === '' ? null : line_quota()]);
    }

    // ---------- เพิ่ม/แก้ไข ลูกค้าต่อเมล ----------
    if ($action === 'renew_save') {
        $id = renew_post('id');
        $email = strtolower(renew_post('customer_email'));
        $fam = strtolower(renew_post('shop_email'));
        $pkg = renew_post('package_id');
        $exp = renew_post('expires_on');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) renew_fail('กรุณากรอกเมลลูกค้าให้ถูกต้อง');
        if ($fam !== '' && !filter_var($fam, FILTER_VALIDATE_EMAIL)) renew_fail('เมลร้าน (fam) ไม่ถูกต้อง');
        if (!renew_package($pkg)) renew_fail('กรุณาเลือกแพ็กเกจ (เพิ่มแพ็กเกจในส่วน "แพ็กเกจต่อเมล" ก่อน)');
        if (!renew_valid_date($exp)) renew_fail('กรุณาเลือกวันหมดอายุ');
        $note = mb_substr(renew_post('note'), 0, 500);
        // วัน-เวลาแจ้งเตือนกำหนดเอง (ไม่บังคับ) จาก <input type="datetime-local"> เช่น 2027-01-05T10:00
        $remind_at = str_replace('T', ' ', renew_post('remind_at'));
        if ($remind_at !== '' && !preg_match('/^\d{4}-\d{2}-\d{2} ([01]\d|2[0-3]):[0-5]\d$/', $remind_at)) renew_fail('วัน-เวลาแจ้งเตือนไม่ถูกต้อง');
        // แชท LINE ที่เลือกจากการค้นชื่อ (ว่าง = ยังไม่ผูก ให้ลูกค้าพิมพ์รหัสเอง)
        $line_uid = renew_post('line_user_id');
        $line_name = '';
        if ($line_uid !== '') {
            $cst = $db->prepare("SELECT display_name FROM renew_contacts WHERE line_user_id = ?");
            $cst->execute([$line_uid]);
            $cn = $cst->fetchColumn();
            if ($cn === false) renew_fail('ไม่พบแชท LINE ที่เลือก (ลูกค้าต้องทักแชทร้านมาก่อน)');
            $line_name = (string)$cn;
        }
        if ($id !== '') {
            $r = renew_get($id);
            if (!$r) renew_fail('ไม่พบรายการ', 404);
            // เปลี่ยนวันหมดอายุ / เวลาแจ้งเตือน → เริ่มนับเตือนใหม่
            $reset_remind = $r['expires_on'] !== $exp || (string)($r['remind_at'] ?? '') !== $remind_at;
            $db->prepare("UPDATE renewals SET customer_email = ?, shop_email = ?, package_id = ?, expires_on = ?, note = ?, remind_at = ?, updated_at = ?,
                          reminded_for = ?, lapsed_for = ? WHERE id = ?")
               ->execute([$email, $fam, $pkg, $exp, $note, $remind_at !== '' ? $remind_at : null, time(),
                          $reset_remind ? null : $r['reminded_for'], $r['expires_on'] !== $exp ? null : $r['lapsed_for'], $id]);
            if ($reset_remind || $line_uid !== (string)($r['line_user_id'] ?? '')) {
                $db->prepare("UPDATE renewals SET " . RENEW_REMIND_RESET . " WHERE id = ?")->execute([$id]);
            }
            if ($line_uid !== (string)($r['line_user_id'] ?? '')) {
                if ($line_uid !== '') {
                    $db->prepare("UPDATE renewals SET line_user_id = ?, line_name = ? WHERE id = ?")->execute([$line_uid, $line_name, $id]);
                } else {
                    $db->prepare("UPDATE renewals SET line_user_id = NULL, line_name = '', link_code = ? WHERE id = ?")->execute([renew_new_link_code(), $id]);
                }
            }
            if ($r['expires_on'] !== $exp) {
                // เปลี่ยนวันหมดอายุ = เริ่มรอบใหม่ → ล้างรายการรอจ่าย/สลิปค้างของรอบเก่า
                // และไม่ให้การจ่ายรอบเก่าทำให้ระบบตอบลูกค้าว่า "ต่ออายุเรียบร้อยแล้ว"
                $db->prepare("UPDATE renew_payments SET status = 'cancelled' WHERE renewal_id = ? AND status IN ('pending', 'slip')")->execute([$id]);
                $db->prepare("UPDATE renew_payments SET status = 'paid_old' WHERE renewal_id = ? AND status = 'paid'")->execute([$id]);
                renew_out(['success' => true, 'message' => 'บันทึกแล้ว · เริ่มรอบใหม่ (ล้างรายการชำระเงินค้างของรอบเก่าแล้ว)']);
            }
            renew_out(['success' => true, 'message' => 'บันทึกแล้ว']);
        }
        $code = renew_new_link_code();
        $db->prepare("INSERT INTO renewals (id, customer_email, shop_email, package_id, line_user_id, line_name, link_code, expires_on, note, remind_at, status, renewed_count, created_at, updated_at)
                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', 0, ?, ?)")
           ->execute([renew_id('r'), $email, $fam, $pkg, $line_uid !== '' ? $line_uid : null, $line_name, $code, $exp, $note, $remind_at !== '' ? $remind_at : null, time(), time()]);
        if ($line_uid !== '') renew_out(['success' => true, 'message' => 'เพิ่มลูกค้าแล้ว · ผูก LINE "' . $line_name . '" แล้ว']);
        renew_out(['success' => true, 'message' => 'เพิ่มลูกค้าแล้ว', 'link_code' => $code]);
    }

    // ---------- คำสั่งกับรายการเดียว ----------
    if (in_array($action, ['renew_delete', 'renew_extend', 'renew_removed', 'renew_cancel', 'renew_unlink', 'renew_remind'], true)) {
        $r = renew_get(renew_post('id'));
        if (!$r) renew_fail('ไม่พบรายการ', 404);

        if ($action === 'renew_delete') {
            $db->prepare("DELETE FROM renewals WHERE id = ?")->execute([$r['id']]);
            $db->prepare("UPDATE renew_payments SET status = 'cancelled' WHERE renewal_id = ? AND status = 'pending'")->execute([$r['id']]);
            renew_out(['success' => true, 'message' => 'ลบรายการแล้ว']);
        }
        if ($action === 'renew_extend') {
            // แอดมินต่อเอง (ลูกค้าโอนนอกระบบ / ตรวจสลิปเอง)
            $pkg = renew_package(renew_post('package_id', $r['package_id']));
            if (!$pkg) renew_fail('กรุณาเลือกแพ็กเกจ');
            $was_removed = !empty($r['removed_at']);
            $new = renew_extend($r['id'], $pkg['id'], (int)$pkg['days']);
            $db->prepare("UPDATE renew_payments SET status = 'cancelled' WHERE renewal_id = ? AND status IN ('pending', 'slip')")->execute([$r['id']]);
            renew_log('🔁 แอดมินต่ออายุให้เอง', ["เมลลูกค้า: {$r['customer_email']}", "แพ็กเกจ: {$pkg['name']}", 'ใช้ได้ถึง ' . renew_date_th($new)]);
            if (renew_post('notify') === '1' && $r['line_user_id']) {
                line_push($r['line_user_id'], [line_text(renew_msg('msg_renewed', renew_msg_vars(renew_get($r['id']), ['package' => $pkg['name'], 'readd_line' => renew_readd_line($was_removed)])))]);
            }
            renew_out(['success' => true, 'message' => 'ต่ออายุถึง ' . renew_date_th($new) . ($was_removed ? ' — อย่าลืมเชิญเมลกลับเข้า fam' : '')]);
        }
        if ($action === 'renew_removed') {
            $on = renew_post('on') === '1';
            $db->prepare("UPDATE renewals SET removed_at = ?, updated_at = ? WHERE id = ?")->execute([$on ? time() : null, time(), $r['id']]);
            renew_out(['success' => true, 'message' => $on ? 'ทำเครื่องหมายว่าลบเมลออกจาก fam แล้ว' : 'ยกเลิกเครื่องหมายลบเมลแล้ว']);
        }
        if ($action === 'renew_cancel') {
            $on = renew_post('on') === '1';
            $db->prepare("UPDATE renewals SET status = ?, updated_at = ? WHERE id = ?")->execute([$on ? 'cancelled' : 'active', time(), $r['id']]);
            renew_out(['success' => true, 'message' => $on ? 'หยุดต่อ/ไม่เตือนรายการนี้แล้ว' : 'เปิดรายการนี้อีกครั้งแล้ว']);
        }
        if ($action === 'renew_unlink') {
            $db->prepare("UPDATE renewals SET line_user_id = NULL, line_name = '', link_code = ?, updated_at = ? WHERE id = ?")
               ->execute([renew_new_link_code(), time(), $r['id']]);
            renew_out(['success' => true, 'message' => 'ยกเลิกการผูก LINE แล้ว (ได้รหัสใหม่)']);
        }
        if ($action === 'renew_remind') {
            if (!$r['line_user_id']) renew_fail('ลูกค้ายังไม่ได้ผูกแชท LINE — ส่งรหัส ' . $r['link_code'] . ' ให้ลูกค้าก่อน');
            if (renew_settings()['line_token'] === '') renew_fail('ยังไม่ได้ใส่ Channel access token ของ LINE');
            $db->prepare("UPDATE renewals SET remind_try_at = ? WHERE id = ?")->execute([time(), $r['id']]); // cron ที่วิ่งพร้อมกันจะไม่ส่งซ้อน
            $r['remind_key'] = ''; // กดส่งเอง = ตั้งใจส่งอีกครั้ง
            [$ok, $note] = renew_send_reminder($r);
            if (!$ok) renew_fail('ส่งไม่สำเร็จ — ' . $note);
            renew_out(['success' => true, 'message' => 'ส่งการ์ดเตือนทาง LINE แล้ว' . ($note !== '' ? ' · ⚠️ ' . $note : '')]);
        }
    }

    // ---------- รูปสลิปที่ลูกค้าส่ง (แอดมินดูเท่านั้น) ----------
    if ($action === 'renew_slip_img') {
        $c = renew_file('slip_' . (string)($_GET['pay_id'] ?? ''));
        if (!$c) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo 'ไม่มีรูปสลิป (ลูกค้าอาจส่งก่อนอัปเดตระบบ — ดูในแชท LINE แทน)'; exit; }
        header('Content-Type: ' . $c['mime']);
        header('Cache-Control: private, max-age=300');
        echo base64_decode($c['data']);
        exit;
    }

    // ---------- ยืนยัน / ปฏิเสธ สลิปที่ลูกค้าส่ง (แอดมินตรวจเอง) ----------
    if ($action === 'renew_confirm_pay') {
        $res = renew_confirm_payment(renew_post('pay_id'));
        if (!$res['ok']) renew_fail($res['error']);
        renew_out(['success' => true, 'message' => 'ต่ออายุถึง ' . renew_date_th($res['until']) . ' และแจ้งลูกค้าแล้ว' . ($res['readd'] ? ' — อย่าลืมเชิญเมลกลับเข้า fam' : '')]);
    }
    if ($action === 'renew_reject_pay') {
        $q = $db->prepare("SELECT * FROM renew_payments WHERE id = ? AND status IN ('slip', 'pending')");
        $q->execute([renew_post('pay_id')]);
        $pay = $q->fetch();
        if (!$pay) renew_fail('ไม่พบรายการ');
        $db->prepare("UPDATE renew_payments SET status = 'rejected' WHERE id = ?")->execute([$pay['id']]);
        if (renew_post('notify') === '1') {
            $r = renew_get($pay['renewal_id']);
            if ($r && $r['line_user_id']) line_push($r['line_user_id'], [line_text(renew_msg('msg_slip_rejected', renew_msg_vars($r, ['amount' => renew_baht($pay['amount'])])))]);
        }
        renew_out(['success' => true, 'message' => 'ปฏิเสธสลิปแล้ว']);
    }

    // ---------- รูปการ์ดเตือน ----------
    if ($action === 'renew_card_upload') {
        $k = renew_post('k') === 'pay' ? 'pay' : 'card';
        $f = $_FILES['card'] ?? null;
        if (!$f || $f['error'] !== UPLOAD_ERR_OK) renew_fail('อัปโหลดไม่สำเร็จ (ไฟล์ต้องไม่เกิน 1.5MB)');
        $info = @getimagesize($f['tmp_name']);
        $mime = $info['mime'] ?? '';
        if (!in_array($mime, ['image/jpeg', 'image/png'], true)) renew_fail('รองรับเฉพาะไฟล์ JPG หรือ PNG');
        if (filesize($f['tmp_name']) > 1536 * 1024) renew_fail('ไฟล์ใหญ่เกิน 1.5MB');
        if (abs($info[0] - $info[1]) > max(4, $info[0] * 0.02)) renew_fail('รูปต้องเป็นสี่เหลี่ยมจัตุรัส (กว้าง = สูง) แบบเดียวกับรูปตั้งต้น เพื่อให้ข้อความลงช่องพอดี');
        $data = base64_encode(file_get_contents($f['tmp_name']));
        $db->prepare("DELETE FROM renew_files WHERE k = ?")->execute([$k]);
        $db->prepare("INSERT INTO renew_files (k, mime, data, updated_at) VALUES (?, ?, ?, ?)")->execute([$k, $mime, $data, time()]);
        renew_out(['success' => true, 'message' => 'อัปโหลดรูปแล้ว']);
    }
    if ($action === 'renew_card_reset') {
        $k = renew_post('k') === 'pay' ? 'pay' : 'card';
        $db->prepare("DELETE FROM renew_files WHERE k = ?")->execute([$k]);
        renew_out(['success' => true, 'message' => 'กลับไปใช้รูปตั้งต้นแล้ว']);
    }
    if ($action === 'renew_card_test') {
        // ส่งการ์ดตัวอย่างหาแอดมินที่ลงทะเบียนรับแจ้งเตือน (ดูหน้าตาจริงใน LINE)
        $admins = $db->query("SELECT line_user_id FROM renew_contacts WHERE is_admin = 1")->fetchAll(PDO::FETCH_COLUMN);
        if (!$admins) renew_fail('ยังไม่มีแอดมินรับแจ้งเตือน — พิมพ์รหัสแอดมินในแชท LINE ร้านก่อน');
        $sample = ['id' => 'sample', 'customer_email' => 'customer.email@gmail.com', 'expires_on' => renew_today(3), 'shop_email' => 'fam@gmail.com',
                   'package_id' => '', 'removed_at' => null];
        $msg = renew_flex_message([$sample]);
        $msgs = [line_text('ตัวอย่างการ์ดเตือนต่ออายุ + หน้าชำระเงิน (ปุ่มในการ์ดตัวอย่างกดใช้งานจริงไม่ได้)'), $msg];
        if (renew_pay_mode() === 'static') {
            $img = renew_site_url() . '/' . renew_image_path('pay');
            $msgs[] = ['type' => 'image', 'originalContentUrl' => $img, 'previewImageUrl' => $img];
        } else {
            // ตัวอย่างหน้าชำระเงิน: QR ยอด 1 บาท (รายการทดสอบ ไม่ผูกลูกค้า)
            $pid = renew_id('p');
            $db->prepare("INSERT INTO renew_payments (id, renewal_id, package_id, line_user_id, amount, fee, readd, status, attempts, created_at, expires_at)
                          VALUES (?, 'sample', '', 'sample', 1, 0, 0, 'cancelled', 0, ?, ?)")->execute([$pid, time(), time()]);
            $qr = renew_site_url() . '/renew_qr.php?id=' . $pid . '&t=' . renew_qr_sig($pid);
            $msgs[] = renew_pay_mode() === 'overlay' ? renew_pay_flex($qr, 1) : ['type' => 'image', 'originalContentUrl' => $qr, 'previewImageUrl' => $qr];
        }
        $sent = 0;
        foreach ($admins as $uid) if (line_push($uid, $msgs)) $sent++;
        if (!$sent) renew_fail('ส่ง LINE ไม่สำเร็จ — ตรวจ Channel access token แล้วลองใหม่');
        renew_out(['success' => true, 'message' => "ส่งการ์ดตัวอย่างให้แอดมิน $sent คนแล้ว ดูใน LINE ได้เลย"]);
    }

    // ---------- เมลร้าน (fam) ----------
    if ($action === 'renew_fam_add') {
        $email = strtolower(renew_post('email'));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) renew_fail('เมลร้านไม่ถูกต้อง');
        $q = $db->prepare("SELECT 1 FROM renew_fams WHERE email = ?");
        $q->execute([$email]);
        if (!$q->fetch()) $db->prepare("INSERT INTO renew_fams (email, created_at) VALUES (?, ?)")->execute([$email, time()]);
        renew_out(['success' => true, 'message' => 'เพิ่มเมลร้านแล้ว']);
    }
    if ($action === 'renew_fam_delete') {
        // ลบเมลร้านออกจากรายการ · ลูกค้าที่อยู่ใน fam นี้จะกลายเป็น "ไม่ระบุ fam" (รายการลูกค้าไม่ถูกลบ)
        $email = strtolower(renew_post('email'));
        if ($email === '') renew_fail('ไม่พบเมลร้าน');
        $db->prepare("DELETE FROM renew_fams WHERE email = ?")->execute([$email]);
        $st = $db->prepare("UPDATE renewals SET shop_email = '', updated_at = ? WHERE LOWER(shop_email) = ?");
        $st->execute([time(), $email]);
        $n = $st->rowCount();
        renew_out(['success' => true, 'message' => 'ลบเมลร้านแล้ว' . ($n ? " · ลูกค้า $n รายการเปลี่ยนเป็นไม่ระบุ fam" : '')]);
    }

    // ---------- ข้อความที่ส่งให้ลูกค้า ----------
    if ($action === 'renew_msgs_save') {
        $in = json_decode((string)($_POST['msgs'] ?? ''), true);
        if (!is_array($in)) renew_fail('ข้อมูลไม่ถูกต้อง');
        foreach (renew_msg_defs() as $k => $d) {
            if (!array_key_exists($k, $in)) continue;
            $v = trim(str_replace("\r\n", "\n", (string)$in[$k]));
            if ($v === '' || $v === $d['default']) renew_unset($k);   // ว่าง/เหมือนเดิม = ใช้ข้อความตั้งต้น
            else renew_set($k, mb_substr($v, 0, 2000));
        }
        renew_out(['success' => true, 'message' => 'บันทึกข้อความแล้ว']);
    }

    // ---------- แพ็กเกจ ----------
    if ($action === 'renew_pkg_save') {
        $id = renew_post('id');
        $name = mb_substr(renew_post('name'), 0, 120);
        $price = (float)str_replace(',', '', renew_post('price'));
        $days = (int)renew_post('days');
        if ($name === '') renew_fail('กรุณากรอกชื่อแพ็กเกจ');
        if ($price <= 0) renew_fail('ราคาต้องมากกว่า 0');
        if ($days <= 0 || $days > 3660) renew_fail('จำนวนวันไม่ถูกต้อง');
        $active = renew_post('active', '1') === '1' ? 1 : 0;
        if ($id !== '' && renew_package($id)) {
            $db->prepare("UPDATE renew_packages SET name = ?, price = ?, days = ?, active = ? WHERE id = ?")->execute([$name, $price, $days, $active, $id]);
        } else {
            $sort = (int)$db->query("SELECT COUNT(*) FROM renew_packages")->fetchColumn();
            $db->prepare("INSERT INTO renew_packages (id, name, price, days, active, sort) VALUES (?, ?, ?, ?, ?, ?)")
               ->execute([renew_id('k'), $name, $price, $days, $active, $sort]);
        }
        renew_out(['success' => true, 'message' => 'บันทึกแพ็กเกจแล้ว']);
    }
    if ($action === 'renew_pkg_delete') {
        $id = renew_post('id');
        $used = $db->prepare("SELECT COUNT(*) FROM renewals WHERE package_id = ?");
        $used->execute([$id]);
        if ((int)$used->fetchColumn() > 0) renew_fail('มีลูกค้าใช้แพ็กเกจนี้อยู่ — ปิดการใช้งานแทนการลบ');
        $db->prepare("DELETE FROM renew_packages WHERE id = ?")->execute([$id]);
        renew_out(['success' => true, 'message' => 'ลบแพ็กเกจแล้ว']);
    }

    // ---------- ตั้งค่า ----------
    if ($action === 'renew_settings_save') {
        $_POST['slip_mode'] = 'chat'; // ตรวจสลิปโดยแอดมินเท่านั้น
        if (isset($_POST['card_style'])) $_POST['card_style'] = renew_post('card_style') === 'basic' ? 'basic' : 'image';
        if (isset($_POST['pay_text'])) $_POST['pay_text'] = renew_post('pay_text') === '0' ? '0' : '1';
        if (isset($_POST['pay_style'])) $_POST['pay_style'] = in_array(renew_post('pay_style'), ['static', 'image', 'qr'], true) ? renew_post('pay_style') : 'static';
        $plain = ['slip_mode', 'card_style', 'pay_style', 'pay_text', 'line_oa_id', 'forward_webhook', 'slip2go_url', 'promptpay_id', 'pay_name', 'receiver_type', 'receiver_account'];
        $secret = ['line_token', 'line_secret', 'slip2go_secret']; // เว้นว่าง = ไม่เปลี่ยน
        $nums = ['amount_extra' => [0, 1000], 'pay_before_days' => [0, 30], 'remind_days' => [0, 30], 'grace_days' => [0, 60], 'late_fee' => [0, 100000], 'removed_fee' => [0, 100000], 'fam_size' => [1, 100]];
        if (isset($_POST['promptpay_id'])) {
            $pp = preg_replace('/\D/', '', renew_post('promptpay_id'));
            if ($pp !== '' && !in_array(strlen($pp), [10, 13, 15], true)) renew_fail('พร้อมเพย์ต้องเป็นเบอร์มือถือ 10 หลัก / เลข 13 หลัก / e-Wallet 15 หลัก');
            $_POST['promptpay_id'] = $pp;
        }
        if (isset($_POST['forward_webhook']) && renew_post('forward_webhook') !== '') {
            $fw = renew_post('forward_webhook');
            if (!preg_match('#^https://#i', $fw)) renew_fail('ลิงก์ Webhook เดิมต้องขึ้นต้นด้วย https://');
            if (stripos($fw, '/line_webhook.php') !== false && stripos($fw, (string)($_SERVER['HTTP_HOST'] ?? '#')) !== false) renew_fail('ห้ามใส่ Webhook ของเว็บนี้เอง (จะวนส่งไม่จบ) — ใส่ลิงก์ของ Slip2Go หรือบริการเดิม');
        }
        if (isset($_POST['slip2go_url']) && renew_post('slip2go_url') !== '' && !preg_match('#^https://#i', renew_post('slip2go_url'))) {
            renew_fail('Slip2Go API URL ต้องขึ้นต้นด้วย https://');
        }
        $cur = renew_settings();
        if ((isset($_POST['remind_time']) && renew_post('remind_time') !== $cur['remind_time']) || (isset($_POST['remind_days']) && (float)renew_post('remind_days') !== (float)$cur['remind_days'])) {
            renew_set('remind_cfg_at', (string)time()); // เพิ่งเปลี่ยนเวลา → ไม่ตามส่งของเวลาที่ผ่านไปแล้ว
        }
        foreach ($plain as $k) if (isset($_POST[$k])) renew_set($k, mb_substr(renew_post($k), 0, 300));
        foreach ($secret as $k) if (renew_post($k) !== '') renew_set($k, renew_post($k));
        if (renew_post('line_token') !== '') $db->exec("UPDATE renewals SET remind_try_at = 0, remind_fails = 0 WHERE remind_fails > 0"); // ใส่ token ใหม่ → ลองส่งใหม่ได้เลย
        foreach ($nums as $k => [$lo, $hi]) {
            if (!isset($_POST[$k])) continue;
            $v = (float)renew_post($k);
            renew_set($k, (string)max($lo, min($hi, $v)));
        }
        if (isset($_POST['remind_time'])) {
            $t = renew_post('remind_time');
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)) renew_fail('เวลาแจ้งเตือนไม่ถูกต้อง (เช่น 09:00)');
            renew_set('remind_time', $t);
        }
        if (renew_post('new_cron_key') === '1') renew_set('cron_key', bin2hex(random_bytes(12)));
        renew_out(['success' => true, 'message' => 'บันทึกการตั้งค่าแล้ว']);
    }

    // ---------- ทดสอบ LINE: ส่งข้อความหาแอดมินที่ลงทะเบียนไว้ ----------
    if ($action === 'renew_test_line') {
        renew_settings(true);
        [$http, $res] = line_api('GET', 'info');
        if ($http !== 200) renew_fail('เชื่อมต่อ LINE ไม่ได้ (HTTP ' . $http . ') — ตรวจ Channel access token อีกครั้ง');
        $bot = json_decode($res, true);
        $admins = $db->query("SELECT line_user_id FROM renew_contacts WHERE is_admin = 1")->fetchAll(PDO::FETCH_COLUMN);
        $sent = 0;
        foreach ($admins as $uid) if (line_push($uid, [line_text('✅ ทดสอบแจ้งเตือนระบบต่อเมลจากหน้าแอดมิน')])) $sent++;
        renew_out(['success' => true, 'message' => 'เชื่อมต่อ LINE OA "' . ($bot['displayName'] ?? '') . '" สำเร็จ'
            . ($admins ? " · ส่งข้อความทดสอบถึงแอดมิน $sent/" . count($admins) . ' คน' : ' · ยังไม่มีแอดมินลงทะเบียนรับแจ้งเตือน')]);
    }

    renew_fail('ไม่รู้จักคำสั่ง', 404);
} catch (Throwable $e) {
    error_log('[renew_admin] ' . $e->getMessage());
    renew_fail('เกิดข้อผิดพลาด: ' . $e->getMessage(), 500);
}
