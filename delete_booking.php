<?php
// delete_booking.php - delete single booking (sessions cascade)
require_once 'config.php';
session_start();
if (!isset($_SESSION['is_admin']) || !$_SESSION['is_admin']) { header('Location: login.php'); exit; }

$id = intval($_GET['id'] ?? 0);
if (!$id) { header('Location: admindashboard.php'); exit; }
$stmt = $mysqli->prepare("DELETE FROM tempahan WHERE id = ?");
$stmt->bind_param('i', $id);
$stmt->execute();
header('Location: admindashboard.php?status=deleted');
exit;
