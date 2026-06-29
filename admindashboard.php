<?php
// admindashboard.php - admin calendar and pending list
require_once 'config.php';
session_start();

// simple auth check (replace with your real auth)
if (!isset($_SESSION['is_admin']) || !$_SESSION['is_admin']) {
  header('Location: login.php'); exit;
}

// get pending bookings with up to two sessions (simple grouping)
$pending = [];
$sql = "
  SELECT t.id, t.tarikh_tempahan, t.tujuan, p.nama_pemohon, GROUP_CONCAT(CONCAT(s.masa_mula,'-',s.masa_tamat) SEPARATOR '|') AS sessions
  FROM tempahan t
  JOIN pemohon p ON t.pemohon_id = p.id
  LEFT JOIN sesi_tempahan s ON s.tempahan_id = t.id
  WHERE t.status = 'Menunggu Pengesahan'
  GROUP BY t.id
  ORDER BY t.tarikh_tempahan DESC
";
if ($res = $mysqli->query($sql)) {
  while ($r = $res->fetch_assoc()) $pending[] = $r;
  $res->free();
}

// reuse the same events query used in index.php to show calendar
$events = [];
$evSql = "
  SELECT s.id AS session_id, t.id AS booking_id, t.tarikh_tempahan AS date,
         s.masa_mula AS start_time, s.masa_tamat AS end_time,
         b.nama_bilik, p.nama_pemohon, t.tujuan, t.lampiran
  FROM sesi_tempahan s
  JOIN tempahan t ON s.tempahan_id = t.id
  JOIN bilik b ON t.bilik_id = b.id
  JOIN pemohon p ON t.pemohon_id = p.id
  WHERE t.status = 'Lulus'
";
if ($res2 = $mysqli->query($evSql)) {
  while ($row = $res2->fetch_assoc()) {
    $start = $row['date'] . 'T' . substr($row['start_time'],0,8);
    $end   = $row['date'] . 'T' . substr($row['end_time'],0,8);
    $title = "Room " . htmlspecialchars($row['nama_bilik']) . " — " . htmlspecialchars(substr($row['tujuan'],0,30));
    $color = '#2d3748';
    if (stripos($row['nama_bilik'],'small') !== false) $color = '#00b894';
    $events[] = [
      'id' => $row['session_id'],
      'title' => $title,
      'start' => $start,
      'end' => $end,
      'color' => $color,
      'extendedProps' => [
        'bookingId' => $row['booking_id'],
        'applicant' => $row['nama_pemohon'],
        'purpose' => $row['tujuan'],
        'attachment' => $row['lampiran']
      ]
    ];
  }
  $res2->free();
}
?>
<!doctype html>
<html>
<head><meta charset="utf-8"><title>Admin Dashboard</title>
<link href="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.8/main.min.css" rel="stylesheet" />
</head>
<body>
  <h1>Admin Dashboard</h1>
  <p><a href="logout.php">Logout</a></p>

  <section>
    <h2>Pending Bookings</h2>
    <table border="1" cellpadding="6">
      <tr><th>ID</th><th>Date</th><th>Applicant</th><th>Purpose</th><th>Sessions</th><th>Actions</th></tr>
      <?php foreach ($pending as $p): ?>
      <tr>
        <td><?php echo $p['id']; ?></td>
        <td><?php echo $p['tarikh_tempahan']; ?></td>
        <td><?php echo htmlspecialchars($p['nama_pemohon']); ?></td>
        <td><?php echo htmlspecialchars($p['tujuan']); ?></td>
        <td><?php echo htmlspecialchars($p['sessions']); ?></td>
        <td>
          <a href="update_status.php?id=<?php echo $p['id']; ?>&action=approve">Approve</a> |
          <a href="update_status.php?id=<?php echo $p['id']; ?>&action=reject">Reject</a> |
          <a href="delete_booking.php?id=<?php echo $p['id']; ?>">Delete</a>
        </td>
      </tr>
      <?php endforeach; ?>
    </table>
  </section>

  <hr>

  <section id="admin-calendar">
    <h2>Approved Schedule</h2>
    <div id="calendar"></div>
  </section>

  <script src="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.8/main.min.js"></script>
  <script>
    const events = <?php echo json_encode($events); ?>;
    document.addEventListener('DOMContentLoaded', function() {
      const calendarEl = document.getElementById('calendar');
      const calendar = new FullCalendar.Calendar(calendarEl, {
        initialView: 'dayGridMonth',
        headerToolbar: { left: 'prev,next today', center: 'title', right: 'dayGridMonth,timeGridWeek,timeGridDay' },
        events: events,
        eventClick: function(info) {
          const e = info.event.extendedProps;
          alert(`Title: ${info.event.title}\nApplicant: ${e.applicant}\nPurpose: ${e.purpose}`);
        }
      });
      calendar.render();
    });
  </script>
</body>
</html>
