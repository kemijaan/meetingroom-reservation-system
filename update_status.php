<?php
// update_status.php - approve or reject pending booking
require_once 'config.php';
session_start();
if (!isset($_SESSION['is_admin']) || !$_SESSION['is_admin']) { header('Location: login.php'); exit; }

$id = intval($_GET['id'] ?? 0);
$action = $_GET['action'] ?? '';

if (!$id || !in_array($action, ['approve','reject'])) { header('Location: admindashboard.php'); exit; }

if ($action === 'reject') {
  $u = $mysqli->prepare("UPDATE tempahan SET status = 'Gagal' WHERE id = ?");
  $u->bind_param('i', $id);
  $u->execute();
  header('Location: admindashboard.php?status=rejected'); exit;
}

// approve: check clash and then update status
// get booking sessions
$sessions = [];
$stm = $mysqli->prepare("SELECT masa_mula, masa_tamat, tempahan_id, (SELECT bilik_id FROM tempahan WHERE id = ?) as bilik_id, (SELECT tarikh_tempahan FROM tempahan WHERE id = ?) as tarikh FROM sesi_tempahan WHERE tempahan_id = ?");
$stm->bind_param('iii', $id, $id, $id);
$stm->execute();
$stm->bind_result($m1,$m2,$tpid,$b_id,$t_date);
while ($stm->fetch()) { $sessions[] = [$m1,$m2]; }
$stm->close();

// check other approved sessions
$clashSql = "SELECT s.masa_mula, s.masa_tamat FROM sesi_tempahan s JOIN tempahan t ON s.tempahan_id = t.id
  WHERE t.tarikh_tempahan = ? AND t.bilik_id = ? AND t.status = 'Lulus' AND t.id != ?";
$cs = $mysqli->prepare($clashSql);
$cs->bind_param('sii', $t_date, $b_id, $id);
$cs->execute();
$cs->bind_result($ex_start, $ex_end);
$overlap = false;
while ($cs->fetch()) {
  foreach ($sessions as $s) {
    if (!($s[1] <= $ex_start || $s[0] >= $ex_end)) { $overlap = true; break 2; }
  }
}
$cs->close();
if ($overlap) { header("Location: admindashboard.php?status=clash"); exit; }

$u = $mysqli->prepare("UPDATE tempahan SET status = 'Lulus' WHERE id = ?");
$u->bind_param('i', $id);
$u->execute();
header('Location: admindashboard.php?status=approved');
exit;
