<?php
// config.php - DB connection and helper functions
// Replace these with your DB credentials before use
$db_host = '127.0.0.1';
$db_user = 'db_user';
$db_pass = 'db_pass';
$db_name = 'reservation_db';

$mysqli = new mysqli($db_host, $db_user, $db_pass, $db_name);
if ($mysqli->connect_errno) {
  die("DB connect failed: " . $mysqli->connect_error);
}
$mysqli->set_charset('utf8mb4');

// Simple helper: get room id by name (creates sample mapping if needed)
function get_room_id_by_name($mysqli, $name) {
  $stmt = $mysqli->prepare("SELECT id FROM bilik WHERE nama_bilik = ?");
  $stmt->bind_param('s', $name);
  $stmt->execute();
  $stmt->bind_result($id);
  if ($stmt->fetch()) { $stmt->close(); return $id; }
  $stmt->close();
  // fallback: create room
  $stmt = $mysqli->prepare("INSERT INTO bilik (nama_bilik, kapasiti) VALUES (?, 0)");
  $stmt->bind_param('s', $name);
  $stmt->execute();
  $newId = $mysqli->insert_id;
  $stmt->close();
  return $newId;
}
