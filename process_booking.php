<?php
// process_booking.php - public booking submission
require_once 'config.php';

function safeFilename($name) {
  $name = preg_replace('/[^a-zA-Z0-9._-]/', '_', $name);
  return time() . '_' . $name;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  header('Location: index.php'); exit;
}

// collect fields (basic validation)
$nama = trim($_POST['nama_pemohon'] ?? '');
$email = trim($_POST['email'] ?? '');
$no_tel = trim($_POST['no_tel'] ?? '');
$jabatan = trim($_POST['jabatan'] ?? '');
$jenis_bilik = trim($_POST['jenis_bilik'] ?? '');
$tarikh = $_POST['tarikh_tempahan'] ?? '';
$masa_mula = $_POST['masa_mula'] ?? '';
$masa_tamat = $_POST['masa_tamat'] ?? '';
$tujuan = trim($_POST['tujuan'] ?? '');

if (!$nama || !$email || !$tarikh || !$masa_mula || !$masa_tamat || !$tujuan) {
  header('Location: index.php?status=invalid'); exit;
}

// handle file upload
$lampiran_path = null;
if (!empty($_FILES['lampiran']['name'])) {
  $allowed = ['pdf','doc','docx'];
  $ext = strtolower(pathinfo($_FILES['lampiran']['name'], PATHINFO_EXTENSION));
  if (!in_array($ext, $allowed) || $_FILES['lampiran']['size'] > 5*1024*1024) {
    header('Location: index.php?status=badfile'); exit;
  }
  if (!is_dir('uploads')) mkdir('uploads', 0755, true);
  $target = 'uploads/' . safeFilename($_FILES['lampiran']['name']);
  if (!move_uploaded_file($_FILES['lampiran']['tmp_name'], $target)) {
    header('Location: index.php?status=uploaderr'); exit;
  }
  $lampiran_path = $target;
}

// lookup or create applicant
$stmt = $mysqli->prepare("SELECT id FROM pemohon WHERE email = ?");
$stmt->bind_param('s', $email);
$stmt->execute();
$stmt->bind_result($pemohon_id);
if (!$stmt->fetch()) {
  $stmt->close();
  $ins = $mysqli->prepare("INSERT INTO pemohon (nama_pemohon, jawatan, no_tel, jabatan, email) VALUES (?, '', ?, ?, ?)");
  $ins->bind_param('ssss', $nama, $no_tel, $jabatan, $email);
  $ins->execute();
  $pemohon_id = $mysqli->insert_id;
  $ins->close();
} else {
  $stmt->close();
}

// get room id
$bilik_id = get_room_id_by_name($mysqli, $jenis_bilik);

// clash check: compare against approved sessions on same date and room
$clashSql = "SELECT s.masa_mula, s.masa_tamat FROM sesi_tempahan s
  JOIN tempahan t ON s.tempahan_id = t.id
  WHERE t.tarikh_tempahan = ? AND t.bilik_id = ? AND t.status = 'Lulus'";
$cs = $mysqli->prepare($clashSql);
$cs->bind_param('si', $tarikh, $bilik_id);
$cs->execute();
$cs->bind_result($ex_start, $ex_end);
$overlap = false;
function isOverlap($a_start, $a_end, $b_start, $b_end) {
  return !($a_end <= $b_start || $a_start >= $b_end);
}
while ($cs->fetch()) {
  if (isOverlap($masa_mula, $masa_tamat, $ex_start, $ex_end)) { $overlap = true; break; }
}
$cs->close();
if ($overlap) { header('Location: index.php?status=clash'); exit; }

// insert booking + session(s) in transaction
$mysqli->begin_transaction();
try {
  $status = 'Menunggu Pengesahan';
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
  header('Location: index.php?status=success');
} catch (Exception $e) {
  $mysqli->rollback();
  header('Location: index.php?status=error');
}
exit;
