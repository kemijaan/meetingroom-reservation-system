<?php
// process_admin_booking.php - admin creates booking and auto-approves
require_once 'config.php';
session_start();
if (!isset($_SESSION['is_admin']) || !$_SESSION['is_admin']) { header('Location: login.php'); exit; }

// reuse similar logic to process_booking but status = 'Lulus'
$nama = trim($_POST['nama_pemohon'] ?? '');
$email = trim($_POST['email'] ?? '');
$jenis_bilik = trim($_POST['jenis_bilik'] ?? '');
$tarikh = $_POST['tarikh_tempahan'] ?? '';
$masa_mula = $_POST['masa_mula'] ?? '';
$masa_tamat = $_POST['masa_tamat'] ?? '';
$tujuan = trim($_POST['tujuan'] ?? '');
if (!$nama || !$email || !$tarikh) { header('Location: admindashboard.php?status=invalid'); exit; }

// minimal file handling (reuse safe rules)
$lampiran_path = null;
if (!empty($_FILES['lampiran']['name'])) {
  $ext = strtolower(pathinfo($_FILES['lampiran']['name'], PATHINFO_EXTENSION));
  $allowed = ['pdf','doc','docx'];
  if (in_array($ext, $allowed) && $_FILES['lampiran']['size'] <= 5*1024*1024) {
    if (!is_dir('uploads')) mkdir('uploads',0755,true);
    $target = 'uploads/' . preg_replace('/[^a-zA-Z0-9._-]/','_',time().'_'.$_FILES['lampiran']['name']);
    move_uploaded_file($_FILES['lampiran']['tmp_name'], $target);
    $lampiran_path = $target;
  }
}

// pemohon lookup/insert
$stmt = $mysqli->prepare("SELECT id FROM pemohon WHERE email = ?");
$stmt->bind_param('s', $email);
$stmt->execute();
$stmt->bind_result($pemohon_id);
if (!$stmt->fetch()) {
  $stmt->close();
  $ins = $mysqli->prepare("INSERT INTO pemohon (nama_pemohon, jawatan, no_tel, jabatan, email) VALUES (?, '', '', '', ?)");
  $ins->bind_param('ss', $nama, $email);
  $ins->execute();
  $pemohon_id = $mysqli->insert_id;
  $ins->close();
} else { $stmt->close(); }

$bilik_id = get_room_id_by_name($mysqli, $jenis_bilik);

// simple clash check as before
$clashSql = "SELECT s.masa_mula, s.masa_tamat FROM sesi_tempahan s
JOIN tempahan t ON s.tempahan_id = t.id
WHERE t.tarikh_tempahan = ? AND t.bilik_id = ? AND t.status = 'Lulus'";
$cs = $mysqli->prepare($clashSql);
$cs->bind_param('si', $tarikh, $bilik_id);
$cs->execute();
$cs->bind_result($ex_start, $ex_end);
$overlap = false;
while ($cs->fetch()) {
  if (!($masa_tamat <= $ex_start || $masa_mula >= $ex_end)) { $overlap = true; break; }
}
$cs->close();
if ($overlap) { header('Location: admindashboard.php?status=clash'); exit; }

// insert booking as approved
$mysqli->begin_transaction();
try {
  $status = 'Lulus';
  $insB = $mysqli->prepare("INSERT INTO tempahan (pemohon_id, bilik_id, tarikh_tempahan, tujuan, status, lampiran) VALUES (?, ?, ?, ?, ?, ?)");
  $insB->bind_param('iissss', $pemohon_id, $bilik_id, $tarikh, $tujuan, $status, $lampiran_path);
  $insB->execute();
  $booking_id = $mysqli->insert_id;
  $insB->close();

  $insS = $mysqli->prepare("INSERT INTO sesi_tempahan (tempahan_id, masa_mula, masa_tamat) VALUES (?, ?, ?)");
  $insS->bind_param('iss', $booking_id, $masa_mula, $masa_tamat);
  $insS->execute();
  $insS->close();

  $mysqli->commit();
  header('Location: admindashboard.php?status=success');
} catch (Exception $e) {
  $mysqli->rollback();
  header('Location: admindashboard.php?status=error');
}
exit;
