<?php
// simple login.php - for admin only
require_once 'config.php';
session_start();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $email = $_POST['email'] ?? '';
  $pass = $_POST['password'] ?? '';
  $stmt = $mysqli->prepare("SELECT accountID, accountPassword, userRole FROM account WHERE accountEmail = ?");
  $stmt->bind_param('s', $email);
  $stmt->execute();
  $stmt->bind_result($id, $hash, $role);
  if ($stmt->fetch() && password_verify($pass, $hash) && strtolower($role) === 'admin') {
    $_SESSION['is_admin'] = true;
    $_SESSION['account_id'] = $id;
    header('Location: admindashboard.php');
    exit;
  } else {
    $error = "Invalid credentials";
  }
  $stmt->close();
}
?>
<!doctype html>
<html><head><meta charset="utf-8"><title>Login</title></head><body>
<h2>Admin Login</h2>
<?php if (!empty($error)) echo "<p style='color:red'>".htmlspecialchars($error)."</p>"; ?>
<form method="post">
  <label>Email: <input type="email" name="email" required></label><br>
  <label>Password: <input type="password" name="password" required></label><br>
  <button type="submit">Login</button>
</form>
</body></html>
