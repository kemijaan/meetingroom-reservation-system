<?php
$icon = static function (string $name, int $size = 18): string {
    $paths = [
        'office' => '<path d="M2.5 9 12 3l9.5 6M3 21h18M5 18h14M7 10v8m5-8v8m5-8v8"/><path d="M11.99 7h.02"/>',
        'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18m-13 5h2m4 0h2"/>',
        'grid' => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
        'inbox' => '<path d="M4 4h16l2 11v4a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1v-4Zm-2 11h6l2 3h4l2-3h6"/>',
        'folder' => '<path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2Z"/>',
        'user' => '<circle cx="12" cy="8" r="3.5"/><path d="M5 21v-2a5 5 0 0 1 5-5h4a5 5 0 0 1 5 5v2"/>',
        'users' => '<circle cx="9" cy="8" r="3.5"/><path d="M3 20v-2a4 4 0 0 1 4-4h4a4 4 0 0 1 4 4v2m2-15a3 3 0 0 1 0 6m4 9v-2a4 4 0 0 0-3-4"/>',
        'activity' => '<path d="M3 12h4l3-8 4 16 3-8h4"/>',
        'menu' => '<path d="M4 6h16M4 12h16M4 18h16"/>',
        'external' => '<path d="M14 4h6v6m0-6-9 9m8 1v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1h5"/>',
        'logout' => '<path d="M10 4H5v16h5m4-4 4-4-4-4m4 4H8"/>',
        'left' => '<path d="m14 6-6 6 6 6"/>',
        'right' => '<path d="m10 6 6 6-6 6"/>',
        'plus' => '<path d="M12 5v14M5 12h14"/>',
        'check' => '<path d="m5 12 4 4L19 6"/>',
        'alert' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v6m0 4h.01"/>',
        'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l4 2"/>',
        'filter' => '<path d="M3 6h18M6 12h12m-8 6h4"/>',
        'file' => '<path d="M6 3h8l4 4v14H6Zm7 0v6h5M9 13h6m-6 4h6"/>',
        'lock' => '<rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3m-4 4v3"/>',
    ];
    return '<svg aria-hidden="true" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">' . $paths[$name] . '</svg>';
};
$monthNames = ['Januari', 'Februari', 'Mac', 'April', 'Mei', 'Jun', 'Julai', 'Ogos', 'September', 'Oktober', 'November', 'Disember'];
$dateLabel = static function (string $iso, bool $withDay = false) use ($monthNames): string {
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $iso);
    if ($date === false || $date->format('Y-m-d') !== $iso) {
        return $iso;
    }
    $days = ['Isnin', 'Selasa', 'Rabu', 'Khamis', 'Jumaat', 'Sabtu', 'Ahad'];
    return ($withDay ? $days[(int) $date->format('N') - 1] . ', ' : '') . $date->format('j') . ' ' . $monthNames[(int) $date->format('n') - 1] . $date->format(' Y');
};
$badge = static fn (string $state, string $label): string => '<span class="badge badge-' . $escape($state) . '">' . $escape($label) . '</span>';
$roomColor = static fn (int $id): int => ($id - 1) % 6 + 1;
$eventLabels = [
    'reservation_created' => 'Tempahan dicipta', 'reservation_approved' => 'Tempahan diluluskan',
    'reservation_updated' => 'Butiran dikemas kini', 'reservation_rejected' => 'Tempahan ditolak',
    'reservation_cancelled' => 'Tempahan dibatalkan', 'reservation_reopened' => 'Tempahan dibuka semula',
    'reservation_deleted' => 'Tempahan dipadam', 'reservation_restored' => 'Tempahan dipulihkan',
    'reservation_attachment_replaced' => 'Lampiran disimpan', 'reservation_attachment_removed' => 'Lampiran dibuang',
    'admin_account_created' => 'Akaun dicipta', 'admin_account_modified' => 'Akaun dikemas kini',
    'admin_account_activated' => 'Akaun diaktifkan', 'admin_account_deactivated' => 'Akaun dinyahaktifkan',
    'admin_password_changed' => 'Kata laluan ditukar', 'admin_password_reset_issued' => 'Kod penetapan semula dijana',
    'admin_password_reset_completed' => 'Kata laluan ditetapkan semula',
];
