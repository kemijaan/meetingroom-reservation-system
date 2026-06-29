<?php
// index.php - Public booking page with calendar
require_once 'config.php';
session_start();

// build events array from approved sessions
$events = [];
$sql = "
  SELECT s.id AS session_id, t.id AS booking_id, t.tarikh_tempahan AS date,
         s.masa_mula AS start_time, s.masa_tamat AS end_time,
         b.nama_bilik, p.nama_pemohon, t.tujuan, t.lampiran
  FROM sesi_tempahan s
  JOIN tempahan t ON s.tempahan_id = t.id
  JOIN bilik b ON t.bilik_id = b.id
  JOIN pemohon p ON t.pemohon_id = p.id
  WHERE t.status = 'Lulus'
";
if ($res = $mysqli->query($sql)) {
  while ($row = $res->fetch_assoc()) {
    $start = $row['date'] . 'T' . substr($row['start_time'],0,8);
    $end   = $row['date'] . 'T' . substr($row['end_time'],0,8);
    $title = "Room " . htmlspecialchars($row['nama_bilik']) . " — " . htmlspecialchars(substr($row['tujuan'],0,30));
    $color = '#2d3748'; // default
    // simple room color rule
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
  $res->free();
}
?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8" />
  <title>Meeting Room Reservation</title>
  <link href="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.8/main.min.css" rel="stylesheet" />
  <style>
    body { font-family: Arial, sans-serif; margin: 20px; }
    #calendar { max-width: 900px; margin: 0 auto; }
    .legend { margin-bottom: 8px; }
    .legend span { display:inline-block; width:12px;height:12px;margin-right:6px;vertical-align:middle; }
  </style>
</head>
<body>
  <h1>Meeting Room Reservation</h1>

  <section id="book-form">
    <h2>Book a Room</h2>
    <form action="process_booking.php" method="post" enctype="multipart/form-data">
      <label>Name: <input type="text" name="nama_pemohon" required></label><br>
      <label>Email: <input type="email" name="email" required></label><br>
      <label>Phone: <input type="text" name="no_tel"></label><br>
      <label>Department: <input type="text" name="jabatan"></label><br>
      <label>Room: 
        <select name="jenis_bilik">
          <option>Main Hall</option>
          <option>Small Meeting Room</option>
        </select>
      </label><br>
      <label>Date: <input type="date" name="tarikh_tempahan" required></label><br>
      <label>Start time: <input type="time" name="masa_mula" required></label>
      <label>End time: <input type="time" name="masa_tamat" required></label><br>
      <label>Purpose: <input type="text" name="tujuan" required></label><br>
      <label>Attachment: <input type="file" name="lampiran"></label><br>
      <button type="submit">Submit Booking</button>
    </form>
  </section>

  <hr>

  <section id="schedule">
    <h2>Schedule</h2>
    <div class="legend">
      <span style="background:#2d3748"></span> Main Hall
      <span style="background:#00b894; margin-left:10px;"></span> Small Meeting Room
    </div>
    <div id='calendar'></div>
  </section>

  <script src="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.8/main.min.js"></script>
  <script>
    const events = <?php echo json_encode($events); ?>;
    document.addEventListener('DOMContentLoaded', function() {
      const calendarEl = document.getElementById('calendar');
      const calendar = new FullCalendar.Calendar(calendarEl, {
        initialView: 'dayGridMonth',
        headerToolbar: {
          left: 'prev,next today',
          center: 'title',
          right: 'dayGridMonth,timeGridWeek,timeGridDay'
        },
        events: events,
        eventClick: function(info) {
          const e = info.event.extendedProps;
          let html = `<strong>${info.event.title}</strong><br>`;
          html += `Applicant: ${e.applicant}<br>`;
          html += `Purpose: ${e.purpose}<br>`;
          if (e.attachment) {
            html += `<a href="${e.attachment}" target="_blank">Download attachment</a><br>`;
          }
          alert(html.replace(/<br>/g, "\n").replace(/<[^>]+>/g,""));
        }
      });
      calendar.render();
    });
  </script>
</body>
</html>
